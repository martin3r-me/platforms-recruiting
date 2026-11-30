<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecVorschuss;

/**
 * Vorschuss anfordern (Portal), freigeben, kürzen, ablehnen und vom Büro anlegen
 * (Clara 20.11.2026: „Ist es mir zukünftig noch möglich manuell Vorschüsse auszulösen …?“).
 *
 * Anfordern und Büro-Vorschuss laufen je Anstellung nacheinander (Sperre auf der Mitarbeiter-Zeile),
 * damit zwei schnelle Anforderungen zusammen nie über die Grenze kommen.
 *
 * Ergebnisse: ok | ungueltig | zu_hoch | schon_entschieden | im_lauf | aus | gesperrt | ohne_firma | kein_lohn | akte
 *
 * Entscheiden (freigeben, ablehnen, zurückziehen) geht auch bei ausgeschaltetem Vorschuss — sonst blieben
 * offene Anforderungen nach dem Abschalten für immer liegen.
 */
class VorschussDienst
{
    public const MAX_CENT = 500000;

    public function __construct(
        private readonly VorschussEinstellungen $einstellungen,
        private readonly VorschussRechner $rechner,
    ) {}

    public function anfordern(RecEmployee $e, int $cent, \DateTimeInterface $jetzt, string $wer): string
    {
        if ($cent < 100 || $cent > self::MAX_CENT) {
            return 'ungueltig';
        }

        return $this->gesperrt($e, function (RecEmployee $frisch) use ($cent, $jetzt, $wer) {
            $hindernis = $this->rechner->hindernis($frisch);
            if ($hindernis !== null) {
                return $hindernis;
            }
            $r = $this->rechner->rechne($frisch, $jetzt);
            if ($cent > $r['verfuegbarCent']) {
                return 'zu_hoch';
            }
            $ohneFreigabe = $this->einstellungen->ohneFreigabe();
            RecVorschuss::create([
                'team_id'          => $this->einstellungen->teamId() ?: null,
                'rec_employee_id'  => (int) $frisch->id,
                'firma'            => VorschussRechner::firma($frisch->personnel_number),
                'monat'            => $r['monat'],
                'quelle'           => RecVorschuss::QUELLE_PORTAL,
                'status'           => $ohneFreigabe ? RecVorschuss::FREIGEGEBEN : RecVorschuss::ANGEFORDERT,
                'angefordert_cent' => $cent,
                'betrag_cent'      => $ohneFreigabe ? $cent : null,
                'angefordert_von'  => mb_substr($wer, 0, 120),
                'entschieden_at'   => $ohneFreigabe ? now() : null,
                'entschieden_von'  => $ohneFreigabe ? 'automatisch' : null,
            ]);

            return 'ok';
        });
    }

    /** Freigeben, auf Wunsch gekürzt (nie höher als angefordert). */
    public function freigeben(RecVorschuss $v, ?int $cent, string $wer): string
    {
        return $this->entscheiden($v, function (RecVorschuss $frisch) use ($cent, $wer) {
            $betrag = $cent ?? (int) $frisch->angefordert_cent;
            if ($betrag < 100 || $betrag > (int) $frisch->angefordert_cent) {
                return 'ungueltig';
            }
            if ((bool) (\Platform\Recruiting\Models\RecEmployeeHrData::query()->where('rec_employee_id', $frisch->rec_employee_id)->value('kein_vorschuss') ?? false)) {
                return 'gesperrt'; // nach der Anforderung gesetzt (z. B. Pfändung): nur noch ablehnen
            }
            $frisch->update([
                'status' => RecVorschuss::FREIGEGEBEN, 'betrag_cent' => $betrag,
                'entschieden_at' => now(), 'entschieden_von' => mb_substr($wer, 0, 120),
            ]);

            return 'ok';
        });
    }

    public function ablehnen(RecVorschuss $v, string $notiz, string $wer): string
    {
        $notiz = trim($notiz);
        if (mb_strlen($notiz) > 255) {
            return 'ungueltig';
        }

        return $this->entscheiden($v, function (RecVorschuss $frisch) use ($notiz, $wer) {
            $frisch->update([
                'status' => RecVorschuss::ABGELEHNT, 'notiz' => $notiz !== '' ? $notiz : null,
                'entschieden_at' => now(), 'entschieden_von' => mb_substr($wer, 0, 120),
            ]);

            return 'ok';
        });
    }

    /**
     * Freigegeben, aber noch in keiner Datei: zurückziehen (z. B. Tippfehler beim Büro-Vorschuss, keine IBAN).
     * Gilt danach als abgelehnt und zählt nicht mehr.
     */
    public function zurueckziehen(RecVorschuss $v, string $notiz, string $wer): string
    {
        $notiz = trim($notiz);
        if ($notiz === '' || mb_strlen($notiz) > 255) {
            return 'ungueltig';
        }

        return DB::connection($v->getConnectionName())->transaction(function () use ($v, $notiz, $wer) {
            $frisch = RecVorschuss::query()->whereKey($v->getKey())->lockForUpdate()->first();
            if ($frisch === null) {
                return 'ungueltig';
            }
            if ($frisch->rec_vorschuss_lauf_id !== null) {
                return 'im_lauf';
            }
            if ($frisch->status !== RecVorschuss::FREIGEGEBEN) {
                return 'schon_entschieden';
            }
            $frisch->update([
                'status' => RecVorschuss::ABGELEHNT, 'notiz' => 'zurückgezogen: ' . $notiz,
                'entschieden_at' => now(), 'entschieden_von' => mb_substr($wer, 0, 120),
            ]);

            return 'ok';
        });
    }

    /**
     * Vom Büro angelegt (z. B. Nachbuchung aus dem Vormonat): ohne Stunden-Grenze und ohne Akten-Prüfung,
     * Clara entscheidet selbst; gleich freigegeben. Braucht Schalter und Firmenkennung.
     */
    public function anlegen(RecEmployee $e, int $cent, string $notiz, \DateTimeInterface $jetzt, string $wer): string
    {
        $notiz = trim($notiz);
        if ($cent < 100 || $cent > self::MAX_CENT || $notiz === '' || mb_strlen($notiz) > 255) {
            return 'ungueltig';
        }

        return $this->gesperrt($e, function (RecEmployee $frisch) use ($cent, $notiz, $jetzt, $wer) {
            if (!$this->einstellungen->aktiv()) {
                return 'aus';
            }
            $firma = VorschussRechner::firma($frisch->personnel_number);
            if ($firma === null) {
                return 'ohne_firma';
            }
            if ((bool) (\Platform\Recruiting\Models\RecEmployeeHrData::query()->where('rec_employee_id', $frisch->id)->value('kein_vorschuss') ?? false)) {
                return 'gesperrt'; // Haken „kein Vorschuss“ (z. B. Pfändung): erst in der Akte lösen
            }
            RecVorschuss::create([
                'team_id'          => $this->einstellungen->teamId() ?: null,
                'rec_employee_id'  => (int) $frisch->id,
                'firma'            => $firma,
                'monat'            => VorschussRechner::monat($jetzt),
                'quelle'           => RecVorschuss::QUELLE_BUERO,
                'status'           => RecVorschuss::FREIGEGEBEN,
                'angefordert_cent' => $cent,
                'betrag_cent'      => $cent,
                'notiz'            => $notiz,
                'angefordert_von'  => mb_substr($wer, 0, 120),
                'entschieden_at'   => now(),
                'entschieden_von'  => mb_substr($wer, 0, 120),
            ]);

            return 'ok';
        });
    }

    /** @param \Closure(RecEmployee): string $schritt */
    private function gesperrt(RecEmployee $e, \Closure $schritt): string
    {
        return DB::connection($e->getConnectionName())->transaction(function () use ($e, $schritt) {
            $frisch = RecEmployee::query()->whereKey($e->getKey())->lockForUpdate()->first();

            return $frisch === null ? 'ungueltig' : $schritt($frisch);
        });
    }

    /** Nur offene Anforderungen; nie, wenn schon in einer SEPA-Datei. @param \Closure(RecVorschuss): string $schritt */
    private function entscheiden(RecVorschuss $v, \Closure $schritt): string
    {
        return DB::connection($v->getConnectionName())->transaction(function () use ($v, $schritt) {
            $frisch = RecVorschuss::query()->whereKey($v->getKey())->lockForUpdate()->first();
            if ($frisch === null) {
                return 'ungueltig';
            }
            if ($frisch->rec_vorschuss_lauf_id !== null) {
                return 'im_lauf';
            }
            if ($frisch->status !== RecVorschuss::ANGEFORDERT) {
                return 'schon_entschieden';
            }

            return $schritt($frisch);
        });
    }
}

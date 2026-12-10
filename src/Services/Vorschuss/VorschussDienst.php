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
 * Ergebnisse: ok | ungueltig | zu_hoch | schon_entschieden | im_lauf | aus | gesperrt | ohne_firma | kein_lohn | akte | keine_iban
 *             | neue_iban (Freigabe auf eine IBAN unter der Frist nur durch den Freigeber)
 *             | iban_geaendert (die IBAN ist seit dem Anzeigen der Liste eine andere — neu ansehen)
 *
 * IBAN-Schutz (30.11.2026): jeder freigegebene Vorschuss merkt sich die IBAN (Hash), auf die er freigegeben
 * wurde. Automatisch freigegeben wird nur auf eine vertraute IBAN (seit der Frist unverändert); sonst
 * bleibt die Anforderung offen und Clara entscheidet.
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
        private readonly ?IbanWache $wache = null,
    ) {}

    private function wache(): IbanWache
    {
        return $this->wache ?? new IbanWache($this->einstellungen);
    }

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
            $iban = $this->wache()->beobachte($frisch, $jetzt);
            if ($iban === null) {
                return 'keine_iban';
            }
            // Vollautomatisch nur auf eine vertraute IBAN; eine neue geht zu Clara.
            $ohneFreigabe = $this->einstellungen->ohneFreigabe() && $this->wache()->vertraut($iban, $jetzt);
            $hinweis = $this->einstellungen->ohneFreigabe() && !$ohneFreigabe ? $this->wache()->hinweis($iban, $jetzt) : null;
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
                'iban_hash'        => $ohneFreigabe ? $iban->iban_hash : null,
                'notiz'            => $hinweis,
            ]);

            return 'ok';
        });
    }

    /**
     * Freigeben, auf Wunsch gekürzt (nie höher als angefordert). $gesehen = Beobachtungs-ID der IBAN, die beim
     * Klicken angezeigt wurde (Liste); passt sie nicht mehr, wird nicht freigegeben. Auf eine neue IBAN nur durch
     * den Freigeber ($werEmail).
     */
    public function freigeben(RecVorschuss $v, ?int $cent, string $wer, ?string $werEmail = null, ?int $gesehen = null): string
    {
        return self::melde($v, \Platform\Recruiting\Jobs\SendPortalPush::ART_VORSCHUSS_FREIGEGEBEN, $this->entscheiden($v, function (RecVorschuss $frisch) use ($cent, $wer, $werEmail, $gesehen) {
            $betrag = $cent ?? (int) $frisch->angefordert_cent;
            if ($betrag < 100 || $betrag > (int) $frisch->angefordert_cent) {
                return 'ungueltig';
            }
            if ((bool) (\Platform\Recruiting\Models\RecEmployeeHrData::query()->where('rec_employee_id', $frisch->rec_employee_id)->value('kein_vorschuss') ?? false)) {
                return 'gesperrt'; // nach der Anforderung gesetzt (z. B. Pfändung): nur noch ablehnen
            }
            $emp = RecEmployee::query()->find($frisch->rec_employee_id);
            $iban = $emp === null ? null : $this->wache()->beobachte($emp, now());
            if ($iban === null) {
                return 'keine_iban';
            }
            if ($gesehen !== null && (int) $iban->id !== $gesehen) {
                return 'iban_geaendert';
            }
            if (!$this->wache()->vertraut($iban, now()) && !$this->einstellungen->istFreigeber($werEmail)) {
                return 'neue_iban';
            }
            $frisch->update([
                'iban_hash' => $iban->iban_hash,
                'status' => RecVorschuss::FREIGEGEBEN, 'betrag_cent' => $betrag,
                'entschieden_at' => now(), 'entschieden_von' => mb_substr($wer, 0, 120),
            ]);

            return 'ok';
        }));
    }

    /**
     * Benachrichtigung im Portal zur Entscheidung (Sebastian 10.12.2026) — NACH der Transaktion und nur bei
     * 'ok'. Ohne Betrag. Wirft nie; an der Entscheidung selbst aendert sie nichts.
     */
    private static function melde(RecVorschuss $v, ?string $art, string $ergebnis): string
    {
        if ($ergebnis === 'ok' && $art !== null) {
            \Platform\Recruiting\Services\Push\PortalPushHinweis::fuer((int) $v->rec_employee_id, $art);
        }

        return $ergebnis;
    }

    public function ablehnen(RecVorschuss $v, string $notiz, string $wer): string
    {
        $notiz = trim($notiz);
        if (mb_strlen($notiz) > 255) {
            return 'ungueltig';
        }

        return self::melde($v, \Platform\Recruiting\Jobs\SendPortalPush::ART_VORSCHUSS_ABGELEHNT, $this->entscheiden($v, function (RecVorschuss $frisch) use ($notiz, $wer) {
            $frisch->update([
                'status' => RecVorschuss::ABGELEHNT, 'notiz' => $notiz !== '' ? $notiz : null,
                'entschieden_at' => now(), 'entschieden_von' => mb_substr($wer, 0, 120),
            ]);

            return 'ok';
        }));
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

        // Benachrichtigt wird nur bei einem Vorschuss, den der Mitarbeiter SELBST angefordert hat: er hat
        // „freigegeben“ gehoert oder gesehen und muss dann auch das Zurueckziehen erfahren. Einen vom Buero
        // angelegten Vorschuss (Hauptfall des Zurueckziehens: Tippfehler) kennt er gar nicht — „abgelehnt“
        // waere dort irrefuehrend (Review 10.12.).
        $selbst = (string) $v->quelle === RecVorschuss::QUELLE_PORTAL;

        return self::melde($v, $selbst ? \Platform\Recruiting\Jobs\SendPortalPush::ART_VORSCHUSS_ABGELEHNT : null, DB::connection($v->getConnectionName())->transaction(function () use ($v, $notiz, $wer) {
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
        }));
    }

    /**
     * Vom Büro angelegt (z. B. Nachbuchung aus dem Vormonat): ohne Stunden-Grenze und ohne Akten-Prüfung,
     * Clara entscheidet selbst; gleich freigegeben. Braucht Schalter und Firmenkennung.
     */
    public function anlegen(RecEmployee $e, int $cent, string $notiz, \DateTimeInterface $jetzt, string $wer, ?string $werEmail = null): string
    {
        $notiz = trim($notiz);
        if ($cent < 100 || $cent > self::MAX_CENT || $notiz === '' || mb_strlen($notiz) > 255) {
            return 'ungueltig';
        }

        return $this->gesperrt($e, function (RecEmployee $frisch) use ($cent, $notiz, $jetzt, $wer, $werEmail) {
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
            $iban = $this->wache()->beobachte($frisch, $jetzt);
            if ($iban === null) {
                return 'keine_iban';
            }
            if (!$this->wache()->vertraut($iban, $jetzt) && !$this->einstellungen->istFreigeber($werEmail)) {
                return 'neue_iban';
            }
            RecVorschuss::create([
                'iban_hash'        => $iban->iban_hash,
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

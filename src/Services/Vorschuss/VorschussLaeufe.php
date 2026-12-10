<?php

namespace Platform\Recruiting\Services\Vorschuss;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecVorschuss;
use Platform\Recruiting\Models\RecVorschussLauf;
use Platform\Recruiting\Services\Zeit\ZeitAnzeige;

/**
 * Bündelt die freigegebenen Vorschüsse je Firma zu einer SEPA-Datei (Markus 11.11.2026: „hier immer eine
 * gebündelte Datei final an mich senden um Uhrzeit 17 Uhr täglich“). Die Datei wird beim Erzeugen
 * festgehalten; Markus lädt sie im HCM herunter — damit gilt der Lauf als bezahlt (Markus 01.12.2026) — und bei der Bank hoch.
 *
 * Ein Vorschuss steckt in höchstens einem Lauf. Ohne gültige IBAN des Mitarbeiters bleibt er
 * freigegeben liegen und steht als Problem in der Hinweis-Mail.
 */
class VorschussLaeufe
{
    public function __construct(
        private readonly VorschussEinstellungen $einstellungen,
        private readonly ?IbanWache $wache = null,
    ) {}

    /**
     * @return array{laeufe: list<RecVorschussLauf>, probleme: list<string>}
     */
    public function erzeugen(\DateTimeInterface $jetzt): array
    {
        $laeufe = [];
        $probleme = [];
        if (!$this->einstellungen->aktiv()) {
            return ['laeufe' => [], 'probleme' => []];
        }
        $team = $this->einstellungen->teamId();
        foreach (VorschussEinstellungen::FIRMEN as $firma => $firmenName) {
            $kandidaten = RecVorschuss::query()
                ->with('employee:id,first_name,last_name,personnel_number,iban,account_holder')
                ->where('status', RecVorschuss::FREIGEGEBEN)
                ->whereNull('rec_vorschuss_lauf_id')
                ->where('firma', $firma)
                ->when($team > 0, fn ($q) => $q->where(fn ($t) => $t->whereNull('team_id')->orWhere('team_id', $team)))
                ->orderBy('id')
                ->get();
            if ($kandidaten->isEmpty()) {
                continue;
            }
            $konto = $this->einstellungen->konto($firma);
            if ($konto === null) {
                $probleme[] = "{$firmenName}: kein zahlendes Konto eingetragen – {$kandidaten->count()} Vorschüsse warten.";
                continue;
            }

            $posten = [];
            $ids = [];
            foreach ($kandidaten as $v) {
                $emp = $v->employee;
                $iban = Iban::normal((string) ($emp?->iban ?? ''));
                $name = trim((string) ($emp?->account_holder ?? ''));
                if ($name === '') {
                    $name = trim((string) ($emp?->first_name ?? '') . ' ' . (string) ($emp?->last_name ?? ''));
                }
                if ($emp === null || !Iban::gueltig($iban) || SepaUeberweisung::text($name, 70) === '') {
                    $probleme[] = 'Vorschuss ' . SepaUeberweisung::betrag($v->zaehltCent()) . ' € für ' . trim((string) $emp?->personnel_number) . ': keine gültige Bankverbindung – nicht in der Datei.';
                    continue;
                }
                // IBAN-Schutz: nur auf die IBAN, auf die freigegeben wurde. Steht inzwischen eine andere in der
                // Akte (egal auf welchem Weg), geht der Vorschuss zurück zur Prüfung.
                $wache = $this->wache ?? new IbanWache($this->einstellungen);
                $beob = $wache->beobachte($emp, $jetzt, false, true);
                if ($v->iban_hash === null || !hash_equals((string) $v->iban_hash, IbanWache::hash($iban))) {
                    $notiz = trim(((string) $v->notiz) . ' · IBAN nach der Freigabe geändert – bitte neu prüfen', ' ·');
                    RecVorschuss::query()->whereKey($v->id)->whereNull('rec_vorschuss_lauf_id')->where('status', RecVorschuss::FREIGEGEBEN)
                        ->update(['status' => RecVorschuss::ANGEFORDERT, 'iban_hash' => null, 'notiz' => mb_substr($notiz, 0, 255)]);
                    $probleme[] = 'Vorschuss ' . SepaUeberweisung::betrag($v->zaehltCent()) . ' € für ' . trim((string) $emp->personnel_number) . ': IBAN seit der Freigabe geändert – zurück zur Prüfung, nicht in der Datei.';
                    continue;
                }
                if ($beob !== null && !$wache->vertraut($beob, $jetzt)) {
                    // Vom Freigeber auf eine neue IBAN freigegeben: zahlt, steht aber zur Kontrolle in der Mail.
                    $probleme[] = 'Hinweis: Vorschuss ' . SepaUeberweisung::betrag($v->zaehltCent()) . ' € für ' . trim((string) $emp->personnel_number)
                        . ' geht auf eine neue IBAN (' . $beob->iban_maske . '), freigegeben von ' . ($v->entschieden_von ?: 'unbekannt') . '.';
                }
                if ($beob !== null && $wache->nurSelbstBestaetigt($beob, $jetzt)) {
                    // Vom Mitarbeiter mit Passwort bestätigt: zahlt ohne Frist — steht deshalb auch in der Mail.
                    $probleme[] = 'Hinweis: Vorschuss ' . SepaUeberweisung::betrag($v->zaehltCent()) . ' € für ' . trim((string) $emp->personnel_number)
                        . ' geht auf eine neue IBAN (' . $beob->iban_maske . '), vom Mitarbeiter im Portal mit Passwort bestätigt.';
                }
                $posten[] = [
                    'id'    => 'V' . $v->id,
                    'name'  => $name,
                    'iban'  => $iban,
                    'cent'  => $v->zaehltCent(),
                    'zweck' => 'Vorschuss ' . substr((string) $v->monat, 5, 2) . '/' . substr((string) $v->monat, 0, 4) . ' ' . trim((string) $emp->personnel_number),
                ];
                $ids[] = (int) $v->id;
            }
            if ($posten === []) {
                continue;
            }

            // Firmenkonto seit der letzten Datei anders? Fällt auch auf, wenn es an der Einstellungsseite
            // vorbei geändert wurde (Datenbank) — dann steht es in der Hinweis-Mail.
            $letztesKonto = RecVorschussLauf::query()->where('firma', $firma)->whereNull('verworfen_at')->whereNotNull('konto_hash')
                ->when($team > 0, fn ($q) => $q->where(fn ($t) => $t->whereNull('team_id')->orWhere('team_id', $team)))
                ->orderByDesc('id')->value('konto_hash');
            if ($letztesKonto !== null && !hash_equals((string) $letztesKonto, IbanWache::hash($konto['iban']))) {
                $probleme[] = "{$firmenName}: zahlendes Konto seit der letzten Datei geändert (jetzt " . IbanWache::maske($konto['iban']) . ') – bitte vor dem Hochladen prüfen.';
            }

            $ort = ZeitAnzeige::ortszeit($jetzt);
            // Eindeutig auch bei zwei Läufen in derselben Sekunde (Hand + Zeitplan).
            $nachricht = 'RGVS' . $firma . $ort->format('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
            $xml = SepaUeberweisung::xml($nachricht, $ort, self::ausfuehrungstag($ort), $konto, $posten);

            try {
                $laeufe[] = DB::connection((new RecVorschuss())->getConnectionName())->transaction(function () use ($team, $firma, $nachricht, $posten, $ids, $xml, $konto) {
                    $lauf = RecVorschussLauf::create([
                        'team_id'      => $team ?: null,
                        'firma'        => $firma,
                        'nachricht_id' => $nachricht,
                        'anzahl'       => count($posten),
                        'summe_cent'   => array_sum(array_column($posten, 'cent')),
                        'datei'        => $xml,
                        'konto_hash'   => IbanWache::hash($konto['iban']),
                    ]);
                    $n = RecVorschuss::query()->whereIn('id', $ids)->whereNull('rec_vorschuss_lauf_id')
                        ->where('status', RecVorschuss::FREIGEGEBEN)
                        ->update(['rec_vorschuss_lauf_id' => $lauf->id]);
                    if ($n !== count($ids)) {
                        // Ein paralleler Lauf oder eine Änderung war schneller: Datei und Zuordnung verwerfen.
                        throw new \RuntimeException('Vorschüsse haben sich während des Laufs geändert.');
                    }

                    return $lauf;
                });
            } catch (\Throwable $ex) {
                // NIE die Meldung weitergeben: bei Datenbankfehlern steht darin das SQL samt Datei (Namen, IBANs).
                Log::warning('recruiting.vorschuss.lauf_verworfen', ['firma' => $firma, 'fehler' => $ex::class]);
                $probleme[] = "{$firmenName}: Datei konnte nicht erzeugt werden – der nächste Lauf versucht es wieder.";
            }
        }

        // Offene Nachrichten „Bankverbindung geändert“ nachholen (außerhalb jeder Sperre).
        try {
            ($this->wache ?? new IbanWache($this->einstellungen))->offeneSenden();
        } catch (\Throwable $ex) {
            Log::warning('recruiting.iban.offene_senden_fehler', ['fehler' => $ex::class]);
        }

        return ['laeufe' => $laeufe, 'probleme' => $probleme];
    }

    /** Nächster Bankarbeitstag (Mo–Fr) nach dem Erzeugen: die Datei wird erst danach hochgeladen. */
    public static function ausfuehrungstag(\DateTimeInterface $erstellt): \Carbon\CarbonImmutable
    {
        $t = \Carbon\CarbonImmutable::instance(\DateTime::createFromInterface($erstellt))->addDay()->startOfDay();
        while ($t->isWeekend()) {
            $t = $t->addDay();
        }

        return $t;
    }

    /**
     * Datei verwerfen (z. B. von der Bank abgelehnt oder fehlerhaft): solange ZAS noch keinen Vorschuss daraus abgeholt hat
     * (`bei_zas`), auch wenn sie durch das Herunterladen schon als bezahlt gilt. Die Vorschüsse
     * darin sind wieder freigegeben und kommen in den nächsten Lauf; der Lauf bleibt als verworfen sichtbar.
     */
    public function verwerfen(RecVorschussLauf $lauf, string $wer): string
    {
        return DB::connection($lauf->getConnectionName())->transaction(function () use ($lauf, $wer) {
            $frisch = RecVorschussLauf::query()->whereKey($lauf->getKey())->lockForUpdate()->first();
            if ($frisch === null) {
                return 'weg';
            }
            if ($frisch->verworfen_at !== null) {
                return 'schon';
            }
            if ($frisch->bezahlt_at !== null) {
                // Seit 01.12.2026 gilt die Datei mit dem Herunterladen als bezahlt (Markus). Lehnt die Bank sie danach ab,
                // darf sie noch verworfen werden — aber nur, solange ZAS keinen Vorschuss daraus abgeholt hat.
                // Zeilen sperren: ein gleichzeitiger ZAS-Abruf (bedingter UPDATE) wartet, bis hier entschieden ist.
                $zeilen = RecVorschuss::query()->where('rec_vorschuss_lauf_id', $frisch->id)->orderBy('id')->lockForUpdate()->get(['id', 'zas_exported_at']);
                if ($zeilen->contains(fn ($v) => $v->zas_exported_at !== null)) {
                    return 'bei_zas';
                }
                RecVorschuss::query()->where('rec_vorschuss_lauf_id', $frisch->id)->where('status', RecVorschuss::BEZAHLT)
                    ->update(['status' => RecVorschuss::FREIGEGEBEN]);
            }
            $frisch->update(['verworfen_at' => now(), 'verworfen_von' => mb_substr($wer, 0, 120)]);
            RecVorschuss::query()->where('rec_vorschuss_lauf_id', $frisch->id)->where('status', RecVorschuss::FREIGEGEBEN)
                ->update(['rec_vorschuss_lauf_id' => null]);

            return 'ok';
        });
    }

    /** Markus hat die Datei heruntergeladen (Index::herunterladen): Lauf und alle Vorschüsse darin gelten als bezahlt. */
    public function bezahlt(RecVorschussLauf $lauf, string $wer): string
    {
        $ergebnis = DB::connection($lauf->getConnectionName())->transaction(function () use ($lauf, $wer) {
            $frisch = RecVorschussLauf::query()->whereKey($lauf->getKey())->lockForUpdate()->first();
            if ($frisch === null) {
                return 'weg';
            }
            // Verworfen zuerst: eine nach dem Herunterladen verworfene Datei hat beide Stempel und darf nie
            // wieder ausgeliefert werden (ihre Vorschüsse stecken schon im nächsten Lauf → doppelt bezahlt).
            if ($frisch->verworfen_at !== null) {
                return 'verworfen';
            }
            if ($frisch->bezahlt_at !== null) {
                return 'schon';
            }
            $frisch->update(['bezahlt_at' => now(), 'bezahlt_von' => mb_substr($wer, 0, 120)]);
            RecVorschuss::query()->where('rec_vorschuss_lauf_id', $frisch->id)->update(['status' => RecVorschuss::BEZAHLT]);

            return 'ok';
        });
        // Benachrichtigung im Portal (Sebastian 10.12.2026): das Portal zeigt ab jetzt „überwiesen“. Nach der
        // Transaktion, nur beim ersten Mal ('ok'), ein Auftrag fuer alle, ohne Betrag; wirft nie.
        if ($ergebnis === 'ok') {
            try {
                \Platform\Recruiting\Services\Push\PortalPushHinweis::fuerViele(
                    RecVorschuss::query()->where('rec_vorschuss_lauf_id', $lauf->getKey())->pluck('rec_employee_id')->map(fn ($id) => (int) $id)->all(),
                    \Platform\Recruiting\Jobs\SendPortalPush::ART_VORSCHUSS_UEBERWIESEN
                );
            } catch (\Throwable) {
                // Der Lauf gilt schon als bezahlt — an der Benachrichtigung darf das Herunterladen nie scheitern.
            }
        }

        return $ergebnis;
    }
}

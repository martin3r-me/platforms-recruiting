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
 * festgehalten; Markus lädt sie im HCM herunter, bei der Bank hoch und hakt den Lauf als bezahlt ab.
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
     * Datei verwerfen (z. B. von der Bank abgelehnt oder fehlerhaft): nur solange sie nicht bezahlt ist. Die Vorschüsse
     * darin sind wieder freigegeben und kommen in den nächsten Lauf; der Lauf bleibt als verworfen sichtbar.
     */
    public function verwerfen(RecVorschussLauf $lauf, string $wer): string
    {
        return DB::connection($lauf->getConnectionName())->transaction(function () use ($lauf, $wer) {
            $frisch = RecVorschussLauf::query()->whereKey($lauf->getKey())->lockForUpdate()->first();
            if ($frisch === null) {
                return 'weg';
            }
            if ($frisch->bezahlt_at !== null) {
                return 'bezahlt';
            }
            if ($frisch->verworfen_at !== null) {
                return 'schon';
            }
            $frisch->update(['verworfen_at' => now(), 'verworfen_von' => mb_substr($wer, 0, 120)]);
            RecVorschuss::query()->where('rec_vorschuss_lauf_id', $frisch->id)->where('status', RecVorschuss::FREIGEGEBEN)
                ->update(['rec_vorschuss_lauf_id' => null]);

            return 'ok';
        });
    }

    /** Markus hat die Datei bei der Bank hochgeladen: Lauf und alle Vorschüsse darin sind bezahlt. */
    public function bezahlt(RecVorschussLauf $lauf, string $wer): string
    {
        return DB::connection($lauf->getConnectionName())->transaction(function () use ($lauf, $wer) {
            $frisch = RecVorschussLauf::query()->whereKey($lauf->getKey())->lockForUpdate()->first();
            if ($frisch === null) {
                return 'weg';
            }
            if ($frisch->bezahlt_at !== null) {
                return 'schon';
            }
            if ($frisch->verworfen_at !== null) {
                return 'verworfen';
            }
            $frisch->update(['bezahlt_at' => now(), 'bezahlt_von' => mb_substr($wer, 0, 120)]);
            RecVorschuss::query()->where('rec_vorschuss_lauf_id', $frisch->id)->update(['status' => RecVorschuss::BEZAHLT]);

            return 'ok';
        });
    }
}

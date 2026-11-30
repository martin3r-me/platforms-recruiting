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
    public function __construct(private readonly VorschussEinstellungen $einstellungen) {}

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

            $ort = ZeitAnzeige::ortszeit($jetzt);
            $nachricht = 'RGVS' . $firma . $ort->format('YmdHis');
            $xml = SepaUeberweisung::xml($nachricht, $ort, $ort, $konto, $posten);

            try {
                $laeufe[] = DB::connection((new RecVorschuss())->getConnectionName())->transaction(function () use ($team, $firma, $nachricht, $posten, $ids, $xml) {
                    $lauf = RecVorschussLauf::create([
                        'team_id'      => $team ?: null,
                        'firma'        => $firma,
                        'nachricht_id' => $nachricht,
                        'anzahl'       => count($posten),
                        'summe_cent'   => array_sum(array_column($posten, 'cent')),
                        'datei'        => $xml,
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
                Log::warning('recruiting.vorschuss.lauf_verworfen', ['firma' => $firma, 'fehler' => $ex->getMessage()]);
                $probleme[] = "{$firmenName}: Datei nicht erzeugt ({$ex->getMessage()}) – nächster Lauf versucht es wieder.";
            }
        }

        return ['laeufe' => $laeufe, 'probleme' => $probleme];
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
            $frisch->update(['bezahlt_at' => now(), 'bezahlt_von' => mb_substr($wer, 0, 120)]);
            RecVorschuss::query()->where('rec_vorschuss_lauf_id', $frisch->id)->update(['status' => RecVorschuss::BEZAHLT]);

            return 'ok';
        });
    }
}

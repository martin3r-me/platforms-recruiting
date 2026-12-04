<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Services\AktenVerlauf;

/**
 * Stellt das Geschlecht wieder her, das VOR einem ZAS-Kippen in der Akte
 * stand (Vorfall 04.12.2026).
 *
 * ZAS fuehrt fuer RG- und MA-Akte derselben Person teils verschiedene
 * Geschlechter; ueber Lieferung + Spiegel kippte der Wert in beiden Akten hin
 * und her. Der Verlauf der Akte (rec_employee_field_changes) kennt jeden
 * Schritt. Je Akte gilt der ALTE Wert der ersten Aenderung seit --seit, die
 * von einer ZAS-Lieferung ("zas") oder dem Spiegel ("spiegel") kam.
 *
 * Nicht angefasst wird eine Akte, in der seit --seit auch ein Mensch das
 * Geschlecht geaendert hat (HR oder Portal) — dessen Angabe gilt. Das gilt
 * auch, wenn der Mensch die ANDERE Akte der Person geaendert hat und der Wert
 * nur per Spiegel hierher kam. Ein frueherer Lauf dieses Befehls zaehlt nicht
 * als Mensch, der Befehl ist also wiederholbar.
 *
 * Ohne --schreiben nur Liste (Akten-Nummern und Werte, keine Namen). Kein
 * Export-Marker, kein updated_at; jede Ruecknahme steht im Verlauf ("abgleich").
 */
final class GeschlechtZuruecksetzen extends Command
{
    protected $signature = 'recruiting:geschlecht-zuruecksetzen
        {--seit= : Zeitpunkt, ab dem die Aenderungen zurueckgenommen werden, z. B. "2026-12-04 00:00:00" (Pflicht)}
        {--schreiben : wirklich schreiben; ohne diesen Schalter nur Liste}';

    protected $description = 'Geschlecht auf den Stand vor den ZAS-/Spiegel-Aenderungen seit --seit zuruecksetzen; ohne --schreiben nur Liste';

    public function handle(): int
    {
        $seit = trim((string) $this->option('seit'));
        if (preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $seit) !== 1) {
            $this->error('--seit fehlt oder ist kein Datum (JJJJ-MM-TT oder JJJJ-MM-TT HH:MM:SS). Es wird nichts geschrieben.');

            return self::FAILURE;
        }
        $schreiben = (bool) $this->option('schreiben');

        $zeilen = DB::table('rec_employee_field_changes')
            ->where('field', 'gender')->where('created_at', '>=', $seit)
            ->orderBy('id')->get(['rec_employee_id', 'old_value', 'new_value', 'source', 'note']);

        $jeAkte = [];
        foreach ($zeilen as $z) {
            $jeAkte[(int) $z->rec_employee_id][] = $z;
        }

        // Akten, in denen seit --seit ein MENSCH das Geschlecht geaendert hat.
        // Fruehere Laeufe dieses Befehls ("abgleich") zaehlen nicht als Mensch.
        $maschine = [AktenVerlauf::ZAS, AktenVerlauf::SPIEGEL, AktenVerlauf::ABGLEICH];
        $vonHand = [];
        foreach ($jeAkte as $id => $schritte) {
            foreach ($schritte as $s) {
                if (!in_array((string) $s->source, $maschine, true)) {
                    $vonHand[$id] = true;
                }
            }
        }

        $zurueck = 0;
        $schonRichtig = 0;
        $mensch = 0;
        $leerVorher = 0;
        foreach ($jeAkte as $id => $schritte) {
            // Von Hand geaendert — in dieser Akte, oder in der Akte, aus der
            // der Spiegel den Wert hierher getragen hat ("aus Akte #id"): HR
            // aendert EINE Akte, die andere bekommt nur den Spiegel-Eintrag.
            $grund = isset($vonHand[$id]) ? 'in dieser Akte' : null;
            foreach ($schritte as $s) {
                if ($grund === null && (string) $s->source === AktenVerlauf::SPIEGEL
                    && preg_match('/#(\d+)/', (string) $s->note, $m) === 1 && isset($vonHand[(int) $m[1]])) {
                    $grund = 'in der anderen Akte #' . $m[1];
                }
            }
            if ($grund !== null) {
                $mensch++;
                $this->line("  bleibt   #{$id}: seit {$seit} auch von Hand geaendert ({$grund})");
                continue;
            }
            $vorher = trim((string) $schritte[0]->old_value);
            if ($vorher === '') {
                $leerVorher++;   // ZAS hat nur nachgetragen — das bleibt
                continue;
            }
            $akte = DB::table('rec_employees')->where('id', $id)->first(['id', 'personnel_number', 'gender', 'is_test']);
            if ($akte === null || (bool) $akte->is_test) {
                continue;
            }
            $jetzt = trim((string) $akte->gender);
            if ($jetzt === $vorher) {
                $schonRichtig++;
                continue;
            }
            $zurueck++;
            $this->line(sprintf('  %s #%d (%s): %s  ->  %s  (%d Aenderungen)', $schreiben ? 'zurueck ' : 'wuerde  ',
                $id, $akte->personnel_number ?? '-', $jetzt === '' ? 'leer' : $jetzt, $vorher, count($schritte)));
            if ($schreiben) {
                DB::transaction(function () use ($id, $jetzt, $vorher, $seit) {
                    DB::table('rec_employees')->where('id', $id)->update(['gender' => $vorher]);
                    AktenVerlauf::schreibe($id, ['gender' => ['old' => $jetzt, 'new' => $vorher]], AktenVerlauf::ABGLEICH, "Stand vor dem ZAS-Kippen seit {$seit}");
                });
            }
        }

        $this->line('');
        $this->line(($schreiben ? 'Akten zurueckgesetzt: ' : 'Akten, die zurueckgesetzt wuerden: ') . $zurueck);
        $this->line("Stehen schon auf dem alten Wert: {$schonRichtig}");
        $this->line("Von Hand geaendert, nicht angefasst: {$mensch}");
        $this->line("Nur Nachtrag in ein leeres Feld, bleibt: {$leerVorher}");
        $this->line($schreiben ? 'Geschrieben. Kein Export-Marker gesetzt.' : 'Nur Liste — nichts geschrieben. Mit --schreiben ausfuehren.');

        return self::SUCCESS;
    }
}

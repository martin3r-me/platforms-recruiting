<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\AktenVerlauf;
use Platform\Recruiting\Services\IfsgBelehrungsStand;
use Platform\Recruiting\Support\KrankenkasseReal;

/**
 * Fuellt das neue Feld "Krankenkasse real" im Bestand (04.12.2026).
 *
 * Je Mensch (alle seine Nicht-Test-Akten):
 *  - Steht "Krankenkasse real" schon in einer Akte (eindeutig), bekommen die
 *    anderen Akten denselben Wert, wo das Feld leer ist.
 *  - Sonst wird aus "Krankenkasse" abgeleitet: alle Werte, die NICHT die
 *    Knappschaft sind. Genau eine Kasse -> sie ist die persoenliche.
 *  - Zwei verschiedene Kassen, oder nur die Knappschaft: nichts schreiben,
 *    in der Liste als "unklar" bzw. "nur Knappschaft" zaehlen. Dort liefert
 *    die naechste ZAS-Lieferung (Spalte KKreal) oder HR den Wert.
 *
 * Geschrieben wird nur in LEERE Felder, nie ueberschrieben. Ohne --schreiben
 * nur Liste. Kein Export-Marker, kein updated_at; jede Aenderung steht im
 * Verlauf der Akte (Quelle "abgleich").
 */
final class KrankenkasseRealAuffuellen extends Command
{
    protected $signature = 'recruiting:krankenkasse-real-auffuellen
        {--schreiben : wirklich schreiben; ohne diesen Schalter nur zaehlen}
        {--liste : jede Akte einzeln ausgeben (sonst nur unklare Faelle und Summen)}';

    protected $description = '"Krankenkasse real" im Bestand fuellen (aus vorhandenem Wert oder eindeutig aus "Krankenkasse"); ohne --schreiben nur Liste';

    public function handle(): int
    {
        $schreiben = (bool) $this->option('schreiben');
        $einzeln = (bool) $this->option('liste');
        $stand = new IfsgBelehrungsStand();

        $erledigt = [];
        $akten = 0;
        $menschen = 0;
        $unklar = 0;
        $nurKnappschaft = 0;
        $ohneAngabe = 0;

        $alle = RecEmployee::query()->where('is_test', false)->orderBy('id')->get();
        foreach ($alle as $akte) {
            if (isset($erledigt[(int) $akte->id])) {
                continue;
            }
            $ids = $stand->akten($akte);
            $zeilen = DB::table('rec_employees')->whereIn('id', $ids)->where('is_test', false)->orderBy('id')
                ->get(['id', 'personnel_number', KrankenkasseReal::MELDESTELLE, KrankenkasseReal::FELD]);
            foreach ($zeilen as $z) {
                $erledigt[(int) $z->id] = true;
            }
            $erledigt[(int) $akte->id] = true;

            $leere = $zeilen->filter(fn ($z) => KrankenkasseReal::norm($z->{KrankenkasseReal::FELD}) === null);
            if ($leere->isEmpty()) {
                continue;
            }

            $vorhanden = [];
            foreach ($zeilen as $z) {
                $n = KrankenkasseReal::norm($z->{KrankenkasseReal::FELD});
                if ($n !== null && !KrankenkasseReal::istKnappschaft($n)) {
                    $vorhanden[$n] = trim((string) $z->{KrankenkasseReal::FELD});
                }
            }
            $name = fn () => $zeilen->map(fn ($z) => '#' . $z->id . ' (' . ($z->personnel_number ?? '-') . '): '
                . (trim((string) $z->{KrankenkasseReal::MELDESTELLE}) ?: 'leer'))->implode(', ');

            if (count($vorhanden) > 1) {
                $unklar++;
                $this->line('unklar (zwei verschiedene „Krankenkasse real“): ' . $name());
                continue;
            }
            $wert = count($vorhanden) === 1
                ? array_values($vorhanden)[0]
                : KrankenkasseReal::ableiten($zeilen->pluck(KrankenkasseReal::MELDESTELLE)->all());

            if ($wert === null) {
                $gefuellt = $zeilen->filter(fn ($z) => trim((string) $z->{KrankenkasseReal::MELDESTELLE}) !== '');
                if ($gefuellt->isEmpty()) {
                    $ohneAngabe++;
                } elseif ($gefuellt->every(fn ($z) => KrankenkasseReal::istKnappschaft($z->{KrankenkasseReal::MELDESTELLE}))) {
                    $nurKnappschaft++;
                } else {
                    $unklar++;
                    $this->line('unklar (zwei verschiedene Kassen): ' . $name());
                }
                continue;
            }

            $menschen++;
            foreach ($leere as $z) {
                if ($schreiben) {
                    $getroffen = DB::transaction(function () use ($z, $wert) {
                        $n = DB::table('rec_employees')->where('id', $z->id)
                            ->where(fn ($q) => $q->whereNull(KrankenkasseReal::FELD)->orWhere(KrankenkasseReal::FELD, ''))
                            ->update([KrankenkasseReal::FELD => $wert]);
                        if ($n > 0) {
                            AktenVerlauf::schreibe((int) $z->id, [KrankenkasseReal::FELD => ['old' => null, 'new' => $wert]], AktenVerlauf::ABGLEICH, 'Bestand: aus „Krankenkasse“ bzw. der anderen Akte');
                        }

                        return $n;
                    });
                    if ($getroffen === 0) {
                        continue;   // inzwischen von jemand anderem gefuellt
                    }
                }
                $akten++;
                if ($einzeln) {
                    $this->line(sprintf('  %s #%d (%s): %s', $schreiben ? 'geschrieben' : 'wuerde', $z->id, $z->personnel_number ?? '-', $wert));
                }
            }
        }

        $this->line('');
        $this->line(($schreiben ? 'Personen gefuellt: ' : 'Personen, die gefuellt wuerden: ') . $menschen);
        $this->line(($schreiben ? 'Akten geschrieben: ' : 'Akten, die geschrieben wuerden: ') . $akten);
        $this->line("Unklar (zwei verschiedene Kassen, nichts geschrieben): {$unklar}");
        $this->line("Nur Knappschaft bekannt (nichts geschrieben): {$nurKnappschaft}");
        $this->line("Ohne jede Angabe: {$ohneAngabe}");
        $this->line($schreiben ? 'Geschrieben. Kein Export-Marker gesetzt.' : 'Nur Liste — nichts geschrieben. Mit --schreiben ausfuehren.');

        return self::SUCCESS;
    }
}

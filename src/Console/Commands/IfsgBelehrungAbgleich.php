<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\AktenVerlauf;
use Platform\Recruiting\Services\IfsgBelehrungsSpiegel;
use Platform\Recruiting\Services\IfsgBelehrungsStand;

/**
 * Gleicht die Felder "IfSG-Belehrung am / gueltig bis" zwischen den Akten
 * eines Menschen an (Bestand; neue Eintraege uebernimmt der Beobachter ueber
 * IfsgBelehrungsSpiegel selbst).
 *
 * Regeln (wie recruiting:nachweisdaten-abgleich, Sebastian: "nichts Fatales"):
 *  - Ohne --schreiben wird NUR gelesen und gelistet.
 *  - Quelle ist je Mensch die Akte, deren FELDER am spaetesten enden. Ein
 *    Vertrag wird nie in ein Feld geschrieben — er gilt ohnehin (Export und
 *    Hinweis in der Akte rechnen ihn mit).
 *  - Uebernommen wird in Akten, deren Felder leer sind oder frueher enden;
 *    nie, wenn der eigene IfSG-Vertrag der Zielakte laenger gilt. Nur ein
 *    vollstaendiges Paar (am + gueltig bis) wird uebernommen.
 *  - Kein updated_at an der Zielakte (wie --auffuellen im
 *    Personendaten-Abgleich): ein Massenlauf soll keine Reihenfolgen kippen.
 *  - Nur Nicht-Test-Akten; Ziel sind nur AKTIVE Akten (Quelle darf
 *    ausgeschieden sein — die Belehrung gehoert dem Menschen).
 *  - Kein Export-Marker: was an ZAS geht, aendert sich dadurch nicht (der
 *    Export schickt schon den Stand der Person).
 *  - Jede geschriebene Aenderung steht im Verlauf der Akte (Quelle "abgleich").
 */
final class IfsgBelehrungAbgleich extends Command
{
    protected $signature = 'recruiting:ifsg-belehrung-abgleich
        {--schreiben : wirklich schreiben; ohne diesen Schalter nur Liste}';

    protected $description = 'IfSG-Belehrung (am / gueltig bis) zwischen den Akten eines Menschen angleichen; ohne --schreiben nur Liste';

    public function handle(): int
    {
        $schreiben = (bool) $this->option('schreiben');
        $stand = new IfsgBelehrungsStand();
        $spiegel = new IfsgBelehrungsSpiegel($stand);

        $erledigt = [];
        $menschen = 0;
        $akten = 0;
        $belassen = 0;

        $quellen = RecEmployee::query()
            ->where('is_test', false)
            ->where(fn ($q) => $q->whereNotNull(IfsgBelehrungsSpiegel::AM)->orWhereNotNull(IfsgBelehrungsSpiegel::BIS))
            ->orderBy('id')
            ->get();

        foreach ($quellen as $akte) {
            if (isset($erledigt[(int) $akte->id])) {
                continue;
            }
            $andere = $stand->geschwisterZeilen($akte);
            $erledigt[(int) $akte->id] = true;
            foreach ($andere as $z) {
                $erledigt[(int) $z->id] = true;
            }
            if ($andere->isEmpty()) {
                continue;
            }

            // Alle Akten des Menschen; Quelle = spaetestes Ende der Felder.
            $alle = $andere->all();
            $alle[] = (object) [
                'id' => (int) $akte->id, 'personnel_number' => $akte->personnel_number, 'is_active' => $akte->is_active,
                'rec_applicant_id' => $akte->rec_applicant_id,
                IfsgBelehrungsSpiegel::AM => $akte->getRawOriginal(IfsgBelehrungsSpiegel::AM),
                IfsgBelehrungsSpiegel::BIS => $akte->getRawOriginal(IfsgBelehrungsSpiegel::BIS),
            ];
            usort($alle, fn ($a, $b) => (int) $a->id <=> (int) $b->id);
            $quelle = null;
            $quelleEnde = null;
            foreach ($alle as $z) {
                // Nur ein vollstaendiges Paar kann Quelle sein (siehe IfsgBelehrungsSpiegel).
                $ende = IfsgBelehrungsStand::tag($z->{IfsgBelehrungsSpiegel::AM}) !== null
                    ? IfsgBelehrungsStand::tag($z->{IfsgBelehrungsSpiegel::BIS})
                    : null;
                if ($ende !== null && ($quelleEnde === null || $ende > $quelleEnde)) {
                    $quelle = $z;
                    $quelleEnde = $ende;
                }
            }
            if ($quelle === null) {
                continue;
            }
            $paar = IfsgBelehrungsSpiegel::paar($quelle->{IfsgBelehrungsSpiegel::AM}, $quelle->{IfsgBelehrungsSpiegel::BIS});
            $vertraege = IfsgBelehrungsStand::vertraegeAm(
                array_values(array_filter(array_map(fn ($z) => $z->rec_applicant_id !== null ? (int) $z->rec_applicant_id : null, $alle)))
            );

            $zeilen = [];
            $mitSchreiben = false;
            foreach ($alle as $ziel) {
                if ((int) $ziel->id === (int) $quelle->id || !$ziel->is_active) {
                    continue;
                }
                $vertragAm = $ziel->rec_applicant_id !== null ? ($vertraege[(int) $ziel->rec_applicant_id] ?? null) : null;
                $was = $schreiben
                    ? DB::transaction(fn () => $spiegel->uebernehme($paar, null, $ziel, $vertragAm, true, AktenVerlauf::ABGLEICH, 'IfSG-Belehrung aus Akte #' . $quelle->id, false))
                    : $spiegel->uebernehme($paar, null, $ziel, $vertragAm, false, AktenVerlauf::ABGLEICH, '');
                if ($was === IfsgBelehrungsSpiegel::GLEICH) {
                    continue;
                }
                $dort = IfsgBelehrungsSpiegel::paar($ziel->{IfsgBelehrungsSpiegel::AM}, $ziel->{IfsgBelehrungsSpiegel::BIS});
                $zeilen[] = sprintf(
                    '  %s  #%d (%s): %s / %s  ->  %s',
                    $was === IfsgBelehrungsSpiegel::GESCHRIEBEN ? ($schreiben ? 'geschrieben' : 'wuerde    ') : 'bleibt     ',
                    $ziel->id, $ziel->personnel_number ?? '-', $dort[0] ?? 'leer', $dort[1] ?? 'leer',
                    $was === IfsgBelehrungsSpiegel::GESCHRIEBEN ? ($paar[0] ?? 'leer') . ' / ' . ($paar[1] ?? 'leer') : 'unveraendert (dort gilt Spaeteres oder der eigene Vertrag laenger)',
                );
                if ($was === IfsgBelehrungsSpiegel::GESCHRIEBEN) {
                    $akten++;
                    $mitSchreiben = true;
                } else {
                    $belassen++;
                }
            }
            if ($zeilen !== []) {
                $menschen += $mitSchreiben ? 1 : 0;
                $this->line(sprintf('Quelle #%d (%s): %s / %s', $quelle->id, $quelle->personnel_number ?? '-', $paar[0] ?? 'leer', $paar[1] ?? 'leer'));
                foreach ($zeilen as $z) {
                    $this->line($z);
                }
            }
        }

        $this->line('');
        $this->line(($schreiben ? 'Personen angeglichen: ' : 'Personen, bei denen geschrieben wuerde: ') . $menschen);
        $this->line(($schreiben ? 'Akten geschrieben: ' : 'Akten, die geschrieben wuerden: ') . $akten);
        $this->line("Akten unveraendert gelassen: {$belassen}");
        $this->line($schreiben ? 'Geschrieben. Kein Export-Marker gesetzt.' : 'Nur Liste — nichts geschrieben. Mit --schreiben ausfuehren.');

        return self::SUCCESS;
    }
}

<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\PersonScopeResolver;

/**
 * Schaltet die kurze Tour durch das neue Portal frei (Sebastian 11.12.2026).
 *
 * Erst für einzelne Personen zum Ausprobieren, später für alle, die umgestellt
 * werden. Freischalten setzt "gesehen" zurück: die Tour startet beim nächsten
 * Öffnen des Portals von selbst, einmal. Danach steht sie nur noch im Profil
 * unter "Kurze Tour ansehen". Wer keine Freigabe hat, sieht weder die Tour
 * noch den Link.
 *
 * Wie bei recruiting:portal-umstellen zieht eine Person mit RG UND MA mit
 * beiden Anstellungen mit (PersonScopeResolver). Geschrieben wird über den
 * Query-Builder: keine fachliche Änderung, also kein ZAS-/Lohn-Marker.
 */
final class PortalTourFreigeben extends Command
{
    protected $signature = 'recruiting:portal-tour
        {--ids= : Mitarbeiter-Kennungen, komma-getrennt}
        {--alle-umgestellten : Alle aktiven Mitarbeiter auf dem neuen Portal}
        {--team= : Nur dieses Team (mit --alle-umgestellten)}
        {--aus : Freigabe zurücknehmen (keine Tour, kein Link)}
        {--dry-run : Nur zeigen, was passieren würde}';

    protected $description = 'Kurze Tour durch das neue Mitarbeiterportal freischalten (startet beim nächsten Öffnen einmal von selbst) oder zurücknehmen';

    public function handle(): int
    {
        $aus = (bool) $this->option('aus');
        $alle = (bool) $this->option('alle-umgestellten');
        $ids = array_values(array_filter(array_map(
            'intval',
            preg_split('/\s*,\s*/', (string) $this->option('ids'), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        )));

        if (!$alle && $ids === []) {
            $this->error('Bitte --ids=… oder --alle-umgestellten angeben.');

            return self::FAILURE;
        }
        if ($alle && $ids !== []) {
            $this->error('--alle-umgestellten und --ids schliessen einander aus.');

            return self::FAILURE;
        }
        if ($this->option('team') !== null && !$alle) {
            $this->error('--team nur zusammen mit --alle-umgestellten.');

            return self::FAILURE;
        }

        if ($alle) {
            // Sammellauf: wer schon freigeschaltet ist (Pilot), behaelt sein
            // "gesehen" und bekommt die Tour nicht ein zweites Mal (Review 11.12.).
            $ziel = DB::table('rec_employees')
                ->where('is_active', true)
                ->whereNotNull('portal_v2_since')
                ->when(!$aus, fn ($q) => $q->whereNull('portal_tour_freigegeben_at'))
                ->when($this->option('team') !== null, fn ($q) => $q->where('team_id', (int) $this->option('team')))
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        } else {
            $gefunden = DB::table('rec_employees')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach (array_diff($ids, $gefunden) as $fehlt) {
                $this->warn("Mitarbeiter {$fehlt} gibt es nicht — übersprungen.");
            }
            $ziel = $this->mitPersonenUmfang($gefunden);
        }

        if ($ziel === []) {
            $this->info('Niemand betroffen.');

            return self::SUCCESS;
        }

        if (!$aus) {
            $nochAlt = DB::table('rec_employees')->whereIn('id', $ziel)->whereNull('portal_v2_since')->orderBy('id')->pluck('id')->all();
            if ($nochAlt !== []) {
                $this->warn('Noch auf dem alten Portal (Tour erscheint erst nach recruiting:portal-umstellen): ' . implode(', ', $nochAlt));
            }
        }

        $anzahl = count($ziel);
        $was = $aus ? 'zurückgenommen' : 'freigeschaltet';

        if ($this->option('dry-run')) {
            $this->info("Trockenlauf: Tour würde für {$anzahl} Mitarbeiter {$was}.");
            $this->line(implode(', ', array_slice($ziel, 0, 50)) . ($anzahl > 50 ? ' …' : ''));

            return self::SUCCESS;
        }

        foreach (array_chunk($ziel, 500) as $teil) {
            DB::table('rec_employees')->whereIn('id', $teil)->update($aus
                ? ['portal_tour_freigegeben_at' => null, 'portal_tour_gesehen_at' => null]
                : ['portal_tour_freigegeben_at' => now(), 'portal_tour_gesehen_at' => null]);
        }

        $this->info("Tour für {$anzahl} Mitarbeiter {$was}: " . implode(', ', array_slice($ziel, 0, 50)) . ($anzahl > 50 ? ' …' : ''));
        if (!$aus) {
            $this->line('Sie startet beim nächsten Öffnen des Portals einmal von selbst (eine schon offene Seite einmal neu laden).');
        }

        return self::SUCCESS;
    }

    /**
     * Die genannten Kennungen plus alle Anstellungen derselben Menschen —
     * dieselbe Regel wie recruiting:portal-umstellen. Zweifelsfälle (gleicher
     * Marker, andere Nummer) werden nur gemeldet, nicht mitgenommen.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function mitPersonenUmfang(array $ids): array
    {
        $alle = array_fill_keys($ids, true);
        $resolver = new PersonScopeResolver();

        foreach (RecEmployee::query()->whereIn('id', $ids)->orderBy('id')->get() as $employee) {
            $umfang = $resolver->forEmployee($employee);

            foreach ($umfang['ids'] as $id) {
                if (!isset($alle[$id])) {
                    $alle[$id] = true;
                    $this->line("Mitgenommen (gleiche Person): {$id} (zu {$employee->id})");
                }
            }
            foreach ($umfang['abweichend'] as $id) {
                if (!isset($alle[$id])) {
                    $this->warn("NICHT mitgenommen, bitte prüfen (gleicher Marker, andere Nummer): {$id} (zu {$employee->id})");
                }
            }
        }

        $ergebnis = array_map('intval', array_keys($alle));
        sort($ergebnis);

        return $ergebnis;
    }
}

<?php

namespace Platform\Recruiting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\AktenVerlauf;
use Platform\Recruiting\Services\NachweisAusAltspalten;
use Platform\Recruiting\Services\PersonScopeResolver;
use Platform\Recruiting\Support\PersonenFelder;
use Platform\Recruiting\Support\ProofTypes;

/**
 * Gleicht die Nachweis-Spalten (gueltig bis + Dateien) zwischen den AKTIVEN
 * Akten eines Menschen an (Fall Konde, Clara/Markus 02.12.2026). Bis dahin
 * schrieb die HR-Akte sie nur in EINE Akte; die andere blieb alt und
 * ueberschrieb spaeter ueber ZAS den neuen Wert.
 *
 * Regeln (Sebastian 02.12.2026: „nichts Fatales, nichts ohne Sicherheit“):
 *  - Ohne --schreiben wird NUR gelesen und gelistet.
 *  - gueltig bis: eine Akte leer -> auffuellen; zwei verschiedene Daten ->
 *    das SPAETERE gewinnt (eine Verlaengerung schiebt immer nach hinten;
 *    Markus: „neusten Eintrag uebernehmen“).
 *  - Dateien: eine Akte leer -> auffuellen; zwei verschiedene Dateien ->
 *    nur melden, nie ueberschreiben.
 *  - Personen aus --ohne bleiben unberuehrt (Verdacht auf falsche Verknuepfung).
 *  - Jede geschriebene Aenderung steht im Verlauf der Akte (Quelle „abgleich“).
 *  - Export-Marker NUR mit --mit-marker, und nur an Akten, deren Datum durch
 *    ein spaeteres ersetzt wurde (ZAS kann dort den alten Stand haben). Der
 *    Marker schickt die GANZE Zeile zu ZAS — vorher Olaf ankuendigen.
 *  - Der Nachweis (Portal) wird nachgezogen, wenn sich ein Datum aendert.
 */
final class NachweisdatenAbgleich extends Command
{
    protected $signature = 'recruiting:nachweisdaten-abgleich
        {--person= : rec_person_id — nur diese Person}
        {--ohne= : rec_person_id, komma-getrennt — diese Personen auslassen}
        {--nur-daten : nur gueltig-bis-Spalten, keine Dateien}
        {--schreiben : wirklich schreiben (ohne diese Option nur Liste)}
        {--mit-marker : Akten mit ersetztem Datum fuer den ZAS-Export markieren (nur mit --schreiben)}';

    protected $description = 'Nachweis-Daten und -Dateien zwischen den Akten einer Person angleichen (ohne --schreiben nur Liste)';

    public function handle(): int
    {
        foreach (['person', 'ohne'] as $name) {
            $wert = trim((string) $this->option($name));
            if ($wert !== '' && !preg_match('/^\d+(\s*,\s*\d+)*$/', $wert)) {
                $this->error("--{$name} erwartet Zahlen (IDs), bekam '{$wert}'. Es wird nichts geschrieben.");

                return self::FAILURE;
            }
        }
        $schreiben = (bool) $this->option('schreiben');
        $marker = (bool) $this->option('mit-marker');
        if ($marker && !$schreiben) {
            $this->error('--mit-marker geht nur zusammen mit --schreiben. Es wird nichts geschrieben.');

            return self::FAILURE;
        }
        $person = trim((string) $this->option('person')) !== '' ? (int) $this->option('person') : null;
        $ohne = array_map('intval', preg_split('/\s*,\s*/', trim((string) $this->option('ohne')), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        $daten = ProofTypes::legacyExpiryColumnsAll();
        $dateien = $this->option('nur-daten') ? [] : ProofTypes::legacyFileColumnsAll();

        $zeilen = [];
        $zaehler = ['auffuellen' => 0, 'spaeter' => 0, 'datei_konflikt' => 0, 'personen' => 0, 'akten' => 0, 'marker' => 0];
        $markerVorher = DB::table('rec_employees')->whereNotNull('zas_changed_at')->count();

        foreach ($this->gruppen($person) as $g) {
            if ($g['person_id'] !== null && in_array($g['person_id'], $ohne, true)) {
                continue;
            }
            $akten = DB::table('rec_employees')->whereIn('id', $g['ids'])->where('is_active', 1)->where('is_test', false)
                ->orderBy('id')->get()->all();
            if (count($akten) < 2) {
                continue;
            }

            $plan = [];          // akteId => [spalte => ['old'=>, 'new'=>, 'art'=>, 'von'=>]]
            foreach (array_merge($daten, $dateien) as $spalte) {
                $istDatum = in_array($spalte, $daten, true);
                $werte = [];     // norm => [roh, akteId]
                foreach ($akten as $a) {
                    $n = self::norm($a->{$spalte} ?? null);
                    if ($n !== null && !isset($werte[$n])) {
                        $werte[$n] = [$a->{$spalte}, (int) $a->id];
                    }
                }
                if ($werte === []) {
                    continue;
                }
                $leere = array_filter($akten, fn ($a) => self::norm($a->{$spalte} ?? null) === null);
                if (count($werte) === 1 && $leere === []) {
                    continue;
                }
                $name = trim(($akten[0]->first_name ?? '') . ' ' . ($akten[0]->last_name ?? ''));
                $zellen = implode(' | ', array_map(fn ($a) => sprintf('#%d (%s): %s', $a->id, $a->personnel_number ?? '-', self::norm($a->{$spalte} ?? null) ?? 'leer'), $akten));

                if (count($werte) > 1 && !$istDatum) {
                    $zaehler['datei_konflikt']++;
                    $zeilen[] = [$g['label'], $name, $spalte, 'verschiedene Dateien — bleibt', $zellen];
                    continue;
                }
                // Datum: das spaeteste; sonst der einzige Wert.
                $schluessel = array_keys($werte);
                rsort($schluessel, SORT_STRING);
                $sieger = $schluessel[0];
                [$roh, $vonAkte] = $werte[$sieger];
                $art = count($werte) > 1 ? 'spaeter' : 'auffuellen';
                $zaehler[$art]++;
                $zeilen[] = [$g['label'], $name, $spalte, $art === 'spaeter' ? 'späteres Datum gewinnt: ' . $sieger : 'auffüllen: ' . $sieger, $zellen];
                foreach ($akten as $a) {
                    $dort = self::norm($a->{$spalte} ?? null);
                    if ($dort === $sieger) {
                        continue;
                    }
                    $plan[(int) $a->id][$spalte] = ['old' => $a->{$spalte} ?? null, 'new' => $roh, 'ersetzt' => $dort !== null, 'von' => $vonAkte];
                }
            }

            if ($plan === []) {
                continue;
            }
            $zaehler['personen']++;
            $zaehler['akten'] += count($plan);
            foreach ($plan as $aenderungen) {
                if (array_filter($aenderungen, fn ($w) => $w['ersetzt']) !== []) {
                    $zaehler['marker']++;
                }
            }
            if ($schreiben) {
                $this->schreibe($plan, $marker, array_values(array_intersect($daten, array_merge(...array_map('array_keys', array_values($plan))))));
            }
        }

        if ($zeilen !== []) {
            $this->table(['Person', 'Name', 'Feld', 'Was', 'Akte (PNr): Wert'], $zeilen);
        }
        $this->line(sprintf(
            'Personen: %d · Akten: %d · aufzufüllen: %d Felder · späteres Datum: %d Felder · verschiedene Dateien (bleiben): %d',
            $zaehler['personen'], $zaehler['akten'], $zaehler['auffuellen'], $zaehler['spaeter'], $zaehler['datei_konflikt'],
        ));
        $this->line(sprintf('Akten mit ersetztem Datum (für --mit-marker): %d', $zaehler['marker']));
        $this->line(sprintf('Marker vorher: %d, nachher: %d', $markerVorher, DB::table('rec_employees')->whereNotNull('zas_changed_at')->count()));
        $this->line($schreiben ? 'Geschrieben.' : 'Nur Liste — nichts geschrieben. Zum Schreiben: --schreiben');

        return self::SUCCESS;
    }

    /**
     * @param array<int, array<string, array{old:mixed,new:mixed,ersetzt:bool,von:int}>> $plan
     * @param list<string> $geaenderteDaten
     */
    private function schreibe(array $plan, bool $marker, array $geaenderteDaten): void
    {
        DB::transaction(function () use ($plan, $marker) {
            foreach ($plan as $akteId => $aenderungen) {
                $update = ['updated_at' => now()];
                $verlauf = [];
                $ersetzt = false;
                $von = [];
                foreach ($aenderungen as $spalte => $w) {
                    $update[$spalte] = $w['new'];
                    $verlauf[$spalte] = ['old' => $w['old'], 'new' => $w['new']];
                    $ersetzt = $ersetzt || $w['ersetzt'];
                    $von[$w['von']] = true;
                }
                DB::table('rec_employees')->where('id', $akteId)->update($update);
                if ($marker && $ersetzt) {
                    // Test-MA nie markieren.
                    DB::table('rec_employees')->where('id', $akteId)->where('is_test', false)->update(['zas_changed_at' => now()]);
                }
                AktenVerlauf::schreibe($akteId, $verlauf, AktenVerlauf::ABGLEICH, 'aus Akte #' . implode(', #', array_keys($von)));
            }
        });

        // Nachweis (Portal) nachziehen — er gilt fuer die Person, einmal reicht.
        $akte = RecEmployee::find(array_key_first($plan));
        if ($akte === null) {
            return;
        }
        foreach (NachweisAusAltspalten::codesFuerAblaufSpalten($geaenderteDaten) as $code) {
            try {
                app(NachweisAusAltspalten::class)->nachDatum($akte, $code);
            } catch (\Throwable $e) {
                $this->warn("Nachweis {$code} für Akte #{$akte->id} nicht nachgezogen: " . $e->getMessage());
            }
        }
    }

    /** @return list<array{ids: list<int>, label: string, person_id: ?int}> */
    private function gruppen(?int $person): array
    {
        $q = RecEmployee::query()->orderBy('id');
        if ($person !== null) {
            $q->where('rec_person_id', $person);
        }
        $resolver = new PersonScopeResolver();
        $gruppen = [];
        foreach ($q->get() as $akte) {
            $ids = $resolver->forEmployee($akte)['ids'];
            sort($ids);
            if (count($ids) < 2) {
                continue;
            }
            $schluessel = implode(',', $ids);
            if (isset($gruppen[$schluessel])) {
                continue;
            }
            $gruppen[$schluessel] = [
                'ids'       => $ids,
                'label'     => $akte->rec_person_id !== null ? 'person:' . $akte->rec_person_id : 'key:' . substr((string) $akte->person_key, 0, 8),
                'person_id' => $akte->rec_person_id !== null ? (int) $akte->rec_person_id : null,
            ];
        }

        return array_values($gruppen);
    }

    private static function norm(mixed $wert): ?string
    {
        return PersonenFelder::normalisiere('birth_date', $wert);
    }
}

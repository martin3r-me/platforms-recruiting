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
 *  - Dateien gelten je Nachweisart als EIN Dokument: ist eine Seite oder das
 *    Gueltig-bis verschieden, wird fuer diese Art keine Datei aufgefuellt.
 *  - Personen aus --ohne / Gruppen mit einer Akte aus --ohne-akten bleiben
 *    unberuehrt (Verdacht auf falsche Verknuepfung).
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
        {--ohne-akten= : rec_employee_id, komma-getrennt — Gruppen mit einer dieser Akten auslassen (fuer Gruppen ohne Personen-Kennung)}
        {--nur-daten : nur gueltig-bis-Spalten, keine Dateien}
        {--schreiben : wirklich schreiben (ohne diese Option nur Liste)}
        {--mit-marker : Akten mit ersetztem Datum fuer den ZAS-Export markieren (nur mit --schreiben)}';

    protected $description = 'Nachweis-Daten und -Dateien zwischen den Akten einer Person angleichen (ohne --schreiben nur Liste)';

    public function handle(): int
    {
        foreach (['person', 'ohne', 'ohne-akten'] as $name) {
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
        $ohneAkten = array_map('intval', preg_split('/\s*,\s*/', trim((string) $this->option('ohne-akten')), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        $daten = ProofTypes::legacyExpiryColumnsAll();
        $dateien = $this->option('nur-daten') ? [] : ProofTypes::legacyFileColumnsAll();

        $zeilen = [];
        $zaehler = ['auffuellen' => 0, 'spaeter' => 0, 'datei_konflikt' => 0, 'personen' => 0, 'akten' => 0, 'marker' => 0];
        $markerVorher = DB::table('rec_employees')->whereNotNull('zas_changed_at')->count();

        foreach ($this->gruppen($person) as $g) {
            // Ausschluss ueber ALLE Mitglieder (Review 03.12.): eine Gruppe kann
            // ueber eine Akte ohne Personen-Kennung entstehen (person_key +
            // Telefon) und trotzdem eine ausgenommene Person enthalten.
            if (array_intersect($g['person_ids'], $ohne) !== [] || array_intersect($g['ids'], $ohneAkten) !== []) {
                continue;
            }
            $akten = DB::table('rec_employees')->whereIn('id', $g['ids'])->where('is_active', 1)->where('is_test', false)
                ->orderBy('id')->get()->all();
            if (count($akten) < 2) {
                continue;
            }

            $plan = [];          // akteId => [spalte => ['old'=>, 'new'=>, 'ersetzt'=>, 'von'=>]]
            $gesperrt = $this->gesperrteDateiSpalten($akten, $dateien);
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

                if (!$istDatum && (count($werte) > 1 || isset($gesperrt[$spalte]))) {
                    $zaehler['datei_konflikt']++;
                    $zeilen[] = [$g['label'], $name, $spalte, count($werte) > 1 ? 'verschiedene Dateien — bleibt' : 'bleibt — ' . $gesperrt[$spalte], $zellen];
                    continue;
                }
                // Datum: das spaeteste; sonst der einzige Wert.
                // (string): PHP macht aus Ziffern-Schluesseln (Datei-Kennungen) Zahlen —
                // der strenge Vergleich unten hielte sonst JEDE Akte fuer abweichend
                // und markierte auch die Quelle (Review 03.12.).
                $schluessel = array_map('strval', array_keys($werte));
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

    /** @return list<array{ids: list<int>, label: string, person_ids: list<int>}> */
    private function gruppen(?int $person): array
    {
        // Ohne Vorfilter: dieselbe Akte kann je nach Ausgangspunkt in
        // verschiedenen Gruppen stehen (rec_person_id sticht person_key).
        // --person waehlt danach ueber die Mitgliedschaft (Review 03.12.).
        $resolver = new PersonScopeResolver();
        $gruppen = [];
        foreach (RecEmployee::query()->orderBy('id')->get() as $akte) {
            $ids = $resolver->forEmployee($akte)['ids'];
            sort($ids);
            if (count($ids) < 2) {
                continue;
            }
            $schluessel = implode(',', $ids);
            if (isset($gruppen[$schluessel])) {
                continue;
            }
            $personIds = DB::table('rec_employees')->whereIn('id', $ids)->whereNotNull('rec_person_id')
                ->pluck('rec_person_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            if ($person !== null && !in_array($person, $personIds, true)) {
                continue;
            }
            $gruppen[$schluessel] = [
                'ids'        => $ids,
                'label'      => $akte->rec_person_id !== null ? 'person:' . $akte->rec_person_id : 'key:' . substr((string) $akte->person_key, 0, 8),
                'person_ids' => $personIds,
            ];
        }

        return array_values($gruppen);
    }

    /**
     * Dateien gehoeren als DOKUMENT zusammen (Vorder-/Rueckseite) und zu ihrem
     * Gueltig-bis (Review 03.12.): tragen zwei Akten verschiedene Dateien in
     * IRGENDEINER Spalte der Nachweisart, oder verschiedene Daten, wird fuer
     * diese Art keine Datei aufgefuellt — sonst haengt die Rueckseite des alten
     * Dokuments an der Vorderseite des neuen bzw. die alte Datei am neuen Datum.
     *
     * @param  list<object> $akten
     * @param  list<string> $dateien
     * @return array<string,string> Spalte => Grund
     */
    private function gesperrteDateiSpalten(array $akten, array $dateien): array
    {
        $verschieden = function (string $spalte) use ($akten): bool {
            $werte = [];
            foreach ($akten as $a) {
                $n = self::norm($a->{$spalte} ?? null);
                if ($n !== null) {
                    $werte[$n] = true;
                }
            }

            return count($werte) > 1;
        };

        $gesperrt = [];
        foreach (ProofTypes::all() as $code) {
            $spalten = array_values(array_intersect(ProofTypes::legacyFileColumns($code), $dateien));
            if ($spalten === []) {
                continue;
            }
            $grund = null;
            foreach ($spalten as $spalte) {
                if ($verschieden($spalte)) {
                    $grund = 'andere Seite des Dokuments ist verschieden';
                }
            }
            $ablauf = ProofTypes::legacyExpiryColumn($code);
            if ($grund === null && $ablauf !== null && $verschieden($ablauf)) {
                $grund = 'Gültig-bis ist verschieden';
            }
            if ($grund !== null) {
                foreach ($spalten as $spalte) {
                    $gesperrt[$spalte] = $grund;
                }
            }
        }

        return $gesperrt;
    }

    private static function norm(mixed $wert): ?string
    {
        return PersonenFelder::normalisiere('birth_date', $wert);
    }
}

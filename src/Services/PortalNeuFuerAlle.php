<?php

namespace Platform\Recruiting\Services;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Support\ProofMigrationPlanner;
use Platform\Recruiting\Support\ProofTypes;
use Symfony\Component\Uid\UuidV7;

/**
 * Hauptschalter „Alle Mitarbeiter im neuen Portal“ (Sebastian 17.12.2026: „das sie dann direkt im
 * neuen portal landen und nicht mehr im alten. das ich das dann via schalter anstellen kann“).
 *
 * Bis hierher kam man nur über recruiting:portal-umstellen ins neue Portal. Wer NACH einer
 * Umstellung angelegt oder wieder aktiv wurde, landete im alten: dort schreibt das Portal über
 * Eloquent (ZAS-Marker) und legt keine Nachweis-Zeile an.
 *
 * Schalter an ⇒ jede AKTIVE Anstellung des Anker-Teams ohne `portal_v2_since` wird umgestellt:
 *  - sofort beim Anlegen (RecEmployee::created → fuerNeue), also Anlage aus der Bewerbung und
 *    ZAS-Neuanlage;
 *  - alle zehn Minuten im Nachzug (recruiting:portal-neu-nachziehen → nachziehen): der ZAS-Import
 *    reaktiviert per Datenbank-Update und kommt an keinem Modell-Ereignis vorbei.
 * Das heißt auch: den Schalter einzuschalten stellt binnen zehn Minuten den ganzen aktiven
 * Bestand um. Ausschalten stellt niemanden zurück (dafür: recruiting:portal-umstellen --zurueck).
 *
 * Dieselben drei Regeln wie das Kommando:
 *  - GANZE MENSCHEN: die übrigen Anstellungen derselben Person ziehen mit (PersonScopeResolver),
 *    Zweifelsfälle (gleicher Marker, andere Nummer) nicht.
 *  - ERST DIE NACHWEISE: was in den Altspalten liegt, bekommt vorher seine Nachweis-Zeile
 *    (ProofMigrationPlanner, wie recruiting:nachweise-umziehen) — sonst sagt der Start „Fehlt noch“.
 *  - OHNE ZAS-MARKER: geschrieben wird über den Query-Builder.
 *
 * Gelesen am Anker-Team wie die übrigen Mitarbeiter-Schalter; umgestellt werden nur Anstellungen
 * dieses Teams. Jeder Lesefehler heißt „aus“.
 */
class PortalNeuFuerAlle
{
    public const SETTING = 'portal_neu_fuer_alle';

    public function __construct(
        private readonly ZeitSchalter $schalter,
        private readonly PersonScopeResolver $umfang = new PersonScopeResolver(),
    ) {}

    public function teamId(): int
    {
        return $this->schalter->teamId();
    }

    public function aktiv(): bool
    {
        try {
            $team = $this->teamId();
            if ($team === 0) {
                return false;
            }

            return (bool) RecApplicantSettings::query()->where('team_id', $team)->first()?->getSetting(self::SETTING);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Gerade angelegte Anstellung. Liefert den gesetzten Zeitpunkt oder null (aus, anderes Team,
     * inaktiv, schon umgestellt). Wirft nicht: die Anlage eines Mitarbeiters hängt nie daran —
     * einzige Ausnahme ist ein Deadlock, den die Anlage ohnehin nicht überlebt.
     */
    public function fuerNeue(RecEmployee $employee): ?string
    {
        try {
            if ($employee->portal_v2_since !== null || !(bool) $employee->is_active) {
                return null;
            }
            $team = $this->teamId();
            if ($team === 0 || (int) $employee->team_id !== $team || !$this->aktiv()) {
                return null;
            }

            // Eigener Savepoint: die Anlage läuft in einer Transaktion des Aufrufers; ein Fehler hier
            // darf sie nicht mitreißen.
            $ergebnis = DB::connection($employee->getConnectionName())->transaction(
                fn () => $this->umstellen([(int) $employee->id], $team, false),
            );

            return in_array((int) $employee->id, $ergebnis['umgestellt'], true) ? $ergebnis['seit'] : null;
        } catch (\Illuminate\Database\DeadlockException $e) {
            // Bei einem Deadlock hat die Datenbank die GANZE Transaktion des Aufrufers verworfen (kein
            // Rücksprung zum Savepoint). Das zu schlucken ließe die Anlage auf einer toten Transaktion
            // weiterlaufen — hier muss sie als Ganzes scheitern (Prüf-Lauf 17.12.2026).
            throw $e;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Nachzug: alle aktiven Anstellungen des Anker-Teams ohne neues Portal. Bei ausgeschaltetem
     * Schalter passiert nichts.
     *
     * @return array{aktiv: bool, umgestellt: list<int>, nachweise: int, zweifel: list<int>, seit: ?string}
     */
    public function nachziehen(bool $probe = false): array
    {
        $leer = ['aktiv' => false, 'umgestellt' => [], 'nachweise' => 0, 'zweifel' => [], 'seit' => null];
        $team = $this->teamId();
        if ($team === 0 || !$this->aktiv()) {
            return $leer;
        }

        $ids = DB::table('rec_employees')
            ->where('team_id', $team)->where('is_active', true)->whereNull('portal_v2_since')
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return ['aktiv' => true] + $leer;
        }

        $ergebnis = $probe
            ? $this->umstellen($ids, $team, true)
            : DB::transaction(fn () => $this->umstellen($ids, $team, false));

        return ['aktiv' => true] + $ergebnis;
    }

    /**
     * @param  list<int> $ids
     * @return array{umgestellt: list<int>, nachweise: int, zweifel: list<int>, seit: ?string}
     */
    private function umstellen(array $ids, int $team, bool $probe): array
    {
        // Ganze Menschen: Geschwister-Anstellungen ziehen mit, Zweifelsfälle nur gemeldet.
        $alle = array_fill_keys($ids, true);
        $zweifel = [];
        foreach (RecEmployee::query()->whereIn('id', $ids)->orderBy('id')->get() as $employee) {
            $u = $this->umfang->forEmployee($employee);
            foreach ($u['ids'] as $id) {
                $alle[(int) $id] = true;
            }
            foreach ($u['abweichend'] as $id) {
                $zweifel[(int) $id] = true;
            }
        }

        // Nur dieses Team, nur wer wirklich noch im alten Portal ist (auch inaktive Geschwister).
        $ziel = [];
        $menschen = [];
        foreach (array_chunk(array_keys($alle), 500) as $teil) {
            foreach (DB::table('rec_employees')->whereIn('id', $teil)->where('team_id', $team)->orderBy('id')->get(['id', 'portal_v2_since']) as $r) {
                $menschen[] = (int) $r->id;
                if ($r->portal_v2_since === null) {
                    $ziel[] = (int) $r->id;
                }
            }
        }
        sort($ziel);
        $zweifel = array_values(array_diff(array_keys($zweifel), $ziel));
        sort($zweifel);

        if ($ziel === []) {
            return ['umgestellt' => [], 'nachweise' => 0, 'zweifel' => $zweifel, 'seit' => null];
        }

        // Über ALLE Anstellungen dieser Menschen im Team, nicht nur über die Umzustellenden: liegt die
        // Unterlage an einer schon umgestellten Geschwister-Anstellung ohne Nachweis-Zeile, bliebe der
        // Mensch sonst bei „Fehlt noch“ (Prüf-Lauf 17.12.2026). So rechnet auch nachweise-umziehen.
        $nachweise = $this->nachweiseUmziehen($menschen, $probe);

        $seit = now()->format('Y-m-d H:i:s');
        if (!$probe) {
            foreach (array_chunk($ziel, 500) as $teil) {
                DB::table('rec_employees')->whereIn('id', $teil)->whereNull('portal_v2_since')->update(['portal_v2_since' => $seit]);
            }
        }

        return ['umgestellt' => $ziel, 'nachweise' => $nachweise, 'zweifel' => $zweifel, 'seit' => $seit];
    }

    /**
     * Nachweise aus den Altspalten dieser Anstellungen (alle Anstellungen der betroffenen Menschen im
     * Team), soweit die Person die Art noch nicht hat — derselbe Planer und derselbe Personen-Schlüssel
     * wie recruiting:nachweise-umziehen, nur auf die Betroffenen begrenzt.
     *
     * @param list<int> $ids
     */
    private function nachweiseUmziehen(array $ids, bool $probe): int
    {
        $spalten = ['id', 'team_id', 'person_key'];
        foreach (ProofTypes::all() as $code) {
            $spalten = array_merge($spalten, ProofTypes::legacyFileColumns($code));
            if ($ablauf = ProofTypes::legacyExpiryColumn($code)) {
                $spalten[] = $ablauf;
            }
        }
        $spalten = array_values(array_unique($spalten));

        $zeilen = [];
        foreach (array_chunk($ids, 500) as $teil) {
            foreach (DB::table('rec_employees')->whereIn('id', $teil)->orderBy('id')->get($spalten) as $r) {
                $zeilen[] = (array) $r;
            }
        }
        $plan = ProofMigrationPlanner::plan($zeilen);
        if ($plan === []) {
            return 0;
        }

        $teamJeId = [];
        $schluessel = [];
        foreach ($zeilen as $z) {
            $teamJeId[(int) $z['id']] = $z['team_id'] ?? null;
            $k = trim((string) ($z['person_key'] ?? ''));
            if ($k !== '') {
                $schluessel[$k] = true;
            }
        }

        // Was die Person schon hat: über den Marker (auch an einer Geschwister-Anstellung) oder über
        // die Anstellung selbst.
        $vorhanden = [];
        $merken = function ($gefunden) use (&$vorhanden) {
            foreach ($gefunden as $z) {
                $vorhanden[ProofMigrationPlanner::personSchluessel($z->person_key, (int) $z->rec_employee_id) . '|' . $z->proof_type_code] = true;
            }
        };
        foreach (array_chunk($ids, 500) as $teil) {
            $merken(DB::table('rec_employee_proofs')->whereIn('rec_employee_id', $teil)->get(['rec_employee_id', 'person_key', 'proof_type_code']));
        }
        foreach (array_chunk(array_map('strval', array_keys($schluessel)), 500) as $teil) {
            $merken(DB::table('rec_employee_proofs')->whereIn('person_key', $teil)->get(['rec_employee_id', 'person_key', 'proof_type_code']));
        }

        $angelegt = 0;
        foreach ($plan as $eintrag) {
            $person = ProofMigrationPlanner::personSchluessel($eintrag['person_key'], $eintrag['rec_employee_id']);
            if (isset($vorhanden[$person . '|' . $eintrag['proof_type_code']])) {
                continue;
            }
            if (!$probe) {
                DB::table('rec_employee_proofs')->insert([
                    'uuid'            => (string) UuidV7::generate(),
                    'team_id'         => $teamJeId[$eintrag['rec_employee_id']] ?? null,
                    'rec_employee_id' => $eintrag['rec_employee_id'],
                    'person_key'      => $eintrag['person_key'],
                    'proof_type_code' => $eintrag['proof_type_code'],
                    'file_id'         => $eintrag['file_id'],
                    'file_back_id'    => $eintrag['file_back_id'],
                    'valid_until'     => $eintrag['valid_until'],
                    'version'         => 1,
                    'uploaded_via'    => 'import',
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
            }
            $angelegt++;
        }

        return $angelegt;
    }
}

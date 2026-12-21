<?php

namespace Platform\Recruiting\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Support\PortalAppRegel;

/**
 * Portal als App am Handy (Check-in-Nachbesserungen 12/2026, Baustein D): Schalter, Stand je Person
 * und die Uebersicht. Der Server weiss nicht, ob das Portal als App laeuft — die App meldet es selbst
 * (appGemeldet). Besuche im Browser aendern den Stand nie.
 *
 * Nichts hier darf die Anmeldung kosten: jeder Fehler heisst „aus“ bzw. „nicht gespeichert“.
 */
class PortalAppStand
{
    public const SETTING_AKTIV = 'portal_app_pflicht';

    /** Zwei Meldungen derselben Person innerhalb dieser Zeit sind ein Doppel-Tipp. */
    private const DOPPELT_SEKUNDEN = 60;

    public function __construct(private readonly ZeitSchalter $schalter) {}

    /** Schalter an (Anker-Team wie die uebrigen Mitarbeiter-Schalter) und beide Tabellen da. */
    public function aktiv(): bool
    {
        try {
            $team = $this->schalter->teamId();
            if ($team === 0) {
                return false;
            }

            return (bool) RecApplicantSettings::query()->where('team_id', $team)->first()?->getSetting(self::SETTING_AKTIV)
                && self::tabellenDa();
        } catch (\Throwable) {
            return false;
        }
    }

    public static function tabellenDa(): bool
    {
        try {
            $schema = DB::connection()->getSchemaBuilder();

            return $schema->hasTable('rec_portal_app_stand') && $schema->hasTable('rec_portal_app_meldungen');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param list<int> $employeeIds alle Anstellungen der Person
     * @return array{stand:string, je_als_app:bool, befreit:bool}
     */
    public function fuer(array $employeeIds): array
    {
        $aus = ['stand' => 'aus', 'je_als_app' => false, 'befreit' => false];
        try {
            if ($employeeIds === [] || !$this->aktiv()) {
                return $aus;
            }
            $jeAlsApp = DB::table('rec_portal_app_stand')->whereIn('rec_employee_id', $employeeIds)->whereNotNull('app_seit')->exists();
            $befreit = PortalAppRegel::befreit($this->gruende($employeeIds));

            return ['stand' => PortalAppRegel::stand(true, $jeAlsApp, $befreit), 'je_als_app' => $jeAlsApp, 'befreit' => $befreit];
        } catch (\Throwable $e) {
            self::warnen('recruiting.portal_app.stand_fehlgeschlagen', $e);

            return $aus;
        }
    }

    /**
     * Die Seite meldet beim Laden, wie sie laeuft. Gemerkt wird nur, was aus der APP kommt: das erste Mal
     * (bleibt), das letzte Mal und der Stand der Benachrichtigungen. Auch bei Schalter aus — so kennt die
     * Uebersicht den Stand schon, bevor die Pflicht eingeschaltet wird.
     */
    public function appGemeldet(int $teamId, int $employeeId, bool $alsApp, string $push): void
    {
        try {
            if (!$alsApp || $employeeId <= 0 || !self::tabellenDa()) {
                return;
            }
            $jetzt = Carbon::now();
            $pushStand = PortalAppRegel::pushStand($push);
            $da = DB::table('rec_portal_app_stand')->where('rec_employee_id', $employeeId)->exists();
            if (!$da) {
                DB::table('rec_portal_app_stand')->insertOrIgnore([
                    'team_id' => $teamId, 'rec_employee_id' => $employeeId, 'app_seit' => $jetzt, 'app_zuletzt_at' => $jetzt,
                    'push_stand' => $pushStand, 'created_at' => $jetzt, 'updated_at' => $jetzt,
                ]);

                return;
            }
            $neu = ['app_zuletzt_at' => $jetzt, 'updated_at' => $jetzt];
            if ($pushStand !== null) {
                $neu['push_stand'] = $pushStand;
            }
            DB::table('rec_portal_app_stand')->where('rec_employee_id', $employeeId)->update($neu);
            DB::table('rec_portal_app_stand')->where('rec_employee_id', $employeeId)->whereNull('app_seit')->update(['app_seit' => $jetzt]);
        } catch (\Throwable $e) {
            self::warnen('recruiting.portal_app.melden_fehlgeschlagen', $e);
        }
    }

    /**
     * „Trotzdem weiter im Browser“ mit Grund. true = gespeichert (oder Doppel-Tipp, der schon zaehlt).
     *
     * @param list<int> $employeeIds alle Anstellungen der Person (fuer den Doppel-Tipp)
     */
    public function weiterImBrowser(int $teamId, int $employeeId, array $employeeIds, string $grund, string $geraet): bool
    {
        try {
            $grund = PortalAppRegel::grund($grund);
            if ($grund === null || $employeeId <= 0 || !$this->aktiv()) {
                return false;
            }
            $jetzt = Carbon::now();
            $ids = array_values(array_unique([$employeeId, ...array_map('intval', $employeeIds)]));
            $eben = DB::table('rec_portal_app_meldungen')
                ->whereIn('rec_employee_id', $ids)
                ->where('grund', $grund)
                ->where('created_at', '>', $jetzt->copy()->subSeconds(self::DOPPELT_SEKUNDEN))
                ->exists();
            if ($eben) {
                return true;
            }
            DB::table('rec_portal_app_meldungen')->insert([
                'team_id' => $teamId, 'rec_employee_id' => $employeeId, 'grund' => $grund,
                'geraet' => PortalAppRegel::geraet($geraet), 'created_at' => $jetzt,
            ]);

            return true;
        } catch (\Throwable $e) {
            self::warnen('recruiting.portal_app.meldung_fehlgeschlagen', $e);

            return false;
        }
    }

    /**
     * Nur lesend, fuer die Einstellungen: Zahlen je PERSON und die Anzahl der Meldungen.
     * Die Meldungen selbst stehen im HR-Schreibtisch (meldungen()) — Sebastian 21.12.2026:
     * die Einstellungs-Seite soll nicht mit jeder Meldung laenger werden.
     *
     * @return array{als_app:int, push_an:int, push_abgelehnt:int, befreit:int, gruende:array<string,int>, meldungen:int}
     */
    public function uebersicht(int $teamId): array
    {
        $leer = ['als_app' => 0, 'push_an' => 0, 'push_abgelehnt' => 0, 'befreit' => 0,
                 'gruende' => array_fill_keys(array_keys(PortalAppRegel::GRUENDE), 0), 'meldungen' => 0];
        try {
            if ($teamId === 0 || !self::tabellenDa()) {
                return $leer;
            }
            $aus = $leer;

            $staende = DB::table('rec_portal_app_stand as s')
                ->leftJoin('rec_employees as e', 'e.id', '=', 's.rec_employee_id')
                ->where('s.team_id', $teamId)->whereNotNull('s.app_seit')
                ->get(['s.rec_employee_id', 's.push_stand', 'e.rec_person_id']);
            $jePerson = [];
            foreach ($staende as $s) {
                $jePerson[self::mensch($s->rec_person_id, (int) $s->rec_employee_id)][] = (string) $s->push_stand;
            }
            $aus['als_app'] = count($jePerson);
            foreach ($jePerson as $pushs) {
                if (in_array('an', $pushs, true)) {
                    $aus['push_an']++;
                } elseif (in_array('abgelehnt', $pushs, true)) {
                    $aus['push_abgelehnt']++;
                }
            }

            $meldungen = $this->meldungsZeilen($teamId);
            $gruendeJePerson = [];
            foreach ($meldungen as $m) {
                $gruendeJePerson[self::mensch($m->rec_person_id, (int) $m->rec_employee_id)][] = (string) $m->grund;
                if (isset($aus['gruende'][$m->grund])) {
                    $aus['gruende'][$m->grund]++;
                }
            }
            $aus['befreit'] = count(array_filter(array_map(static fn (array $g) => PortalAppRegel::befreit($g), $gruendeJePerson)));
            $aus['meldungen'] = $meldungen->count();

            return $aus;
        } catch (\Throwable $e) {
            self::warnen('recruiting.portal_app.uebersicht_fehlgeschlagen', $e);

            return $leer;
        }
    }

    /**
     * Alle „Geht bei mir nicht“-Meldungen des Teams, neueste zuerst — fuer den
     * Reiter „App-Meldungen“ im HR-Schreibtisch (dort wird geblaettert, deshalb
     * hier keine Obergrenze). Nur lesend; jeder Fehler heisst „leer“.
     *
     * @return list<array{employee_id:int, name:string, nummer:string, grund:string, geraet:string, am:string, befreit:bool}>
     */
    public function meldungen(int $teamId, string $suche = ''): array
    {
        try {
            if ($teamId === 0 || !self::tabellenDa()) {
                return [];
            }
            $meldungen = $this->meldungsZeilen($teamId);
            $gruendeJePerson = [];
            foreach ($meldungen as $m) {
                $gruendeJePerson[self::mensch($m->rec_person_id, (int) $m->rec_employee_id)][] = (string) $m->grund;
            }
            $suche = mb_strtolower(trim($suche));
            $aus = [];
            foreach ($meldungen as $m) {
                $name = trim(($m->first_name ?? '') . ' ' . ($m->last_name ?? '')) ?: '—';
                $nummer = (string) ($m->personnel_number ?? '');
                if ($suche !== '' && !str_contains(mb_strtolower($name . ' ' . $nummer), $suche)) {
                    continue;
                }
                $aus[] = [
                    'employee_id' => (int) $m->rec_employee_id,
                    'name' => $name,
                    'nummer' => $nummer,
                    'grund' => PortalAppRegel::GRUENDE[$m->grund]['kurz'] ?? (string) $m->grund,
                    'geraet' => PortalAppRegel::GERAETE[$m->geraet] ?? (string) $m->geraet,
                    'am' => Carbon::parse((string) $m->created_at)->format('d.m.Y H:i'),
                    'befreit' => PortalAppRegel::befreit($gruendeJePerson[self::mensch($m->rec_person_id, (int) $m->rec_employee_id)]),
                ];
            }

            return $aus;
        } catch (\Throwable $e) {
            self::warnen('recruiting.portal_app.meldungen_fehlgeschlagen', $e);

            return [];
        }
    }

    /** Meldungen des Teams mit der Akte dazu, neueste zuerst. */
    private function meldungsZeilen(int $teamId): \Illuminate\Support\Collection
    {
        return DB::table('rec_portal_app_meldungen as m')
            ->leftJoin('rec_employees as e', 'e.id', '=', 'm.rec_employee_id')
            ->where('m.team_id', $teamId)
            ->orderByDesc('m.created_at')->orderByDesc('m.id')
            ->get(['m.rec_employee_id', 'm.grund', 'm.geraet', 'm.created_at', 'e.rec_person_id', 'e.first_name', 'e.last_name', 'e.personnel_number']);
    }

    /** @param list<int> $employeeIds @return list<string> */
    private function gruende(array $employeeIds): array
    {
        return DB::table('rec_portal_app_meldungen')->whereIn('rec_employee_id', $employeeIds)->pluck('grund')->map(fn ($g) => (string) $g)->all();
    }

    private static function mensch(mixed $personId, int $employeeId): string
    {
        return $personId !== null ? 'p' . (int) $personId : 'e' . $employeeId;
    }

    private static function warnen(string $was, \Throwable $e): void
    {
        try {
            Log::warning($was, ['error' => $e->getMessage()]);
        } catch (\Throwable) {
            // ohne Log (Test-Container) bleibt es still
        }
    }
}

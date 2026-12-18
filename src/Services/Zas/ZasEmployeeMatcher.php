<?php

namespace Platform\Recruiting\Services\Zas;

use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Support\ZasPersonnelNumber;

/**
 * Findet den Mitarbeiter zu einer ZAS-Zeile: UUID → exakte Personalnummer →
 * Kurzform → praefixlose Form, team-gescoped.
 *
 * Lag bis 2026-09-08 privat im ZasInboundEmployeeImporter. Der Datei-Eingang
 * (POST eines Selfies) braucht genau dieselbe Zuordnung — und zwei Kopien
 * dieser Kaskade waeren die gefaehrlichste Art von Drift, die dieses Modul
 * kennt: sie haengt Dokumente an die falsche Person. Deshalb ein gemeinsamer
 * Dienst statt einer zweiten Implementierung.
 *
 * Warum es mehrere Formen gibt: ZAS kuerzt Nummern oberhalb einer Milliarde im
 * Dispo-Export (`MA1000000878` → `MA878`), im Mitarbeiter-Export nicht mehr —
 * dieselbe Person kann uns also in beiden Formen begegnen. Und bis zur
 * Praefix-Umstellung kamen Nummern blank.
 */
class ZasEmployeeMatcher
{
    /**
     * @param  string $ownPrefix eigener Firmen-Praefix (fuer die praefixlose Form)
     * @return array{employee: ?RecEmployee, via: ?string} via: uuid|exact|shortened|bare
     */
    public function match(?string $uuid, ?string $personnelNumber, $teamId, string $ownPrefix = ''): array
    {
        if ($uuid) {
            $byUuid = RecEmployee::where('uuid', $uuid)
                ->where('is_test', false) // Test-MA sind kein Inbound-Ziel
                ->first();
            if ($byUuid) {
                return ['employee' => $this->aktivesDoppel($byUuid) ?? $byUuid, 'via' => 'uuid'];
            }
        }

        if (!$personnelNumber) {
            return ['employee' => null, 'via' => null];
        }

        $candidates = ['exact' => $personnelNumber];

        $shortened = ZasPersonnelNumber::shortenedForm($personnelNumber);
        if ($shortened !== null) {
            $candidates['shortened'] = $shortened;
        }

        if ($ownPrefix !== '' && str_starts_with($personnelNumber, $ownPrefix)) {
            $bare = substr($personnelNumber, strlen($ownPrefix));
            if ($bare !== '') {
                $candidates['bare'] = $bare;
            }
        }

        $employee = RecEmployee::whereIn('personnel_number', array_values($candidates))
            ->where('is_test', false) // Test-MA sind kein Inbound-Ziel
            ->when($teamId, fn ($q) => $q->where('team_id', $teamId))
            // Liegen mehrere Formen vor, gewinnt die exakte.
            ->orderByRaw('personnel_number = ? DESC', [$personnelNumber])
            // Zwei Akten mit DERSELBEN Nummer (18.12.2026, Fall RG12024):
            // die aktive gewinnt, sonst die juengere. Vorher entschied die
            // Reihenfolge der Datenbank — und die Lieferung landete in der
            // stillgelegten Akte.
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->first();

        if ($employee === null) {
            return ['employee' => null, 'via' => null];
        }

        $via = array_search((string) $employee->personnel_number, $candidates, true);

        return ['employee' => $employee, 'via' => $via === false ? 'exact' : $via];
    }

    /**
     * ZAS merkt sich die uuid der Akte, die wir zuletzt gemeldet haben. Ist
     * genau diese Akte inzwischen stillgelegt und gibt es AM SELBEN
     * PERSONEN-EINTRAG eine AKTIVE mit derselben Personalnummer, ist die
     * gemeint (zusammengefuehrte Akten, AktenZusammenfuehrung). Die gleiche
     * Nummer allein reicht nicht: sie beweist nicht denselben Menschen, und
     * die uuid ist der staerkere Schluessel (Pruef-Lauf 18.12.2026 — sonst
     * deaktivierte die INAKTIV-Zeile eines Alt-Datensatzes die aktive Akte
     * eines anderen). Ohne solches Doppel bleibt es beim
     * uuid-Treffer: ein ausgeschiedener Mitarbeiter muss weiter erreichbar
     * sein (Statusmeldung, Reaktivierung).
     */
    private function aktivesDoppel(RecEmployee $treffer): ?RecEmployee
    {
        $nummer = trim((string) $treffer->personnel_number);
        if ((bool) $treffer->is_active || $nummer === '' || $treffer->rec_person_id === null) {
            return null;
        }

        return RecEmployee::where('personnel_number', $nummer)
            ->where('id', '!=', $treffer->id)
            ->where('rec_person_id', $treffer->rec_person_id)
            ->where('team_id', $treffer->team_id)
            ->where('is_active', true)
            ->where('is_test', false)
            ->orderByDesc('id')
            ->first();
    }
}

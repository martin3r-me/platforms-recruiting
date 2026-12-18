<?php

namespace Platform\Recruiting\Services\Zas\Dispo;

use Platform\Recruiting\Models\RecEmployee;

/**
 * EINZIGE Tuer vom Dispo-Code zum Recruiting-Personal (Entkopplungs-
 * Leitplanke 3 der Spec): liefert die PNr-Map fuers Matching. Beim
 * spaeteren Staffing-Modul-Auszug wird genau diese Klasse gegen den
 * dortigen Personen-Verzeichnis-Adapter getauscht.
 */
class DispoEmployeeDirectory
{
    /** @return array<string, int> personnel_number => employee_id */
    public function map(): array
    {
        return RecEmployee::query()
            ->whereNotNull('personnel_number')
            ->where('personnel_number', '!=', '')
            ->where('is_test', false) // Test-MA nie Dispo-Ziel
            // Zwei Akten mit DERSELBEN Nummer (18.12.2026, zusammengefuehrte
            // Akten): pluck() behaelt je Nummer die zuletzt gelesene Zeile.
            // Deshalb inaktive zuerst, aktive zuletzt — die aktive gewinnt,
            // bei Gleichstand wie bisher die juengere.
            ->orderBy('is_active')
            ->orderBy('id')
            ->pluck('id', 'personnel_number')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Aktive Mitarbeiter mit Nummer — fuer den Vorrang im Matcher, wenn eine
     * Dispo-Nummer auf einen aktiven und einen inaktiven Datensatz passt.
     *
     * @return list<int>
     */
    public function activeIds(): array
    {
        return RecEmployee::query()
            ->whereNotNull('personnel_number')
            ->where('personnel_number', '!=', '')
            ->where('is_active', true)
            ->where('is_test', false)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}

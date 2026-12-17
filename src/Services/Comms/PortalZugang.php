<?php

namespace Platform\Recruiting\Services\Comms;

use Illuminate\Support\Facades\DB;

/**
 * Zugang zum neuen Mitarbeiter-Portal fuer den Punkt „Link zum Portal“ der
 * Themen-Auswahl (Check-in-Nachbesserungen 12/2026, Baustein C).
 *
 * Derselbe Personen-Schnitt wie PilotKreis: das Datum steht an der ANSTELLUNG.
 * Schreibt ein RG+MA ueber die nicht umgestellte Zeile, gilt der Zugang der
 * aktiven, umgestellten Schwester (gleiche rec_person_id, gleiches Team).
 * Ohne neues Portal gibt es keinen Link — das alte Portal antwortet dort mit 404.
 */
final class PortalZugang
{
    /** Zugangs-Schluessel der umgestellten Anstellung dieses Menschen, sonst null. */
    public static function tokenFuer(int $employeeId, int $teamId): ?string
    {
        $zeile = DB::table('rec_employees')
            ->where('id', $employeeId)
            ->where('team_id', $teamId)
            ->where('is_active', true)
            ->first(['id', 'rec_person_id', 'portal_v2_since', 'portal_token']);
        if ($zeile === null) {
            return null;
        }
        if ($zeile->portal_v2_since !== null && (string) $zeile->portal_token !== '') {
            return (string) $zeile->portal_token;
        }
        if ($zeile->rec_person_id === null) {
            return null;
        }
        $token = DB::table('rec_employees')
            ->where('rec_person_id', (int) $zeile->rec_person_id)
            ->where('team_id', $teamId)
            ->where('id', '!=', $employeeId)
            ->where('is_active', true)
            ->whereNotNull('portal_v2_since')
            ->whereNotNull('portal_token')
            ->where('portal_token', '!=', '')
            ->orderBy('id')
            ->value('portal_token');

        return $token === null ? null : (string) $token;
    }

    public static function url(string $token): string
    {
        return route('recruiting.public.employee-portal', ['token' => $token]);
    }
}

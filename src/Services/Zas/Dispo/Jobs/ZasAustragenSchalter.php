<?php

namespace Platform\Recruiting\Services\Zas\Dispo\Jobs;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Platform\Recruiting\Models\RecApplicantSettings;

/**
 * Schalter „Austragen an ZAS“ (Sebastian 01.12.2026). Gespeichert wird der Zeitpunkt des Einschaltens:
 * nur Austragungen AB dann gehen als Austragen = 1 an ZAS. Ältere hat das Büro nach dem bisherigen
 * Hinweis („bitte dort auch austragen“) von Hand erledigt — sie nachträglich zu schicken könnte eine
 * inzwischen von Hand neu eingetragene Buchung löschen.
 *
 * Nicht final: Tests binden eine Attrappe in den Container. Jeder Fehler heißt „aus“.
 */
class ZasAustragenSchalter
{
    public const SETTING_AB = 'dispo_zas_austragen_ab';

    public function teamId(): int
    {
        try {
            return (int) (config('recruiting.zas.inbound_team_id') ?: 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Seit wann der Schalter an ist; null = aus. */
    public function ab(): ?CarbonInterface
    {
        try {
            $team = $this->teamId();
            if ($team === 0) {
                return null;
            }
            $wert = RecApplicantSettings::query()->where('team_id', $team)->first()?->getSetting(self::SETTING_AB);

            return self::lesen($wert);
        } catch (\Throwable) {
            return null;
        }
    }

    public function aktiv(): bool
    {
        return $this->ab() !== null;
    }

    public static function lesen(mixed $wert): ?CarbonInterface
    {
        if (!is_string($wert) || trim($wert) === '') {
            return null;
        }
        try {
            return Carbon::parse($wert);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Geht eine Austragung dieser Zusage automatisch an ZAS? Schalter an, die Zusage steht in ZAS, und die
     * Schicht liegt nicht vor dem Tag der Austragung (ein vergangener Tag kann in ZAS schon Zeiten und Lohn
     * tragen — das bleibt Handarbeit).
     */
    public static function gehtAutomatisch(?CarbonInterface $ab, bool $inZas, CarbonInterface $schichtTag, CarbonInterface $ausgetragenAm): bool
    {
        return $ab !== null && $inZas && $ausgetragenAm->greaterThanOrEqualTo($ab)
            && $schichtTag->format('Y-m-d') >= $ausgetragenAm->copy()->setTimezone('Europe/Berlin')->format('Y-m-d');
    }
}

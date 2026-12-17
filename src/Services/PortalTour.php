<?php

namespace Platform\Recruiting\Services;

use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;

/**
 * Kurze Tour durch das neue Portal — der Hauptschalter (Sebastian 17.12.2026: „tour ist super …
 * für alle … anstellen via setting“).
 *
 * Schalter an ⇒ jeder im neuen Portal hat Tour und Link „Kurze Tour ansehen“; wer sie noch nie
 * gesehen hat, bekommt sie beim nächsten Öffnen einmal von selbst — auch neu Eingeladene.
 * Schalter aus ⇒ es bleibt bei der Einzel-Freigabe (recruiting:portal-tour).
 * Bewusst NICHT an recruiting:portal-umstellen gekoppelt (Sebastian 11.12.2026).
 * Gelesen am Anker-Team wie die übrigen Mitarbeiter-Schalter. Jeder Fehler heißt „aus“.
 */
final class PortalTour
{
    public const SETTING_ALLE = 'portal_tour_fuer_alle';

    public function __construct(private readonly ZeitSchalter $schalter) {}

    public function fuerAlle(): bool
    {
        try {
            $team = $this->schalter->teamId();
            if ($team === 0) {
                return false;
            }

            return (bool) RecApplicantSettings::query()->where('team_id', $team)->first()?->getSetting(self::SETTING_ALLE);
        } catch (\Throwable) {
            return false;
        }
    }
}

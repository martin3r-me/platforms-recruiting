<?php

namespace Platform\Recruiting\Services;

/**
 * Karte „Jobangebote“ unten auf der Startseite des neuen Mitarbeiterportals (Sebastian 18.12.2026).
 *
 * Übergang: Auf offene Schichten bewerben sich die Mitarbeiter vorerst noch im bisherigen Portal der
 * Rheingedeck-Webseite (WordPress). Bis das hier nachgebaut ist, führt die Karte dorthin. Die Adresse
 * steht in den Dispo-Einstellungen (Bereich Mitarbeiter); leer = keine Karte. Abschalten braucht
 * damit keinen neuen Stand.
 *
 * Nur https: die Adresse landet als Link im Portal jedes Mitarbeiters. Geprüft wird beim Speichern
 * UND beim Lesen — ein von Hand in die Datenbank geschriebener Wert wird nie zum Knopf.
 */
final class PortalJobangebote
{
    public const SETTING = 'portal_jobangebote_url';

    public const MAX = 300;

    /** @return array{wert: ?string, fehler: ?string} */
    public static function pruefe(string $roh): array
    {
        $wert = trim($roh);
        if ($wert === '') {
            return ['wert' => null, 'fehler' => null];
        }
        $host = parse_url($wert, PHP_URL_HOST);
        $ok = mb_strlen($wert) <= self::MAX
            && str_starts_with(strtolower($wert), 'https://')
            && filter_var($wert, FILTER_VALIDATE_URL) !== false
            && is_string($host) && $host !== ''
            // Kein Benutzerteil: „https://rheingedeck.de@andere-seite.de/“ sähe nach der eigenen Seite aus.
            && parse_url($wert, PHP_URL_USER) === null && !str_contains($wert, '@')
            && preg_match('/[\s"\'<>`\\\\]/', $wert) !== 1;

        return $ok
            ? ['wert' => $wert, 'fehler' => null]
            : ['wert' => null, 'fehler' => 'Nicht gespeichert: die Adresse muss mit https:// beginnen und darf keine Leerzeichen oder Anführungszeichen enthalten (höchstens ' . self::MAX . ' Zeichen).'];
    }

    /** Der gespeicherte Wert, wie ihn das Portal benutzen darf — sonst null. */
    public static function ausEinstellung(mixed $roh): ?string
    {
        return is_string($roh) ? self::pruefe($roh)['wert'] : null;
    }
}

<?php

namespace Platform\Recruiting\Support;

/**
 * Portal als App am Handy (Check-in-Nachbesserungen 12/2026, Baustein D): die Regeln ohne Datenbank.
 *
 * Markus 16.12.2026: Pflicht am Handy, „werden wir merken ob sie genervt sind“. Niemand darf vor einem
 * Einsatz vor verschlossenem Portal stehen — deshalb gibt es immer den Weg „Geht bei mir nicht“, und
 * wer ihn dreimal geht (oder kein eigenes Handy hat), wird von selbst in Ruhe gelassen. Ohne Handarbeit.
 */
final class PortalAppRegel
{
    public const BEFREIT_AB = 3;
    public const GRUND_KEIN_HANDY = 'kein_handy';

    /** Gruende hinter „Geht bei mir nicht“: Wortlaut im Portal (du/Sie) und Kurzform fuer die Uebersicht. */
    public const GRUENDE = [
        'finde_nicht'   => ['du' => 'Ich finde das Symbol oder den Menüpunkt nicht', 'sie' => 'Ich finde das Symbol oder den Menüpunkt nicht', 'kurz' => 'Findet das Symbol nicht'],
        'gibt_es_nicht' => ['du' => 'Bei mir gibt es den Menüpunkt nicht', 'sie' => 'Bei mir gibt es den Menüpunkt nicht', 'kurz' => 'Menüpunkt fehlt'],
        'kein_handy'    => ['du' => 'Ich habe kein eigenes Handy dafür', 'sie' => 'Ich habe kein eigenes Handy dafür', 'kurz' => 'Kein eigenes Handy'],
        'anderes'       => ['du' => 'Etwas anderes', 'sie' => 'Etwas anderes', 'kurz' => 'Etwas anderes'],
    ];

    public const GERAETE = ['iphone' => 'iPhone', 'android' => 'Android', 'sonstiges' => 'Sonstiges'];

    private const PUSH = ['an', 'abgelehnt', 'offen'];

    /** @param list<string> $gruende alle bisherigen „Trotzdem weiter“-Meldungen der Person */
    public static function befreit(array $gruende): bool
    {
        return count($gruende) >= self::BEFREIT_AB || in_array(self::GRUND_KEIN_HANDY, $gruende, true);
    }

    /**
     * Was die Seite vom Server wissen muss. Ob das Geraet ein Handy ist und ob das Portal gerade als App
     * laeuft, weiss nur der Browser — er zeigt die Pflicht-Seite bei „pflicht“ nur am Beruehrungsgeraet
     * ausserhalb der App, den Hinweis bei „hinweis“ ebenso.
     *
     *   aus     — Schalter aus: alles wie bisher.
     *   pflicht — Pflicht-Seite.
     *   hinweis — hat die App schon (je als App gemeldet): im Browser nur der schmale Hinweis. Jeder
     *             WhatsApp-Link oeffnet den Browser; ohne das kaeme die Pflicht-Seite bei jedem Link.
     *   frei    — von selbst befreit.
     */
    public static function stand(bool $schalter, bool $jeAlsApp, bool $befreit): string
    {
        if (!$schalter) {
            return 'aus';
        }
        if ($jeAlsApp) {
            return 'hinweis';
        }

        return $befreit ? 'frei' : 'pflicht';
    }

    public static function grund(string $wert): ?string
    {
        return array_key_exists($wert, self::GRUENDE) ? $wert : null;
    }

    public static function geraet(string $wert): string
    {
        return array_key_exists($wert, self::GERAETE) ? $wert : 'sonstiges';
    }

    public static function pushStand(string $wert): ?string
    {
        return in_array($wert, self::PUSH, true) ? $wert : null;
    }
}

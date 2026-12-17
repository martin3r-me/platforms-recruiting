<?php

namespace Platform\Recruiting\Services\Zeit;

use Carbon\CarbonImmutable;

/**
 * Ende nachmelden (Markus 16.12.2026): was ein Mitarbeiter als Ende angeben darf. Rein, ohne Datenbank.
 *
 * Die Angabe ist nur ein Vorschlag — der Projektleiter gibt sie frei (ZeitNachmelden). Die Grenzen
 * fangen Tippfehler ab, nicht Betrug: nach dem Einchecken, nicht in der Zukunft, hoechstens
 * 16 Stunden nach dem Einchecken.
 */
final class NachmeldungRegel
{
    public const MAX_STUNDEN = 16;

    public const ZONE = 'Europe/Berlin';

    /** null = in Ordnung, sonst vor_kommen | zukunft | zu_lang. */
    public static function fehler(CarbonImmutable $kommen, CarbonImmutable $gemeldet, CarbonImmutable $jetzt): ?string
    {
        if ($gemeldet->lte($kommen)) {
            return 'vor_kommen';
        }
        if ($gemeldet->gt($jetzt)) {
            return 'zukunft';
        }
        if ($gemeldet->gt($kommen->addHours(self::MAX_STUNDEN))) {
            return 'zu_lang';
        }

        return null;
    }

    /**
     * Tag (JJJJ-MM-TT) und Uhrzeit (HH:MM) aus dem Portal, gemeint als Ortszeit; Ergebnis in der
     * PHP-Standardzone (so speichert die Zeiterfassung). Alles andere: null.
     */
    public static function ausEingabe(string $tag, string $uhrzeit): ?CarbonImmutable
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $tag) || !preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $uhrzeit)) {
            return null;
        }
        [$j, $m, $t] = array_map('intval', explode('-', $tag));
        if (!checkdate($m, $t, $j)) {
            return null;
        }

        $zeit = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $tag . ' ' . $uhrzeit . ':00', self::ZONE);
        // Zeitumstellung: eine Uhrzeit, die es an dem Tag nicht gibt, wuerde still um eine Stunde verschoben.
        if ($zeit === false || $zeit->format('Y-m-d H:i') !== $tag . ' ' . $uhrzeit) {
            return null;
        }

        return $zeit->setTimezone(date_default_timezone_get());
    }
}

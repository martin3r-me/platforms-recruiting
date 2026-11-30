<?php

namespace Platform\Recruiting\Services\Zeit\Waesche;

use Platform\Recruiting\Models\RecApplicantSettings;

/**
 * Feste Wäsche-Artikel mit den Preisen aus Vorschüsse → Einstellungen (Markus 18.11.2026: „Wir definieren
 * feste Artikel mit Preisen“). Ohne Eintrag gelten Markus' Werte aus WaescheArtikel::fest().
 * Setting `waesche_preise`: {key: {preis_cent:int, reinigung_cent:int}}; Jacke/Weste haben keine
 * Reinigung im Lohn (Leihgebühr an den Kunden), dort zählt nur der Preis.
 */
class WaescheKatalog
{
    public const SETTING = 'waesche_preise';

    /** @return array<string, WaescheArtikel> */
    public function artikel(int $teamId): array
    {
        $roh = [];
        try {
            $roh = $teamId > 0 ? (array) (RecApplicantSettings::query()->where('team_id', $teamId)->first()?->getSetting(self::SETTING) ?? []) : [];
        } catch (\Throwable) {
            $roh = [];
        }

        return self::mitPreisen($roh);
    }

    /**
     * @param array<string, mixed> $roh
     * @return array<string, WaescheArtikel>
     */
    public static function mitPreisen(array $roh): array
    {
        $aus = [];
        foreach (WaescheArtikel::fest() as $key => $a) {
            $p = is_array($roh[$key] ?? null) ? $roh[$key] : [];
            $preis = self::cent($p['preis_cent'] ?? null) ?? $a->preisCent;
            $reinigung = $a->leiheKunde ? 0 : (self::cent($p['reinigung_cent'] ?? null) ?? $a->reinigungLohnCent);
            $aus[$key] = new WaescheArtikel($key, $a->name, $preis, $reinigung, $a->leiheKunde);
        }

        return $aus;
    }

    private static function cent(mixed $wert): ?int
    {
        if (is_int($wert) && $wert >= 0 && $wert <= 100000) {
            return $wert;
        }
        if (is_string($wert) && ctype_digit($wert) && (int) $wert <= 100000) {
            return (int) $wert;
        }

        return null;
    }
}

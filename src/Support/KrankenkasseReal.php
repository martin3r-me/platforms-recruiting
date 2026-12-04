<?php

namespace Platform\Recruiting\Support;

/**
 * Zwei Krankenkassen-Felder, wie in ZAS (Clara 03.12.2026):
 *
 *  - health_insurance      "Krankenkasse": die Meldestelle der ANSTELLUNG.
 *                          Bei einem Minijob immer die Knappschaft
 *                          (Minijob-Zentrale), sonst die Kasse des Menschen.
 *                          Je Akte, nie gespiegelt.
 *  - health_insurance_real "Krankenkasse real": die Kasse des MENSCHEN.
 *                          In allen Akten gleich (PersonenFelder::SPIEGELN).
 *
 * Reine Logik ohne Datenbank.
 */
final class KrankenkasseReal
{
    public const FELD = 'health_insurance_real';
    public const MELDESTELLE = 'health_insurance';

    /** Knappschaft / Minijob-Zentrale — nie die persoenliche Kasse im Sinn dieses Felds. */
    public static function istKnappschaft(mixed $wert): bool
    {
        $text = mb_strtolower(trim((string) $wert));

        if ($text === '') {
            return false;
        }
        // Auch die Kurzform "KBS" (Knappschaft-Bahn-See), als eigenes Wort.
        return str_contains($text, 'knappschaft') || str_contains($text, 'minijob')
            || str_contains($text, 'bahn-see') || preg_match('/(^|[^a-z0-9])kbs([^a-z0-9]|$)/u', $text) === 1;
    }

    /**
     * Die persoenliche Kasse aus den "Krankenkasse"-Feldern der Akten eines
     * Menschen ableiten: alle gefuellten Werte, die NICHT die Knappschaft
     * sind. Nur wenn genau EINE Kasse uebrig bleibt, gilt sie — bei zwei
     * verschiedenen wird nicht geraten (null).
     *
     * @param  list<mixed> $meldestellen health_insurance aller Akten des Menschen
     */
    public static function ableiten(array $meldestellen): ?string
    {
        $kassen = [];
        foreach ($meldestellen as $wert) {
            $text = trim((string) $wert);
            if ($text === '' || self::istKnappschaft($text)) {
                continue;
            }
            $kassen[mb_strtolower($text)] ??= $text;   // erste Schreibweise bleibt
        }

        return count($kassen) === 1 ? array_values($kassen)[0] : null;
    }

    /** Vergleichsform: leer = null, sonst klein und ohne Rand. */
    public static function norm(mixed $wert): ?string
    {
        $text = mb_strtolower(trim((string) $wert));

        return $text === '' ? null : $text;
    }
}

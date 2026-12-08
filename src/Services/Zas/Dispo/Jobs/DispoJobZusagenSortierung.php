<?php

namespace Platform\Recruiting\Services\Zas\Dispo\Jobs;

use Platform\Recruiting\Models\RecDispoJobOfferShift;

/**
 * Reihenfolge der Zusagen je Schicht auf der Anfrage-Seite (Sheran 07.12.2026):
 * Standard „Nachname, Vorname“; per Klick auf den Spaltenkopf auch nach Zusage-Zeit,
 * Einsätzen, Tätigkeit, Bewertung oder Absagen. Gleichstand → wer zuerst zugesagt hat.
 * Zeilen ohne Wert (keine Bewertung, keine Tätigkeit aus ZAS) stehen immer unten.
 */
final class DispoJobZusagenSortierung
{
    public const STANDARD = 'name';

    public const SPALTEN = ['name', 'zusage', 'einsaetze', 'taetigkeit', 'bewertung', 'absagen'];

    /**
     * @param list<RecDispoJobOfferShift> $zeilen
     * @param array<int, array<string,mixed>> $info rec_employee_id => DispoJobZusagenInfo-Zeile
     * @return list<RecDispoJobOfferShift>
     */
    public static function sortiere(array $zeilen, array $info, string $spalte, string $richtung, string $taetigkeit = ''): array
    {
        if (!in_array($spalte, self::SPALTEN, true)) {
            $spalte = self::STANDARD;
        }
        $ab = $richtung === 'desc' ? -1 : 1;

        $schluessel = [];
        foreach ($zeilen as $i => $z) {
            $zi = $info[(int) ($z->offer?->rec_employee_id ?? 0)] ?? null;
            $schluessel[$i] = [self::wert($spalte, $z, $zi, $taetigkeit), $z->accepted_at?->getTimestamp() ?? PHP_INT_MAX, (int) $z->id];
        }

        $reihe = array_keys($zeilen);
        usort($reihe, function ($a, $b) use ($schluessel, $ab) {
            [$wa, $za, $ia] = $schluessel[$a];
            [$wb, $zb, $ib] = $schluessel[$b];
            if ($wa === null || $wb === null) {
                $vgl = ($wa === null) <=> ($wb === null);   // ohne Wert immer unten
            } else {
                $vgl = (is_string($wa) ? strnatcasecmp($wa, $wb) : $wa <=> $wb) * $ab;
            }

            return $vgl ?: ($za <=> $zb ?: $ia <=> $ib);
        });

        return array_map(fn ($i) => $zeilen[$i], $reihe);
    }

    /** Nächster Zustand nach einem Klick: aufsteigend → absteigend → zurück zum Standard. @return array{0:string,1:string} */
    public static function klick(string $aktuell, string $richtung, string $spalte): array
    {
        if (!in_array($spalte, self::SPALTEN, true)) {
            return [$aktuell, $richtung];
        }
        if ($aktuell !== $spalte) {
            return [$spalte, 'asc'];
        }
        if ($richtung === 'asc') {
            return [$spalte, 'desc'];
        }

        return [self::STANDARD, 'asc'];
    }

    private static function wert(string $spalte, RecDispoJobOfferShift $z, ?array $info, string $taetigkeit): string|int|float|null
    {
        return match ($spalte) {
            'zusage'     => $z->accepted_at?->getTimestamp(),
            'einsaetze'  => (int) ($info['einsaetze'] ?? 0),
            'absagen'    => (int) ($info['absagen_60'] ?? 0),
            'bewertung'  => ($info['ratings'] ?? []) === [] ? null : array_sum($info['ratings']) / count($info['ratings']),
            // „passt“ vor „andere“; ohne Tätigkeiten aus ZAS unten.
            'taetigkeit' => ($info['taetigkeiten'] ?? []) === [] ? null
                : (DispoJobZusagenInfo::passt($taetigkeit, $info['taetigkeiten']) ? 0 : 1),
            default      => $info === null ? null : DispoJobZahlen::sortSchluessel((string) ($info['listenname'] ?? $info['name'] ?? '')),
        };
    }
}

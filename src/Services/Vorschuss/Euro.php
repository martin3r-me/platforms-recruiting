<?php

namespace Platform\Recruiting\Services\Vorschuss;

/**
 * Euro-Eingabe → Cent. Versteht „80“, „80,5“, „80,50“, „80.50“ und Tausenderpunkte („1.000“,
 * „1.000,50“) — ein Punkt mit genau drei Ziffern dahinter ist ein Tausenderpunkt, kein Komma.
 * null bei allem anderen.
 */
final class Euro
{
    public static function cent(string $eingabe): ?int
    {
        $t = trim(str_replace([' ', '€'], '', $eingabe));
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $t)) {
            $t = str_replace('.', '', $t);
        }
        $t = str_replace(',', '.', $t);
        if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $t)) {
            return null;
        }

        return (int) round(((float) $t) * 100);
    }
}

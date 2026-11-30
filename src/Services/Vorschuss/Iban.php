<?php

namespace Platform\Recruiting\Services\Vorschuss;

/** IBAN-Prüfung nach ISO 13616 (Länge 15–34, Prüfziffer mod 97). Leerzeichen werden ignoriert. */
final class Iban
{
    public static function normal(string $iban): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $iban));
    }

    public static function gueltig(string $iban): bool
    {
        $iban = self::normal($iban);
        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }
        if (str_starts_with($iban, 'DE') && strlen($iban) !== 22) {
            return false;
        }
        $umgestellt = substr($iban, 4) . substr($iban, 0, 4);
        $zahl = '';
        foreach (str_split($umgestellt) as $z) {
            $zahl .= ctype_alpha($z) ? (string) (ord($z) - 55) : $z;
        }
        $rest = 0;
        foreach (str_split($zahl, 7) as $teil) {
            $rest = (int) (($rest . $teil) % 97);
        }

        return $rest === 1;
    }
}

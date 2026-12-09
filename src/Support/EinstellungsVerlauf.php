<?php

namespace Platform\Recruiting\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Verlauf der Team-Einstellungen (Sebastian 09.12.2026): jede geänderte Einstellung wird mit altem und neuem Wert,
 * Nutzer und Zeitpunkt festgehalten — an EINER Stelle, dem Speichern von RecApplicantSettings, damit keine Seite
 * daran vorbeikommt (Dispo-Einstellungen, Vorschuss, Bewerber-Einstellungen, Kommandos).
 *
 *  - Kontonummern (vorschuss_konten) nur maskiert, wie überall im IBAN-Schutz.
 *  - Schlüssel, die nach einem Geheimnis aussehen (token, secret, password, api_key), ohne Wert: nur „geändert“.
 *  - Lange Werte werden gekürzt; der Verlauf soll zeigen, DASS und von wem etwas geändert wurde.
 *  - Das Festhalten darf das Speichern nie aufhalten: ein Fehler (z. B. Tabelle fehlt vor dem migrate) landet im
 *    Log, die Einstellung wird trotzdem gespeichert.
 */
final class EinstellungsVerlauf
{
    public const TABELLE = 'rec_settings_changes';
    public const MAX_LAENGE = 2000;
    public const GEHEIM = '•••';

    /**
     * Welche Schlüssel haben sich geändert? Reihenfolge und Schreibweise von Arrays zählen nicht als Änderung,
     * solange der Inhalt gleich ist (JSON mit sortierten Schlüsseln); null und fehlender Schlüssel sind dasselbe.
     *
     * @param array<string, mixed> $alt
     * @param array<string, mixed> $neu
     * @return list<array{key:string, alt:?string, neu:?string}>
     */
    public static function unterschiede(array $alt, array $neu): array
    {
        $aus = [];
        $schluessel = array_values(array_unique(array_merge(array_keys($alt), array_keys($neu))));
        sort($schluessel);
        foreach ($schluessel as $k) {
            $a = self::kanonisch($alt[$k] ?? null);
            $n = self::kanonisch($neu[$k] ?? null);
            if ($a === $n) {
                continue;
            }
            $aus[] = ['key' => (string) $k, 'alt' => self::anzeige((string) $k, $alt[$k] ?? null), 'neu' => self::anzeige((string) $k, $neu[$k] ?? null)];
        }

        return $aus;
    }

    /**
     * Änderungen festhalten. Wirft nie.
     *
     * @param array<string, mixed> $alt
     * @param array<string, mixed> $neu
     * @return int Anzahl festgehaltener Zeilen
     */
    public static function schreibe(int $teamId, array $alt, array $neu, mixed $nutzer, ?string $verbindung = null): int
    {
        try {
            $zeilen = self::unterschiede($alt, $neu);
            if ($zeilen === []) {
                return 0;
            }
            $jetzt = now();
            $email = mb_substr(mb_strtolower(trim((string) ($nutzer?->email ?? ''))), 0, 190);
            $id = $nutzer?->id ?? null;
            DB::connection($verbindung)->table(self::TABELLE)->insert(array_map(fn ($z) => [
                'team_id'     => $teamId,
                'setting_key' => mb_substr($z['key'], 0, 150),
                'old_value'   => $z['alt'],
                'new_value'   => $z['neu'],
                'user_id'     => is_numeric($id) ? (int) $id : null,
                // Ohne angemeldeten Nutzer (Kommando, Hintergrundlauf) steht „system“ da — nie leer.
                'user_email'  => $email !== '' ? $email : 'system',
                'created_at'  => $jetzt,
            ], $zeilen));

            return count($zeilen);
        } catch (\Throwable $ex) {
            try {
                Log::warning('recruiting.einstellungen.verlauf_fehler', ['team_id' => $teamId, 'fehler' => $ex::class]);
            } catch (\Throwable) {
            }

            return 0;
        }
    }

    /** Vergleichsform: gleiche Inhalte ergeben denselben Text, egal in welcher Schlüssel-Reihenfolge. */
    private static function kanonisch(mixed $wert): string
    {
        if ($wert === null) {
            return 'null';
        }
        if (is_array($wert)) {
            $wert = self::sortiert($wert);
        }

        return (string) json_encode($wert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private static function sortiert(array $a): array
    {
        if (!array_is_list($a)) {
            ksort($a);
        }
        foreach ($a as $k => $v) {
            if (is_array($v)) {
                $a[$k] = self::sortiert($v);
            }
        }

        return $a;
    }

    /** Was im Verlauf steht: null bleibt null, Geheimnisse ohne Wert, Kontonummern maskiert, Rest als gekürzter Text. */
    private static function anzeige(string $key, mixed $wert): ?string
    {
        if ($wert === null) {
            return null;
        }
        if (self::istGeheim($key)) {
            return self::GEHEIM;
        }
        if ($key === \Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::SETTING_KONTEN && is_array($wert)) {
            $wert = self::kontenMaskiert($wert);
        }
        $text = is_string($wert) ? $wert : self::kanonisch($wert);

        return mb_strlen($text) > self::MAX_LAENGE ? mb_substr($text, 0, self::MAX_LAENGE) . '…' : $text;
    }

    public static function istGeheim(string $key): bool
    {
        return (bool) preg_match('/(token|secret|password|passwort|api_?key|private_?key)/i', $key);
    }

    private static function kontenMaskiert(array $konten): array
    {
        foreach ($konten as $firma => $k) {
            if (is_array($k) && isset($k['iban'])) {
                $konten[$firma]['iban'] = \Platform\Recruiting\Services\Vorschuss\IbanWache::maske((string) $k['iban']);
            }
        }

        return $konten;
    }
}

<?php

namespace Platform\Recruiting\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Verlauf der Akte (Sebastian 02.12.2026): EIN Schreiber fuer
 * rec_employee_field_changes. Gefuehrt wird jedes Feld, das NICHT
 * ausgenommen ist — bewusst so herum: ein neues Feld ist damit von selbst
 * im Verlauf, niemand muss daran denken (genau so eine vergessene Liste war
 * der Fall Konde).
 *
 * Ausgenommen (Sebastian: „unwichtige Felder wie Kleidergroesse oder PKW“)
 * und alles Technische: Marker, Zaehler, Portal-Zustand, Schluessel.
 *
 * Ein Fehler hier kippt nie das Speichern der Akte (Aufrufer fangen ab bzw.
 * schreibe() faengt selbst).
 */
final class AktenVerlauf
{
    public const HR = 'hr';
    public const PORTAL = 'portal';
    public const ZAS = 'zas';
    public const SPIEGEL = 'spiegel';
    public const REGEL = 'regel';
    public const ABGLEICH = 'abgleich';
    public const SYSTEM = 'system';

    /** Felder ohne Verlauf (exakt). Tabelle rec_employees und rec_employee_hr_data (mit Vorsatz „hr.“). */
    public const AUSGENOMMEN = [
        'id', 'uuid', 'team_id', 'created_at', 'updated_at', 'deleted_at',
        'shirt_size', 'pants_size', 'shoe_size', 'has_car',
        'is_test', 'agenda_zugang', 'rec_zas_inbound_file_id', 'person_key', 'created_by_user_id',
        'hr.id', 'hr.uuid', 'hr.rec_employee_id', 'hr.team_id', 'hr.created_at', 'hr.updated_at',
        'hr.linen_package_items', 'hr.dispo_taetigkeiten', 'hr.dispo_taetigkeiten_synced_at',
    ];

    /** Felder ohne Verlauf (Anfang des Namens): Marker, Portal-Zustand, ZAS-Lesewerte, Zaehler. */
    public const AUSGENOMMEN_ANFANG = [
        'portal_', 'zas_', 'payroll_', 'konto_', 'push_',
        'hr.zas_', 'hr.short_term_days_',
    ];

    private static ?string $quelle = null;
    private static ?string $hinweis = null;
    private static ?bool $tabelleDa = null;

    /** Alles, was in $tun geschrieben wird, bekommt diese Quelle (verschachtelbar). */
    public static function als(string $quelle, \Closure $tun, ?string $hinweis = null): mixed
    {
        [$vorQuelle, $vorHinweis] = [self::$quelle, self::$hinweis];
        self::$quelle = $quelle;
        self::$hinweis = $hinweis;
        try {
            return $tun();
        } finally {
            self::$quelle = $vorQuelle;
            self::$hinweis = $vorHinweis;
        }
    }

    public static function gefuehrt(string $feld): bool
    {
        if (in_array($feld, self::AUSGENOMMEN, true)) {
            return false;
        }
        foreach (self::AUSGENOMMEN_ANFANG as $anfang) {
            if (str_starts_with($feld, $anfang)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string,array{old:mixed,new:mixed}> $aenderungen Feld => alt/neu
     * @return int geschriebene Zeilen
     */
    public static function schreibe(int $employeeId, array $aenderungen, ?string $quelle = null, ?string $hinweis = null): int
    {
        try {
            $zeilen = [];
            foreach ($aenderungen as $feld => $w) {
                if (!self::gefuehrt((string) $feld)) {
                    continue;
                }
                $alt = self::text($w['old'] ?? null);
                $neu = self::text($w['new'] ?? null);
                if ($alt === $neu) {
                    continue;
                }
                $zeilen[] = ['field' => (string) $feld, 'old_value' => $alt, 'new_value' => $neu];
            }
            if ($zeilen === [] || !self::tabelleDa()) {
                return 0;
            }

            $akte = DB::table('rec_employees')->where('id', $employeeId)->first(['team_id', 'rec_person_id']);
            $userId = self::userId();
            $quelle ??= self::$quelle ?? ($userId !== null ? self::HR : self::SYSTEM);
            $hinweis ??= self::$hinweis;
            $jetzt = now();
            foreach ($zeilen as &$z) {
                $z += [
                    'team_id'         => $akte->team_id ?? null,
                    'rec_employee_id' => $employeeId,
                    'rec_person_id'   => $akte->rec_person_id ?? null,
                    'source'          => $quelle,
                    'user_id'         => $userId,
                    'note'            => $hinweis !== null ? mb_substr($hinweis, 0, 190) : null,
                    'created_at'      => $jetzt,
                ];
            }
            unset($z);
            DB::table('rec_employee_field_changes')->insert($zeilen);

            return count($zeilen);
        } catch (\Throwable $e) {
            try {
                \Illuminate\Support\Facades\Log::warning('[Recruiting] Akten-Verlauf nicht geschrieben', ['employee_id' => $employeeId, 'error' => $e->getMessage()]);
            } catch (\Throwable) {
            }

            return 0;
        }
    }

    /** Vergleichs- und Speicherform: leer = null, Datum ohne Mitternacht, Bool als 1/0, Listen als JSON. */
    public static function text(mixed $wert): ?string
    {
        if ($wert === null) {
            return null;
        }
        if ($wert instanceof \DateTimeInterface) {
            return $wert->format('H:i:s') === '00:00:00' ? $wert->format('Y-m-d') : $wert->format('Y-m-d H:i:s');
        }
        if (is_bool($wert)) {
            return $wert ? '1' : '0';
        }
        if (is_array($wert) || is_object($wert)) {
            return json_encode($wert, JSON_UNESCAPED_UNICODE);
        }
        $text = trim((string) $wert);
        if ($text === '') {
            return null;
        }

        return preg_match('/^(\d{4}-\d{2}-\d{2}) 00:00:00$/', $text, $m) ? $m[1] : $text;
    }

    private static function userId(): ?int
    {
        try {
            $id = \Illuminate\Support\Facades\Auth::id();

            return $id !== null ? (int) $id : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function tabelleDa(): bool
    {
        // Zwischen Code-Deploy und migrate darf das Speichern nicht scheitern.
        // Nur das JA wird gemerkt (Review 03.12.): ein Dauerprozess, der vor
        // migrate startet, bliebe sonst bis zum Neustart stumm.
        if (self::$tabelleDa === true) {
            return true;
        }

        return self::$tabelleDa = Schema::hasTable('rec_employee_field_changes');
    }

    /** Nur fuer Tests: Zwischenspeicher leeren. */
    public static function vergiss(): void
    {
        self::$tabelleDa = null;
        self::$quelle = null;
        self::$hinweis = null;
    }
}

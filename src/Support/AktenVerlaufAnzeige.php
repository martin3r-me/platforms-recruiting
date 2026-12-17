<?php

namespace Platform\Recruiting\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lesesicht auf den Verlauf der Akte (rec_employee_field_changes) fuer die
 * HR-Akte: letzte Aenderungen mit lesbarem Feldnamen, Weg und Bearbeiter.
 * Schreibt nie. Fehlt die Tabelle (Deploy ohne migrate), ist die Liste leer.
 */
final class AktenVerlaufAnzeige
{
    public const WEGE = [
        'hr'       => 'HR',
        'portal'   => 'Mitarbeiter (Portal)',
        'zas'      => 'ZAS-Lieferung',
        'spiegel'  => 'aus der anderen Akte übernommen',
        'regel'    => 'Folge aus der anderen Akte',
        'abgleich' => 'Abgleich',
        'system'   => 'System',
    ];

    /** Feldnamen, die in keiner Feldgruppe der Akte stehen (dort bedingt ausgeblendet). */
    private const NAMEN = [
        'residence_permit_valid_until'   => 'Aufenthaltserlaubnis bis',
        'work_permit_valid_until'        => 'Arbeitsgenehmigung bis',
        'school_certificate_valid_until' => 'Schulbescheinigung gültig bis',
        'identity_card_valid_until'      => 'Ausweis gültig bis',
        'first_aider_valid_until'        => 'Ersthelfer gültig bis',
        'is_active'                      => 'Aktiv',
        'personnel_number'               => 'Personalnummer',
        'company'                        => 'Gesellschaft',
        'cost_center'                    => 'Kostenstelle',
        'health_insurance'               => 'Krankenkasse',
        'health_insurance_real'          => 'Krankenkasse real',
        'tax_class'                      => 'Steuerklasse',
        'is_main_employer'               => 'Hauptarbeitgeber',
        'is_eu_citizen'                  => 'EU-Bürger',
        'other_employer'                 => 'Anderer Arbeitgeber',
    ];

    /**
     * @param  array<string,string> $namen Feld => Anzeigename (Feldgruppen der Akte; HR-Daten mit Vorsatz „hr.“)
     * @return list<array{wann:string, feld:string, alt:string, neu:string, weg:string, wer:string, hinweis:string}>
     */
    public static function zeilen(int $employeeId, array $namen = [], int $limit = 50): array
    {
        try {
            if (!Schema::hasTable('rec_employee_field_changes')) {
                return [];
            }
            $roh = DB::table('rec_employee_field_changes')->where('rec_employee_id', $employeeId)
                ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();
            if ($roh->isEmpty()) {
                return [];
            }
            $userIds = $roh->pluck('user_id')->filter()->unique()->values()->all();
            $user = [];
            if ($userIds !== [] && Schema::hasTable('users')) {
                $user = DB::table('users')->whereIn('id', $userIds)->pluck('name', 'id')->all();
            }

            $aus = [];
            foreach ($roh as $z) {
                $feld = (string) $z->field;
                $aus[] = [
                    'wann'    => self::zeit((string) $z->created_at),
                    'feld'    => $namen[$feld] ?? self::name($feld),
                    'alt'     => self::wert($feld, $z->old_value),
                    'neu'     => self::wert($feld, $z->new_value),
                    'weg'     => self::WEGE[(string) $z->source] ?? (string) $z->source,
                    'wer'     => $z->user_id !== null ? (string) ($user[$z->user_id] ?? ('Benutzer #' . $z->user_id)) : '',
                    'hinweis' => (string) ($z->note ?? ''),
                ];
            }

            return $aus;
        } catch (\Throwable) {
            return [];
        }
    }

    private static function name(string $feld): string
    {
        if (isset(self::NAMEN[$feld])) {
            return self::NAMEN[$feld];
        }
        $code = ProofTypes::codeForLegacyColumn($feld);
        if ($code !== null) {
            return ProofTypes::label($code) . ' (Datei)';
        }

        return str_starts_with($feld, 'hr.') ? substr($feld, 3) : $feld;
    }

    private static function wert(string $feld, mixed $wert): string
    {
        if ($wert === null || $wert === '') {
            return 'leer';
        }
        $text = (string) $wert;
        if (ProofTypes::codeForLegacyColumn($feld) !== null) {
            return 'Datei #' . $text;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m)) {
            return "{$m[3]}.{$m[2]}.{$m[1]}";
        }

        return mb_strlen($text) > 80 ? mb_substr($text, 0, 77) . '…' : $text;
    }

    private static function zeit(string $wert): string
    {
        try {
            return \Carbon\CarbonImmutable::parse($wert)->format('d.m.Y H:i');
        } catch (\Throwable) {
            return $wert;
        }
    }
}

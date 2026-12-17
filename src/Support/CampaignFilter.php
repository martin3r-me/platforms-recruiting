<?php

namespace Platform\Recruiting\Support;

/**
 * Filter im Kampagnen-Fenster „Ohne Termin“ (Clara, 17.12.2026): wer steht
 * nach dem Filtern noch in der Liste? Alle Filter wirken zusammen (UND).
 *
 * Rein, ohne Framework (Muster CampaignSegment). Die Felder der Zeile kommen
 * aus NewDatesCampaignRecipients (template, applied_at, last_campaign_at) und
 * CampaignMerkmale (Rest). Versendet wird nur, was apply() uebrig laesst.
 */
final class CampaignFilter
{
    /** Auswahlwert „keine Angabe“ im Taetigkeits-Filter. */
    public const OHNE_ANGABE = '__ohne';

    public const KONTAKT_NIE = 'nie';
    public const KONTAKT_TAGE = ['30', '60', '90'];

    public const DEFAULTS = [
        'nachricht' => '',
        'von' => '',
        'bis' => '',
        'taetigkeit' => '',
        'wunschort' => '',
        'warteliste' => false,
        'kontakt' => '',
        'freier_termin' => false,
    ];

    /**
     * Eingabe vom Client auf bekannte Schluessel und Werte zurueckfuehren.
     *
     * @param array<string, mixed> $in
     * @return array{nachricht:string, von:string, bis:string, taetigkeit:string, wunschort:string, warteliste:bool, kontakt:string, freier_termin:bool}
     */
    public static function normalize(array $in): array
    {
        $text = fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';
        $aus = fn (string $k, array $erlaubt): string => in_array($text($k), $erlaubt, true) ? $text($k) : '';
        $tag = fn (string $k): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $text($k)) === 1 ? $text($k) : '';

        return [
            'nachricht' => $aus('nachricht', [CampaignSegment::TEMPLATE_FORM, CampaignSegment::TEMPLATE_BOOKING]),
            'von' => $tag('von'),
            'bis' => $tag('bis'),
            'taetigkeit' => $text('taetigkeit'),
            'wunschort' => $text('wunschort'),
            'warteliste' => filter_var($in['warteliste'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'kontakt' => $aus('kontakt', [self::KONTAKT_NIE, ...self::KONTAKT_TAGE]),
            'freier_termin' => filter_var($in['freier_termin'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** @param array<string, mixed> $filter */
    public static function isActive(array $filter): bool
    {
        return self::normalize($filter) !== self::DEFAULTS;
    }

    /**
     * @template T of array<string, mixed>
     * @param array<int, T> $rows applicant_id => Zeile
     * @param array<string, mixed> $filter Ergebnis von normalize()
     * @return array<int, T>
     */
    public static function apply(array $rows, array $filter, \DateTimeImmutable $now): array
    {
        $grenze = in_array($filter['kontakt'], self::KONTAKT_TAGE, true)
            ? $now->modify('-' . $filter['kontakt'] . ' days')->format('Y-m-d H:i:s')
            : null;

        return array_filter($rows, function (array $row) use ($filter, $grenze): bool {
            $datum = (string) ($row['applied_at'] ?? '');
            $kontakt = (string) ($row['last_campaign_at'] ?? '');
            $taetigkeiten = $row['taetigkeiten'] ?? [];

            return ($filter['nachricht'] === '' || $row['template'] === $filter['nachricht'])
                && ($filter['von'] === '' || ($datum !== '' && $datum >= $filter['von']))
                && ($filter['bis'] === '' || ($datum !== '' && $datum <= $filter['bis']))
                && match ($filter['taetigkeit']) {
                    '' => true,
                    self::OHNE_ANGABE => $taetigkeiten === [],
                    // Wer mehrere angekreuzt hat, zaehlt bei jeder davon
                    // (Sebastian, 17.12.2026).
                    default => in_array($filter['taetigkeit'], $taetigkeiten, true),
                }
                && ($filter['wunschort'] === '' || in_array($filter['wunschort'], $row['wunschorte'] ?? [], true))
                && (!$filter['warteliste'] || ($row['auf_warteliste'] ?? false) === true)
                && ($filter['kontakt'] !== self::KONTAKT_NIE || $kontakt === '')
                && ($grenze === null || $kontakt === '' || $kontakt < $grenze)
                && (!$filter['freier_termin'] || !self::findetKeinenTermin($row));
        });
    }

    /**
     * Wie viele der Gewaehlten bekaemen „Termine ansehen“, obwohl ihre
     * Terminauswahl keinen freien Termin zeigt?
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<int> $selectedIds
     */
    public static function ohneFreienTermin(array $rows, array $selectedIds): int
    {
        return count(array_filter($selectedIds, fn (int $id): bool => isset($rows[$id]) && self::findetKeinenTermin($rows[$id])));
    }

    private static function findetKeinenTermin(array $row): bool
    {
        return $row['template'] === CampaignSegment::TEMPLATE_BOOKING && ($row['freier_termin'] ?? true) === false;
    }
}

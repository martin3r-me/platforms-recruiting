<?php

namespace Platform\Recruiting\Services\Zeit;

use Carbon\CarbonImmutable;

/**
 * Welche Erinnerung ans Auschecken ist faellig? Rein, ohne Datenbank.
 *
 * Markus 16.12.2026 nach dem ersten Check-in-Test (RG20660): eine Mitarbeiterin hatte das
 * Auschecken vergessen. Erinnert wird nur per Benachrichtigung („Keine WhatsApp kostet unser Geld“).
 *  - Stufe 1: ab 30 Minuten nach dem geplanten Schichtende.
 *  - Stufe 2: ab 60 Minuten, bevor das Auscheck-Fenster zugeht.
 * Wer erst spaet erfasst wird, bekommt nur die zweite — nie beide hintereinander.
 */
final class AuscheckErinnerungRegel
{
    public const NACH_ENDE_MINUTEN = 30;
    public const VOR_SCHLUSS_MINUTEN = 60;

    /** 1, 2 oder null (nichts faellig). $spaetestes = bis wann selbst ausgecheckt werden kann. */
    public static function faellig(?CarbonImmutable $sollBis, ?CarbonImmutable $spaetestes, bool $erinnert1, bool $erinnert2, CarbonImmutable $jetzt): ?int
    {
        if ($sollBis === null || $spaetestes === null || $erinnert2 || $jetzt->gt($spaetestes)) {
            return null;
        }
        if ($jetzt->gte($spaetestes->subMinutes(self::VOR_SCHLUSS_MINUTEN))) {
            return 2;
        }
        if (!$erinnert1 && $jetzt->gte($sollBis->addMinutes(self::NACH_ENDE_MINUTEN))) {
            return 1;
        }

        return null;
    }
}

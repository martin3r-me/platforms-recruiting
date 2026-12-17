<?php

namespace Platform\Recruiting\Tests\Unit;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Zeit\AuscheckErinnerungRegel;

/**
 * Welche Erinnerung ans Auschecken ist faellig? (Markus 16.12.2026)
 * Stufe 1: ab 30 Minuten nach dem geplanten Schichtende. Stufe 2: ab 60 Minuten vor Fensterschluss.
 */
class AuscheckErinnerungRegelTest extends TestCase
{
    private function t(string $s): CarbonImmutable
    {
        return CarbonImmutable::parse($s, 'Europe/Berlin');
    }

    private function f(string $jetzt, bool $e1 = false, bool $e2 = false, ?string $ende = '2026-12-15 22:00', ?string $schluss = '2026-12-16 02:00'): ?int
    {
        return AuscheckErinnerungRegel::faellig(
            $ende === null ? null : $this->t($ende),
            $schluss === null ? null : $this->t($schluss),
            $e1, $e2, $this->t($jetzt),
        );
    }

    public function test_stufe_1_ab_30_minuten_nach_ende(): void
    {
        $this->assertNull($this->f('2026-12-15 22:29'));
        $this->assertSame(1, $this->f('2026-12-15 22:30'));
        $this->assertNull($this->f('2026-12-15 22:30', true));
    }

    public function test_stufe_2_ab_60_minuten_vor_fensterschluss(): void
    {
        $this->assertNull($this->f('2026-12-16 00:59', true));
        $this->assertSame(2, $this->f('2026-12-16 01:00', true));
        // Wer erst spaet erfasst wird, bekommt nur die zweite.
        $this->assertSame(2, $this->f('2026-12-16 01:00'));
        $this->assertNull($this->f('2026-12-16 01:30', true, true));
        $this->assertNull($this->f('2026-12-16 01:30', false, true));
    }

    public function test_nach_fensterschluss_und_ohne_schichtende_nichts(): void
    {
        $this->assertNull($this->f('2026-12-16 02:01'));
        $this->assertSame(2, $this->f('2026-12-16 02:00'));
        $this->assertNull($this->f('2026-12-15 23:00', false, false, null, '2026-12-16 02:00'));
        $this->assertNull($this->f('2026-12-15 23:00', false, false, '2026-12-15 22:00', null));
    }

    public function test_schicht_ueber_mitternacht(): void
    {
        $this->assertNull($this->f('2026-12-16 02:29', false, false, '2026-12-16 02:00', '2026-12-16 06:00'));
        $this->assertSame(1, $this->f('2026-12-16 02:30', false, false, '2026-12-16 02:00', '2026-12-16 06:00'));
        $this->assertSame(2, $this->f('2026-12-16 05:00', true, false, '2026-12-16 02:00', '2026-12-16 06:00'));
    }

    public function test_grenzen_stehen_als_konstanten(): void
    {
        $this->assertSame(30, AuscheckErinnerungRegel::NACH_ENDE_MINUTEN);
        $this->assertSame(60, AuscheckErinnerungRegel::VOR_SCHLUSS_MINUTEN);
    }
}

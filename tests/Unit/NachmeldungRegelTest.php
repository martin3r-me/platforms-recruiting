<?php

namespace Platform\Recruiting\Tests\Unit;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Zeit\NachmeldungRegel;

/**
 * Ende nachmelden (Markus 16.12.2026): was der Mitarbeiter als Ende angeben darf.
 * Nach dem Kommen, nicht in der Zukunft, hoechstens 16 Stunden nach dem Kommen.
 */
class NachmeldungRegelTest extends TestCase
{
    private function t(string $s): CarbonImmutable
    {
        return CarbonImmutable::parse($s, 'Europe/Berlin');
    }

    private function f(string $gemeldet, string $jetzt = '2026-12-16 09:40', string $kommen = '2026-12-15 16:00'): ?string
    {
        return NachmeldungRegel::fehler($this->t($kommen), $this->t($gemeldet), $this->t($jetzt));
    }

    public function test_ende_muss_nach_dem_kommen_liegen(): void
    {
        $this->assertSame('vor_kommen', $this->f('2026-12-15 15:59'));
        $this->assertSame('vor_kommen', $this->f('2026-12-15 16:00'));
        $this->assertNull($this->f('2026-12-15 16:01'));
    }

    public function test_ende_darf_nicht_in_der_zukunft_liegen(): void
    {
        $this->assertNull($this->f('2026-12-15 23:15', '2026-12-15 23:15'));
        $this->assertSame('zukunft', $this->f('2026-12-15 23:16', '2026-12-15 23:15'));
    }

    public function test_hoechstens_16_stunden_nach_dem_kommen(): void
    {
        $this->assertSame(16, NachmeldungRegel::MAX_STUNDEN);
        $this->assertNull($this->f('2026-12-16 08:00'));
        $this->assertSame('zu_lang', $this->f('2026-12-16 08:01'));
    }

    public function test_ende_am_folgetag_ist_gueltig(): void
    {
        $this->assertNull($this->f('2026-12-16 01:30', '2026-12-16 09:40', '2026-12-15 18:00'));
    }

    public function test_eingabe_ist_berliner_ortszeit_in_der_standardzone(): void
    {
        $z = NachmeldungRegel::ausEingabe('2026-12-15', '23:15');
        $this->assertNotNull($z);
        $this->assertSame('2026-12-15 23:15', $z->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
        $this->assertSame(date_default_timezone_get(), $z->getTimezone()->getName());
        // Sommerzeit: dieselbe Wanduhr, anderer Abstand zu UTC.
        $this->assertSame('2026-07-01 21:15', NachmeldungRegel::ausEingabe('2026-07-01', '23:15')->setTimezone('UTC')->format('Y-m-d H:i'));
    }

    /** Zeitumstellung: 02:30 gibt es am 28.03.2027 nicht — abweisen statt still verschieben (wie ZeitAnzeige::ausEingabe). */
    public function test_uhrzeit_die_es_nicht_gibt_ergibt_null(): void
    {
        $this->assertNull(NachmeldungRegel::ausEingabe('2027-03-28', '02:30'));
        $this->assertNotNull(NachmeldungRegel::ausEingabe('2027-03-28', '03:30'));
        $this->assertNotNull(NachmeldungRegel::ausEingabe('2026-10-25', '02:30'));
    }

    public function test_kaputte_eingabe_ergibt_null(): void
    {
        foreach ([['15.12.2026', '23:15'], ['2026-12-15', '25:00'], ['2026-12-15', '23:60'], ['2026-02-30', '10:00'], ['', ''], ['2026-12-15', '23:15:00'], ['2026-12-15 ', '23:15'], ["2026-12-15\n", '23:15']] as [$tag, $zeit]) {
            $this->assertNull(NachmeldungRegel::ausEingabe($tag, $zeit), $tag . ' ' . $zeit);
        }
    }
}

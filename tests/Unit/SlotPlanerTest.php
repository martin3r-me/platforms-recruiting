<?php

namespace Platform\Recruiting\Tests\Unit;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Support\SlotPlaner;

class SlotPlanerTest extends TestCase
{
    private const JETZT = '2026-12-17 15:00:00';

    private function plan(array $tage, string $von, string $bis, int $dauer, int $pause = 0, array $vorhanden = []): array
    {
        return SlotPlaner::plan($tage, $von, $bis, $dauer, $pause, $vorhanden, Carbon::parse(self::JETZT));
    }

    private function zeiten(array $plan): array
    {
        return array_map(fn ($s) => $s['start']->format('d.m. H:i') . '-' . $s['ende']->format('H:i'), $plan);
    }

    public function testTeiltDasZeitfensterAuf(): void
    {
        $this->assertSame(
            ['14.01. 10:00-10:30', '14.01. 10:30-11:00', '14.01. 11:00-11:30'],
            $this->zeiten($this->plan(['2027-01-14'], '10:00', '11:30', 30))
        );
    }

    public function testPauseUndAngebrochenerRestEntfaellt(): void
    {
        $this->assertSame(
            ['14.01. 10:00-10:30', '14.01. 10:40-11:10'],
            $this->zeiten($this->plan(['2027-01-14'], '10:00', '11:45', 30, 10))
        );
    }

    public function testMehrereTageSortiertUndOhneDoppelte(): void
    {
        $this->assertSame(
            ['14.01. 10:00-11:00', '15.01. 10:00-11:00'],
            $this->zeiten($this->plan(['2027-01-15', '2027-01-14', '', '2027-01-15'], '10:00', '11:00', 60))
        );
    }

    public function testVorhandeneTermineWerdenErkannt(): void
    {
        $vorhanden = [
            ['start' => Carbon::parse('2027-01-14 10:15'), 'ende' => Carbon::parse('2027-01-14 10:30')],
            ['start' => Carbon::parse('2027-01-14 11:00'), 'ende' => null],
        ];
        $this->assertSame(
            [true, false, true, false],
            array_column($this->plan(['2027-01-14'], '10:00', '12:00', 30, 0, $vorhanden), 'belegt'),
            'angrenzend ist nicht belegt; ohne Ende zaehlt der Beginn'
        );
    }

    public function testVergangeneZeitenHeute(): void
    {
        $this->assertSame([true, true, false], array_column($this->plan(['2026-12-17'], '14:00', '17:00', 60), 'vorbei'));
    }

    public function testUnfertigeEingabenErgebenNichts(): void
    {
        $this->assertSame([], $this->plan(['2027-01-14'], '', '12:00', 30));
        $this->assertSame([], $this->plan(['quatsch'], '10:00', '12:00', 30));
        $this->assertSame([], $this->plan(['2027-02-31'], '10:00', '12:00', 30));
        $this->assertSame([], $this->plan(['2027-01-14'], '12:00', '10:00', 30));
        $this->assertSame([], $this->plan(['2027-01-14'], '10:00', '12:00', 0));
    }

    public function testDeckelSchuetztVorMinutenSlots(): void
    {
        $this->assertCount(SlotPlaner::MAX, $this->plan(['2027-01-14', '2027-01-15'], '00:00', '23:59', 5));
    }
}

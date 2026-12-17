<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Support\CampaignFilter;

/**
 * Filter im Kampagnen-Fenster „Ohne Termin“ (Clara, 17.12.2026): reine Regel,
 * wer nach dem Filtern noch in der Liste steht. Was hier herausfaellt, ist
 * auch nicht mehr sendbar (StatisticsCampaignFilterTest).
 */
final class CampaignFilterTest extends TestCase
{
    private const NOW = '2026-12-17 12:00:00';

    /** @return array<int, array<string, mixed>> */
    private function rows(): array
    {
        return [
            1 => ['template' => 'A', 'applied_at' => '2026-11-01', 'last_campaign_at' => null, 'wunschorte' => ['duesseldorf'], 'taetigkeiten' => ['thekenkraft'], 'auf_warteliste' => false, 'freier_termin' => false],
            2 => ['template' => 'B', 'applied_at' => '2026-10-17', 'last_campaign_at' => '2026-09-25 10:00:00', 'wunschorte' => ['koeln', 'duesseldorf'], 'taetigkeiten' => ['kellner', 'thekenkraft', 'logistiker'], 'auf_warteliste' => true, 'freier_termin' => true],
            3 => ['template' => 'B', 'applied_at' => '2026-12-10', 'last_campaign_at' => '2026-12-01 10:00:00', 'wunschorte' => ['koeln'], 'taetigkeiten' => ['logistiker'], 'auf_warteliste' => true, 'freier_termin' => false],
            4 => ['template' => 'A', 'applied_at' => null, 'last_campaign_at' => null, 'wunschorte' => [], 'taetigkeiten' => [], 'auf_warteliste' => false, 'freier_termin' => false],
        ];
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<int>}> */
    public static function faelle(): array
    {
        return [
            'ohne Filter alle' => [[], [1, 2, 3, 4]],
            'nur Angaben ergaenzen' => [['nachricht' => 'A'], [1, 4]],
            'nur Termine ansehen' => [['nachricht' => 'B'], [2, 3]],
            'von schliesst den Tag ein' => [['von' => '2026-11-01'], [1, 3]],
            'bis schliesst den Tag ein, ohne Datum faellt raus' => [['bis' => '2026-10-17'], [2]],
            'Zeitraum' => [['von' => '2026-10-17', 'bis' => '2026-11-01'], [1, 2]],
            'Taetigkeit trifft auch Mehrfach-Angaben' => [['taetigkeit' => 'thekenkraft'], [1, 2]],
            'keine Angabe zur Taetigkeit' => [['taetigkeit' => CampaignFilter::OHNE_ANGABE], [4]],
            'Wunschort trifft auch Zweitwunsch' => [['wunschort' => 'duesseldorf'], [1, 2]],
            'nur Warteliste' => [['warteliste' => true], [2, 3]],
            'noch nie angeschrieben' => [['kontakt' => 'nie'], [1, 4]],
            'nicht in den letzten 30 Tagen' => [['kontakt' => '30'], [1, 2, 4]],
            'nicht in den letzten 90 Tagen' => [['kontakt' => '90'], [1, 4]],
            'freier Termin betrifft nur Termine ansehen' => [['freier_termin' => true], [1, 2, 4]],
            'Claras Beispiel, alles kombiniert' => [['wunschort' => 'duesseldorf', 'von' => '2026-10-17', 'taetigkeit' => 'thekenkraft', 'warteliste' => true], [2]],
            'unbekannte Werte filtern nicht' => [['nachricht' => 'X', 'kontakt' => 'abc', 'von' => 'quatsch', 'wunschort' => ['x']], [1, 2, 3, 4]],
        ];
    }

    #[DataProvider('faelle')]
    public function testFilter(array $eingabe, array $erwartet): void
    {
        $filter = CampaignFilter::normalize($eingabe);

        $this->assertSame($erwartet, array_keys(CampaignFilter::apply($this->rows(), $filter, new \DateTimeImmutable(self::NOW))));
    }

    public function testAktivErkenntJedenGesetztenFilter(): void
    {
        $this->assertFalse(CampaignFilter::isActive(CampaignFilter::DEFAULTS));
        foreach (['nachricht' => 'A', 'von' => '2026-01-01', 'bis' => '2026-01-01', 'taetigkeit' => 'kellner', 'wunschort' => 'koeln', 'warteliste' => true, 'kontakt' => 'nie', 'freier_termin' => true] as $key => $wert) {
            $this->assertTrue(CampaignFilter::isActive([$key => $wert] + CampaignFilter::DEFAULTS), $key);
        }
    }

    public function testOhneFreienTerminZaehltNurGewaehlteMitTerminNachricht(): void
    {
        $this->assertSame(1, CampaignFilter::ohneFreienTermin($this->rows(), [1, 2, 3]));
        $this->assertSame(0, CampaignFilter::ohneFreienTermin($this->rows(), [1, 2, 4, 99]));
    }
}

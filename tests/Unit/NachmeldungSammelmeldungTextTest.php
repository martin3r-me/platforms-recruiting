<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Zeit\NachmeldungSammelmeldung;

/**
 * Sammelmeldung „nachgemeldete Zeiten“ an die Filiale (Markus 16.12.2026: „müssen wir irgendwie bündeln“).
 * Der Text nennt Veranstaltungen und Anzahl — keine Namen von Mitarbeitern.
 */
class NachmeldungSammelmeldungTextTest extends TestCase
{
    private function va(string $projekt, int $anzahl, int $id = 1): array
    {
        return ['projekt' => $projekt, 'name' => 'Gala Nacht', 'datum' => '15.12.2026', 'anzahl' => $anzahl, 'url' => 'https://hcm.test/va/' . $id];
    }

    public function test_betreff_einzahl_und_mehrzahl(): void
    {
        $this->assertSame('1 nachgemeldete Zeit wartet auf Freigabe', NachmeldungSammelmeldung::text([$this->va('RG20660', 1)], [])['betreff']);
        $this->assertSame('3 nachgemeldete Zeiten warten auf Freigabe', NachmeldungSammelmeldung::text([$this->va('RG20660', 2)], [$this->va('RG20700', 1, 2)])['betreff']);
    }

    public function test_text_nennt_veranstaltung_anzahl_und_link(): void
    {
        $t = NachmeldungSammelmeldung::text([$this->va('RG20660', 2), $this->va('RG20700', 1, 2)], [])['text'];

        $this->assertStringStartsWith("Hallo,\n", $t);
        $this->assertStringContainsString("RG20660 Gala Nacht, 15.12.2026: 2 Zeiten – https://hcm.test/va/1\n", $t);
        $this->assertStringContainsString("RG20700 Gala Nacht, 15.12.2026: 1 Zeit – https://hcm.test/va/2\n", $t);
        $this->assertStringContainsString('Die Veranstaltung lässt sich erst abschließen, wenn diese Zeiten freigegeben sind.', $t);
        $this->assertStringNotContainsString('Noch offen:', $t);
    }

    public function test_noch_offen_nur_wenn_es_welche_gibt(): void
    {
        $t = NachmeldungSammelmeldung::text([], [$this->va('RG20700', 1, 2)])['text'];

        $this->assertStringContainsString("Noch offen:\nRG20700 Gala Nacht, 15.12.2026: 1 Zeit – https://hcm.test/va/2\n", $t);
        $this->assertStringNotContainsString('Neu gemeldet', $t);

        $beide = NachmeldungSammelmeldung::text([$this->va('RG20660', 2)], [$this->va('RG20700', 1, 2)])['text'];
        $this->assertLessThan(strpos($beide, 'Noch offen:'), strpos($beide, 'RG20660'));
        $this->assertGreaterThan(strpos($beide, 'Noch offen:'), strpos($beide, 'RG20700'));
    }

    /** Veranstaltung ohne Projektnummer oder ohne Link: die Zeile bleibt lesbar. */
    public function test_fehlende_angaben_hinterlassen_keine_luecken(): void
    {
        $t = NachmeldungSammelmeldung::text([['projekt' => '', 'name' => 'Gala Nacht', 'datum' => '', 'anzahl' => 1, 'url' => '']], [])['text'];

        $this->assertStringContainsString("Gala Nacht: 1 Zeit\n", $t);
    }
}

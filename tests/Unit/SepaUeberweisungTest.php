<?php

namespace Platform\Recruiting\Tests\Unit;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Vorschuss\SepaUeberweisung;

/** pain.001.001.03: Summen, Zeichensatz, Kennungen; gültiges XML. */
class SepaUeberweisungTest extends TestCase
{
    public function test_datei(): void
    {
        $t = CarbonImmutable::parse('2026-11-30 17:00:00');
        $xml = SepaUeberweisung::xml('RGVSRG20261130170000', $t, $t,
            ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => ''],
            [
                ['id' => 'V1', 'name' => 'Jörg Müller-Weiß & Söhne', 'iban' => 'de89370400440532013000', 'cent' => 12000, 'zweck' => 'Vorschuss 11/2026 RG901'],
                ['id' => 'V2', 'name' => 'Anna B', 'iban' => 'AT611904300234573201', 'cent' => 5, 'zweck' => 'Vorschuss 11/2026 RG902'],
            ]);

        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($xml), 'wohlgeformt');
        $this->assertStringContainsString('<NbOfTxs>2</NbOfTxs><CtrlSum>120.05</CtrlSum>', $xml);
        $this->assertStringContainsString('<InstdAmt Ccy="EUR">0.05</InstdAmt>', $xml);
        $this->assertStringContainsString('<Nm>Joerg Mueller-Weiss + Soehne</Nm>', $xml, 'Umlaute umschrieben, & erlaubt nicht');
        $this->assertStringContainsString('<IBAN>DE89370400440532013000</IBAN>', $xml);
        $this->assertStringContainsString('<Othr><Id>NOTPROVIDED</Id></Othr>', $xml, 'ohne BIC');
        $this->assertStringContainsString('<ReqdExctnDt>2026-11-30</ReqdExctnDt>', $xml);
        $this->assertStringContainsString('urn:iso:std:iso:20022:tech:xsd:pain.001.001.03', $xml);
    }

    public function test_namen_ausserhalb_der_umlaute_bleiben_lesbar(): void
    {
        $this->assertSame('Mihaela Stefanescu', SepaUeberweisung::text('Mihaela Ștefănescu', 70));
        $this->assertSame('Jose Celik', SepaUeberweisung::text('José Çelik', 70));
        $this->assertNotSame('', SepaUeberweisung::text('Иван Петров', 70), 'kyrillisch wird umschrieben, nicht leer');
        $this->assertSame('Joerg Mueller', SepaUeberweisung::text('Jörg Müller', 70), 'deutsche Umlaute weiter als ae/oe/ue');
    }

    public function test_ausfuehrungstag_ist_der_naechste_bankarbeitstag(): void
    {
        $l = \Platform\Recruiting\Services\Vorschuss\VorschussLaeufe::class;
        $this->assertSame('2026-12-01', $l::ausfuehrungstag(CarbonImmutable::parse('2026-11-30 17:00'))->format('Y-m-d'), 'Mo → Di');
        $this->assertSame('2026-12-07', $l::ausfuehrungstag(CarbonImmutable::parse('2026-12-04 17:00'))->format('Y-m-d'), 'Fr → Mo');
        $this->assertSame('2026-12-07', $l::ausfuehrungstag(CarbonImmutable::parse('2026-12-05 17:00'))->format('Y-m-d'), 'Sa → Mo');
    }

    public function test_hilfen(): void
    {
        $this->assertSame('12.30', SepaUeberweisung::betrag(1230));
        $this->assertSame(70, mb_strlen(SepaUeberweisung::text(str_repeat('a', 90), 70)));
        $this->assertSame('ABC-1', SepaUeberweisung::kennung('A B C - 1 ä'));
        $this->expectException(\InvalidArgumentException::class);
        SepaUeberweisung::xml('X', CarbonImmutable::now(), CarbonImmutable::now(), ['inhaber' => 'A', 'iban' => 'DE89370400440532013000', 'bic' => ''], []);
    }
}

<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Vorschuss\Iban;

class IbanTest extends TestCase
{
    public function test_pruefziffer(): void
    {
        $this->assertTrue(Iban::gueltig('DE89 3704 0044 0532 0130 00'), 'Beispiel-IBAN der Bundesbank');
        $this->assertTrue(Iban::gueltig('de89370400440532013000'));
        $this->assertFalse(Iban::gueltig('DE89370400440532013001'), 'falsche Prüfziffer');
        $this->assertFalse(Iban::gueltig('DE8937040044053201300'), 'zu kurz für DE');
        $this->assertFalse(Iban::gueltig(''));
        $this->assertTrue(Iban::gueltig('AT611904300234573201'), 'Österreich');
    }
}

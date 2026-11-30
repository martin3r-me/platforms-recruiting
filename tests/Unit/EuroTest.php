<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Vorschuss\Euro;

class EuroTest extends TestCase
{
    public function test_eingaben(): void
    {
        $this->assertSame(8000, Euro::cent('80'));
        $this->assertSame(8050, Euro::cent('80,5'));
        $this->assertSame(8050, Euro::cent('80.50'));
        $this->assertSame(29, Euro::cent('0,29'));
        $this->assertSame(100000, Euro::cent('1.000'), 'Tausenderpunkt, nicht 1,00 €');
        $this->assertSame(123450, Euro::cent('1.234,50'));
        $this->assertSame(5000, Euro::cent('50 €'));
        $this->assertNull(Euro::cent('viel'));
        $this->assertNull(Euro::cent('1,2,3'));
        $this->assertNull(Euro::cent(''));
    }
}

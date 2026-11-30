<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Zeit\Waesche\WaescheKatalog;

/** Preise aus den Einstellungen, sonst Markus' Werte; Jacke/Weste nie mit Reinigung im Lohn. */
class WaescheKatalogTest extends TestCase
{
    public function test_ohne_einstellung_gelten_markus_werte(): void
    {
        $a = WaescheKatalog::mitPreisen([]);
        $this->assertSame([2500, 400], [$a['hemd']->preisCent, $a['hemd']->reinigungLohnCent]);
        $this->assertSame([3000, 0, true], [$a['weste']->preisCent, $a['weste']->reinigungLohnCent, $a['weste']->leiheKunde]);
    }

    public function test_einstellung_ueberschreibt_ungueltiges_wird_ignoriert(): void
    {
        $a = WaescheKatalog::mitPreisen([
            'hemd'  => ['preis_cent' => 2700, 'reinigung_cent' => '450'],
            'weste' => ['preis_cent' => 3500, 'reinigung_cent' => 999],
            'schuerze' => ['preis_cent' => -5, 'reinigung_cent' => 'abc'],
            'socke' => ['preis_cent' => 100],
        ]);
        $this->assertSame([2700, 450], [$a['hemd']->preisCent, $a['hemd']->reinigungLohnCent]);
        $this->assertSame([3500, 0], [$a['weste']->preisCent, $a['weste']->reinigungLohnCent], 'Weste: keine Reinigung im Lohn');
        $this->assertSame([1500, 400], [$a['schuerze']->preisCent, $a['schuerze']->reinigungLohnCent], 'ungültige Werte: Standard');
        $this->assertArrayNotHasKey('socke', $a);
    }
}

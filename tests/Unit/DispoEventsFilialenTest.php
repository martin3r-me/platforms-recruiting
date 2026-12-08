<?php

namespace Platform\Recruiting\Tests\Unit;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\Dispo\Events\Index;

/**
 * Mehrere Filialen zugleich in der VA-Übersicht (Sheran 07.12.2026: „DUS/ES und RUG in einer gemeinsamen
 * Übersicht“) — reine Eigenschafts-Logik, ohne Sitzung (die Merk-Funktion schluckt das Fehlen still).
 */
class DispoEventsFilialenTest extends TestCase
{
    protected function setUp(): void
    {
        Carbon::setTestNow('2026-12-08 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function test_an_und_abwaehlen_mehrerer_filialen(): void
    {
        $c = new Index();
        $c->filialeUmschalten(3);
        $c->filialeUmschalten(1);
        $this->assertSame([1, 3], $c->filialen, 'beide gewählt, aufsteigend');

        $c->filialeUmschalten(3);
        $this->assertSame([1], $c->filialen, 'nochmal klicken wählt ab');

        $c->alleFilialen();
        $this->assertSame([], $c->filialen, '„Alle“ leert die Auswahl');
    }

    public function test_alte_einzel_auswahl_aus_der_url_wird_uebernommen(): void
    {
        $c = new Index();
        $c->filialeFilter = '4';
        $c->mount();
        $this->assertSame([4], $c->filialen);
        $this->assertSame('', $c->filialeFilter);
    }

    public function test_eingaben_aus_url_oder_sitzung_werden_bereinigt(): void
    {
        $this->assertSame([1, 2, 7], Index::filialNummern(['7', 2, '2', 'x', '', 0, -3, '1', null, ['9']]));
    }

    /** Sieht aus wie das alte Auswahlfeld, klappt aber eine Hakenliste auf (wie der Spaltenfilter der VA-Seite). */
    public function test_ansicht_bietet_hakenliste_statt_auswahlfeld(): void
    {
        $blade = file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/index.blade.php');
        $this->assertMatchesRegularExpression('/<input type="checkbox" wire:click="filialeUmschalten\(/', $blade);
        $this->assertStringContainsString('wire:click="alleFilialen"', $blade);
        $this->assertStringNotContainsString('wire:model.live="filialeFilter"', $blade);
    }
}

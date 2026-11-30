<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\Einstellungen\Index;

/** Seite „Einstellungen“ (Sebastian 30.11.2026): Reiter-Liste, Weiterleitung der alten Adresse, beide Einstiege mit demselben Inhalt. */
class EinstellungenSeiteTest extends TestCase
{
    private static function quelle(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    public function test_reiter_nur_aus_der_liste(): void
    {
        $this->assertSame(['bewerbung', 'disposition', 'mitarbeiter', 'zugriffe'], array_keys(Index::REITER));
        $this->assertSame('disposition', Index::reiter('disposition'));
        $this->assertSame('bewerbung', Index::reiter('<script>'));
        $this->assertSame('bewerbung', Index::reiter(['x']));
    }

    public function test_alte_dispo_adresse_leitet_auf_den_reiter(): void
    {
        $routen = self::quelle('routes/web.php');
        $this->assertMatchesRegularExpression("#/dispo-settings', fn \\(\\) => redirect\\(\\)->route\\('recruiting\\.einstellungen\\.index', \\['tab' => 'disposition'\\]\\)\\)\\s*->name\\('recruiting\\.dispo\\.settings'\\)#", $routen);
    }

    public function test_fenster_und_seite_zeigen_denselben_inhalt(): void
    {
        $huelle = self::quelle('resources/views/livewire/applicant/applicant-settings-modal.blade.php');
        $this->assertSame(2, substr_count($huelle, "@include('recruiting::livewire.applicant._applicant-settings-inhalt')"), 'eingebettet und als Fenster');
        $this->assertStringContainsString('wire:click="save"', $huelle);
        $seite = self::quelle('resources/views/livewire/einstellungen/index.blade.php');
        $this->assertStringContainsString(':eingebettet="true"', $seite);
    }
}

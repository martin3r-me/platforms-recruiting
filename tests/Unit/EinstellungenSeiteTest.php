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

    public function test_jeder_abschnitt_hat_genau_einen_ort(): void
    {
        $dispo = self::quelle('resources/views/livewire/dispo/settings.blade.php');
        foreach ([
            'Jobs anbieten: Versandweg' => "'disposition'",
            'Filial-Konfiguration' => "'disposition'",
            'CRM-Zuordnung offen' => "'disposition'",
            '<h2 class="text-base font-semibold">Freigeber</h2>' => "'zugriffe'",
            'Zugriff „Nur Veranstaltungen"' => "'zugriffe'",
            'Zugriff „Schulungsbewertung"' => "'zugriffe'",
            'Erledigte Zeiten wieder öffnen</h2>' => "'zugriffe'",
            '<h2 class="text-base font-semibold">Zeiterfassung</h2>' => "'mitarbeiter'",
        ] as $text => $bereich) {
            $pos = strpos($dispo, $text);
            $this->assertNotFalse($pos, $text);
            $davor = substr($dispo, 0, $pos);
            $letzteBedingung = substr($davor, strrpos($davor, 'in_array($bereich'));
            $this->assertStringContainsString($bereich, strtok($letzteBedingung, "\n"), "{$text} gehört zu {$bereich}");
        }
        $this->assertSame(1, substr_count($dispo, 'E-Mail-Adresse des Freigebers'), 'Freigeber nur einmal');
    }

    public function test_hilfe_zur_disposition_ist_auf_der_seite_erreichbar(): void
    {
        // Die Dispo-Einstellungen sind immer eingebettet (alte Adresse leitet weiter): ihr eigenes „?“ rendert nie.
        $seite = self::quelle('resources/views/livewire/einstellungen/index.blade.php');
        $this->assertStringContainsString("@include('recruiting::anleitungen._hilfe', ['route' => 'recruiting.dispo.settings'])", $seite);
    }
}

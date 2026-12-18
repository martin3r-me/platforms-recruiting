<?php

namespace Platform\Recruiting\Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\PortalJobangebote;

/**
 * Karte „Jobangebote“ unten auf der Startseite des neuen Portals (Sebastian 18.12.2026): auf offene
 * Schichten bewerben sich die Mitarbeiter vorerst noch im bisherigen Portal der Rheingedeck-Webseite
 * („der einzige punkt den wir in der web app bei uns einblenden müssten … leitet dann zu dem alten
 * mitarbeiterportal weiter“, „auf start packen? ganz unten? ist ja nur vorübergehend“). Die Adresse
 * steht in den Einstellungen; leer = keine Karte.
 */
class PortalJobangeboteTest extends TestCase
{
    private const URL = 'https://rheingedeck.de/intern/admin/';

    private function quelle(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    private function karte(?string $jobangeboteUrl, bool $duzen = true): string
    {
        $php = (new BladeCompiler(new Filesystem(), sys_get_temp_dir()))
            ->compileString($this->quelle('resources/views/livewire/public/_portal-jobangebote.blade.php'));
        ob_start();
        (static function () use ($php, $jobangeboteUrl, $duzen) {
            eval('?>' . $php);
        })();

        return (string) ob_get_clean();
    }

    public function test_leer_ist_erlaubt_und_heisst_aus(): void
    {
        $this->assertSame(['wert' => null, 'fehler' => null], PortalJobangebote::pruefe(''));
        $this->assertSame(['wert' => null, 'fehler' => null], PortalJobangebote::pruefe("  \n"));
    }

    public function test_https_adresse_wird_getrimmt_uebernommen(): void
    {
        $this->assertSame(['wert' => self::URL, 'fehler' => null], PortalJobangebote::pruefe('  ' . self::URL . ' '));
    }

    /** @dataProvider unbrauchbar */
    public function test_alles_andere_wird_abgelehnt(string $roh): void
    {
        $e = PortalJobangebote::pruefe($roh);
        $this->assertNull($e['wert']);
        $this->assertIsString($e['fehler']);
        $this->assertStringContainsString('https://', $e['fehler']);
        $this->assertNull(PortalJobangebote::ausEinstellung($roh), 'auch ein schon gespeicherter Unsinn wird nie zum Knopf');
    }

    public static function unbrauchbar(): array
    {
        return [
            'http' => ['http://rheingedeck.de/intern/admin/'],
            'javascript' => ['javascript:alert(1)'],
            'nur schema' => ['https://'],
            'ohne schema' => ['rheingedeck.de/intern/admin/'],
            'leerzeichen' => ['https://rheingedeck.de/intern admin/'],
            'anfuehrungszeichen' => ['https://rheingedeck.de/"><script>'],
            'zu lang' => ['https://rheingedeck.de/' . str_repeat('a', 500)],
            'benutzer im host' => ['https://rheingedeck.de@andere-seite.example/'],
            'benutzer und passwort' => ['https://user:pass@rheingedeck.de/intern/'],
        ];
    }

    public function test_aus_der_einstellung_kommt_nur_eine_brauchbare_adresse(): void
    {
        $this->assertSame(self::URL, PortalJobangebote::ausEinstellung(' ' . self::URL));
        $this->assertNull(PortalJobangebote::ausEinstellung(null));
        $this->assertNull(PortalJobangebote::ausEinstellung(''));
        $this->assertNull(PortalJobangebote::ausEinstellung(['x']));
    }

    public function test_ohne_adresse_gibt_es_keine_karte(): void
    {
        $this->assertSame('', trim($this->karte(null)));
    }

    public function test_karte_fuehrt_in_neuem_fenster_zum_bisherigen_portal(): void
    {
        $html = $this->karte(self::URL);

        $this->assertStringContainsString('Jobangebote', $html);
        $this->assertSame(1, preg_match('#<a href="https://rheingedeck\.de/intern/admin/" target="_blank" rel="noopener noreferrer" class="btn">\s*Zum bisherigen Portal\s*</a>#', $html), $html);
        $this->assertStringContainsString('meldest du dich vorerst noch im bisherigen Mitarbeiterportal', $html);
        $this->assertStringContainsString('deinen bisherigen Zugangsdaten', $html);
    }

    public function test_karte_siezt_wenn_das_team_siezt(): void
    {
        $html = $this->karte(self::URL, false);

        $this->assertStringContainsString('melden Sie sich vorerst noch im bisherigen Mitarbeiterportal', $html);
        $this->assertStringContainsString('Ihren bisherigen Zugangsdaten', $html);
        $this->assertStringNotContainsString(' du ', $html);
    }

    public function test_adresse_wird_im_html_maskiert(): void
    {
        $html = $this->karte('https://x.de/?a=1&b="2"');

        $this->assertStringContainsString('href="https://x.de/?a=1&amp;b=&quot;2&quot;"', $html);
    }

    public function test_karte_steht_ganz_unten_auf_der_startseite(): void
    {
        $s = $this->quelle('resources/views/livewire/public/portal-shell.blade.php');
        $start = strpos($s, "<div class=\"pane\" :class=\"tab === 'start' && 'on'\">");
        $jobs = strpos($s, "<div class=\"pane\" :class=\"tab === 'jobs' && 'on'\">");
        $karte = strpos($s, "@include('recruiting::livewire.public._portal-jobangebote')");
        $app = strpos($s, "@include('recruiting::livewire.public._portal-app-karte')");

        $this->assertNotFalse($karte);
        $this->assertTrue($start < $karte && $karte < $jobs, 'auf der Startseite');
        $this->assertTrue($app < $karte, 'unter allem anderen, auch unter der App-Karte');
        $this->assertSame(1, substr_count($s, '_portal-jobangebote'));
    }

    public function test_portal_gibt_die_adresse_des_teams_an_die_seite(): void
    {
        $s = $this->quelle('src/Livewire/Public/PortalShell.php');

        $this->assertStringContainsString("'jobangeboteUrl'    => \$employee !== null ? self::jobangeboteUrl((int) \$employee->team_id) : null,", $s);
        $this->assertStringContainsString('PortalJobangebote::ausEinstellung(', $s);
        $this->assertStringContainsString('PortalJobangebote::SETTING', $s);
    }
}

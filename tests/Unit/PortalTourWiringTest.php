<?php

namespace Platform\Recruiting\Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\TestCase;

/**
 * Kurze Tour durch das Portal (Sebastian 11.12.2026) — Verdrahtung und Texte.
 * Wie sie am Gerät aussieht, ist mit Bildschirmfotos aus Chrome geprüft
 * (Handy 390 px und Rechner 1280 px); hier wird festgehalten, was dafür
 * stimmen muss.
 */
class PortalTourWiringTest extends TestCase
{
    private function quelle(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    private function tour(bool $duzen, bool $tourAuto = true): string
    {
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $php = $compiler->compileString($this->quelle('resources/views/livewire/public/_portal-tour.blade.php'));
        ob_start();
        (static function () use ($php, $duzen, $tourAuto) {
            eval('?>' . $php);
        })();

        return (string) ob_get_clean();
    }

    /** @return list<array<string,mixed>> */
    private function schritte(string $html): array
    {
        $this->assertSame(1, preg_match("#schritte: JSON\\.parse\\('(.*?)'\\)#s", $html, $m));
        $json = json_decode('"' . $m[1] . '"');
        $this->assertIsString($json);

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_tour_und_link_nur_fuer_freigeschaltete_und_nur_angemeldet(): void
    {
        $b = $this->quelle('resources/views/livewire/public/portal-shell.blade.php');
        $include = "@include('recruiting::livewire.public._portal-tour')";

        $this->assertSame(1, substr_count($b, $include));
        $this->assertSame(1, substr_count($b, "\$dispatch('rg-tour-start')"));
        $this->assertMatchesRegularExpression("#@if \\(\\\$tourFreigegeben\\)\\s*@include\\('recruiting::livewire\\.public\\._portal-tour'\\)\\s*@endif#", $b);
        $this->assertMatchesRegularExpression("#@if \\(\\\$tourFreigegeben\\)\\s*\\{?\\{?[^@]*?<button type=\"button\" class=\"btn\" @click=\"\\\$dispatch\\('rg-tour-start'\\)\">Kurze Tour ansehen</button>\\s*@endif#", $b);

        $sonst = strpos($b, '@else', (int) strpos($b, "@if (\$state !== 'verified')"));
        $this->assertGreaterThan($sonst, strpos($b, $include), 'erst nach dem Anmelde-Zweig');
        $this->assertGreaterThan($sonst, strpos($b, "\$dispatch('rg-tour-start')"));
    }

    public function test_reiter_wechselt_ueber_das_ereignis_und_jedes_ziel_steht_in_beiden_gestellen(): void
    {
        $b = $this->quelle('resources/views/livewire/public/portal-shell.blade.php');

        $this->assertStringContainsString('x-data="{ tab: @js($startReiter) }" @rg-tour-reiter.window="tab = $event.detail"', $b);
        // Seitenleiste (Rechner) UND Reiterleiste (Handy) — die Tour nimmt das sichtbare.
        $this->assertSame(2, substr_count($b, 'data-tour="nav"'));
        foreach (['start', 'jobs', 'docs', 'me'] as $reiter) {
            $this->assertSame(2, substr_count($b, "data-tour=\"nav-{$reiter}\" @click=\"tab = '{$reiter}'\""), $reiter);
        }
        $this->assertStringContainsString('data-tour="app"', $this->quelle('resources/views/livewire/public/_portal-app-karte.blade.php'));
    }

    public function test_jedes_ziel_der_tour_gibt_es_und_reiter_sind_gueltig(): void
    {
        $markup = $this->quelle('resources/views/livewire/public/portal-shell.blade.php')
            . $this->quelle('resources/views/livewire/public/_portal-app-karte.blade.php');

        $schritte = $this->schritte($this->tour(true));
        $this->assertCount(8, $schritte);
        $this->assertNull($schritte[0]['ziel'], 'Begrüßung ohne Ziel');
        $this->assertNull($schritte[7]['ziel'], 'Abschluss ohne Ziel');

        foreach ($schritte as $s) {
            if ($s['ziel'] !== null) {
                $this->assertStringContainsString('data-tour="' . $s['ziel'] . '"', $markup, $s['ziel']);
            }
            if ($s['reiter'] !== null) {
                $this->assertContains($s['reiter'], \Platform\Recruiting\Livewire\Public\PortalShell::REITER);
            }
        }
        // Nur die App-Karte darf fehlen (läuft schon als App) — alle anderen Ziele gibt es immer.
        $optional = array_values(array_filter($schritte, static fn ($s) => !empty($s['optional'])));
        $this->assertSame(['app'], array_column($optional, 'ziel'));
    }

    public function test_duzen_und_siezen(): void
    {
        $du = implode(' ', array_column($this->schritte($this->tour(true)), 'text'));
        $sie = implode(' ', array_column($this->schritte($this->tour(false)), 'text'));

        $this->assertStringContainsString('Wir zeigen dir kurz', $du);
        $this->assertStringContainsString('Wir zeigen Ihnen kurz', $sie);
        $this->assertDoesNotMatchRegularExpression('/\b(Sie|Ihnen|Ihre[nmrs]?)\b/', $du);
        $this->assertDoesNotMatchRegularExpression('/\b(du|dir|dich|deine[nmrs]?)\b/', $sie);
    }

    public function test_auto_start_kommt_vom_server_und_gesehen_nur_einmal(): void
    {
        $this->assertStringContainsString('auto: true', $this->tour(true, true));
        $this->assertStringContainsString('auto: false', $this->tour(true, false));

        $t = $this->quelle('resources/views/livewire/public/_portal-tour.blade.php');
        $this->assertSame(1, substr_count($t, '$wire.tourGesehen()'));
        $this->assertStringContainsString('x-init="autoStart(tab)"', $t);
        $this->assertStringContainsString('@rg-tour-start.window="starte(tab)"', $t);
        // x-show statt x-if: von Alpine eingefügte Knoten könnte ein Livewire-Morph wegräumen.
        $this->assertStringNotContainsString('x-if', $t);

        $shell = $this->quelle('src/Livewire/Public/PortalShell.php');
        // Ohne Neuaufbau nur, wenn die Sitzung noch gilt — sonst zeigt die Seite sofort die Anmeldung.
        $this->assertMatchesRegularExpression('/public function tourGesehen\(\): void\s*\{\s*\$employee = \$this->berechtigterMitarbeiter\(\);\s*if \(\$employee === null \|\| !\$this->tourFreigegeben\) \{\s*return;\s*\}\s*\$this->skipRender\(\);/', $shell);
        $t = $this->quelle('resources/views/livewire/public/_portal-tour.blade.php');
        $this->assertStringContainsString('if (!this.offen || this.i !== nr) { return; }', $t, 'überholte Messung nach Doppeltipp');
        $this->assertStringContainsString('#[Locked] public bool $tourFreigegeben', $shell);
        $this->assertStringContainsString('#[Locked] public bool $tourAuto', $shell);
    }
}

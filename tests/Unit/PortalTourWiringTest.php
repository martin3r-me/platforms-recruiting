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

    /** @param list<array<string,mixed>>|null $vorschuss wie PortalShell::vorschuss() — null = Funktion aus */
    /** @param array<string,mixed> $mehr weitere View-Variablen (stempelnAktiv, stempelZeilen) */
    private function tour(bool $duzen, bool $tourAuto = true, ?array $vorschuss = null, array $mehr = []): string
    {
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $php = $compiler->compileString($this->quelle('resources/views/livewire/public/_portal-tour.blade.php'));
        ob_start();
        (static function () use ($php, $duzen, $tourAuto, $vorschuss, $mehr) {
            extract($mehr);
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
        $this->assertStringContainsString('data-tour="vorschuss"', $this->quelle('resources/views/livewire/public/_vorschuss.blade.php'));
    }

    /** @return array<string,mixed> */
    private static function vorschussZeile(?string $verfuegbar, ?string $hinweis = null): array
    {
        return ['id' => 1, 'firma' => 'MA', 'monat' => 'Dezember', 'verfuegbar' => $verfuegbar, 'hinweis' => $hinweis, 'eintraege' => []];
    }

    public function test_vorschuss_schritt_nur_wenn_der_kasten_erscheint(): void
    {
        foreach ([null, []] as $aus) {
            $ziele = array_column($this->schritte($this->tour(true, true, $aus)), 'ziel');
            $this->assertNotContains('vorschuss', $ziele);
            $this->assertStringNotContainsString('etwas Neues', $this->schritte($this->tour(true, true, $aus))[0]['text']);
        }

        $schritte = $this->schritte($this->tour(true, true, [self::vorschussZeile('120,00')]));
        $this->assertCount(9, $schritte);
        // Höhepunkt am Schluss: direkt vor „Das war’s!“, auf der Startseite, mit Plakette.
        $v = $schritte[7];
        $this->assertSame('vorschuss', $v['ziel']);
        $this->assertSame('start', $v['reiter']);
        $this->assertTrue($v['neu']);
        $this->assertTrue($v['optional']);
        $this->assertStringContainsString('Gerade sind bis zu 120,00 € für Dezember drin.', $v['text']);
        $this->assertStringContainsString('Und am Ende gibt’s noch etwas Neues.', $schritte[0]['text']);
        $this->assertNull($schritte[8]['ziel']);
    }

    public function test_vorschuss_betrag_nur_wenn_eindeutig_und_frei(): void
    {
        $text = fn (array $vs) => $this->schritte($this->tour(false, true, $vs))[7]['text'];

        $this->assertStringContainsString('Gerade sind bis zu 80,50 € für Dezember drin.', $text([self::vorschussZeile('80,50')]));
        // Akte unvollständig / nichts verfügbar / zwei Firmen: erklären, aber keinen Betrag nennen.
        $this->assertStringNotContainsString('Gerade sind', $text([self::vorschussZeile(null, 'Ein Vorschuss geht erst, wenn …')]));
        $this->assertStringNotContainsString('Gerade sind', $text([self::vorschussZeile('0,40', 'Im Moment ist kein Vorschuss verfügbar.')]));
        $this->assertStringNotContainsString('Gerade sind', $text([self::vorschussZeile('50,00'), self::vorschussZeile('70,00')]));
        $this->assertStringContainsString('fordern Sie hier einen Vorschuss', $text([self::vorschussZeile(null, 'x')]));
    }

    /** @return array<string,mixed>|null */
    private function stempelSchritt(bool $duzen, array $mehr, ?array $vorschuss = null): ?array
    {
        foreach ($this->schritte($this->tour($duzen, true, $vorschuss, $mehr)) as $s) {
            if ($s['titel'] === 'Ein- und Auschecken') {
                return $s;
            }
        }

        return null;
    }

    public function test_stempel_schritt_nur_bei_eingeschaltetem_stempeln(): void
    {
        $this->assertNull($this->stempelSchritt(true, []));
        $this->assertNull($this->stempelSchritt(true, ['stempelnAktiv' => false, 'stempelZeilen' => [['x' => 1]]]));
        $this->assertNotNull($this->stempelSchritt(true, ['stempelnAktiv' => true, 'stempelZeilen' => []]));
    }

    public function test_stempel_schritt_zeigt_auf_die_kachel_oder_auf_start(): void
    {
        $ohne = $this->stempelSchritt(true, ['stempelnAktiv' => true, 'stempelZeilen' => []]);
        $this->assertSame('nav-start', $ohne['ziel']);
        $this->assertNull($ohne['ersatz']);
        $this->assertSame('start', $ohne['reiter']);
        $this->assertStringContainsString('Am Tag deines Einsatzes erscheint auf der Startseite der Knopf „Einchecken“.', $ohne['text']);

        $mit = $this->stempelSchritt(true, ['stempelnAktiv' => true, 'stempelZeilen' => [['assignment_id' => 1]]]);
        $this->assertSame('stempel', $mit['ziel']);
        $this->assertSame('nav-start', $mit['ersatz'], 'Kachel verschwindet während der Tour ⇒ Start');
        $this->assertStringStartsWith('Hier checkst du zu deinem Einsatz ein', $mit['text']);

        // Reihenfolge: nach Profil, vor App-Tipp und Vorschuss (alles auf der Startseite beieinander).
        $ziele = array_column($this->schritte($this->tour(true, true, [self::vorschussZeile('5,00')], ['stempelnAktiv' => true, 'stempelZeilen' => []])), 'ziel');
        $this->assertSame([null, 'nav', 'nav-start', 'nav-jobs', 'nav-docs', 'nav-me', 'nav-start', 'app', 'vorschuss', null], $ziele);

        $t = $this->quelle('resources/views/livewire/public/_portal-tour.blade.php');
        $this->assertSame(2, substr_count($t, '|| this.ziel(s.ersatz)') + substr_count($t, '|| this.ziel(this.schritt.ersatz)'), 'Ersatzziel beim Suchen UND beim Messen');
        $this->assertStringContainsString('data-tour="stempel"', $this->quelle('resources/views/livewire/public/_stempel-kachel.blade.php'));
    }

    public function test_stempel_schritt_verweist_auf_den_vorschuss_nur_wenn_es_ihn_gibt(): void
    {
        $an = ['stempelnAktiv' => true, 'stempelZeilen' => []];
        $this->assertStringContainsString('nach denen richtet sich auch dein Vorschuss', $this->stempelSchritt(true, $an, [self::vorschussZeile(null, 'x')])['text']);
        $this->assertStringNotContainsString('Vorschuss', $this->stempelSchritt(true, $an)['text']);
        $this->assertStringEndsWith('So stimmen Ihre Stunden.', $this->stempelSchritt(false, $an)['text']);
        $this->assertStringContainsString('Tippen Sie ihn an', $this->stempelSchritt(false, $an)['text']);
        $this->assertStringStartsWith('Hier checken Sie zu Ihrem Einsatz ein', $this->stempelSchritt(false, ['stempelnAktiv' => true, 'stempelZeilen' => [['a' => 1]]])['text']);
    }

    public function test_stempeln_aktiv_kommt_nur_fuer_tour_personen_vom_schalter(): void
    {
        $shell = $this->quelle('src/Livewire/Public/PortalShell.php');
        $this->assertStringContainsString("'stempelnAktiv'     => \$employee !== null && \$this->tourFreigegeben && self::stempelnAktiv(),", $shell);
        $this->assertMatchesRegularExpression('/private static function stempelnAktiv\(\): bool\s*\{\s*try \{\s*return app\(\\\\Platform\\\\Recruiting\\\\Services\\\\Zeit\\\\ZeitSchalter::class\)->aktiv\(\);\s*\} catch \(\\\\Throwable\) \{\s*return false;/', $shell);
    }

    public function test_neuheit_hat_plakette_und_ruhigen_glanz(): void
    {
        $t = $this->quelle('resources/views/livewire/public/_portal-tour.blade.php');
        $this->assertStringContainsString('<span class="rg-tour-plakette" x-show="schritt.neu"', $t);
        $this->assertStringContainsString("glanz: !!schritt.neu", $t);
        $css = $this->quelle('resources/views/layouts/portal.blade.php');
        $this->assertMatchesRegularExpression('/prefers-reduced-motion: reduce\)\s*\{[^}]*\}[^}]*\.rg-tour-loch\.glanz \{ animation: none \}/', $css);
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
        $mitVorschuss = $this->schritte($this->tour(true, true, [self::vorschussZeile('10,00')]));
        $optional = array_values(array_filter($mitVorschuss, static fn ($s) => !empty($s['optional'])));
        $this->assertSame(['app', 'vorschuss'], array_column($optional, 'ziel'));
        $markup .= $this->quelle('resources/views/livewire/public/_vorschuss.blade.php');
        foreach ($mitVorschuss as $s) {
            if ($s['ziel'] !== null) {
                $this->assertStringContainsString('data-tour="' . $s['ziel'] . '"', $markup, $s['ziel']);
            }
        }
    }

    public function test_duzen_und_siezen(): void
    {
        $vs = [self::vorschussZeile('20,00')];
        $st = ['stempelnAktiv' => true, 'stempelZeilen' => []];
        $du = implode(' ', array_column($this->schritte($this->tour(true, true, $vs, $st)), 'text'));
        $sie = implode(' ', array_column($this->schritte($this->tour(false, true, $vs, $st)), 'text'));
        $du .= ' ' . implode(' ', array_column($this->schritte($this->tour(true, true, $vs, ['stempelnAktiv' => true, 'stempelZeilen' => [[1]]])), 'text'));
        $sie .= ' ' . implode(' ', array_column($this->schritte($this->tour(false, true, $vs, ['stempelnAktiv' => true, 'stempelZeilen' => [[1]]])), 'text'));

        $this->assertStringContainsString('Wir zeigen dir kurz', $du);
        $this->assertStringContainsString('Wir zeigen Ihnen kurz', $sie);
        $this->assertDoesNotMatchRegularExpression('/\b(Sie|Ihnen|Ihre[nmrs]?)\b/', $du);
        $this->assertDoesNotMatchRegularExpression('/\b(du|dir|dich|deine[nmrs]?)\b/', $sie);
    }

    /** Prüf-Lauf 17.12.: am Einsatztag startet die Tour nicht von selbst über der Stempel-Kachel — beim nächsten Öffnen. */
    public function test_am_einsatztag_startet_die_tour_nicht_von_selbst(): void
    {
        $this->assertStringContainsString('einsatz: false', $this->tour(true, true));
        $mit = $this->tour(true, true, null, ['stempelZeilen' => [['id' => 1]]]);
        $this->assertStringContainsString('einsatz: true', $mit);
        $this->assertStringContainsString('if (!this.auto || this.einsatz) { return; }', $mit);
        // Auch der Zeitgeber prüft noch einmal, ob sie inzwischen gelaufen ist.
        $this->assertSame(1, preg_match('~setTimeout\(\(\) => \{\s*if \(!this\.auto\) \{ return; \}~', $mit));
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

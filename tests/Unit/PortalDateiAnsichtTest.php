<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Http\Controllers\PortalAppController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Datei-Ansicht im Portal (Sebastian 10.12.2026): In der iPhone-App vom Startbildschirm öffnete „PDF öffnen“
 * die Datei ohne Rückweg, und das Kästchen „gelesen und verstanden“ sah aus wie ein leeres Textfeld.
 *
 * Die Entscheidung „diesen Tipp abfangen?“ wird WIRKLICH ausgeführt (node). Dass die Seiten gezeichnet
 * werden, ist am 10.12. in Chrome mit einer dreiseitigen PDF geprüft — das kann die Suite nicht.
 */
final class PortalDateiAnsichtTest extends TestCase
{
    private const HERKUNFT = 'https://mitarbeiter.rheingedeck.de';

    private static function wurzel(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @param list<array{0:array<string,mixed>,1:bool}> $faelle @return list<?string> */
    private function abfangen(array $faelle): array
    {
        $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node fehlt');
        }
        $skript = 'const a = require(process.argv[2]); const f = JSON.parse(process.argv[3]);'
            . 'console.log(JSON.stringify(f.map(x => a.abfangen(x[0], x[1], process.argv[4]))));';
        $datei = sys_get_temp_dir() . '/rg-datei-test-' . bin2hex(random_bytes(6)) . '.js';
        file_put_contents($datei, $skript);
        try {
            $roh = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($datei) . ' '
                . escapeshellarg(self::wurzel() . '/resources/pwa/datei-ansicht.js') . ' '
                . escapeshellarg((string) json_encode($faelle)) . ' ' . escapeshellarg(self::HERKUNFT) . ' 2>&1');
        } finally {
            @unlink($datei);
        }
        $erg = json_decode($roh, true);
        $this->assertIsArray($erg, 'node-Ausgabe: ' . $roh);

        return $erg;
    }

    public function test_nur_in_der_app_und_nur_eigene_dateien_im_neuen_fenster_werden_abgefangen(): void
    {
        $pdf = '/recruiting/mitarbeiter/dokument/0190aaaa-bbbb-7ccc-8ddd-eeeeeeeeeeee';
        $erg = $this->abfangen([
            [['href' => $pdf, 'target' => '_blank'], true],                              // der Fall von Sebastian
            [['href' => self::HERKUNFT . $pdf, 'target' => '_blank'], true],             // volle Adresse
            [['href' => $pdf, 'target' => '_blank'], false],                             // im Browser: wie bisher
            [['href' => $pdf, 'target' => null], true],                                  // gewöhnlicher Link: wie bisher
            [['href' => 'https://wa.me/4917000000', 'target' => '_blank'], true],        // WhatsApp: fremd
            [['href' => '//boese.example/recruiting/x.pdf', 'target' => '_blank'], true],
            [['href' => '/login', 'target' => '_blank'], true],                          // Plattform, nicht Portal
            [['href' => 'javascript:alert(1)', 'target' => '_blank'], true],
            [['href' => null, 'target' => '_blank'], true],
        ]);

        $this->assertSame([
            self::HERKUNFT . $pdf,
            self::HERKUNFT . $pdf,
            null, null, null, null, null, null, null,
        ], $erg);
    }

    public function test_skripte_kommen_ueber_die_modul_route_und_nur_die_drei(): void
    {
        foreach (PortalAppController::SKRIPTE as $name) {
            $antwort = (new PortalAppController())->skript($name);
            $this->assertStringStartsWith('application/javascript', (string) $antwort->headers->get('Content-Type'), $name);
            $this->assertSame('nosniff', $antwort->headers->get('X-Content-Type-Options'));
            $this->assertGreaterThan(1000, strlen((string) $antwort->getContent()), $name);
        }
        $this->assertSame(['datei-ansicht.js', 'pdf.min.mjs', 'pdf.worker.min.mjs'], PortalAppController::SKRIPTE);
        foreach (['sw.js', '../../composer.json', 'icon-192.png', 'PDFJS-LICENSE.txt', 'pdf.min.js', ''] as $fremd) {
            try {
                (new PortalAppController())->skript($fremd);
                $this->fail('ausgeliefert: ' . $fremd);
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
        // Die Route lässt dieselben drei Namen durch — und sw.js behält seine eigene Route davor.
        $routen = (string) file_get_contents(self::wurzel() . '/routes/public.php');
        $this->assertStringContainsString("->where('name', 'datei-ansicht\\\\.js|pdf\\\\.min\\\\.mjs|pdf\\\\.worker\\\\.min\\\\.mjs')", $routen);
        $this->assertLessThan(strpos($routen, "'/portal-app/{name}'"), strpos($routen, "'/portal-app/sw.js'"));
        // Bibliothek unverändert und mit Lizenz.
        $this->assertStringContainsString('Apache License', (string) file_get_contents(self::wurzel() . '/resources/pwa/PDFJS-LICENSE.txt'));
        // Genau die geprüfte Fassung 4.10.38 (legacy) — Prüfsummen der Dateien aus dem npm-Paket pdfjs-dist.
        // Ältere Fassungen (< 4.2.67) führen Code aus präparierten PDFs aus (CVE-2024-4367).
        $this->assertSame('44ec6f011027ee77791386b66c14876a5fc29e20bf0433c07c6726fff7212b72', hash_file('sha256', self::wurzel() . '/resources/pwa/pdf.min.mjs'));
        $this->assertSame('bd88805178a26c729db8c0107a5b630cb900ec070f4d8c7529a3e45530afd41d', hash_file('sha256', self::wurzel() . '/resources/pwa/pdf.worker.min.mjs'));
        $this->assertFileDoesNotExist(self::wurzel() . '/resources/pwa/pdf.min.js');
    }

    public function test_ansicht_hat_immer_einen_rueckweg_und_faellt_auf_das_alte_verhalten_zurueck(): void
    {
        $js = (string) file_get_contents(self::wurzel() . '/resources/pwa/datei-ansicht.js');

        $this->assertStringContainsString("zurueck.textContent = '‹ Zurück'", $js);
        $this->assertStringContainsString("zurueck.addEventListener('click', schliessen)", $js);
        $this->assertStringContainsString('window.navigator.standalone === true', $js, 'nur in der iPhone-App');
        $this->assertStringContainsString("'Trotzdem öffnen'", $js, 'Fehler: nie eine Sackgasse');
        $this->assertStringContainsString("credentials: 'same-origin'", $js, 'Datei mit der Portal-Sitzung holen');
        $this->assertStringContainsString('isEvalSupported: false', $js, 'eine PDF darf nie Code im Portal ausführen');
        $this->assertSame(1, substr_count($js, 'getDocument('), 'nur EIN Weg, eine PDF zu öffnen — der abgesicherte');
        $this->assertStringContainsString("meldung('Deine Anmeldung ist abgelaufen. Bitte geh zurück und melde dich neu an.', null)", $js);
        $this->assertStringNotContainsString('http://', str_replace('http://www.apache.org', '', $js));
        $this->assertStringNotContainsString('cdn', strtolower($js), 'nichts von fremden Servern');
    }

    public function test_portal_bindet_die_ansicht_ein_und_das_kaestchen_ist_ein_echtes_kaestchen(): void
    {
        $layout = (string) file_get_contents(self::wurzel() . '/resources/views/layouts/portal.blade.php');
        $shell = (string) file_get_contents(self::wurzel() . '/resources/views/livewire/public/portal-shell.blade.php');

        $this->assertSame(1, substr_count($layout, '<script src="/recruiting/portal-app/datei-ansicht.js" defer></script>'));
        $this->assertStringContainsString('data-datei-titel="{{ $dokumentBlatt[\'title\'] }}">PDF öffnen</a>', $shell);

        // Das Kästchen steht NICHT mehr in .feld (dort wird jedes Eingabefeld zum breiten Kasten ohne Haken).
        $this->assertMatchesRegularExpression('/<label class="haken-zeile">\s*<input type="checkbox" wire:model="dokumentGelesen">/', $shell);
        $this->assertDoesNotMatchRegularExpression('/<label class="feld">\s*<input type="checkbox"/', $shell);
        $this->assertMatchesRegularExpression('/\.portal-body \.haken-zeile input \{\s*width: 24px; height: 24px;/', $layout);
        // Die Regel, die das Kästchen kaputt gemacht hat, gilt weiter nur für .feld.
        $this->assertStringContainsString('.portal-body .feld input, .portal-body .feld select {', $layout);
    }
}

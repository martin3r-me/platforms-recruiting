<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Der Service Worker des Portals WIRKLICH ausgeführt (node): Benachrichtigung anzeigen, dann antippen.
 *
 * Anlass (Sebastian 10.12.2026): Der Tipp auf die Benachrichtigung führte zur Microsoft-Anmeldung der
 * Plattform statt ins Portal. Das Ziel wurde beim Anzeigen zur vollen Adresse gemacht und beim Antippen
 * noch einmal geprüft — die Prüfung kannte aber nur Pfade und warf die volle Adresse weg.
 */
final class PortalAppServiceWorkerTest extends TestCase
{
    /** @return array{gezeigt: array<string,mixed>, geoeffnet: list<string>} */
    private function antippen(array $push): array
    {
        $node = trim((string) @shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node fehlt');
        }
        $sw = dirname(__DIR__, 2) . '/resources/pwa/sw.js';
        $skript = <<<'JS'
const fs = require('fs');
const horcher = {};
const aus = { gezeigt: null, geoeffnet: [], sofort: 0 };
global.self = {
    location: { origin: 'https://mitarbeiter.rheingedeck.de' },
    skipWaiting: () => { aus.sofort++; },
    addEventListener: (name, fn) => { horcher[name] = fn; },
    registration: { showNotification: (titel, opt) => { aus.gezeigt = { titel, ...opt }; return Promise.resolve(); } },
    clients: {
        matchAll: () => Promise.resolve([]),
        openWindow: (url) => { aus.geoeffnet.push(url); return Promise.resolve(); },
    },
};
eval(fs.readFileSync(process.argv[2], 'utf8'));
(async () => {
    const warten = [];
    if (horcher.install) { horcher.install({}); }
    const push = JSON.parse(process.argv[3]);
    horcher.push({ data: { json: () => push }, waitUntil: (p) => warten.push(p) });
    await Promise.all(warten);
    horcher.notificationclick({ notification: { close() {}, data: aus.gezeigt.data }, waitUntil: (p) => warten.push(p) });
    await Promise.all(warten);
    console.log(JSON.stringify(aus));
})();
JS;
        $datei = sys_get_temp_dir() . '/rg-sw-test-' . bin2hex(random_bytes(6)) . '.js';
        file_put_contents($datei, $skript);
        try {
            $roh = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($datei) . ' ' . escapeshellarg($sw) . ' ' . escapeshellarg((string) json_encode($push)) . ' 2>&1');
        } finally {
            @unlink($datei);
        }
        $erg = json_decode($roh, true);
        $this->assertIsArray($erg, 'node-Ausgabe: ' . $roh);

        return $erg;
    }

    public function test_tipp_auf_die_benachrichtigung_oeffnet_das_portal_des_mitarbeiters(): void
    {
        $erg = $this->antippen(['title' => 'Mein Rheingedeck', 'body' => 'Neu', 'url' => '/recruiting/mitarbeiter/neu/abc123?tab=jobs']);

        $this->assertSame(['https://mitarbeiter.rheingedeck.de/recruiting/mitarbeiter/neu/abc123?tab=jobs'], $erg['geoeffnet']);
        // Eine neue Fassung des Service Workers gilt sofort — sonst sähen schon eingeschaltete Geräte den alten Fehler weiter.
        $this->assertSame(1, $erg['sofort']);
    }

    public function test_fremdes_oder_fehlendes_ziel_faellt_auf_die_anmeldeseite_der_mitarbeiter(): void
    {
        $anmeldung = 'https://mitarbeiter.rheingedeck.de/recruiting/konto';
        foreach ([
            [],
            ['url' => 'https://boese.example/recruiting/mitarbeiter/neu/abc'],
            ['url' => '//boese.example/recruiting/x'],
            ['url' => '/anderes/modul'],
            ['url' => '/recruiting/../admin'],
            ['url' => '/recruiting/'],
            ['url' => 'javascript:alert(1)'],
            ['url' => '/\\boese.example/recruiting/x'],
            ['url' => 'https://mitarbeiter.rheingedeck.de@boese.example/recruiting/x'],
            ['url' => 'https://mitarbeiter.rheingedeck.de:8443/recruiting/x'],
        ] as $push) {
            $erg = $this->antippen($push);
            $this->assertSame([$anmeldung], $erg['geoeffnet'], (string) json_encode($push));
            // Nie der nackte Portal-Anfang: der führt zur Microsoft-Anmeldung der Plattform.
            $this->assertNotSame('https://mitarbeiter.rheingedeck.de/recruiting/', $erg['geoeffnet'][0]);
        }
    }

    public function test_anmeldeseite_gibt_es_als_route(): void
    {
        $routen = (string) file_get_contents(dirname(__DIR__, 2) . '/routes/public.php');
        $this->assertStringContainsString("Route::get('/konto', \\Platform\\Recruiting\\Livewire\\Public\\KontoAnmelden::class)", $routen);
    }
}

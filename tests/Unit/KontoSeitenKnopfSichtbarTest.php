<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 21.12.2026, Einladung an alle: auf kleinen Handys war der Knopf „Anmelden“ weg
 * (Meldungen „der Link funktioniert nicht“). Ursache: .scroll ist eine Flex-Spalte,
 * .card hat overflow:hidden — die Karte durfte schrumpfen, sobald die Seite höher
 * war als der Bildschirm (Hinweis oben, rote Fehlermeldung, drei Wege unten). Im
 * Browser nachgestellt: Karte 53px statt 415px hoch, Knopf abgeschnitten.
 *
 * Wächter: die Regel steht im Layout, und beide Konto-Seiten tragen die Klassen,
 * an denen sie hängt.
 */
final class KontoSeitenKnopfSichtbarTest extends TestCase
{
    private static function datei(string $pfad): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $pfad);
    }

    public function test_auf_den_anmeldeseiten_schrumpft_nichts_im_rollbereich(): void
    {
        $layout = self::datei('resources/views/layouts/portal.blade.php');
        $this->assertStringContainsString('.portal-body .screen.anmeldung .scroll > * { flex-shrink: 0 }', $layout);

        // Die Ursache steht weiter so da — fällt eine der beiden weg, darf der Wächter neu bewertet werden.
        $stile = self::datei('resources/views/layouts/portal-styles.blade.php');
        $this->assertMatchesRegularExpression('/\.scroll\{[^}]*display:flex; flex-direction:column/', $stile);
        $this->assertMatchesRegularExpression('/\.card\{[^}]*overflow:hidden/', $stile);
    }

    public function test_beide_konto_seiten_haengen_an_der_regel(): void
    {
        foreach (['konto-anmelden', 'konto-anlegen'] as $seite) {
            $blade = self::datei("resources/views/livewire/public/{$seite}.blade.php");
            $this->assertMatchesRegularExpression('/<div class="screen anmeldung[^"]*">\s*(<div class="appbar">.*?<\/div>\s*<\/div>\s*)?<div class="scroll">/s', $blade, $seite);
            $this->assertStringContainsString('class="card login"', $blade, $seite);
        }
    }
}

<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 21.12.2026, Umstellung aller Mitarbeiter: „das Fenster hat sich bei der Demo geöffnet und ich
 * komme nicht raus. Kann nicht scrollen oder schließen“ (Schritt „Vorschuss per Klick“).
 *
 * Ursache: die Blase wurde über bzw. unter das gezeigte Element gesetzt, ohne zu prüfen, ob sie
 * dort noch im Bild liegt. Bei einem hohen Element (Vorschuss-Kasten) lag sie samt „Weiter“ und
 * „Überspringen“ außerhalb des Bildschirms; die Sperre fängt jeden Tipp ab. Im Browser
 * nachgestellt: Blase 442–735 px bei 553 px Fensterhöhe, Knopf nicht erreichbar.
 */
final class PortalTourBlaseImBildTest extends TestCase
{
    private static function datei(string $pfad): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $pfad);
    }

    public function test_die_blase_wird_nach_dem_zeichnen_ins_bild_geholt(): void
    {
        $tour = self::datei('resources/views/livewire/public/_portal-tour.blade.php');

        $this->assertStringContainsString('x-ref="blase"', $tour);
        $this->assertStringContainsString('klemmen() {', $tour);
        $this->assertStringContainsString('this.$nextTick(() => this.klemmen());', $tour);
        // Kein Abstand mehr vom unteren Rand aus: der schob die Blase bei hohen Elementen nach oben hinaus.
        $this->assertStringNotContainsString("'bottom:' + Math.round(vh - r.top", $tour);
        // Beide Lagen (über/unter dem Element) werden auf den Bildschirm begrenzt.
        $this->assertStringContainsString('oben2 = Math.max(rand, Math.min(oben2, vh - hoch - rand));', $tour);
    }

    public function test_die_blase_ist_nie_hoeher_als_der_bildschirm(): void
    {
        $layout = self::datei('resources/views/layouts/portal.blade.php');
        $this->assertMatchesRegularExpression(
            '/\.portal-body \.rg-tour-blase \{[^}]*max-height: calc\(100dvh - 24px\); overflow-y: auto/s',
            $layout,
        );
    }
}

<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Support\PortalAppRegel;

/**
 * Portal als App am Handy (Check-in-Nachbesserungen 12/2026, Baustein D): wann die Pflicht-Seite
 * kommt und wann jemand von selbst in Ruhe gelassen wird. Reine Regeln, ohne Datenbank.
 */
final class PortalAppRegelTest extends TestCase
{
    public function test_befreit_nach_dem_dritten_mal(): void
    {
        $this->assertFalse(PortalAppRegel::befreit([]));
        $this->assertFalse(PortalAppRegel::befreit(['finde_nicht', 'gibt_es_nicht']));
        $this->assertTrue(PortalAppRegel::befreit(['finde_nicht', 'gibt_es_nicht', 'anderes']));
        $this->assertTrue(PortalAppRegel::befreit(['finde_nicht', 'finde_nicht', 'finde_nicht', 'finde_nicht']));
    }

    public function test_kein_eigenes_handy_befreit_sofort(): void
    {
        $this->assertTrue(PortalAppRegel::befreit(['kein_handy']));
        $this->assertTrue(PortalAppRegel::befreit(['finde_nicht', 'kein_handy']));
    }

    public function test_stand_fuer_die_seite(): void
    {
        // Schalter aus: nichts, egal was sonst gilt.
        $this->assertSame('aus', PortalAppRegel::stand(false, false, false));
        $this->assertSame('aus', PortalAppRegel::stand(false, true, true));
        // Schalter an, nie als App, nicht befreit: Pflicht.
        $this->assertSame('pflicht', PortalAppRegel::stand(true, false, false));
        // Je als App gemeldet: im Browser nur ein Hinweis, nie die Pflicht-Seite — auch wenn befreit.
        $this->assertSame('hinweis', PortalAppRegel::stand(true, true, false));
        $this->assertSame('hinweis', PortalAppRegel::stand(true, true, true));
        // Befreit und nie als App: in Ruhe gelassen.
        $this->assertSame('frei', PortalAppRegel::stand(true, false, true));
    }

    public function test_nur_bekannte_gruende_geraete_und_push_staende(): void
    {
        $this->assertSame(['finde_nicht', 'gibt_es_nicht', 'kein_handy', 'anderes'], array_keys(PortalAppRegel::GRUENDE));
        $this->assertSame('kein_handy', PortalAppRegel::grund('kein_handy'));
        $this->assertNull(PortalAppRegel::grund('<script>'));
        $this->assertNull(PortalAppRegel::grund(''));

        $this->assertSame('iphone', PortalAppRegel::geraet('iphone'));
        $this->assertSame('android', PortalAppRegel::geraet('android'));
        $this->assertSame('sonstiges', PortalAppRegel::geraet('windows-phone'));

        $this->assertSame('an', PortalAppRegel::pushStand('an'));
        $this->assertSame('abgelehnt', PortalAppRegel::pushStand('abgelehnt'));
        $this->assertSame('offen', PortalAppRegel::pushStand('offen'));
        $this->assertNull(PortalAppRegel::pushStand('irgendwas'));
    }

    public function test_jeder_grund_hat_eine_beschriftung_in_du_und_sie(): void
    {
        foreach (PortalAppRegel::GRUENDE as $code => $texte) {
            $this->assertNotSame('', $texte['du'], $code);
            $this->assertNotSame('', $texte['sie'], $code);
            $this->assertNotSame('', $texte['kurz'], $code);
        }
        $this->assertSame('Ich habe kein eigenes Handy dafür', PortalAppRegel::GRUENDE['kein_handy']['du']);
    }
}

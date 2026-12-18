<?php

namespace Platform\Recruiting\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Zas\Dispo\DispoEmployeeDirectory;

/**
 * Zwei Akten mit derselben Personalnummer (18.12.2026): die Einsaetze aus
 * ZAS gehoeren an die AKTIVE — auch wenn die stillgelegte die hoehere
 * Kennung hat. Vorher gewann still die zuletzt gelesene Zeile.
 */
class DispoEmployeeDirectoryDoppelnummerTest extends TestCase
{
    use SpiegelHarness;

    public static function setUpBeforeClass(): void
    {
        self::baueWelt(false);
    }

    public function test_aktive_akte_gewinnt_auch_mit_kleinerer_kennung(): void
    {
        $aktiv = $this->akte(['personnel_number' => 'RG100', 'is_active' => 1]);
        $this->akte(['personnel_number' => 'RG100', 'is_active' => 0]);

        $this->assertSame($aktiv, (new DispoEmployeeDirectory())->map()['RG100']);
    }

    public function test_aktive_akte_gewinnt_mit_groesserer_kennung(): void
    {
        $this->akte(['personnel_number' => 'RG100', 'is_active' => 0]);
        $aktiv = $this->akte(['personnel_number' => 'RG100', 'is_active' => 1]);

        $this->assertSame($aktiv, (new DispoEmployeeDirectory())->map()['RG100']);
    }

    public function test_sind_beide_aktiv_bleibt_es_bei_der_juengeren(): void
    {
        $this->akte(['personnel_number' => 'RG100', 'is_active' => 1]);
        $jung = $this->akte(['personnel_number' => 'RG100', 'is_active' => 1]);

        $this->assertSame($jung, (new DispoEmployeeDirectory())->map()['RG100']);
    }

    public function test_einzelne_inaktive_akte_bleibt_in_der_liste(): void
    {
        $alt = $this->akte(['personnel_number' => 'RG200', 'is_active' => 0]);

        $this->assertSame($alt, (new DispoEmployeeDirectory())->map()['RG200']);
    }
}

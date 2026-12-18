<?php

namespace Platform\Recruiting\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Zas\ZasEmployeeMatcher;

/**
 * Zwei Akten mit derselben Personalnummer (Fall RG12024, 18.12.2026): nach
 * dem Zusammenfuehren ist eine stillgelegt. Eine ZAS-Lieferung muss dann die
 * AKTIVE treffen — auch wenn die stillgelegte die kleinere Kennung hat oder
 * ZAS noch deren uuid schickt.
 */
class ZasEmployeeMatcherDoppelnummerTest extends TestCase
{
    use SpiegelHarness;

    public static function setUpBeforeClass(): void
    {
        self::baueWelt(false);
    }

    public function test_bei_gleicher_nummer_gewinnt_die_aktive_akte(): void
    {
        $alt = $this->akte(['personnel_number' => 'RG100', 'is_active' => 0]);
        $neu = $this->akte(['personnel_number' => 'RG100', 'is_active' => 1]);

        $m = (new ZasEmployeeMatcher())->match(null, 'RG100', 614, 'RG');

        $this->assertSame($neu, (int) $m['employee']->id);
        $this->assertSame('exact', $m['via']);
        $this->assertNotSame($alt, (int) $m['employee']->id);
    }

    public function test_reihenfolge_der_anlage_spielt_keine_rolle(): void
    {
        $neu = $this->akte(['personnel_number' => 'RG100', 'is_active' => 1]);
        $this->akte(['personnel_number' => 'RG100', 'is_active' => 0]);

        $this->assertSame($neu, (int) (new ZasEmployeeMatcher())->match(null, 'RG100', 614, 'RG')['employee']->id);
    }

    public function test_uuid_einer_stillgelegten_akte_fuehrt_zur_aktiven_mit_derselben_nummer(): void
    {
        $p = $this->person();
        $this->akte(['uuid' => 'uuid-alt', 'personnel_number' => 'RG100', 'is_active' => 0, 'rec_person_id' => $p]);
        $neu = $this->akte(['uuid' => 'uuid-neu', 'personnel_number' => 'RG100', 'is_active' => 1, 'rec_person_id' => $p]);

        $m = (new ZasEmployeeMatcher())->match('uuid-alt', 'RG100', 614, 'RG');

        $this->assertSame($neu, (int) $m['employee']->id);
    }

    public function test_uuid_wird_nie_auf_einen_anderen_menschen_umgeleitet(): void
    {
        // Pruef-Lauf 18.12.: gleiche Nummer allein beweist nicht denselben
        // Menschen — die uuid ist der staerkere Schluessel. Umgeleitet wird
        // nur innerhalb DESSELBEN Personen-Eintrags.
        $alt = $this->akte(['uuid' => 'uuid-alt', 'personnel_number' => 'RG100', 'is_active' => 0, 'rec_person_id' => $this->person()]);
        $this->akte(['uuid' => 'uuid-b', 'personnel_number' => 'RG100', 'is_active' => 1, 'rec_person_id' => $this->person()]);
        $ohne = $this->akte(['uuid' => 'uuid-ohne', 'personnel_number' => 'RG200', 'is_active' => 0]);
        $this->akte(['uuid' => 'uuid-c', 'personnel_number' => 'RG200', 'is_active' => 1]);

        $this->assertSame($alt, (int) (new ZasEmployeeMatcher())->match('uuid-alt', 'RG100', 614, 'RG')['employee']->id);
        $this->assertSame($ohne, (int) (new ZasEmployeeMatcher())->match('uuid-ohne', 'RG200', 614, 'RG')['employee']->id);
    }

    public function test_uuid_einer_inaktiven_akte_ohne_aktives_doppel_bleibt_der_treffer(): void
    {
        // Der Normalfall eines ausgeschiedenen Mitarbeiters: ZAS muss ihn
        // weiter treffen (Reaktivierung, Statusmeldung).
        $alt = $this->akte(['uuid' => 'uuid-alt', 'personnel_number' => 'RG100', 'is_active' => 0]);
        $this->akte(['uuid' => 'uuid-x', 'personnel_number' => 'RG999', 'is_active' => 1]);

        $m = (new ZasEmployeeMatcher())->match('uuid-alt', 'RG100', 614, 'RG');

        $this->assertSame($alt, (int) $m['employee']->id);
        $this->assertSame('uuid', $m['via']);
    }

    public function test_uuid_einer_aktiven_akte_bleibt_der_treffer_auch_bei_aktivem_doppel(): void
    {
        // Vor dem Zusammenfuehren sind beide aktiv: ZAS meint die Akte,
        // deren uuid es schickt — daran aendert die Korrektur nichts.
        $p = $this->person();
        $alt = $this->akte(['uuid' => 'uuid-alt', 'personnel_number' => 'RG100', 'is_active' => 1, 'rec_person_id' => $p]);
        $this->akte(['uuid' => 'uuid-neu', 'personnel_number' => 'RG100', 'is_active' => 1, 'rec_person_id' => $p]);

        $this->assertSame($alt, (int) (new ZasEmployeeMatcher())->match('uuid-alt', 'RG100', 614, 'RG')['employee']->id);
    }

    public function test_aktives_doppel_in_anderem_team_zaehlt_nicht(): void
    {
        $p = $this->person();
        $alt = $this->akte(['uuid' => 'uuid-alt', 'personnel_number' => 'RG100', 'is_active' => 0, 'rec_person_id' => $p]);
        $this->akte(['uuid' => 'uuid-fremd', 'personnel_number' => 'RG100', 'is_active' => 1, 'team_id' => 999, 'rec_person_id' => $p]);

        $this->assertSame($alt, (int) (new ZasEmployeeMatcher())->match('uuid-alt', 'RG100', 614, 'RG')['employee']->id);
    }

    public function test_test_akte_ist_nie_das_aktive_doppel(): void
    {
        $p = $this->person();
        $alt = $this->akte(['uuid' => 'uuid-alt', 'personnel_number' => 'RG100', 'is_active' => 0, 'rec_person_id' => $p]);
        $this->akte(['uuid' => 'uuid-test', 'personnel_number' => 'RG100', 'is_active' => 1, 'is_test' => 1, 'rec_person_id' => $p]);

        $this->assertSame($alt, (int) (new ZasEmployeeMatcher())->match('uuid-alt', 'RG100', 614, 'RG')['employee']->id);
    }

    public function test_die_exakte_schreibweise_geht_weiter_vor(): void
    {
        // Unveraendert: exakt vor Kurzform — auch wenn die Kurzform-Akte aktiv ist.
        $exakt = $this->akte(['personnel_number' => 'MA1000000878', 'is_active' => 0]);
        $this->akte(['personnel_number' => 'MA878', 'is_active' => 1]);

        $this->assertSame($exakt, (int) (new ZasEmployeeMatcher())->match(null, 'MA1000000878', 614, 'MA')['employee']->id);
    }

    public function test_einzelne_inaktive_akte_wird_weiter_ueber_die_nummer_gefunden(): void
    {
        $alt = $this->akte(['personnel_number' => 'RG100', 'is_active' => 0]);

        $this->assertSame($alt, (int) (new ZasEmployeeMatcher())->match(null, 'RG100', 614, 'RG')['employee']->id);
    }
}

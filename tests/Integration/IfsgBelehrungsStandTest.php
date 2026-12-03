<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\IfsgBelehrungsStand;
use Platform\Recruiting\Services\Zas\ZasEmployeeFieldResolver;

/**
 * IfSG-Belehrung gilt fuer den MENSCHEN (Clara 03.12.2026: in ZAS zwischen
 * RG- und MA-Akte verknuepft). Aus den Feldern und IfSG-Vertraegen aller
 * Akten gewinnt der spaeteste Stand; beide Akten schicken denselben an ZAS.
 * Kopiert wird nichts — die Felder jeder Akte bleiben, wie HR/ZAS sie schrieb.
 */
class IfsgBelehrungsStandTest extends TestCase
{
    use SpiegelHarness;

    public static function setUpBeforeClass(): void
    {
        self::baueWelt(false);
        Capsule::schema()->create('rec_contract_templates', function ($t) {
            $t->increments('id');
            $t->string('code');
        });
        Capsule::schema()->create('rec_contracts', function ($t) {
            $t->increments('id');
            $t->integer('rec_applicant_id');
            $t->integer('rec_contract_template_id');
            $t->dateTime('signed_at')->nullable();
        });
        Capsule::table('rec_contract_templates')->insert([['id' => 1, 'code' => 'IFSG'], ['id' => 2, 'code' => 'AV-MINI']]);
    }

    protected function setUp(): void
    {
        Capsule::table('rec_employees')->delete();
        Capsule::table('rec_persons')->delete();
        Capsule::table('rec_contracts')->delete();
    }

    private function vertrag(int $bewerber, ?string $am, int $vorlage = 1): void
    {
        Capsule::table('rec_contracts')->insert(['rec_applicant_id' => $bewerber, 'rec_contract_template_id' => $vorlage, 'signed_at' => $am]);
    }

    /** Export-Spalte ueber den echten Resolver (DB-Wege echt, nur die URL-Signatur fehlt). */
    private function spalte(int $akte, string $spalte): ?string
    {
        $r = new class extends ZasEmployeeFieldResolver {
            public function __construct() {}

            public function col(RecEmployee $e, string $column): ?string
            {
                return $this->resolveColumn($e, null, $column);
            }
        };

        return $r->col(RecEmployee::find($akte), $spalte);
    }

    // ---------------------------------------------------------------- Auswahl (ohne DB)

    public function test_spaetestes_ende_gewinnt(): void
    {
        $stand = IfsgBelehrungsStand::waehle([
            ['am' => '2024-05-01', 'bis' => '2026-05-01', 'quelle' => 'feld', 'akte' => 1],
            ['am' => '2026-03-01', 'bis' => '2028-03-01', 'quelle' => 'vertrag', 'akte' => 2],
        ]);

        $this->assertSame(['am' => '2026-03-01', 'bis' => '2028-03-01', 'quelle' => 'vertrag', 'akte' => 2], $stand);
    }

    public function test_bei_gleichstand_bleibt_die_reihenfolge_eigene_akte_und_feld_zuerst(): void
    {
        $stand = IfsgBelehrungsStand::waehle([
            ['am' => '2026-03-01', 'bis' => '2028-03-01', 'quelle' => 'feld', 'akte' => 1],
            ['am' => '2026-03-01', 'bis' => '2028-03-01', 'quelle' => 'vertrag', 'akte' => 2],
        ]);

        $this->assertSame('feld', $stand['quelle']);
        $this->assertSame(1, $stand['akte']);
    }

    public function test_nur_belehrt_am_zaehlt_im_vergleich_mit_zwei_jahren_erfindet_aber_kein_ende(): void
    {
        // Feld: belehrt 11/2026 ohne "gueltig bis" — neuer als der Vertrag von 2025.
        $stand = IfsgBelehrungsStand::waehle([
            ['am' => '2026-11-01', 'bis' => null, 'quelle' => 'feld', 'akte' => 1],
        ]);
        $this->assertSame('2026-11-01', $stand['am']);
        $this->assertNull($stand['bis'], 'kein erfundenes Ende');

        $mitVertrag = IfsgBelehrungsStand::waehle([
            ['am' => '2026-11-01', 'bis' => null, 'quelle' => 'feld', 'akte' => 1],
            ['am' => '2025-01-10', 'bis' => '2027-01-10', 'quelle' => 'vertrag', 'akte' => 1],
        ]);
        $this->assertSame('feld', $mitVertrag['quelle'], 'belehrt 11/2026 schlaegt den Vertrag bis 01/2027');
        $this->assertSame('2026-11-01', $mitVertrag['am']);
        $this->assertSame('2027-01-10', $mitVertrag['bis'], 'fehlende Angabe wie bisher je Spalte vom naechsten Kandidaten');
    }

    public function test_leere_und_unlesbare_kandidaten_zaehlen_nicht(): void
    {
        $leer = IfsgBelehrungsStand::waehle([
            ['am' => null, 'bis' => '', 'quelle' => 'feld', 'akte' => 1],
            ['am' => 'kaputt', 'bis' => null, 'quelle' => 'feld', 'akte' => 2],
        ]);

        $this->assertSame(['am' => null, 'bis' => null, 'quelle' => null, 'akte' => null], $leer);
    }

    public function test_datum_mit_uhrzeit_wird_als_tag_verglichen(): void
    {
        $stand = IfsgBelehrungsStand::waehle([
            ['am' => '2026-03-01 00:00:00', 'bis' => '2028-03-01 00:00:00', 'quelle' => 'feld', 'akte' => 1],
        ]);

        $this->assertSame('2028-03-01', $stand['bis']);
    }

    // ---------------------------------------------------------------- Stand der Person (DB)

    /** Der Kern: RG hat das alte ZAS-Datum im Feld, MA einen neueren Vertrag — beide schicken den neueren. */
    public function test_beide_akten_schicken_den_spaeteren_stand(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'infection_protection_instructed_at' => '2024-05-01', 'infection_protection_valid_until' => '2026-05-01']);
        $ma = $this->akte(['rec_person_id' => $p, 'rec_applicant_id' => 77]);
        $this->vertrag(77, '2026-03-01 10:15:00');

        foreach ([$rg, $ma] as $akte) {
            $this->assertSame('01.03.2026', $this->spalte($akte, 'FolgeBescheinigungAm'), "Akte {$akte}");
            $this->assertSame('01.03.2028', $this->spalte($akte, 'InfekGueltigBis'), "Akte {$akte}");
        }
        // Kopiert wird nichts: die Felder bleiben, wie sie waren.
        $this->assertSame('2026-05-01', substr((string) $this->zeile($rg)->infection_protection_valid_until, 0, 10));
        $this->assertNull($this->zeile($ma)->infection_protection_valid_until);
        $this->assertNull($this->zeile($ma)->zas_changed_at);
    }

    /** Gegenrichtung: HR traegt in der RG-Akte ein neueres Datum ein als der Vertrag der MA-Akte. */
    public function test_neueres_hr_datum_der_schwester_schlaegt_den_eigenen_vertrag(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'infection_protection_instructed_at' => '2026-11-20', 'infection_protection_valid_until' => '2028-11-20']);
        $ma = $this->akte(['rec_person_id' => $p, 'rec_applicant_id' => 78]);
        $this->vertrag(78, '2025-02-01 09:00:00');

        $this->assertSame('20.11.2026', $this->spalte($ma, 'FolgeBescheinigungAm'));
        $this->assertSame('20.11.2028', $this->spalte($ma, 'InfekGueltigBis'));
    }

    /** Altes Feld verdeckte bisher eine spaeter unterschriebene Belehrung DERSELBEN Akte. */
    public function test_neuerer_vertrag_schlaegt_das_alte_feld_derselben_akte(): void
    {
        $a = $this->akte(['rec_applicant_id' => 79, 'infection_protection_instructed_at' => '2023-01-01', 'infection_protection_valid_until' => '2025-01-01']);
        $this->vertrag(79, '2026-06-15 08:00:00');

        $this->assertSame('15.06.2026', $this->spalte($a, 'FolgeBescheinigungAm'));
        $this->assertSame('15.06.2028', $this->spalte($a, 'InfekGueltigBis'));
    }

    public function test_feld_bleibt_wenn_es_spaeter_ist_als_der_vertrag(): void
    {
        $a = $this->akte(['rec_applicant_id' => 80, 'infection_protection_instructed_at' => '2026-09-01', 'infection_protection_valid_until' => '2028-09-01']);
        $this->vertrag(80, '2024-06-15 08:00:00');

        $this->assertSame('01.09.2026', $this->spalte($a, 'FolgeBescheinigungAm'));
        $this->assertSame('01.09.2028', $this->spalte($a, 'InfekGueltigBis'));
    }

    public function test_juengste_unterschrift_zaehlt_und_nur_der_ifsg_vertrag(): void
    {
        $a = $this->akte(['rec_applicant_id' => 81]);
        $this->vertrag(81, '2024-01-10 08:00:00');
        $this->vertrag(81, '2026-02-10 08:00:00');
        $this->vertrag(81, null);                          // noch nicht unterschrieben
        $this->vertrag(81, '2026-12-01 08:00:00', 2);      // Arbeitsvertrag, kein IfSG

        $this->assertSame('10.02.2026', $this->spalte($a, 'FolgeBescheinigungAm'));
        $this->assertSame('10.02.2028', $this->spalte($a, 'InfekGueltigBis'));
    }

    public function test_fremde_person_zaehlt_nicht(): void
    {
        $a = $this->akte(['rec_person_id' => $this->person(), 'infection_protection_valid_until' => '2026-05-01', 'infection_protection_instructed_at' => '2024-05-01']);
        $this->akte(['rec_person_id' => $this->person(), 'infection_protection_valid_until' => '2030-01-01', 'infection_protection_instructed_at' => '2028-01-01']);

        $this->assertSame('01.05.2026', $this->spalte($a, 'InfekGueltigBis'));
    }

    public function test_ohne_feld_und_vertrag_bleibt_der_export_leer(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $this->akte(['rec_person_id' => $p]);

        $this->assertNull($this->spalte($rg, 'FolgeBescheinigungAm'));
        $this->assertNull($this->spalte($rg, 'InfekGueltigBis'));
    }

    // ---------------------------------------------------------------- Hinweis in der Akte

    public function test_hinweis_nennt_stand_und_herkunft_wenn_die_akte_etwas_anderes_zeigt(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'personnel_number' => 'RG4711', 'infection_protection_instructed_at' => '2026-11-20', 'infection_protection_valid_until' => '2028-11-20']);
        $ma = $this->akte(['rec_person_id' => $p, 'personnel_number' => 'MA4711']);

        $svc = new IfsgBelehrungsStand();
        $maAkte = RecEmployee::find($ma);
        $text = IfsgBelehrungsStand::hinweis($svc->fuer($maAkte), $maAkte);

        $this->assertNotNull($text);
        $this->assertStringContainsString('belehrt am 20.11.2026', $text);
        $this->assertStringContainsString('gültig bis 20.11.2028', $text);
        $this->assertStringContainsString('aus der Akte RG4711', $text);

        // In der RG-Akte steht genau dieser Stand: kein Hinweis.
        $rgAkte = RecEmployee::find($rg);
        $this->assertNull(IfsgBelehrungsStand::hinweis($svc->fuer($rgAkte), $rgAkte));
    }

    public function test_hinweis_bei_eigenem_vertrag_und_keiner_ohne_stand(): void
    {
        $a = $this->akte(['rec_applicant_id' => 82]);
        $this->vertrag(82, '2026-06-15 08:00:00');
        $akte = RecEmployee::find($a);
        $text = IfsgBelehrungsStand::hinweis((new IfsgBelehrungsStand())->fuer($akte), $akte);
        $this->assertStringContainsString('aus dem unterschriebenen IfSG-Vertrag)', (string) $text);
        $this->assertStringContainsString('gültig bis 15.06.2028', (string) $text);

        $leer = RecEmployee::find($this->akte());
        $this->assertNull(IfsgBelehrungsStand::hinweis((new IfsgBelehrungsStand())->fuer($leer), $leer));
    }

    /** Export-Resolver und Akten-Hinweis duerfen nie verschieden rechnen. */
    public function test_export_und_hinweis_lesen_denselben_stand(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, 'rec_applicant_id' => 83, 'infection_protection_instructed_at' => '2024-05-01', 'infection_protection_valid_until' => '2026-05-01']);
        $ma = $this->akte(['rec_person_id' => $p, 'rec_applicant_id' => 84, 'infection_protection_instructed_at' => '2025-08-01']);
        $this->vertrag(83, '2025-12-24 08:00:00');
        $this->vertrag(84, '2026-01-05 08:00:00');

        foreach ([$rg, $ma] as $akte) {
            $stand = (new IfsgBelehrungsStand())->fuer(RecEmployee::find($akte));
            $this->assertSame('2026-01-05', $stand['am'], "Akte {$akte}");
            $this->assertSame('2028-01-05', $stand['bis'], "Akte {$akte}");
            $this->assertSame('05.01.2026', $this->spalte($akte, 'FolgeBescheinigungAm'), "Akte {$akte}");
            $this->assertSame('05.01.2028', $this->spalte($akte, 'InfekGueltigBis'), "Akte {$akte}");
        }
    }
}

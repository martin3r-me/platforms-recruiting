<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Console\Commands\KrankenkasseRealAuffuellen;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Observers\RecEmployeeExportObserver;
use Platform\Recruiting\Services\AktenVerlauf;
use Platform\Recruiting\Services\Zas\ZasEmployeeFieldResolver;
use Platform\Recruiting\Services\Zas\ZasInboundRowMapper;
use Platform\Recruiting\Services\Zas\ZasLookupReverseResolver;
use Platform\Recruiting\Support\KrankenkasseReal;
use Platform\Recruiting\Support\PersonenFelder;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Zwei Krankenkassen-Felder wie in ZAS (Clara 03.12., Olaf 04.12.2026):
 * "Krankenkasse" = Meldestelle der Anstellung (Minijob: Knappschaft), je Akte;
 * "Krankenkasse real" = Kasse des Menschen, in allen Akten gleich, Spalte
 * KKreal als letzte im Austausch mit ZAS.
 */
class KrankenkasseRealTest extends TestCase
{
    use SpiegelHarness {
        setUp as spiegelSetUp;
    }

    private const REAL = 'health_insurance_real';
    private const KK = 'health_insurance';

    public static function setUpBeforeClass(): void
    {
        self::baueWelt(true, ['2026_12_02_000001_create_rec_employee_field_changes']);
    }

    protected function setUp(): void
    {
        $this->spiegelSetUp();
        Capsule::table('rec_employee_field_changes')->delete();
        AktenVerlauf::vergiss();
    }

    private function spalte(int $akte, string $spalte): ?string
    {
        $r = new class extends ZasEmployeeFieldResolver {
            public function __construct() {}

            public function col(RecEmployee $e, string $column): ?string
            {
                return $this->resolveColumn($e, null, $column);
            }

            protected function loadLookupMap(string $lookupName): array
            {
                return ['aok' => 'AOK NordWest', 'tk' => 'Techniker Krankenkasse', 'knappschaft' => 'Bundesknappschaft'];
            }
        };

        return $r->col(RecEmployee::find($akte), $spalte);
    }

    /** @return array{0: int, 1: string} */
    private function auffuellen(array $options = []): array
    {
        $command = new KrankenkasseRealAuffuellen();
        $command->setLaravel(new KkRealFakeLaravel());
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput($options, $command->getDefinition()), $output);

        return [$code, $output->fetch()];
    }

    // ---------------------------------------------------------------- reine Logik

    public function test_knappschaft_wird_erkannt(): void
    {
        foreach (['knappschaft', 'Bundesknappschaft', 'Knappschaft-Bahn-See', 'minijob_zentrale'] as $wert) {
            $this->assertTrue(KrankenkasseReal::istKnappschaft($wert), $wert);
        }
        foreach (['aok', 'AOK NordWest', '', null] as $wert) {
            $this->assertFalse(KrankenkasseReal::istKnappschaft($wert), (string) $wert);
        }
    }

    public function test_ableiten_nur_wenn_eindeutig(): void
    {
        $this->assertSame('aok', KrankenkasseReal::ableiten(['aok', 'knappschaft']));
        $this->assertSame('aok', KrankenkasseReal::ableiten(['knappschaft', 'aok', 'AOK', '']));
        $this->assertNull(KrankenkasseReal::ableiten(['aok', 'tk']), 'zwei Kassen: nicht raten');
        $this->assertNull(KrankenkasseReal::ableiten(['knappschaft', null]), 'nur Knappschaft: keine persoenliche Kasse');
        $this->assertNull(KrankenkasseReal::ableiten([]));
    }

    public function test_real_gehoert_dem_menschen_krankenkasse_der_anstellung(): void
    {
        $this->assertContains(self::REAL, PersonenFelder::SPIEGELN);
        $this->assertNotContains(self::KK, PersonenFelder::SPIEGELN);
        $this->assertContains(self::KK, PersonenFelder::JE_GESELLSCHAFT);
        $this->assertContains(self::REAL, RecEmployeeExportObserver::RELEVANT_EMPLOYEE_FIELDS);
    }

    // ---------------------------------------------------------------- ZAS-Austausch

    public function test_kkreal_ist_die_letzte_spalte_und_krankenkasse_bleibt_wo_sie_war(): void
    {
        $spalten = ZasEmployeeFieldResolver::COLUMNS;
        $this->assertSame('KrankenkasseReal', $spalten[array_key_last($spalten)]);
        $this->assertSame(1, count(array_keys($spalten, 'Krankenkasse', true)));
        $this->assertLessThan(array_search('UplAuweis', $spalten, true), array_search('Krankenkasse', $spalten, true));
    }

    /** Fall Nini (Clara 03.12.): RG fest angestellt = DAK/DAK, MA Minijob = Knappschaft/DAK. */
    public function test_export_schickt_meldestelle_je_akte_und_real_fuer_beide_gleich(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::KK => 'aok', self::REAL => 'aok']);
        $ma = $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft', self::REAL => 'aok']);

        $this->assertSame('AOK NordWest', $this->spalte($rg, 'Krankenkasse'));
        $this->assertSame('AOK NordWest', $this->spalte($rg, 'KrankenkasseReal'));
        $this->assertSame('Bundesknappschaft', $this->spalte($ma, 'Krankenkasse'));
        $this->assertSame('AOK NordWest', $this->spalte($ma, 'KrankenkasseReal'));
    }

    /** Bestand vor dem Auffuellen: lieber eindeutig ableiten als leer schicken, nie die Knappschaft. */
    public function test_export_leitet_bei_leerem_feld_eindeutig_ab(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::KK => 'aok']);
        $ma = $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft']);
        $nurKnappschaft = $this->akte([self::KK => 'knappschaft']);
        $q = $this->person();
        $zweiA = $this->akte(['rec_person_id' => $q, self::KK => 'aok']);
        $this->akte(['rec_person_id' => $q, self::KK => 'tk']);

        $this->assertSame('AOK NordWest', $this->spalte($rg, 'KrankenkasseReal'));
        $this->assertSame('AOK NordWest', $this->spalte($ma, 'KrankenkasseReal'), 'aus der anderen Akte, nicht die Knappschaft');
        $this->assertNull($this->spalte($nurKnappschaft, 'KrankenkasseReal'));
        $this->assertNull($this->spalte($zweiA, 'KrankenkasseReal'), 'zwei verschiedene Kassen: nichts schicken');
    }

    public function test_eingang_liest_kkreal_in_das_neue_feld(): void
    {
        $lookups = new class extends ZasLookupReverseResolver {
            protected function loadPairs(string $lookupName): array
            {
                return [];
            }
        };
        $res = (new ZasInboundRowMapper($lookups))->map(['Krankenkasse' => 'Bundesknappschaft', 'KrankenkasseReal' => 'DAK']);

        $this->assertSame('DAK', $res['employee'][self::REAL]);
        $this->assertSame('Bundesknappschaft', $res['employee'][self::KK]);
        $this->assertContains('KrankenkasseReal', ZasInboundRowMapper::knownColumns());

        // Der Name aus Olafs Mail wird ebenfalls gelesen.
        $kurz = (new ZasInboundRowMapper($lookups))->map(['KKreal' => 'DAK']);
        $this->assertSame('DAK', $kurz['employee'][self::REAL]);
        $this->assertContains('KKreal', ZasInboundRowMapper::knownColumns());

        $leer = (new ZasInboundRowMapper($lookups))->map(['Krankenkasse' => 'DAK', 'KrankenkasseReal' => '']);
        $this->assertArrayNotHasKey(self::REAL, $leer['employee'], 'leere Zelle ueberschreibt nichts');
    }

    // ---------------------------------------------------------------- beim Speichern

    public function test_hr_aendert_real_landet_in_beiden_akten_meldestelle_bleibt(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::KK => 'aok', self::REAL => 'aok']);
        $ma = $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft', self::REAL => 'aok']);

        RecEmployee::find($rg)->update([self::REAL => 'tk']);

        $this->assertSame('tk', $this->zeile($ma)->{self::REAL});
        $this->assertSame('knappschaft', $this->zeile($ma)->{self::KK});
        $this->assertSame('aok', $this->zeile($rg)->{self::KK}, 'nur real wurde geaendert');
    }

    /** Portal/Bewerbung schreiben weiter in "Krankenkasse": ist real leer, wandert die Kasse mit. */
    public function test_krankenkasse_fuellt_leeres_real_und_die_andere_akte(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft']);

        RecEmployee::find($rg)->update([self::KK => 'aok']);

        $this->assertSame('aok', $this->zeile($rg)->{self::REAL});
        $this->assertSame('aok', $this->zeile($ma)->{self::REAL});
        $this->assertSame('knappschaft', $this->zeile($ma)->{self::KK}, 'Meldestelle der Minijob-Akte bleibt');
        $this->assertNotNull($this->zeile($rg)->zas_changed_at);
        $this->assertNull($this->zeile($ma)->zas_changed_at, 'die andere Akte wird nicht an ZAS geschickt');
        $this->assertSame(['regel'], Capsule::table('rec_employee_field_changes')
            ->where('rec_employee_id', $rg)->where('field', self::REAL)->pluck('source')->all());
    }

    public function test_kassenwechsel_zieht_real_mit_wenn_beide_gleich_liefen(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::KK => 'aok', self::REAL => 'aok']);
        $ma = $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft', self::REAL => 'aok']);

        RecEmployee::find($rg)->update([self::KK => 'tk']);

        $this->assertSame('tk', $this->zeile($rg)->{self::REAL});
        $this->assertSame('tk', $this->zeile($ma)->{self::REAL});
    }

    public function test_knappschaft_wird_nie_zur_persoenlichen_kasse(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::KK => 'aok', self::REAL => 'aok']);
        $ma = $this->akte(['rec_person_id' => $p, self::KK => 'aok', self::REAL => 'aok']);

        RecEmployee::find($ma)->update([self::KK => 'knappschaft']);   // MA wird Minijob

        $this->assertSame('aok', $this->zeile($ma)->{self::REAL});
        $this->assertSame('aok', $this->zeile($rg)->{self::REAL});
        $this->assertSame('aok', $this->zeile($rg)->{self::KK});
    }

    public function test_bewusst_abweichendes_real_bleibt(): void
    {
        $rg = $this->akte([self::KK => 'knappschaft', self::REAL => 'tk']);

        RecEmployee::find($rg)->update([self::KK => 'aok']);

        $this->assertSame('tk', $this->zeile($rg)->{self::REAL}, 'real lief nicht gleich mit „Krankenkasse“');
    }

    public function test_beide_felder_im_selben_speichern_real_gilt(): void
    {
        $rg = $this->akte([self::KK => 'aok', self::REAL => 'aok']);

        RecEmployee::find($rg)->update([self::KK => 'tk', self::REAL => 'dak']);

        $this->assertSame('dak', $this->zeile($rg)->{self::REAL});
    }

    public function test_hr_aendert_real_direkt_schwester_bekommt_wert_aber_keinen_marker(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::KK => 'aok', self::REAL => 'aok']);
        $ma = $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft', self::REAL => 'aok']);

        RecEmployee::find($rg)->update([self::REAL => 'tk']);

        $this->assertSame('tk', $this->zeile($ma)->{self::REAL});
        $this->assertNotNull($this->zeile($rg)->zas_changed_at);
        $this->assertNull($this->zeile($ma)->zas_changed_at, 'ZAS verknuepft selbst');
    }

    /** Erstbefuellung: eine abweichende Kasse in der anderen Akte bleibt stehen. */
    public function test_erstbefuellung_ueberschreibt_abweichendes_real_der_anderen_akte_nicht(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p]);
        $ma = $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft', self::REAL => 'tk']);

        RecEmployee::find($rg)->update([self::KK => 'aok']);

        $this->assertSame('aok', $this->zeile($rg)->{self::REAL});
        $this->assertSame('tk', $this->zeile($ma)->{self::REAL});
    }

    /** Die Akte wird zum Minijob: die bisherige Kasse darf nicht verloren gehen. */
    public function test_wechsel_auf_knappschaft_rettet_die_bisherige_kasse_in_das_leere_feld(): void
    {
        $rg = $this->akte([self::KK => 'aok']);

        RecEmployee::find($rg)->update([self::KK => 'knappschaft']);

        $this->assertSame('aok', $this->zeile($rg)->{self::REAL});
        $this->assertSame('knappschaft', $this->zeile($rg)->{self::KK});
    }

    /** Egal ueber welchen Weg: die Knappschaft landet nie in "Krankenkasse real". */
    public function test_knappschaft_kann_nicht_in_real_gespeichert_werden(): void
    {
        $neu = RecEmployee::create(['team_id' => 614, 'first_name' => 'A', 'last_name' => 'B', 'is_active' => true,
            self::KK => 'knappschaft', self::REAL => 'knappschaft']);
        $this->assertNull($this->zeile((int) $neu->id)->{self::REAL});

        $rg = $this->akte([self::KK => 'aok', self::REAL => 'aok']);
        RecEmployee::find($rg)->update([self::REAL => 'Bundesknappschaft']);
        $this->assertSame('aok', $this->zeile($rg)->{self::REAL}, 'bisheriger Wert bleibt');

        $this->assertTrue(KrankenkasseReal::istKnappschaft('KBS'));
        $this->assertTrue(KrankenkasseReal::istKnappschaft('Knappschaft Bahn-See'));
        $this->assertFalse(KrankenkasseReal::istKnappschaft('kbsxyz'));
    }

    public function test_export_nimmt_das_gepflegte_feld_vor_der_ableitung_und_nie_die_knappschaft(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::KK => 'aok', self::REAL => 'tk']);
        $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft', self::REAL => 'tk']);
        $this->assertSame('Techniker Krankenkasse', $this->spalte($rg, 'KrankenkasseReal'), 'Feld vor Ableitung (die ergaebe AOK)');

        // Altbestand per Direkt-Update: Knappschaft im Feld wird nicht geschickt, sondern abgeleitet.
        $alt = $this->akte([self::KK => 'aok']);
        Capsule::table('rec_employees')->where('id', $alt)->update([self::REAL => 'knappschaft']);
        $this->assertSame('AOK NordWest', $this->spalte($alt, 'KrankenkasseReal'));
    }

    // ---------------------------------------------------------------- Bestand

    public function test_auffuellen_ohne_schreiben_zaehlt_nur(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::KK => 'aok']);
        $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft']);

        [$code, $aus] = $this->auffuellen();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Personen, die gefuellt wuerden: 1', $aus);
        $this->assertStringContainsString('Akten, die geschrieben wuerden: 2', $aus);
        $this->assertNull($this->zeile($rg)->{self::REAL});
    }

    public function test_auffuellen_schreibt_eindeutiges_ohne_marker_und_ueberschreibt_nichts(): void
    {
        $p = $this->person();
        $rg = $this->akte(['rec_person_id' => $p, self::KK => 'aok', 'updated_at' => '2026-01-01 00:00:00']);
        $ma = $this->akte(['rec_person_id' => $p, self::KK => 'knappschaft']);
        $q = $this->person();
        $hat = $this->akte(['rec_person_id' => $q, self::KK => 'aok', self::REAL => 'tk']);       // HR hat real bewusst gesetzt
        $leer = $this->akte(['rec_person_id' => $q, self::KK => 'knappschaft']);
        $r = $this->person();
        $zweiA = $this->akte(['rec_person_id' => $r, self::KK => 'aok']);
        $this->akte(['rec_person_id' => $r, self::KK => 'tk']);
        $nurKn = $this->akte([self::KK => 'knappschaft']);
        $nichts = $this->akte();
        $test = $this->akte([self::KK => 'aok', 'is_test' => 1]);

        [, $aus] = $this->auffuellen(['--schreiben' => true]);

        $this->assertSame('aok', $this->zeile($rg)->{self::REAL});
        $this->assertSame('aok', $this->zeile($ma)->{self::REAL});
        $this->assertSame('tk', $this->zeile($hat)->{self::REAL}, 'vorhandenes real bleibt');
        $this->assertSame('tk', $this->zeile($leer)->{self::REAL}, 'und gilt fuer die andere Akte');
        $this->assertNull($this->zeile($zweiA)->{self::REAL});
        $this->assertNull($this->zeile($nurKn)->{self::REAL});
        $this->assertNull($this->zeile($nichts)->{self::REAL});
        $this->assertNull($this->zeile($test)->{self::REAL});
        foreach ([$rg, $ma, $leer] as $akte) {
            $this->assertNull($this->zeile($akte)->zas_changed_at, "Akte {$akte}: kein Export-Marker");
        }
        $this->assertSame('2026-01-01 00:00:00', (string) $this->zeile($rg)->updated_at);
        $this->assertStringContainsString('Personen gefuellt: 2', $aus);
        $this->assertStringContainsString('Akten geschrieben: 3', $aus);
        $this->assertStringContainsString('Unklar (zwei verschiedene Kassen, nichts geschrieben): 1', $aus);
        $this->assertStringContainsString('Nur Knappschaft bekannt (nichts geschrieben): 1', $aus);
        $this->assertStringContainsString('Ohne jede Angabe: 1', $aus);
        $this->assertSame(['abgleich'], Capsule::table('rec_employee_field_changes')
            ->where('rec_employee_id', $ma)->pluck('source')->all());

        [, $nochmal] = $this->auffuellen(['--schreiben' => true]);
        $this->assertStringContainsString('Akten geschrieben: 0', $nochmal);
    }
}

final class KkRealFakeLaravel extends Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}

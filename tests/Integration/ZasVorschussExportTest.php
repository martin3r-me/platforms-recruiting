<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Platform\Recruiting\Models\RecVorschuss;
use Platform\Recruiting\Services\Zas\ZasCsvBuilder;
use Platform\Recruiting\Services\Zas\ZasVorschussExport;

/**
 * Vorschüsse an ZAS (Olaf 01.12.2026, Zusatzlohn „Vorschuss“): nur bezahlte, jede genau einmal,
 * `PNr;Datum;Betrag` mit Datum im Monat, gegen den der Vorschuss im HCM zählt.
 */
class ZasVorschussExportTest extends ZeitTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $own = dirname(__DIR__, 2);
        foreach ([
            '2026_05_20_000001_create_rec_employees_table',
            '2026_05_22_000001_add_personnel_number_to_rec_employees',
            '2026_10_21_000001_add_is_test_to_rec_employees',
            '2026_05_21_000002_create_rec_employee_hr_data_table',
            '2026_11_30_000001_create_rec_vorschuss_tables',
        ] as $name) {
            (require "{$own}/database/migrations/{$name}.php")->up();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['rec_vorschuesse', 'rec_employees'] as $t) {
            Capsule::table($t)->delete();
        }
        Carbon::setTestNow('2026-12-02 09:00:00');
        \Illuminate\Container\Container::getInstance()->instance('log', new class {
            public function __call($m, $a) {}
        });
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('log');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ma(int $id, ?string $pnr, bool $test = false): int
    {
        Capsule::table('rec_employees')->insert([
            'id' => $id, 'uuid' => 'u-' . $id, 'team_id' => 1, 'first_name' => 'V', 'last_name' => 'M' . $id, 'is_active' => true,
            'personnel_number' => $pnr, 'is_test' => $test, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function vorschuss(int $ma, string $status, ?int $cent, string $erstellt = '2026-11-20 10:00:00', string $monat = '2026-11', array $mehr = []): RecVorschuss
    {
        $v = RecVorschuss::create($mehr + [
            'team_id' => 1, 'rec_employee_id' => $ma, 'firma' => 'RG', 'monat' => $monat, 'quelle' => 'portal', 'status' => $status,
            'angefordert_cent' => $cent ?? 5000, 'betrag_cent' => $cent, 'angefordert_von' => 'MA',
        ]);
        Capsule::table('rec_vorschuesse')->where('id', $v->id)->update(['created_at' => $erstellt]);

        return $v->fresh();
    }

    public function test_nur_bezahlte_mit_personalnummer_und_ohne_marker(): void
    {
        $gut = $this->vorschuss($this->ma(1, 'RG1'), RecVorschuss::BEZAHLT, 15000);
        $this->vorschuss($this->ma(2, 'RG2'), RecVorschuss::FREIGEGEBEN, 10000);   // Datei noch nicht bei der Bank
        $this->vorschuss($this->ma(3, 'RG3'), RecVorschuss::ANGEFORDERT, null);
        $this->vorschuss($this->ma(4, 'RG4'), RecVorschuss::ABGELEHNT, 0);
        $this->vorschuss($this->ma(5, 'RG5'), RecVorschuss::BEZAHLT, 8000, mehr: ['zas_exported_at' => now()->subDay()]);
        $this->vorschuss($this->ma(6, 'RG6', true), RecVorschuss::BEZAHLT, 8000);  // Testperson
        $ohneNr = $this->vorschuss($this->ma(7, null), RecVorschuss::BEZAHLT, 8000);
        $this->vorschuss($this->ma(8, '1234'), RecVorschuss::BEZAHLT, 8000);       // ohne RG/MA

        $zeilen = (new ZasVorschussExport())->ermitteln();
        $this->assertSame([(int) $gut->id], array_column($zeilen, 'id'));

        // Personalnummer kommt nach: die Zeile geht dann mit
        Capsule::table('rec_employees')->where('id', 7)->update(['personnel_number' => 'MA7']);
        $this->assertSame([(int) $gut->id, (int) $ohneNr->id], array_column((new ZasVorschussExport())->ermitteln(), 'id'));
    }

    public function test_datei_byteweise_und_datum_im_monat_des_vorschusses(): void
    {
        $this->vorschuss($this->ma(1, 'RG1'), RecVorschuss::BEZAHLT, 15000, '2026-11-30 22:30:00');         // 23:30 Ortszeit, 30.11.
        $this->vorschuss($this->ma(2, 'MA2'), RecVorschuss::BEZAHLT, 2550, '2026-11-30 23:30:00', '2026-12'); // 01.12. Ortszeit, Monat 12
        $this->vorschuss($this->ma(3, 'RG3'), RecVorschuss::BEZAHLT, 1000, '2026-12-03 08:00:00', '2026-11'); // vor dem Stichtag: letzter Tag des Vormonats

        $x = new ZasVorschussExport();
        $this->assertSame(
            "\xEF\xBB\xBF" . "PNr;Datum;Betrag;|;\n"
            . "RG1;30.11.2026;150,00;|;\n"
            . "MA2;01.12.2026;25,50;|;\n"
            . "RG3;30.11.2026;10,00;|;\n",
            $x->csv($x->ermitteln(), new ZasCsvBuilder())
        );
    }

    public function test_jede_zahlung_genau_einmal(): void
    {
        $v = $this->vorschuss($this->ma(1, 'RG1'), RecVorschuss::BEZAHLT, 15000);
        $x = new ZasVorschussExport();

        $stand = $x->ermitteln();
        $this->assertNull($v->fresh()->zas_exported_at, 'Trockenlauf markiert nichts');
        $this->assertCount(1, $x->beanspruchen($stand));
        $this->assertNotNull($v->fresh()->zas_exported_at);
        $this->assertSame([], $x->beanspruchen($stand), 'paralleler Abruf mit demselben Stand liefert nichts');
        $this->assertSame([], $x->ermitteln());
    }
}

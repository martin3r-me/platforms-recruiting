<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Console\Commands\DispoBuchungenErneutCommand;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Models\RecDispoJobOffer;
use Platform\Recruiting\Models\RecDispoJobOfferShift;
use Platform\Recruiting\Models\RecDispoJobRequest;
use Platform\Recruiting\Models\RecDispoJobShift;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobOffeneZusagen;
use Platform\Recruiting\Services\Zas\Dispo\ZasDispoBookingExport;
use Platform\Recruiting\Services\Zas\ZasCsvBuilder;

/** Log-Attrappe: der Abruf schreibt eine Logzeile je Uebergabe. */
class BookingExportLog
{
    /** @var list<array{0:string,1:array}> */
    public static array $zeilen = [];
    public function info(string $m, array $c = []): void { self::$zeilen[] = [$m, $c]; }
    public function warning(string $m, array $c = []): void { self::$zeilen[] = [$m, $c]; }
    public function error(string $m, array $c = []): void { self::$zeilen[] = [$m, $c]; }
}

/** Schalter-Attrappe: fester Einschalt-Zeitpunkt oder aus. */
class AustragenSchalterFest extends \Platform\Recruiting\Services\Zas\Dispo\Jobs\ZasAustragenSchalter
{
    public function __construct(public ?\Carbon\CarbonInterface $wert) {}
    public function ab(): ?\Carbon\CarbonInterface { return $this->wert; }
}

/**
 * Zusagen als Buchungen an ZAS (Spec 2026-10-30 §1–§3): Auswahlregeln je
 * Bedingung, Olafs Zeilenformat byteweise, Beanspruchen vor dem Liefern,
 * Schwester-Zusagen als eine Buchung, Freigabe fuer den erneuten Abruf.
 */
class ZasDispoBookingExportTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $container = Container::getInstance();
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setEventDispatcher(new Dispatcher($container));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        Model::unguard();
        Model::clearBootedModels();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        $container->instance('config', new ConfigRepository(['recruiting' => ['zas' => []]]));
        $own = dirname(__DIR__, 2);
        foreach ([
            'database/migrations/2026_05_20_000001_create_rec_employees_table.php',
            'database/migrations/2026_05_22_000001_add_personnel_number_to_rec_employees.php',
            'database/migrations/2026_10_21_000001_add_is_test_to_rec_employees.php',
            'database/migrations/2026_08_12_000001_create_rec_dispo_events_table.php',
            'database/migrations/2026_08_12_000002_create_rec_dispo_assignments_table.php',
            'database/migrations/2026_10_13_000001_create_rec_dispo_job_tables.php',
            'database/migrations/2026_10_20_000001_add_stati_to_rec_dispo_job_waves.php',
            'database/migrations/2026_10_27_000001_add_wellen_to_rec_dispo_job_tables.php',
            'database/migrations/2026_11_13_000001_add_versandweg_freigabe_to_rec_dispo_job_tables.php',
            'database/migrations/2026_10_13_000002_add_anlass_to_rec_dispo_job_requests.php',
            'database/migrations/2026_10_14_000001_add_bis_to_rec_dispo_job_shifts.php',
            'database/migrations/2026_10_29_000001_create_rec_dispo_bedarfe_table.php',
            'database/migrations/2026_10_29_000002_add_dispoposten_id_to_rec_dispo_job_shifts.php',
            'database/migrations/2026_10_30_000001_add_zas_exported_at_to_rec_dispo_job_offer_shifts.php',
            'database/migrations/2026_11_20_000001_add_ausgetragen_to_rec_dispo_job_offer_shifts.php',
            'database/migrations/2026_12_01_000001_add_zas_austragen_exported_at_to_rec_dispo_job_offer_shifts.php',
        ] as $rel) {
            (require $own . '/' . $rel)->up();
        }
    }

    public static function tearDownAfterClass(): void
    {
        Container::getInstance()->forgetInstance('config');
        Container::getInstance()->forgetInstance('log');
        Facade::clearResolvedInstances();
    }

    protected function setUp(): void
    {
        foreach (['rec_dispo_job_offer_shifts', 'rec_dispo_job_offers', 'rec_dispo_job_waves', 'rec_dispo_job_shifts', 'rec_dispo_job_requests', 'rec_dispo_events', 'rec_employees'] as $t) {
            Capsule::table($t)->delete();
        }
        BookingExportLog::$zeilen = [];
        Container::getInstance()->instance('log', new BookingExportLog());
        Facade::clearResolvedInstance('log');
        Container::getInstance()->instance('config', new ConfigRepository(['recruiting' => ['zas' => []]]));
        Facade::clearResolvedInstance('config');
    }

    private function ma(int $id, ?string $pnr, bool $test = false): int
    {
        Capsule::table('rec_employees')->insert([
            'id' => $id, 'uuid' => 'u-' . $id, 'team_id' => 3, 'first_name' => 'E' . $id, 'last_name' => 'M', 'is_active' => true,
            'personnel_number' => $pnr, 'is_test' => $test, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function anfrage(string $status = RecDispoJobRequest::STATUS_LAEUFT, int $team = 3): RecDispoJobRequest
    {
        $r = RecDispoJobRequest::create(['team_id' => $team, 'filial_nr' => 200, 'zeitraum_von' => '2026-10-20', 'zeitraum_bis' => '2099-11-17',
            'modus' => RecDispoJobRequest::MODUS_SAMMELN, 'status' => $status, 'created_by_user_id' => 1]);
        $r->waves()->create(['nr' => 1, 'ma_bloecke' => [200], 'gruppen' => ['0'], 'nur_passende_taetigkeit' => true]);

        return $r;
    }

    private function schicht(RecDispoJobRequest $r, RecDispoEvent $event, string $datum, ?string $posten = '121000'): RecDispoJobShift
    {
        return $r->shifts()->create(['rec_dispo_event_id' => $event->id, 'datum' => $datum, 'von' => '17:00', 'taetigkeit' => 'Zapfer', 'gesucht' => 5, 'dispoposten_id' => $posten]);
    }

    private function zusage(RecDispoJobShift $shift, int $emp, array $extra = []): RecDispoJobOfferShift
    {
        $r = $shift->request;
        $offer = RecDispoJobOffer::firstOrCreate(
            ['wave_id' => $r->waves()->first()->id, 'request_id' => $r->id, 'rec_employee_id' => $emp],
            ['anchor_employee_id' => $emp]
        );

        return $offer->shifts()->create($extra + ['shift_id' => $shift->id, 'accepted_at' => now()->subHour()]);
    }

    public function test_nur_zusagen_mit_posten_personalnummer_und_ohne_marker(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801', 'name' => 'Borussia']);
        $ohneRef = RecDispoEvent::create(['einsatz_ref' => '', 'name' => 'ohne Nummer']);
        $nurLeerzeichen = RecDispoEvent::create(['einsatz_ref' => '  ', 'name' => 'Leerzeichen']);
        $r = $this->anfrage(RecDispoJobRequest::STATUS_ABGESCHLOSSEN); // Anfrage-Status ist egal
        $morgen = now()->addDay()->toDateString();
        $gut = $this->schicht($r, $va, $morgen);
        $ohnePosten = $this->schicht($r, $va, $morgen, null);
        $leerPosten = $this->schicht($r, $va, $morgen, '');
        $leerzeichenPosten = $this->schicht($r, $va, $morgen, '   ');
        $vorbei = $this->schicht($r, $va, now()->subDay()->toDateString());
        $ohneRefSchicht = $this->schicht($r, $ohneRef, $morgen, '121001');
        $leerzeichenRefSchicht = $this->schicht($r, $nurLeerzeichen, $morgen, '121002');

        $this->ma(1, 'RG17502');
        $this->ma(2, '');
        $this->ma(3, null);
        $this->ma(4, 'RG99999', test: true);
        $this->ma(5, 'RG17533');
        $this->ma(6, 'RG17600');
        $this->ma(7, 'RG17700');
        $this->ma(8, 'RG17800');
        $this->ma(9, 'RG17900');
        $this->ma(10, '   ');
        $this->ma(11, '17502');          // ohne Firmenkennung: RG oder MA? bleibt Handarbeit
        $this->ma(12, ' RG17512 ');      // Leerzeichen drumherum sind ok

        $treffer = $this->zusage($gut, 1);
        $this->zusage($gut, 2);                                              // keine Personalnummer
        $this->zusage($gut, 3);                                              // Personalnummer null
        $this->zusage($gut, 4);                                              // Test-MA
        $this->zusage($gut, 5, ['zas_entered_at' => now()]);                 // von Hand eingetragen
        $this->zusage($gut, 6, ['zas_assignment_id' => 77]);                 // schon angekommen
        $this->zusage($gut, 7, ['zas_exported_at' => now()]);                // schon uebergeben
        $this->zusage($gut, 8, ['accepted_at' => null]);                     // nie zugesagt
        $this->zusage($gut, 9, ['declined_at' => now()]);                    // abgesagt
        $this->zusage($gut, 10);                                             // nur Leerzeichen
        $this->zusage($gut, 11);                                             // ohne Praefix
        $getrimmt = $this->zusage($gut, 12);
        $this->zusage($ohnePosten, 1);
        $this->zusage($leerPosten, 1);
        $this->zusage($leerzeichenPosten, 1);
        $this->zusage($vorbei, 1);
        $this->zusage($ohneRefSchicht, 1);
        $this->zusage($leerzeichenRefSchicht, 1);
        // Angebot auf einen Mitarbeiter, den es nicht (mehr) gibt.
        $this->zusage($gut, 999);

        $rows = (new ZasDispoBookingExport())->rows();

        $this->assertSame([
            ['id' => (int) $treffer->id, 'PNr' => 'RG17502', 'Projekt' => 'RG19801', 'Dispo' => '121000', 'VDatum' => now()->addDay()->format('d.m.Y'), 'ids' => [(int) $treffer->id]],
            ['id' => (int) $getrimmt->id, 'PNr' => 'RG17512', 'Projekt' => 'RG19801', 'Dispo' => '121000', 'VDatum' => now()->addDay()->format('d.m.Y'), 'ids' => [(int) $getrimmt->id]],
        ], $rows);
    }

    public function test_heute_zaehlt_noch_und_sortierung_projekt_datum_pnr(): void
    {
        $b = RecDispoEvent::create(['einsatz_ref' => 'RG19872']);
        $a = RecDispoEvent::create(['einsatz_ref' => 'RG19729']);
        $r = $this->anfrage();
        $this->ma(1, 'RG17970');
        $this->ma(2, 'RG16460');
        $heute = now()->toDateString();
        $uebermorgen = now()->addDays(2)->toDateString();
        $this->zusage($this->schicht($r, $b, $heute, '122087'), 1);
        $this->zusage($this->schicht($r, $a, $uebermorgen, '121001'), 1);
        $this->zusage($this->schicht($r, $a, $heute, '121000'), 1);
        $this->zusage($this->schicht($r, $a, $heute, '120999'), 2);

        $rows = (new ZasDispoBookingExport())->rows();

        $this->assertSame(
            ['RG19729|RG16460|120999', 'RG19729|RG17970|121000', 'RG19729|RG17970|121001', 'RG19872|RG17970|122087'],
            array_map(fn ($r) => $r['Projekt'] . '|' . $r['PNr'] . '|' . $r['Dispo'], $rows)
        );
        $this->assertSame(now()->format('d.m.Y'), $rows[0]['VDatum']);
    }

    public function test_einsatz_filter_und_team_grenze(): void
    {
        $a = RecDispoEvent::create(['einsatz_ref' => 'RG-A']);
        $b = RecDispoEvent::create(['einsatz_ref' => 'RG-B']);
        $r = $this->anfrage();
        $fremd = $this->anfrage(team: 9);
        $this->ma(1, 'RG1');
        // Posten-Nummern sind in ZAS eindeutig — je VA eine andere, sonst gaelte es als dieselbe Buchung.
        $this->zusage($this->schicht($r, $a, now()->addDay()->toDateString(), '100'), 1);
        $this->zusage($this->schicht($r, $b, now()->addDay()->toDateString(), '200'), 1);
        $this->zusage($this->schicht($fremd, $b, now()->addDays(2)->toDateString(), '555'), 1);

        $this->assertCount(3, (new ZasDispoBookingExport())->rows(), 'Ohne inbound_team_id: alle Teams.');
        $this->assertCount(3, (new ZasDispoBookingExport())->rows('  '));
        $rows = (new ZasDispoBookingExport())->rows('RG-B');
        $this->assertCount(2, $rows);
        $this->assertSame('RG-B', $rows[0]['Projekt']);
        $this->assertSame([], (new ZasDispoBookingExport())->rows('RG-C'));

        Container::getInstance()->instance('config', new ConfigRepository(['recruiting' => ['zas' => ['inbound_team_id' => 3]]]));
        Facade::clearResolvedInstance('config');
        $this->assertCount(2, (new ZasDispoBookingExport())->rows(), 'Mit inbound_team_id: nur das Dispo-Team.');
    }

    public function test_csv_bytes_wie_olafs_beispiel(): void
    {
        $rows = [
            ['id' => 1, 'ids' => [1], 'PNr' => 'RG17502', 'Projekt' => 'RG19801', 'Dispo' => '122910', 'VDatum' => '21.09.2026'],
            ['id' => 2, 'ids' => [2, 3], 'PNr' => 'RG17533', 'Projekt' => 'RG19801', 'Dispo' => '122910', 'VDatum' => '21.09.2026'],
        ];

        $csv = (new ZasDispoBookingExport())->csv($rows, new ZasCsvBuilder());

        $this->assertSame(
            "\xEF\xBB\xBF" . "PNr;Projekt;Dispo;VDatum;|;\n"
            . "RG17502;RG19801;122910;21.09.2026;;|;\n"
            . "RG17533;RG19801;122910;21.09.2026;;|;\n",
            $csv
        );
        $this->assertSame("\xEF\xBB\xBF" . "PNr;Projekt;Dispo;VDatum;|;\n", (new ZasDispoBookingExport())->csv([], new ZasCsvBuilder()));
    }

    public function test_beanspruchen_setzt_uebergeben_und_eingetragen_ohne_benutzer_und_nur_einmal(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801']);
        $r = $this->anfrage();
        $this->ma(1, 'RG1');
        $this->ma(2, 'RG2');
        $s = $this->schicht($r, $va, now()->addDays(3)->toDateString());
        $z1 = $this->zusage($s, 1);
        $z2 = $this->zusage($s, 2);
        $this->assertSame(2, DispoJobOffeneZusagen::count(3), 'Vorher: beide noch in ZAS einzutragen.');

        $export = new ZasDispoBookingExport();
        $ermittelt = $export->ermitteln();
        $this->assertCount(2, $ermittelt['rows']);
        $this->assertSame([], $ermittelt['abgedeckt']);

        // Zwischen Lesen und Beanspruchen setzt Sheran bei z2 den Haken von Hand.
        RecDispoJobOfferShift::query()->whereKey($z2->id)->update(['zas_entered_at' => '2026-10-30 09:00:00', 'zas_entered_by_user_id' => 42]);

        $geliefert = $export->beanspruchen($ermittelt);
        $this->assertSame([(int) $z1->id, (int) $z2->id], array_column($geliefert, 'id'));

        $z1->refresh();
        $z2->refresh();
        $this->assertNotNull($z1->zas_exported_at);
        $this->assertNotNull($z1->zas_entered_at, 'Uebergeben = in ZAS eingetragen (Spec §3).');
        $this->assertNull($z1->zas_entered_by_user_id, 'Automatik hat keinen Benutzer.');
        $this->assertNotNull($z2->zas_exported_at, 'Geliefert ist geliefert — auch wenn inzwischen der Haken von Hand kam.');
        $this->assertSame('2026-10-30 09:00:00', $z2->zas_entered_at->format('Y-m-d H:i:s'), 'Haken von Hand bleibt stehen.');
        $this->assertSame(42, (int) $z2->zas_entered_by_user_id);

        $this->assertSame([], $export->rows(), 'Zweiter Abruf liefert nichts mehr.');
        $this->assertSame([], $export->beanspruchen($ermittelt), 'Dieselbe Ermittlung nochmal beanspruchen liefert nichts.');
        $this->assertSame([], $export->beanspruchen(['rows' => [], 'abgedeckt' => []]));
        $this->assertSame(0, DispoJobOffeneZusagen::count(3), 'Uebergebene zaehlen nicht mehr als offen (Sidebar-Badge).');

        $this->assertCount(1, BookingExportLog::$zeilen, 'Eine Logzeile je Uebergabe, keine fuer leere Laeufe.');
        $this->assertSame([(int) $z1->id, (int) $z2->id], BookingExportLog::$zeilen[0][1]['ids']);
    }

    public function test_zwei_parallele_abrufe_liefern_jede_zeile_nur_einmal(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801']);
        $r = $this->anfrage();
        $this->ma(1, 'RG1');
        $this->ma(2, 'RG2');
        $s = $this->schicht($r, $va, now()->addDays(3)->toDateString());
        $this->zusage($s, 1);
        $this->zusage($s, 2);
        $export = new ZasDispoBookingExport();

        // Beide Abrufe lesen denselben Stand, bevor einer markiert hat.
        $abrufA = $export->ermitteln();
        $abrufB = $export->ermitteln();
        $this->assertCount(2, $abrufA['rows']);
        $this->assertCount(2, $abrufB['rows']);

        $geliefertA = $export->beanspruchen($abrufA);
        $geliefertB = $export->beanspruchen($abrufB);

        $this->assertCount(2, $geliefertA);
        $this->assertSame([], $geliefertB, 'Der zweite Abruf bekommt nichts, was der erste schon beansprucht hat.');
    }

    public function test_schwester_zusagen_sind_eine_buchung_und_abgedeckte_werden_nicht_geliefert(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801']);
        $tag = now()->addDays(3)->toDateString();
        $r1 = $this->anfrage();
        $r2 = $this->anfrage();
        $this->ma(1, 'RG1');
        $this->ma(2, 'RG2');
        // Dieselbe Schicht (VA, Tag, Posten) in zwei Anfragen; JobOffersZusage sagt beiden zu.
        $a = $this->zusage($this->schicht($r1, $va, $tag), 1);
        $b = $this->zusage($this->schicht($r2, $va, $tag), 1);
        // Person 2: in Anfrage 1 von Hand eingetragen, in Anfrage 2 noch ohne Haken -> nicht liefern (Dublette)!
        $this->zusage($this->schicht($r1, $va, $tag, '121001'), 2, ['zas_entered_at' => now()]);
        $c = $this->zusage($this->schicht($r2, $va, $tag, '121001'), 2);
        // Person 1 an einem anderen Tag: eigene Buchung.
        $d = $this->zusage($this->schicht($r2, $va, now()->addDays(4)->toDateString()), 1);

        $export = new ZasDispoBookingExport();
        $ermittelt = $export->ermitteln();

        $this->assertSame([(int) $a->id, (int) $d->id], array_column($ermittelt['rows'], 'id'));
        $this->assertSame([(int) $a->id, (int) $b->id], $ermittelt['rows'][0]['ids'], 'Schwester haengt an der fuehrenden Zeile.');
        $this->assertSame([(int) $c->id], $ermittelt['abgedeckt']);

        $geliefert = $export->beanspruchen($ermittelt);
        $this->assertCount(2, $geliefert);
        foreach ([$a, $b] as $z) {
            $z->refresh();
            $this->assertNotNull($z->zas_exported_at, 'Beide Schwestern sind uebergeben.');
            $this->assertNotNull($z->zas_entered_at);
        }
        $c->refresh();
        $this->assertNull($c->zas_exported_at, 'Abgedeckte Zeile wurde nicht geliefert.');
        $this->assertNotNull($c->zas_entered_at, 'Aber sie gilt als eingetragen (ist ueber die Schwester in ZAS).');
        $this->assertSame([], $export->rows());
    }

    public function test_haken_von_hand_wegnehmen_fuehrt_nicht_zur_zweiten_uebergabe(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801']);
        $r = $this->anfrage();
        $this->ma(1, 'RG1');
        $z = $this->zusage($this->schicht($r, $va, now()->addDays(3)->toDateString()), 1);
        $export = new ZasDispoBookingExport();
        $export->beanspruchen($export->ermitteln());

        RecDispoJobOfferShift::query()->whereKey($z->id)->update(['zas_entered_at' => null]);

        $this->assertSame([], $export->rows());
    }

    public function test_dry_run_erkennung(): void
    {
        $this->assertFalse(ZasDispoBookingExport::dryRun([]));
        $this->assertFalse(ZasDispoBookingExport::dryRun(['einsatz' => 'RG1']));
        $this->assertTrue(ZasDispoBookingExport::dryRun(['dry_run' => '']), '?dry_run ohne Wert ist ein Trockenlauf.');
        $this->assertTrue(ZasDispoBookingExport::dryRun(['dry_run' => null]));
        $this->assertTrue(ZasDispoBookingExport::dryRun(['dry_run' => '1']));
        $this->assertTrue(ZasDispoBookingExport::dryRun(['dry_run' => 'true']));
        $this->assertTrue(ZasDispoBookingExport::dryRun(['dry_run' => 'ja']));
        $this->assertTrue(ZasDispoBookingExport::dryRun(['dry_run' => ['1']]));
        foreach (['0', 'false', 'no', 'off', 'nein', ' FALSE '] as $nein) {
            $this->assertFalse(ZasDispoBookingExport::dryRun(['dry_run' => $nein]), $nein);
        }
    }

    public function test_freigeben_fuer_erneuten_abruf(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801']);
        $r = $this->anfrage();
        $r2 = $this->anfrage();
        $this->ma(1, 'RG1');
        $this->ma(2, 'RG2');
        $this->ma(3, 'RG3');
        $tag = now()->addDays(3)->toDateString();
        $s = $this->schicht($r, $va, $tag);
        $auto = $this->zusage($s, 1);
        $schwester = $this->zusage($this->schicht($r2, $va, $tag), 1);   // gleiche Buchung in der Schwester-Anfrage
        $hand = $this->zusage($s, 2);
        $angekommen = $this->zusage($s, 3);
        $export = new ZasDispoBookingExport();
        $export->beanspruchen($export->ermitteln());
        RecDispoJobOfferShift::query()->whereKey($hand->id)->update(['zas_entered_by_user_id' => 42]);
        RecDispoJobOfferShift::query()->whereKey($angekommen->id)->update(['zas_assignment_id' => 7]);
        $this->assertSame([], $export->rows());

        $this->assertSame(['rows' => [], 'uebersprungen' => [], 'freigegeben' => 0], DispoBuchungenErneutCommand::freigeben([], null, false), 'Ohne Eingrenzung passiert nichts.');

        $probe = DispoBuchungenErneutCommand::freigeben([], now()->subMinute()->format('Y-m-d H:i'), true);
        $this->assertSame([(int) $auto->id, (int) $schwester->id], array_column($probe['rows'], 'id'));
        $this->assertSame(
            [['id' => (int) $hand->id, 'grund' => 'Haken von Hand — steht in ZAS'], ['id' => (int) $angekommen->id, 'grund' => 'in ZAS angekommen']],
            $probe['uebersprungen'],
            'Hand-Haken und Angekommene werden nie freigegeben.'
        );
        $this->assertSame(0, $probe['freigegeben']);
        $this->assertSame([], $export->rows(), 'Probelauf schreibt nichts.');

        // Nur die fuehrende Zeile genannt: die Schwester kommt automatisch mit, sonst bliebe die Buchung belegt.
        $echt = DispoBuchungenErneutCommand::freigeben([(int) $auto->id, (int) $hand->id, (int) $angekommen->id], null, false);
        $this->assertSame([(int) $auto->id, (int) $schwester->id], array_column($echt['rows'], 'id'));
        $this->assertSame([false, true], array_column($echt['rows'], 'schwester'));
        $this->assertSame(2, $echt['freigegeben']);
        $auto->refresh();
        $schwester->refresh();
        $hand->refresh();
        $angekommen->refresh();
        $this->assertNull($auto->zas_exported_at);
        $this->assertNull($auto->zas_entered_at, 'Automatik-Haken geht mit weg.');
        $this->assertNull($schwester->zas_exported_at);
        $this->assertNotNull($hand->zas_exported_at, 'Haken von Hand: Zeile bleibt unangetastet.');
        $this->assertNotNull($hand->zas_entered_at);
        $this->assertNotNull($angekommen->zas_exported_at);

        $rows = $export->rows();
        $this->assertSame([(int) $auto->id], array_column($rows, 'id'), 'Die Buchung kommt als EINE Zeile wieder …');
        $this->assertSame([(int) $auto->id, (int) $schwester->id], $rows[0]['ids'], '… mit beiden Schwestern.');
    }

    public function test_belegte_buchung_zaehlt_nicht_wenn_die_schwester_abgesagt_ist(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801']);
        $tag = now()->addDays(3)->toDateString();
        $r1 = $this->anfrage();
        $r2 = $this->anfrage();
        $this->ma(1, 'RG1');
        $this->zusage($this->schicht($r1, $va, $tag), 1, ['zas_entered_at' => now(), 'declined_at' => now()]);
        $neu = $this->zusage($this->schicht($r2, $va, $tag), 1);

        $ermittelt = (new ZasDispoBookingExport())->ermitteln();

        $this->assertSame([(int) $neu->id], array_column($ermittelt['rows'], 'id'));
        $this->assertSame([], $ermittelt['abgedeckt']);
    }

    // ---- Austragen an ZAS (Olaf/Sebastian 01.12.2026) ----

    private function austragenExport(?\Carbon\CarbonInterface $ab = null): ZasDispoBookingExport
    {
        return new ZasDispoBookingExport(new AustragenSchalterFest($ab ?? now()->subDays(2)));
    }

    /** Zusage, die schon in ZAS steht, danach ausgetragen (wie DispoJobZusageAustragen::ausfuehren). */
    private function ausgetragen(RecDispoJobShift $shift, int $emp, array $zas = ['zas_exported_at' => null], ?string $am = null): RecDispoJobOfferShift
    {
        $am ??= now()->subHour()->toDateTimeString();
        $zas = $zas === ['zas_exported_at' => null] ? ['zas_exported_at' => now()->subDay(), 'zas_entered_at' => now()->subDay()] : $zas;

        return $this->zusage($shift, $emp, $zas + [
            'accepted_at' => null, 'ausgetragen_zusage_at' => now()->subDays(2),
            'declined_at' => $am, 'declined_reason' => 'ausgetragen',
        ]);
    }

    /** Olaf 01.12.2026: „Kannst Du die neue Spalte schon mal leer anhängen?“ — Spalte immer da, 1 nur mit Schalter. */
    public function test_austragen_ohne_schalter_kommt_nie_aber_spalte_steht_leer_in_der_datei(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801', 'name' => 'Borussia']);
        $s = $this->schicht($this->anfrage(), $va, now()->addDay()->toDateString());
        $this->ausgetragen($s, $this->ma(1, 'RG1'));

        $aus = new ZasDispoBookingExport(new AustragenSchalterFest(null));
        $ermittelt = $aus->ermitteln();
        $this->assertSame([], $ermittelt['rows']);
        $this->assertTrue($ermittelt['mit_austragen']);
        $this->assertSame("\xEF\xBB\xBF" . "PNr;Projekt;Dispo;VDatum;Austragen;|;\n", $aus->csv([], new ZasCsvBuilder(), $ermittelt['mit_austragen']));

        // Eine normale Buchung ohne Schalter: Austragen-Zelle leer
        $this->zusage($s, $this->ma(2, 'RG2'));
        $ermittelt = $aus->ermitteln();
        $d = now()->addDay()->format('d.m.Y');
        $this->assertSame(
            "\xEF\xBB\xBF" . "PNr;Projekt;Dispo;VDatum;Austragen;|;\n" . "RG2;RG19801;121000;{$d};;;|;\n",
            $aus->csv($ermittelt['rows'], new ZasCsvBuilder(), $ermittelt['mit_austragen'])
        );
    }

    public function test_austragen_zeile_byteweise_neben_einer_buchung(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801', 'name' => 'Borussia']);
        $r = $this->anfrage();
        $tag = now()->addDays(3);
        $s = $this->schicht($r, $va, $tag->toDateString());
        $this->zusage($s, $this->ma(1, 'RG1'));
        $this->ausgetragen($s, $this->ma(2, 'RG2'));

        $x = $this->austragenExport();
        $ermittelt = $x->ermitteln();
        $this->assertTrue($ermittelt['mit_austragen']);
        $d = $tag->format('d.m.Y');
        $this->assertSame(
            "\xEF\xBB\xBF" . "PNr;Projekt;Dispo;VDatum;Austragen;|;\n"
            . "RG1;RG19801;121000;{$d};;;|;\n"
            . "RG2;RG19801;121000;{$d};1;;|;\n",
            $x->csv($ermittelt['rows'], new ZasCsvBuilder(), true)
        );
    }

    public function test_austragen_nur_was_zas_hat_nach_dem_einschalten_und_nicht_fuer_vergangene_tage(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801', 'name' => 'Borussia']);
        $r = $this->anfrage();
        $morgen = $this->schicht($r, $va, now()->addDay()->toDateString(), '1');
        $heute = $this->schicht($r, $va, now()->toDateString(), '2');
        $gestern = $this->schicht($r, $va, now()->subDay()->toDateString(), '3');

        $this->ausgetragen($morgen, $this->ma(1, 'RG1'));                                          // übergeben → ja
        $this->ausgetragen($morgen, $this->ma(2, 'RG2'), ['zas_entered_at' => now(), 'zas_entered_by_user_id' => 5]); // Haken von Hand → ja
        $this->ausgetragen($morgen, $this->ma(3, 'RG3'), ['zas_assignment_id' => 77]);            // angekommen → ja
        $this->ausgetragen($morgen, $this->ma(4, 'RG4'), []);                                      // nie in ZAS → nein
        $this->ausgetragen($morgen, $this->ma(5, 'RG5'), ['zas_exported_at' => now()->subDays(9)], now()->subDays(5)->toDateTimeString()); // vor dem Einschalten → nein
        $this->ausgetragen($heute, $this->ma(6, 'RG6'));                                           // heute für heute → ja
        $this->ausgetragen($gestern, $this->ma(7, 'RG7'));                                         // Tag vor der Austragung → nein
        $this->ausgetragen($gestern, $this->ma(8, 'RG8'), ['zas_exported_at' => now()->subDays(3)], now()->subDays(2)->addMinute()->toDateTimeString()); // vor dem Tag ausgetragen, Tag aber vorbei → nein (Review 01.12.)
        $this->zusage($morgen, $this->ma(11, 'RG11'), ['zas_exported_at' => now()->subDay(), 'accepted_at' => null, 'declined_at' => now()->subHour(),
            'declined_reason' => 'ausgetragen', 'declined_note' => \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusageAustragen::NOTIZ_ABSAGE]); // über Absage auf der VA-Seite → nein
        $this->ausgetragen($morgen, $this->ma(9, 'RG9'), ['zas_exported_at' => now(), 'zas_austragen_exported_at' => now()]); // 1 schon raus → nein
        $this->ausgetragen($morgen, $this->ma(10, 'RG10', true));                                  // Testperson → nein

        $rows = $this->austragenExport(now()->subDays(3))->ermitteln()['rows'];
        $pnr = array_column($rows, 'PNr');
        sort($pnr);
        $this->assertSame(['RG1', 'RG2', 'RG3', 'RG6'], $pnr);
        $this->assertSame(['1'], array_values(array_unique(array_column($rows, 'Austragen'))));
    }

    public function test_wieder_zugesagt_keine_eins_und_keine_dublette(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801', 'name' => 'Borussia']);
        $s1 = $this->schicht($this->anfrage(), $va, now()->addDay()->toDateString());
        $s2 = $this->schicht($this->anfrage(), $va, now()->addDay()->toDateString()); // dieselbe Buchung in einer zweiten Anfrage
        $alt = $this->ausgetragen($s1, $this->ma(1, 'RG1'));
        $neu = $this->zusage($s2, 1);

        $x = $this->austragenExport();
        $ermittelt = $x->ermitteln();
        $this->assertSame([], $ermittelt['rows'], 'ZAS behält die Buchung: weder 1 noch zweite Buchung');
        $this->assertSame([(int) $neu->id], $ermittelt['abgedeckt']);
        $x->beanspruchen($ermittelt);
        $this->assertNotNull(RecDispoJobOfferShift::find($neu->id)->zas_entered_at, 'neue Zusage gilt als eingetragen');
        $this->assertNull(RecDispoJobOfferShift::find($alt->id)->zas_austragen_exported_at);

        // Später wird auch die neue ausgetragen: jetzt geht genau eine 1 raus, für beide Zeilen
        RecDispoJobOfferShift::find($neu->id)->update(['accepted_at' => null, 'declined_at' => now(), 'declined_reason' => 'ausgetragen']);
        $rows = $x->ermitteln()['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame([(int) $alt->id, (int) $neu->id], $rows[0]['ids']);
    }

    public function test_austragen_genau_einmal_und_ruecknahme_vor_dem_abholen_gewinnt(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801', 'name' => 'Borussia']);
        $s = $this->schicht($this->anfrage(), $va, now()->addDay()->toDateString());
        $a = $this->ausgetragen($s, $this->ma(1, 'RG1'));
        $b = $this->ausgetragen($s, $this->ma(2, 'RG2'));
        $x = $this->austragenExport();

        $stand = $x->ermitteln();
        $this->assertNull(RecDispoJobOfferShift::find($a->id)->zas_austragen_exported_at, 'Trockenlauf markiert nichts');
        // B wird zurückgenommen, bevor der Abruf beansprucht
        RecDispoJobOfferShift::find($b->id)->update(['accepted_at' => now(), 'declined_at' => null, 'declined_reason' => null]);

        $geliefert = $x->beanspruchen($stand);
        $this->assertSame(['RG1'], array_column($geliefert, 'PNr'));
        $this->assertNotNull(RecDispoJobOfferShift::find($a->id)->zas_austragen_exported_at);
        $this->assertNull(RecDispoJobOfferShift::find($b->id)->zas_austragen_exported_at);
        $this->assertSame([], $x->beanspruchen($stand), 'zweiter Abruf mit demselben Stand liefert nichts');
        $this->assertSame([], $x->ermitteln()['rows']);

        $log = BookingExportLog::$zeilen[0][1];
        $this->assertSame([], $log['ids'], 'Austragungen nie in `ids` (Eingabe für dispo-buchungen-erneut)');
        $this->assertSame([(int) $a->id], $log['ausgetragen']);
    }

    public function test_austragen_nicht_wenn_zwischen_ermitteln_und_abholen_wieder_zugesagt(): void
    {
        $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801', 'name' => 'Borussia']);
        $s1 = $this->schicht($this->anfrage(), $va, now()->addDay()->toDateString());
        $s2 = $this->schicht($this->anfrage(), $va, now()->addDay()->toDateString());
        $a = $this->ausgetragen($s1, $this->ma(1, 'RG1'));
        $x = $this->austragenExport();
        $stand = $x->ermitteln();
        $this->assertCount(1, $stand['rows']);

        $this->zusage($s2, 1, ['zas_exported_at' => now()]); // dieselbe Buchung steht wieder

        $this->assertSame([], $x->beanspruchen($stand), 'keine 1: ZAS soll die Buchung behalten');
        $this->assertNull(RecDispoJobOfferShift::find($a->id)->zas_austragen_exported_at);
    }

    public function test_hinweis_nach_dem_austragen_nutzt_dieselbe_regel_wie_der_abruf(): void
    {
        $container = \Illuminate\Container\Container::getInstance();
        $container->instance(\Platform\Recruiting\Services\Zas\Dispo\Jobs\ZasAustragenSchalter::class, new AustragenSchalterFest(now()->subDay()));
        try {
            $va = RecDispoEvent::create(['einsatz_ref' => 'RG19801', 'name' => 'Borussia']);
            $r = $this->anfrage();
            $mitPosten = $this->schicht($r, $va, now()->addDays(2)->toDateString(), '5');
            $ohnePosten = $this->schicht($r, $va, now()->addDays(3)->toDateString(), null);
            $gut = $this->zusage($mitPosten, $this->ma(1, 'RG1'), ['zas_exported_at' => now()]);
            $haken = $this->zusage($ohnePosten, $this->ma(2, 'RG2'), ['zas_entered_at' => now(), 'zas_entered_by_user_id' => 3]);
            $ohneNr = $this->zusage($mitPosten, $this->ma(3, '4711'), ['zas_entered_at' => now(), 'zas_entered_by_user_id' => 3]);

            $erg = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusageAustragen::ausfuehren($r, (int) $gut->id, 1);
            $this->assertTrue($erg['automatisch']);
            $this->assertSame(['RG1'], array_column($this->austragenExport(now()->subDay())->ermitteln()['rows'], 'PNr'), '… und geht wirklich raus');

            foreach ([$haken, $ohneNr] as $z) {
                $e = \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusageAustragen::ausfuehren($r, (int) $z->id, 1);
                $this->assertTrue($e['in_zas']);
                $this->assertFalse($e['automatisch'], 'ohne Posten bzw. ohne RG/MA geht keine 1 raus → Hinweis „bitte dort auch austragen“');
                $this->assertSame(\Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusageAustragen::IN_ZAS_TEXT, \Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZusageAustragen::zasHinweis($e));
            }
        } finally {
            $container->forgetInstance(\Platform\Recruiting\Services\Zas\Dispo\Jobs\ZasAustragenSchalter::class);
        }
    }
}

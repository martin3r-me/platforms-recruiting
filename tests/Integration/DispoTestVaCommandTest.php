<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Console\Commands\DispoTestVaCommand;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoEvent;

/**
 * recruiting:dispo-test-va — bucht einen (Test-)MA in eine Test-VA fuer den
 * Bestaetigungs-Flow. Getestet wird die reine Logik (createTestVa/removeTestVa)
 * auf den zwei Dispo-Tabellen (kein rec_employees noetig — MA-ID wird als int
 * uebergeben). Muster wie DispoResetCommandTest (Capsule/SQLite, kein Testbench).
 */
class DispoTestVaCommandTest extends TestCase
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

        $own = dirname(__DIR__, 2);
        // Volle Dispo-Spalten-Kette (Event+Assignment), damit das In-Memory-
        // Schema dem Prod-Stand entspricht (ansprechpartner/individual_note/
        // confirmation-Felder etc. kamen per spaeterer Migration).
        foreach ([
            'database/migrations/2026_08_12_000001_create_rec_dispo_events_table.php',
            'database/migrations/2026_08_12_000002_create_rec_dispo_assignments_table.php',
            'database/migrations/2026_08_14_000001_add_confirmation_fields_to_rec_dispo_assignments.php',
            'database/migrations/2026_08_14_000002_add_vorlauf_minuten_to_rec_dispo_events.php',
            'database/migrations/2026_08_19_000001_add_ansprechpartner_to_rec_dispo_events.php',
            'database/migrations/2026_08_20_000001_add_filiale_to_rec_dispo_events.php',
            'database/migrations/2026_08_20_000002_add_individual_note_to_rec_dispo_assignments.php',
            'database/migrations/2026_08_21_000001_add_filial_nr_to_rec_dispo_events.php',
            'database/migrations/2026_08_24_000002_add_escalation_fields_to_rec_dispo_assignments.php',
            'database/migrations/2026_08_24_000003_add_alarm_message_id_to_rec_dispo_events.php',
            'database/migrations/2026_08_28_000002_add_reconfirm_fields_to_rec_dispo_assignments.php',
            'database/migrations/2026_12_10_000001_add_ist_test_to_rec_dispo_events.php',
        ] as $relative) {
            $path = $own . '/' . $relative;
            if (!file_exists($path)) {
                throw new \RuntimeException("Migration fehlt: {$path}");
            }
            (require $path)->up();
        }
    }

    public static function tearDownAfterClass(): void
    {
        Facade::clearResolvedInstances();
    }

    protected function setUp(): void
    {
        Capsule::table('rec_dispo_assignments')->delete();
        Capsule::table('rec_dispo_events')->delete();
    }

    private function command(): DispoTestVaCommand
    {
        return new DispoTestVaCommand();
    }

    public function test_single_day_creates_one_bookable_assignment(): void
    {
        $result = $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA');

        $this->assertSame(1, RecDispoEvent::count());
        $this->assertSame(1, RecDispoAssignment::count());
        $this->assertSame($result['days'], 1);

        $event = RecDispoEvent::first();
        $this->assertSame('TEST-VA', $event->einsatz_ref);
        $this->assertSame(30, (int) $event->vorlauf_minuten);
        $this->assertNotEmpty($event->venue_text);
        $this->assertNotEmpty($event->dresscode);

        $assignment = RecDispoAssignment::first();
        $this->assertSame(RecDispoAssignment::STATUS_AUFTRAG, (int) $assignment->status_id);
        $this->assertSame(42, (int) $assignment->rec_employee_id);
        $this->assertNull($assignment->missing_since);
        $this->assertNull($assignment->deletion_marked_at);
        $this->assertNull($assignment->confirmed_at);
        $this->assertNull($assignment->reminder_sent_at);
        // ab morgen -> immer >= heute
        $this->assertGreaterThanOrEqual(now()->toDateString(), $assignment->datum->toDateString());
    }

    public function test_multi_day_creates_one_assignment_per_day_with_note_on_first(): void
    {
        $result = $this->command()->createTestVa(7, 'RG7', 3, 'TEST-VA');

        $this->assertSame(3, RecDispoAssignment::count());
        $this->assertSame(3, $result['days']);

        $days = RecDispoAssignment::query()->orderBy('datum')->get();
        $this->assertNotNull($days[0]->individual_note);
        $this->assertNull($days[1]->individual_note);
        $this->assertNull($days[2]->individual_note);
        // Datumsfolge lueckenlos
        $this->assertSame(
            $days[0]->datum->copy()->addDay()->toDateString(),
            $days[1]->datum->toDateString()
        );
    }

    public function test_rerun_is_idempotent_no_duplicate_bookings(): void
    {
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA');
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA');

        $this->assertSame(1, RecDispoEvent::count());
        $this->assertSame(1, RecDispoAssignment::count());
    }

    public function test_second_employee_in_same_va_keeps_both(): void
    {
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA');
        $this->command()->createTestVa(43, 'RG43', 1, 'TEST-VA');

        $this->assertSame(1, RecDispoEvent::count());
        $this->assertSame(2, RecDispoAssignment::count());
    }

    public function test_remove_deletes_event_and_its_assignments(): void
    {
        $this->command()->createTestVa(42, 'RG42', 3, 'TEST-VA');

        $removed = $this->command()->removeTestVa('TEST-VA');

        $this->assertSame(['events' => 1, 'assignments' => 3], $removed);
        $this->assertSame(0, RecDispoEvent::count());
        $this->assertSame(0, RecDispoAssignment::count());
    }

    public function test_remove_unknown_ref_is_noop(): void
    {
        $removed = $this->command()->removeTestVa('NOPE');

        $this->assertSame(['events' => 0, 'assignments' => 0], $removed);
    }

    public function test_taetigkeit_parameter_is_written(): void
    {
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA', 'Teamleitung');
        $this->assertSame('Teamleitung', RecDispoAssignment::first()->taetigkeit);
    }

    /**
     * Rebestaetigungs-Test (Runde 4, #2): eine bereits bestaetigte Test-Buchung
     * bekommt beim naechsten Lauf mit --von eine geaenderte Zeit -> derselbe
     * Weg wie der echte Import (DispoReconfirmMarker) setzt confirmed_at zurueck
     * und markiert reconfirm_required_at. Upsert statt delete+create: die
     * Bestaetigung des ersten Laufs muss ueberhaupt erst stehen bleiben koennen.
     */
    public function test_rerun_with_von_override_resets_confirmation_and_marks_reconfirm(): void
    {
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA');

        $assignment = RecDispoAssignment::first();
        $assignment->update([
            'confirmed_at'    => now(),
            'confirmed_datum' => $assignment->datum,
            'confirmed_von'   => $assignment->von,
            'confirmed_bis'   => $assignment->bis,
        ]);

        $result = $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA', 'Service', '16:30');

        $this->assertSame(1, RecDispoAssignment::count());
        $this->assertSame(1, $result['reconfirm_marked']);

        $fresh = RecDispoAssignment::first();
        $this->assertSame('16:30', $fresh->von);
        $this->assertNull($fresh->confirmed_at);
        $this->assertNotNull($fresh->reconfirm_required_at);
        $this->assertSame($assignment->id, $fresh->id);
    }

    // --- Festes Test-Kennzeichen (Sebastian 10.12.2026) ---

    public function test_test_va_traegt_das_kennzeichen(): void
    {
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA');

        $this->assertTrue((bool) RecDispoEvent::first()->ist_test);
        $this->assertSame(1, RecDispoEvent::testIds()->count());
    }

    public function test_alte_test_va_ohne_kennzeichen_bekommt_es_beim_naechsten_lauf(): void
    {
        // Vor dem Kennzeichen angelegt (wie #2247 auf Prod): Name „TEST — …“, ist_test = 0.
        Capsule::table('rec_dispo_events')->insert(['uuid' => 'u-alt', 'einsatz_ref' => 'TEST-VA', 'name' => 'TEST — Dispo-Bestaetigung', 'ist_test' => 0]);

        $this->assertFalse($this->command()->istEchteVeranstaltung('TEST-VA'));
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA');

        $this->assertSame(1, RecDispoEvent::count());
        $this->assertTrue((bool) RecDispoEvent::first()->ist_test);
    }

    public function test_echte_veranstaltung_wird_nie_zur_test_va(): void
    {
        Capsule::table('rec_dispo_events')->insert(['uuid' => 'u-echt', 'einsatz_ref' => 'RG20329', 'name' => 'Stolzenhoff Siegburg', 'ist_test' => 0]);

        $this->assertTrue($this->command()->istEchteVeranstaltung('RG20329'));
        try {
            $this->command()->createTestVa(42, 'RG42', 1, 'RG20329');
            $this->fail('echte Veranstaltung wurde angefasst');
        } catch (\InvalidArgumentException) {
        }

        $echt = RecDispoEvent::first();
        $this->assertFalse((bool) $echt->ist_test);
        $this->assertSame('Stolzenhoff Siegburg', $echt->name);
        $this->assertSame(0, RecDispoAssignment::count());
    }

    public function test_remove_loescht_keine_echte_veranstaltung(): void
    {
        Capsule::table('rec_dispo_events')->insert(['id' => 5, 'uuid' => 'u-echt', 'einsatz_ref' => 'RG20329', 'name' => 'Stolzenhoff Siegburg', 'ist_test' => 0]);
        Capsule::table('rec_dispo_assignments')->insert(['uuid' => 'a-echt', 'rec_dispo_event_id' => 5, 'ds_ref' => '777', 'pnr_raw' => 'RG1', 'datum' => now()->toDateString(), 'status_id' => 2]);

        $removed = $this->command()->removeTestVa('RG20329');

        $this->assertSame(['events' => 0, 'assignments' => 0], $removed);
        $this->assertSame(1, RecDispoEvent::count());
        $this->assertSame(1, RecDispoAssignment::count());
    }

    public function test_datum_und_zeiten_fuer_tag_1_waehlbar(): void
    {
        $heute = now()->toDateString();
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA', 'Service', '14:00', '18:30', $heute);

        $a = RecDispoAssignment::first();
        $this->assertSame($heute, $a->datum->toDateString());
        $this->assertSame('14:00', $a->von);
        $this->assertSame('18:30', $a->bis);
        $this->assertSame($heute, RecDispoEvent::first()->starts_on->toDateString());
    }

    // --- Review 10.12.2026 ---

    /** Platzhalter aus dem Import (nur {Dispo}, kein {Dispo2}) haben keinen Namen — sie sind trotzdem echt. */
    public function test_veranstaltung_ohne_namen_gilt_als_echt(): void
    {
        Capsule::table('rec_dispo_events')->insert(['id' => 6, 'uuid' => 'u-null', 'einsatz_ref' => 'TEST-ZAS', 'name' => null, 'ist_test' => 0]);
        Capsule::table('rec_dispo_assignments')->insert(['uuid' => 'a-null', 'rec_dispo_event_id' => 6, 'ds_ref' => '778', 'pnr_raw' => 'RG1', 'datum' => now()->toDateString(), 'status_id' => 2]);

        $this->assertTrue($this->command()->istEchteVeranstaltung('TEST-ZAS'));
        $this->assertSame(['events' => 0, 'assignments' => 0], $this->command()->removeTestVa('TEST-ZAS'));
        $this->assertSame(1, RecDispoEvent::count());
    }

    /** Eine Nummer, die ZAS vergeben koennte (heute oder spaeter), wird nie zur Test-VA — auch wenn es sie noch nicht gibt. */
    public function test_ref_muss_mit_test_beginnen(): void
    {
        $this->assertTrue($this->command()->istEchteVeranstaltung('RG20999'));
        $this->assertTrue($this->command()->istEchteVeranstaltung('test-va'), 'Gross-/Kleinschreibung zaehlt');
        $this->assertFalse($this->command()->istEchteVeranstaltung('TEST-VA'));
        $this->assertFalse($this->command()->istEchteVeranstaltung('TEST-2'));

        try {
            $this->command()->createTestVa(42, 'RG42', 1, 'RG20999');
            $this->fail('fremde Nummer wurde zur Test-VA');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame(0, RecDispoEvent::count());
    }

    /** --remove nimmt gestempelte Zeiten, ihren Verlauf und die Waesche der Test-Einbuchungen mit — fremde bleiben. */
    public function test_remove_raeumt_zeiten_und_waesche_mit_ab(): void
    {
        $schema = Capsule::schema();
        foreach (['rec_zeit_verlauf', 'rec_zeit_waesche', 'rec_zeit_eintraege'] as $t) {
            $schema->dropIfExists($t);
        }
        $schema->create('rec_zeit_eintraege', function ($t) { $t->increments('id'); $t->string('bezug_typ'); $t->unsignedBigInteger('bezug_id'); });
        $schema->create('rec_zeit_verlauf', function ($t) { $t->increments('id'); $t->unsignedBigInteger('rec_zeit_eintrag_id'); });
        $schema->create('rec_zeit_waesche', function ($t) { $t->increments('id'); $t->unsignedBigInteger('rec_dispo_assignment_id'); });

        $r = $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA');
        $a = $r['assignment_ids'][0];
        $fremd = 99999;
        $z = Capsule::table('rec_zeit_eintraege')->insertGetId(['bezug_typ' => 'rec_dispo_assignment', 'bezug_id' => $a]);
        $zFremd = Capsule::table('rec_zeit_eintraege')->insertGetId(['bezug_typ' => 'rec_dispo_assignment', 'bezug_id' => $fremd]);
        $zAndererTyp = Capsule::table('rec_zeit_eintraege')->insertGetId(['bezug_typ' => 'anderes', 'bezug_id' => $a]);
        Capsule::table('rec_zeit_verlauf')->insert([['rec_zeit_eintrag_id' => $z], ['rec_zeit_eintrag_id' => $zFremd]]);
        Capsule::table('rec_zeit_waesche')->insert([['rec_dispo_assignment_id' => $a], ['rec_dispo_assignment_id' => $fremd]]);

        try {
            $this->command()->removeTestVa('TEST-VA');

            $this->assertSame([$zFremd, $zAndererTyp], Capsule::table('rec_zeit_eintraege')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all());
            $this->assertSame([$zFremd], Capsule::table('rec_zeit_verlauf')->pluck('rec_zeit_eintrag_id')->map(fn ($i) => (int) $i)->all());
            $this->assertSame([$fremd], Capsule::table('rec_zeit_waesche')->pluck('rec_dispo_assignment_id')->map(fn ($i) => (int) $i)->all());
        } finally {
            foreach (['rec_zeit_verlauf', 'rec_zeit_waesche', 'rec_zeit_eintraege'] as $t) {
                $schema->dropIfExists($t);
            }
        }
    }

    /** --bestaetigt: das Portal zeigt einen Einsatz erst, wenn er angeschrieben oder bestaetigt ist (Kunde 01.09.). */
    public function test_bestaetigt_schreibt_dieselben_felder_wie_der_klick(): void
    {
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA');
        $this->assertNull(RecDispoAssignment::first()->confirmed_at, 'Vorflug: ohne den Zusatz bleibt die Einbuchung offen');

        $heute = now()->toDateString();
        $this->command()->createTestVa(42, 'RG42', 1, 'TEST-VA', 'Service', '14:00', '18:00', $heute, true);

        $a = RecDispoAssignment::first();
        $this->assertNotNull($a->confirmed_at);
        $this->assertSame($heute, \Illuminate\Support\Carbon::parse($a->confirmed_datum)->toDateString());
        $this->assertSame(['14:00', '18:00'], [$a->confirmed_von, $a->confirmed_bis]);
        $this->assertNull($a->reconfirm_required_at);
    }
}

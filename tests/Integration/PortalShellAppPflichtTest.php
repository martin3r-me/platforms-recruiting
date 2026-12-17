<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\Public\PortalShell;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Psr\Log\NullLogger;

/**
 * Portal als App (Baustein D), Server-Seite der PortalShell: der Stand kommt vom Server (gesperrte
 * Eigenschaft), die Seite meldet „läuft als App“ und „Trotzdem weiter im Browser“ — nur mit gültiger
 * Sitzung, und nie für eine andere Person.
 */
final class PortalShellAppPflichtTest extends TestCase
{
    private Capsule $capsule;

    protected function setUp(): void
    {
        parent::setUp();
        $container = Container::getInstance();
        $this->capsule = new Capsule($container);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->capsule->setEventDispatcher(new Dispatcher($container));
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();
        Model::clearBootedModels();
        $container->instance('db', $this->capsule->getDatabaseManager());
        $container->instance('db.schema', $this->capsule->getConnection()->getSchemaBuilder());
        $container->instance('log', new NullLogger());
        $container->instance('session', new Store('test', new ArraySessionHandler(60)));
        $container->instance(ZeitSchalter::class, new class extends ZeitSchalter {
            public function teamId(): int
            {
                return 3;
            }
        });
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();

        $own = dirname(__DIR__, 2);
        (require $own . '/database/migrations/2026_02_09_000008_create_rec_applicant_settings_table.php')->up();
        (require $own . '/database/migrations/2026_12_17_000004_create_rec_portal_app_tables.php')->up();
        $this->capsule->schema()->create('rec_employees', function ($t) {
            $t->increments('id');
            $t->integer('team_id')->nullable();
            $t->string('uuid', 64)->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('person_key', 64)->nullable();
            $t->integer('rec_person_id')->nullable();
            $t->string('phone', 40)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamp('portal_locked_at')->nullable();
            $t->timestamp('portal_v2_since')->nullable();
            $t->timestamp('portal_tour_freigegeben_at')->nullable();
            $t->timestamp('portal_tour_gesehen_at')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        $this->capsule->schema()->create('rec_persons', function ($t) {
            $t->increments('id');
            $t->timestamp('sitzungen_ungueltig_ab')->nullable();
        });
        $this->schalter(true);
    }

    protected function tearDown(): void
    {
        TestPortalSitzung::aufraeumen();
        $container = Container::getInstance();
        foreach (['log', 'session', ZeitSchalter::class] as $k) {
            $container->forgetInstance($k);
            unset($container[$k]);
        }
        unset($container[\Livewire\Mechanisms\DataStore::class]);
        Facade::clearResolvedInstances();
        Model::unsetConnectionResolver();
        Model::clearBootedModels();
        parent::tearDown();
    }

    private function schalter(bool $an): void
    {
        DB::table('rec_applicant_settings')->delete();
        DB::table('rec_applicant_settings')->insert(['team_id' => 3, 'settings' => json_encode(['portal_app_pflicht' => $an])]);
    }

    private function ma(array $attr = []): int
    {
        return (int) DB::table('rec_employees')->insertGetId(array_merge([
            'team_id' => 3, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true,
            'portal_v2_since' => '2026-10-29 08:00:00',
        ], $attr));
    }

    private function shell(int $id): PortalShell
    {
        $s = new PortalShell();
        $s->employeeId = $id;
        $s->state = 'verified';

        return $s;
    }

    private function identitaetLaden(PortalShell $s, int $id): void
    {
        (new \ReflectionMethod(PortalShell::class, 'identitaetLaden'))->invoke($s, RecEmployee::find($id));
    }

    public function test_stand_ist_gesperrt_und_per_vorgabe_aus(): void
    {
        $this->assertSame('aus', (new PortalShell())->appPflicht);
        $attribute = (new \ReflectionProperty(PortalShell::class, 'appPflicht'))->getAttributes(\Livewire\Attributes\Locked::class);
        $this->assertCount(1, $attribute, 'der Browser darf den Stand nicht setzen');
    }

    public function test_anmeldung_setzt_den_stand(): void
    {
        $id = $this->ma();
        $s = new PortalShell();
        $this->identitaetLaden($s, $id);
        $this->assertSame('pflicht', $s->appPflicht);

        $this->schalter(false);
        $s = new PortalShell();
        $this->identitaetLaden($s, $id);
        $this->assertSame('aus', $s->appPflicht);
    }

    public function test_app_der_schwester_anstellung_ergibt_den_hinweis(): void
    {
        $rg = $this->ma(['rec_person_id' => 5]);
        $ma = $this->ma(['rec_person_id' => 5]);
        TestPortalSitzung::oeffne($ma);
        $this->shell($ma)->appStand(true, 'offen');

        $s = new PortalShell();
        $this->identitaetLaden($s, $rg);

        $this->assertSame('hinweis', $s->appPflicht);
    }

    public function test_app_stand_nur_mit_gueltiger_sitzung(): void
    {
        $id = $this->ma();
        $s = $this->shell($id);

        $s->appStand(true, 'an');

        $this->assertSame(0, DB::table('rec_portal_app_stand')->count());
        $this->assertSame('unverified', $s->state);
    }

    public function test_app_stand_merkt_sich_die_app_und_die_benachrichtigungen(): void
    {
        $id = $this->ma();
        TestPortalSitzung::oeffne($id);

        $this->shell($id)->appStand(true, 'abgelehnt');

        $z = DB::table('rec_portal_app_stand')->sole();
        $this->assertSame($id, (int) $z->rec_employee_id);
        $this->assertSame(3, (int) $z->team_id);
        $this->assertSame('abgelehnt', $z->push_stand);
    }

    public function test_geht_bei_mir_nicht_speichert_und_befreit_nach_dem_dritten_mal(): void
    {
        $id = $this->ma();
        TestPortalSitzung::oeffne($id);

        $this->assertTrue($this->shell($id)->appGehtNicht('kein_handy', 'android'));

        $m = DB::table('rec_portal_app_meldungen')->sole();
        $this->assertSame('kein_handy', $m->grund);
        $this->assertSame('android', $m->geraet);
        $this->assertSame($id, (int) $m->rec_employee_id);

        $s = new PortalShell();
        $this->identitaetLaden($s, $id);
        $this->assertSame('frei', $s->appPflicht);
    }

    public function test_geht_bei_mir_nicht_ohne_sitzung_oder_mit_unsinn(): void
    {
        $id = $this->ma();
        $this->assertFalse($this->shell($id)->appGehtNicht('anderes', 'iphone'));

        TestPortalSitzung::oeffne($id);
        $this->assertFalse($this->shell($id)->appGehtNicht('<b>', 'iphone'));
        $this->assertSame(0, DB::table('rec_portal_app_meldungen')->count());
    }
}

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
use Psr\Log\NullLogger;

/**
 * Kurze Tour (Sebastian 11.12.2026), Server-Seite der PortalShell:
 *   · ohne Freigabe weder Tour noch Link, mit Freigabe startet sie einmal von selbst;
 *   · tourGesehen() merkt sich das für ALLE Anstellungen der Person, nur mit gültiger Sitzung,
 *     und nie für jemanden ohne Freigabe.
 */
final class PortalShellTourTest extends TestCase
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
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();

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
        // sitzungGueltig() liest bei Personen die Sitzungsgrenze.
        $this->capsule->schema()->create('rec_persons', function ($t) {
            $t->increments('id');
            $t->timestamp('sitzungen_ungueltig_ab')->nullable();
        });
    }

    protected function tearDown(): void
    {
        TestPortalSitzung::aufraeumen();
        $container = Container::getInstance();
        $container->forgetInstance('log');
        unset($container['log']);
        $container->forgetInstance('session');
        unset($container['session']);
        unset($container[\Livewire\Mechanisms\DataStore::class]);
        Facade::clearResolvedInstances();
        Model::unsetConnectionResolver();
        Model::clearBootedModels();
        parent::tearDown();
    }

    private function ma(array $attr = []): int
    {
        return (int) DB::table('rec_employees')->insertGetId(array_merge([
            'team_id' => 3,
            'first_name' => 'Erika',
            'last_name' => 'Muster',
            'is_active' => true,
            'portal_v2_since' => '2026-10-29 08:00:00',
        ], $attr));
    }

    private function shell(int $id, bool $freigegeben = true): PortalShell
    {
        $s = new PortalShell();
        $s->employeeId = $id;
        $s->state = 'verified';
        $s->tourFreigegeben = $freigegeben;
        $s->tourAuto = $freigegeben;

        return $s;
    }

    private function gesehen(int $id): ?string
    {
        return DB::table('rec_employees')->where('id', $id)->value('portal_tour_gesehen_at');
    }

    private function identitaetLaden(PortalShell $s, int $id): void
    {
        $m = new \ReflectionMethod(PortalShell::class, 'identitaetLaden');
        $m->invoke($s, RecEmployee::find($id));
    }

    public function test_ohne_freigabe_weder_tour_noch_link(): void
    {
        $id = $this->ma();
        $s = new PortalShell();

        $this->identitaetLaden($s, $id);

        $this->assertFalse($s->tourFreigegeben);
        $this->assertFalse($s->tourAuto);
    }

    public function test_freigegeben_und_nicht_gesehen_startet_von_selbst(): void
    {
        $id = $this->ma(['portal_tour_freigegeben_at' => '2026-12-11 09:00:00']);
        $s = new PortalShell();

        $this->identitaetLaden($s, $id);

        $this->assertTrue($s->tourFreigegeben);
        $this->assertTrue($s->tourAuto);
    }

    public function test_gesehen_nur_noch_ueber_den_link(): void
    {
        $id = $this->ma(['portal_tour_freigegeben_at' => '2026-12-11 09:00:00', 'portal_tour_gesehen_at' => '2026-12-11 09:05:00']);
        $s = new PortalShell();

        $this->identitaetLaden($s, $id);

        $this->assertTrue($s->tourFreigegeben);
        $this->assertFalse($s->tourAuto);
    }

    public function test_tour_gesehen_gilt_fuer_alle_anstellungen_der_person(): void
    {
        $rg = $this->ma(['rec_person_id' => 5, 'portal_tour_freigegeben_at' => '2026-12-11 09:00:00']);
        $ma = $this->ma(['rec_person_id' => 5, 'portal_tour_freigegeben_at' => '2026-12-11 09:00:00']);
        $fremd = $this->ma(['rec_person_id' => 6, 'portal_tour_freigegeben_at' => '2026-12-11 09:00:00']);
        TestPortalSitzung::oeffne($rg);
        $s = $this->shell($rg);

        $s->tourGesehen();

        $this->assertNotNull($this->gesehen($rg));
        $this->assertNotNull($this->gesehen($ma));
        $this->assertNull($this->gesehen($fremd));
        $this->assertFalse($s->tourAuto);
        $this->assertSame('verified', $s->state);
    }

    public function test_tour_gesehen_ohne_sitzung_schreibt_nichts(): void
    {
        $id = $this->ma(['portal_tour_freigegeben_at' => '2026-12-11 09:00:00']);
        $s = $this->shell($id);

        $s->tourGesehen();

        $this->assertNull($this->gesehen($id));
        $this->assertSame('unverified', $s->state);
    }

    public function test_tour_gesehen_ohne_freigabe_schreibt_nichts(): void
    {
        $id = $this->ma();
        TestPortalSitzung::oeffne($id);
        $s = $this->shell($id, false);

        $s->tourGesehen();

        $this->assertNull($this->gesehen($id));
    }

    public function test_tour_gesehen_ueberschreibt_den_ersten_zeitpunkt_nicht(): void
    {
        $id = $this->ma(['portal_tour_freigegeben_at' => '2026-12-11 09:00:00', 'portal_tour_gesehen_at' => '2026-12-11 09:05:00']);
        TestPortalSitzung::oeffne($id);

        $this->shell($id)->tourGesehen();

        $this->assertSame('2026-12-11 09:05:00', $this->gesehen($id));
    }
}

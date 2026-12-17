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
 * Schalter „Kurze Tour für alle“ (Sebastian 17.12.2026: Tour ist abgenommen; alle im neuen Portal,
 * die sie noch nie gesehen haben, bekommen sie einmal — auch neu Eingeladene). Ohne Schalter bleibt
 * es bei der Einzel-Freigabe (recruiting:portal-tour).
 */
final class PortalShellTourSchalterTest extends TestCase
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
        DB::table('rec_applicant_settings')->insert(['team_id' => 3, 'settings' => json_encode(['portal_tour_fuer_alle' => $an])]);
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

    public function test_schalter_an_wer_sie_nie_sah_bekommt_sie_einmal_von_selbst(): void
    {
        $id = $this->ma();
        $s = $this->shell($id);
        $this->identitaetLaden($s, $id);

        $this->assertTrue($s->tourFreigegeben, 'Tour und Link sind da — ohne Einzel-Freigabe');
        $this->assertTrue($s->tourAuto);
    }

    public function test_schalter_an_wer_sie_gesehen_hat_bekommt_nur_den_link(): void
    {
        $id = $this->ma(['portal_tour_gesehen_at' => '2026-12-12 10:00:00']);
        $s = $this->shell($id);
        $this->identitaetLaden($s, $id);

        $this->assertTrue($s->tourFreigegeben);
        $this->assertFalse($s->tourAuto);
    }

    /** Eine Person, zwei Anstellungen: über den zweiten Link kommt die Tour nicht noch einmal. */
    public function test_schalter_an_gesehen_an_der_schwester_anstellung_zaehlt(): void
    {
        $this->ma(['rec_person_id' => 5, 'portal_tour_gesehen_at' => '2026-12-12 10:00:00']);
        $neu = $this->ma(['rec_person_id' => 5]);
        $fremd = $this->ma(['rec_person_id' => 6]);

        $s = $this->shell($neu);
        $this->identitaetLaden($s, $neu);
        $this->assertFalse($s->tourAuto);

        $f = $this->shell($fremd);
        $this->identitaetLaden($f, $fremd);
        $this->assertTrue($f->tourAuto, 'eine andere Person ist davon nicht berührt');
    }

    public function test_schalter_aus_bleibt_es_bei_der_einzel_freigabe(): void
    {
        $this->schalter(false);
        $ohne = $this->ma();
        $mit = $this->ma(['portal_tour_freigegeben_at' => '2026-12-11 09:00:00']);

        $s = $this->shell($ohne);
        $this->identitaetLaden($s, $ohne);
        $this->assertFalse($s->tourFreigegeben);
        $this->assertFalse($s->tourAuto);

        $m = $this->shell($mit);
        $this->identitaetLaden($m, $mit);
        $this->assertTrue($m->tourFreigegeben);
        $this->assertTrue($m->tourAuto);
    }

    public function test_schalter_an_gesehen_wird_fuer_alle_anstellungen_der_person_gemerkt(): void
    {
        $rg = $this->ma(['rec_person_id' => 5]);
        $ma = $this->ma(['rec_person_id' => 5]);
        $fremd = $this->ma(['rec_person_id' => 6]);
        TestPortalSitzung::oeffne($rg);
        $s = $this->shell($rg);
        $this->identitaetLaden($s, $rg);

        $s->tourGesehen();

        $this->assertNotNull($this->gesehen($rg));
        $this->assertNotNull($this->gesehen($ma));
        $this->assertNull($this->gesehen($fremd));
        $this->assertFalse($s->tourAuto);

        $wieder = $this->shell($rg);
        $this->identitaetLaden($wieder, $rg);
        $this->assertFalse($wieder->tourAuto, 'beim nächsten Öffnen startet sie nicht mehr');
        $this->assertTrue($wieder->tourFreigegeben, 'der Link im Profil bleibt');
    }

    public function test_schalter_an_ohne_sitzung_wird_nichts_gemerkt(): void
    {
        $id = $this->ma();
        $s = $this->shell($id);
        $this->identitaetLaden($s, $id);

        $s->tourGesehen();

        $this->assertNull($this->gesehen($id));
    }

    /** Wird der Schalter nach dem Laden ausgeschaltet, schreibt ein später Klick nichts für Leute ohne Einzel-Freigabe. */
    public function test_schalter_inzwischen_aus_schreibt_nichts_ohne_einzel_freigabe(): void
    {
        $id = $this->ma();
        TestPortalSitzung::oeffne($id);
        $s = $this->shell($id);
        $this->identitaetLaden($s, $id);
        $this->schalter(false);

        $s->tourGesehen();

        $this->assertNull($this->gesehen($id));
    }

    private function gesehen(int $id): ?string
    {
        return DB::table('rec_employees')->where('id', $id)->value('portal_tour_gesehen_at');
    }
}

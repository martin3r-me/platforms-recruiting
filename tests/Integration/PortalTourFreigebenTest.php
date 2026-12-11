<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Console\Commands\PortalTourFreigeben;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * recruiting:portal-tour (Sebastian 11.12.2026): schaltet die kurze Tour
 * frei, setzt "gesehen" zurück, nimmt die zweite Anstellung derselben Person
 * mit und lässt alle anderen in Ruhe.
 */
final class PortalTourFreigebenTest extends TestCase
{
    private Capsule $capsule;

    protected function setUp(): void
    {
        parent::setUp();
        $container = Container::getInstance();
        Container::setInstance($container);

        $this->capsule = new Capsule($container);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->capsule->setEventDispatcher(new Dispatcher($container));
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();
        Model::clearBootedModels();

        $container->instance('db', $this->capsule->getDatabaseManager());
        $container->instance('db.schema', $this->capsule->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();

        $this->capsule->schema()->create('rec_employees', function ($t) {
            $t->increments('id');
            $t->integer('team_id')->nullable();
            $t->string('person_key', 64)->nullable();
            $t->integer('rec_person_id')->nullable();
            $t->string('phone', 40)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamp('portal_v2_since')->nullable();
            $t->timestamp('portal_tour_freigegeben_at')->nullable();
            $t->timestamp('portal_tour_gesehen_at')->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Model::unsetConnectionResolver();
        Model::clearBootedModels();
        parent::tearDown();
    }

    private function ma(array $attr = []): int
    {
        return (int) DB::table('rec_employees')->insertGetId(array_merge([
            'team_id' => 3,
            'is_active' => true,
            'portal_v2_since' => '2026-10-29 08:00:00',
        ], $attr));
    }

    private function zeile(int $id): object
    {
        return DB::table('rec_employees')->where('id', $id)->first();
    }

    /** @return array{0:int, 1:string} */
    private function lauf(array $optionen): array
    {
        $command = new PortalTourFreigeben();
        $command->setLaravel(new PortalTourFakeLaravel());
        $output = new BufferedOutput();
        $exit = $command->run(new ArrayInput($optionen, $command->getDefinition()), $output);

        return [$exit, $output->fetch()];
    }

    public function test_freischalten_setzt_freigabe_und_gesehen_zurueck_nur_fuer_genannte(): void
    {
        $test = $this->ma(['portal_tour_gesehen_at' => '2026-12-01 10:00:00']);
        $anderer = $this->ma();

        [$exit, $text] = $this->lauf(['--ids' => (string) $test]);

        $this->assertSame(0, $exit, $text);
        $this->assertNotNull($this->zeile($test)->portal_tour_freigegeben_at);
        $this->assertNull($this->zeile($test)->portal_tour_gesehen_at, 'erneut freischalten = Tour startet wieder von selbst');
        $this->assertNull($this->zeile($anderer)->portal_tour_freigegeben_at);
        $this->assertStringContainsString('Tour für 1 Mitarbeiter freigeschaltet', $text);
    }

    public function test_zweite_anstellung_derselben_person_zieht_mit(): void
    {
        $rg = $this->ma(['rec_person_id' => 77]);
        $ma = $this->ma(['rec_person_id' => 77]);
        $fremd = $this->ma(['rec_person_id' => 78]);

        [$exit, $text] = $this->lauf(['--ids' => (string) $rg]);

        $this->assertSame(0, $exit, $text);
        $this->assertNotNull($this->zeile($ma)->portal_tour_freigegeben_at);
        $this->assertNull($this->zeile($fremd)->portal_tour_freigegeben_at);
        $this->assertStringContainsString("Mitgenommen (gleiche Person): {$ma}", $text);
    }

    public function test_aus_nimmt_freigabe_und_gesehen_zurueck(): void
    {
        $id = $this->ma(['portal_tour_freigegeben_at' => '2026-12-11 09:00:00', 'portal_tour_gesehen_at' => '2026-12-11 09:05:00']);

        [$exit] = $this->lauf(['--ids' => (string) $id, '--aus' => true]);

        $this->assertSame(0, $exit);
        $this->assertNull($this->zeile($id)->portal_tour_freigegeben_at);
        $this->assertNull($this->zeile($id)->portal_tour_gesehen_at);
    }

    public function test_trockenlauf_aendert_nichts(): void
    {
        $id = $this->ma();

        [$exit, $text] = $this->lauf(['--ids' => (string) $id, '--dry-run' => true]);

        $this->assertSame(0, $exit);
        $this->assertNull($this->zeile($id)->portal_tour_freigegeben_at);
        $this->assertStringContainsString('Trockenlauf', $text);
    }

    public function test_alte_portal_wird_gemeldet(): void
    {
        $id = $this->ma(['portal_v2_since' => null]);

        [$exit, $text] = $this->lauf(['--ids' => (string) $id]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Noch auf dem alten Portal', $text);
    }

    public function test_alle_umgestellten_nur_aktive_auf_neuem_portal_und_team(): void
    {
        $ja = $this->ma();
        $alt = $this->ma(['portal_v2_since' => null]);
        $inaktiv = $this->ma(['is_active' => false]);
        $anderesTeam = $this->ma(['team_id' => 4]);

        [$exit, $text] = $this->lauf(['--alle-umgestellten' => true, '--team' => '3']);

        $this->assertSame(0, $exit, $text);
        $this->assertNotNull($this->zeile($ja)->portal_tour_freigegeben_at);
        foreach ([$alt, $inaktiv, $anderesTeam] as $nein) {
            $this->assertNull($this->zeile($nein)->portal_tour_freigegeben_at);
        }
    }

    public function test_sammellauf_laesst_schon_freigeschaltete_in_ruhe(): void
    {
        $pilot = $this->ma(['portal_tour_freigegeben_at' => '2026-12-11 09:00:00', 'portal_tour_gesehen_at' => '2026-12-11 09:05:00']);
        $neu = $this->ma();

        [$exit, $text] = $this->lauf(['--alle-umgestellten' => true]);

        $this->assertSame(0, $exit, $text);
        $this->assertSame('2026-12-11 09:05:00', $this->zeile($pilot)->portal_tour_gesehen_at, 'Pilot bekommt die Tour nicht noch einmal');
        $this->assertNotNull($this->zeile($neu)->portal_tour_freigegeben_at);
    }

    public function test_ohne_auswahl_oder_widerspruechlich_bricht_ab(): void
    {
        $id = $this->ma();

        $this->assertSame(1, $this->lauf([])[0]);
        $this->assertSame(1, $this->lauf(['--ids' => (string) $id, '--alle-umgestellten' => true])[0]);
        $this->assertSame(1, $this->lauf(['--ids' => (string) $id, '--team' => '3'])[0]);
        $this->assertNull($this->zeile($id)->portal_tour_freigegeben_at);
    }
}

final class PortalTourFakeLaravel extends Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}

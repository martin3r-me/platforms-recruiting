<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecIbanBeobachtung;
use Platform\Recruiting\Services\Vorschuss\IbanHinweisSender;
use Platform\Recruiting\Services\Vorschuss\IbanWache;
use Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen;

/**
 * IBAN-Schutz (Sebastian 30.11.2026): beobachtet die IBAN, die wirklich in der Akte steht — egal auf welchem
 * Weg sie kam —, meldet einen Wechsel dem Mitarbeiter und vertraut erst nach der Frist.
 */
class IbanWacheTest extends TestCase
{
    private object $sender;
    private object $einst;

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
        $container->instance('config', new ConfigRepository([]));
        $own = dirname(__DIR__, 2);
        foreach ([
            '2026_05_20_000001_create_rec_employees_table',
            '2026_05_22_000001_add_personnel_number_to_rec_employees',
            '2026_11_30_000001_create_rec_vorschuss_tables',
            '2026_11_30_000002_create_rec_iban_beobachtungen',
        ] as $name) {
            (require "{$own}/database/migrations/{$name}.php")->up();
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
        Capsule::table('rec_iban_beobachtungen')->delete();
        Capsule::table('rec_employees')->delete();
        Carbon::setTestNow('2026-11-30 10:00:00');
        Container::getInstance()->instance('log', new class {
            public array $zeilen = [];
            public function __call($m, $a) { $this->zeilen[] = [$m, $a]; }
        });
        Facade::clearResolvedInstance('log');
        $this->sender = new class extends IbanHinweisSender {
            public array $an = [];
            public string $status = 'sent';
            public function sende(RecEmployee $employee): string
            {
                $this->an[] = (int) $employee->id;

                return $this->status;
            }
        };
        $this->einst = new class extends VorschussEinstellungen {
            public int $frist = 7;
            public function ganzzahl(string $key, int $standard, int $min, int $max): int { return $this->frist; }
        };
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    private function wache(): IbanWache
    {
        return new IbanWache($this->einst, $this->sender);
    }

    private function ma(int $id, ?string $iban): RecEmployee
    {
        Capsule::table('rec_employees')->insert(['id' => $id, 'uuid' => 'u' . $id, 'team_id' => 1, 'first_name' => 'E', 'last_name' => 'M',
            'is_active' => true, 'iban' => $iban, 'created_at' => now(), 'updated_at' => now()]);

        return RecEmployee::query()->findOrFail($id);
    }

    public function test_erste_iban_ohne_nachricht_neue_iban_mit_nachricht(): void
    {
        $e = $this->ma(1, 'DE89 3704 0044 0532 0130 00');
        $w = $this->wache();

        $erst = $w->beobachte($e, now());
        $this->assertSame('DE89 •••• •••• 3000', $erst->iban_maske);
        $this->assertSame([], $this->sender->an, 'erste IBAN einer Anstellung: keine Nachricht');
        $this->assertSame($erst->id, $w->beobachte($e, now())->id, 'dieselbe IBAN: dieselbe Zeile');

        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $neu = $w->beobachte($e->fresh(), now());
        $this->assertNotSame($erst->id, $neu->id);
        $this->assertSame([1], $this->sender->an, 'Wechsel: Nachricht an den Mitarbeiter');
        $this->assertSame('sent', $neu->fresh()->benachrichtigung);
        $this->assertNotNull($neu->fresh()->benachrichtigt_at);
        $this->assertStringNotContainsString('AT61190430', json_encode(Capsule::table('rec_iban_beobachtungen')->get()), 'nie die IBAN speichern');
    }

    public function test_ohne_vorlage_wird_der_status_festgehalten(): void
    {
        $this->sender->status = 'nicht_konfiguriert';
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $w->beobachte($e, now());
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $neu = $w->beobachte($e->fresh(), now());

        $this->assertSame('nicht_konfiguriert', $neu->fresh()->benachrichtigung);
        $this->assertNull($neu->fresh()->benachrichtigt_at);
    }

    public function test_vertraut_erst_nach_der_frist_oder_als_bestand(): void
    {
        $w = $this->wache();
        $b = $w->beobachte($this->ma(1, 'DE89370400440532013000'), now());
        $this->assertFalse($w->vertraut($b, now()));
        $this->assertSame('IBAN neu seit 30.11.', $w->hinweis($b, now()));
        $this->assertFalse($w->vertraut($b, now()->addDays(6)));
        $this->assertTrue($w->vertraut($b, now()->addDays(7)));
        $this->assertNull($w->hinweis($b, now()->addDays(7)));

        $bestand = $w->beobachte($this->ma(2, 'DE89370400440532013000'), now(), true);
        $this->assertTrue($bestand->bestand);
        $this->assertTrue($w->vertraut($bestand, now()), 'Bestand beim Start: sofort vertraut');

        // Bestand gilt nur für Anstellungen ohne jede Beobachtung — eine NEUE IBAN wird nie Bestand.
        Capsule::table('rec_employees')->where('id', 2)->update(['iban' => 'AT611904300234573201']);
        $this->assertFalse($w->beobachte(RecEmployee::query()->find(2), now(), true)->bestand);
    }

    public function test_ungueltige_iban_wird_nicht_beobachtet(): void
    {
        $w = $this->wache();
        $this->assertNull($w->beobachte($this->ma(1, null), now()));
        $this->assertNull($w->beobachte($this->ma(2, 'DE00123'), now()));
        $this->assertNull($w->hinweis(null, now()) === null ? 'x' : null);
        $this->assertSame('keine gültige IBAN', $w->hinweis(null, now()));
    }

    public function test_hash_haengt_nicht_an_schreibweise(): void
    {
        $this->assertSame(IbanWache::hash('DE89 3704 0044 0532 0130 00'), IbanWache::hash('de89370400440532013000'));
        $this->assertNotSame(IbanWache::hash('DE89370400440532013000'), IbanWache::hash('AT611904300234573201'));
    }
}

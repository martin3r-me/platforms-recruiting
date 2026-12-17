<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Platform\Core\Models\CoreExtraFieldDefinition;
use Platform\Recruiting\Models\RecApplicant;
use Platform\Recruiting\Models\RecPhase;

/**
 * Gemeinsamer Aufbau fuer die Messe-Tests (Zusatzfragen, Zeit-Slots,
 * Terminseite): Container + Capsule von Hand, echte Migrationen, feste Uhr.
 */
trait MesseHarness
{
    private static int $naechsteId = 5000;

    private static function starteMesse(string $jetzt, int $team = 3, bool $mitEvents = false): void
    {
        $container = Container::getInstance();
        $container->instance('config', new ConfigRepository(['activity-log' => ['events' => []], 'app' => ['locale' => 'de']]));
        $container->instance('log', new class {
            public function __call(string $name, array $args): void {}
        });

        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        Model::unguard();
        Model::clearBootedModels();
        if ($mitEvents) {
            Model::setEventDispatcher(new Dispatcher($container));
        } else {
            Model::unsetEventDispatcher();
        }

        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();

        $container->instance(AuthFactory::class, new class($team) implements AuthFactory {
            public function __construct(private int $team) {}

            public function id(): int
            {
                return 77;
            }

            public function user(): object
            {
                return (object) ['id' => 77, 'currentTeam' => (object) ['id' => $this->team]];
            }

            public function guard($name = null)
            {
                return $this;
            }

            public function shouldUse($name) {}
        });

        // addError()/validate() von Livewire brauchen view, translator, validator und livewire.
        $translator = new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(), 'de');
        $container->instance('translator', $translator);
        $pruefer = new \Illuminate\Validation\Factory($translator, $container);
        $pruefer->setPresenceVerifier(new \Illuminate\Validation\DatabasePresenceVerifier($capsule->getDatabaseManager()));
        $container->instance('validator', $pruefer);
        $container->instance('view', new \Illuminate\View\Factory(
            new \Illuminate\View\Engines\EngineResolver(),
            new \Illuminate\View\FileViewFinder(new Filesystem(), []),
            new Dispatcher($container)
        ));
        $container->instance(\Livewire\Mechanisms\DataStore::class, new \Livewire\Mechanisms\DataStore());
        $container->instance('livewire', $container->make(\Livewire\LivewireManager::class));

        Carbon::setLocale('de');
        Carbon::setTestNow(Carbon::parse($jetzt));

        $schema = $capsule->getConnection()->getSchemaBuilder();
        foreach (['teams', 'users', 'hcm_job_titles', 'comms_channels'] as $tabelle) {
            $schema->create($tabelle, function ($t) {
                $t->id();
                $t->string('name')->nullable();
            });
        }

        $core = dirname((new \ReflectionClass(CoreExtraFieldDefinition::class))->getFileName(), 3) . '/database/migrations';
        $dateien = glob($core . '/*extra_field*.php');
        sort($dateien);
        $eigene = glob(dirname(__DIR__, 2) . '/database/migrations/*.php');
        sort($eigene);
        foreach (array_merge($dateien, $eigene) as $pfad) {
            (require $pfad)->up();
        }
    }

    private static function beendeMesse(): void
    {
        Facade::clearResolvedInstances();
        foreach ([AuthFactory::class, 'view', 'translator', 'validator', 'livewire', \Livewire\Mechanisms\DataStore::class] as $dienst) {
            Container::getInstance()->forgetInstance($dienst);
        }
        Model::clearBootedModels();
        Model::unsetEventDispatcher();
        Carbon::setTestNow();
        Carbon::setLocale('en');
    }

    private static function zeile(string $tabelle, array $daten): int
    {
        $id = $daten['id'] ?? self::$naechsteId++;
        $spalten = Capsule::schema()->getColumnListing($tabelle);
        $basis = ['id' => $id, 'uuid' => $tabelle . '-' . $id, 'team_id' => 3, 'created_at' => now(), 'updated_at' => now()];
        Capsule::table($tabelle)->insert($daten + array_intersect_key($basis, array_flip($spalten)));

        return $id;
    }

    private static function stelle(array $daten = []): int
    {
        return self::zeile('rec_positions', $daten + ['title' => 'Düsseldorf - Einzeltermine', 'location' => 'Düsseldorf', 'is_active' => 1]);
    }

    private static function phase(int $stelle, int $order, array $daten = []): int
    {
        return self::zeile('rec_phases', $daten + ['rec_position_id' => $stelle, 'name' => 'Phase ' . $order, 'order' => $order, 'is_active' => 1]);
    }

    private static function anzeige(int $stelle, string $titel): int
    {
        return self::zeile('rec_postings', ['rec_position_id' => $stelle, 'title' => $titel, 'status' => 'published', 'is_active' => 1]);
    }

    /** @param list<int> $anzeigen */
    private static function bewerber(int $stelle, int $phase, array $anzeigen): RecApplicant
    {
        $id = self::zeile('rec_applicants', ['rec_phase_id' => $phase, 'rec_position_id' => $stelle, 'is_active' => 1, 'is_test' => 0, 'applied_at' => '2026-12-01']);
        foreach ($anzeigen as $anzeige) {
            Capsule::table('rec_applicant_posting')->insert([
                'rec_applicant_id' => $id, 'rec_posting_id' => $anzeige, 'applied_at' => '2026-12-01',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return self::frisch($id);
    }

    private static function frisch(int $id): RecApplicant
    {
        $a = RecApplicant::findOrFail($id);
        $a->clearExtraFieldDefinitionsCache();

        return $a;
    }

    private static function phasenFeld(int $phase, string $name, array $daten = []): CoreExtraFieldDefinition
    {
        return CoreExtraFieldDefinition::create($daten + [
            'team_id' => 3, 'context_type' => RecPhase::class, 'context_id' => $phase,
            'name' => $name, 'label' => ucfirst($name), 'type' => 'text', 'is_required' => false, 'order' => 1,
        ]);
    }

    /** Echte Blade-Vorlage rendern: x-Komponenten werden zu schlichten divs, @include wird eingesetzt. */
    private function rendere(string $blade, object $komponente, array $daten = []): string
    {
        $wurzel = dirname(__DIR__, 2) . '/resources/views/';
        do {
            $blade = (string) preg_replace_callback(
            "/@include\('recruiting::([\w.\-]+)'(?:\s*,\s*(\[[^\n]*\]))?\)/",
            function (array $m) use ($wurzel) {
                $inhalt = (string) file_get_contents($wurzel . str_replace('.', '/', $m[1]) . '.blade.php');

                return (isset($m[2]) ? '<?php extract(' . $m[2] . '); ?>' : '') . $inhalt;
            },
            $blade,
            -1,
            $ersetzt
            );
        } while ($ersetzt > 0);
        $blade = (string) preg_replace('#<(/?)x-[\w.:-]+#', '<$1div', $blade);
        $blade = (string) preg_replace('/@svg\([^)]*\)/', '', $blade);

        $php = (new \Illuminate\View\Compilers\BladeCompiler(new Filesystem(), sys_get_temp_dir()))->compileString($blade);
        $__env = new \Illuminate\View\Factory(
            new \Illuminate\View\Engines\EngineResolver(),
            new \Illuminate\View\FileViewFinder(new Filesystem(), []),
            new Dispatcher(Container::getInstance())
        );
        $daten += ['errors' => new \Illuminate\Support\ViewErrorBag()];

        $level = ob_get_level();
        ob_start();
        try {
            (function () use ($php, $__env, $daten) {
                extract($daten);
                eval('?>' . $php);
            })->call($komponente);

            return (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}

<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\Statistics\Index;
use Platform\Recruiting\Models\RecApplicant;
use Platform\Recruiting\Services\Campaign\CampaignMerkmale;

/**
 * Filter im Kampagnen-Fenster (Clara, 17.12.2026) — Datenseite und Anschluss
 * an die Statistik-Seite. Kern: gesendet wird nur an Leute, die SICHTBAR und
 * angehakt sind, und „Wunschort“ findet auch Bewerber, die ueber die Anzeige
 * einer anderen Filiale kamen.
 *
 * Aufbau wie StatisticsFullTrainingCampaignTest: echte Migrationen, Capsule.
 */
final class StatisticsCampaignFilterTest extends TestCase
{
    private const TEAM = 5;
    private const HEUTE = '2026-12-17 10:00:00';

    public static function setUpBeforeClass(): void
    {
        $container = Container::getInstance();
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        Model::unguard();
        Model::unsetEventDispatcher();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        $container->instance('config', new \Illuminate\Config\Repository([]));
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();
        $container->instance(AuthFactory::class, new class(self::TEAM) implements AuthFactory
        {
            public function __construct(private int $teamId) {}
            public function user(): object { return (object) ['currentTeam' => (object) ['id' => $this->teamId]]; }
            public function guard($name = null) { return $this; }
            public function id(): int { return 77; }
            public function shouldUse($name) {}
        });
        Carbon::setTestNow(Carbon::parse(self::HEUTE));

        $core = self::coreRoot();
        $files = [
            $core . '/database/migrations/2026_02_07_000001_create_core_extra_field_definitions_table.php',
            $core . '/database/migrations/2026_02_07_000002_create_core_extra_field_values_table.php',
            $core . '/database/migrations/2026_02_12_000003_create_core_lookups_tables.php',
        ];
        $own = glob(dirname(__DIR__, 2) . '/database/migrations/*.php');
        sort($own);
        foreach (array_merge($files, $own) as $path) {
            (require $path)->up();
        }
        $s = $capsule->schema();
        foreach (['crm_contact_links', 'crm_contacts', 'crm_phone_numbers'] as $t) {
            $s->dropIfExists($t);
        }
        $s->create('crm_contact_links', function ($t) {
            $t->increments('id'); $t->integer('contact_id'); $t->integer('linkable_id'); $t->string('linkable_type'); $t->integer('team_id')->nullable(); $t->timestamps();
        });
        $s->create('crm_contacts', function ($t) {
            $t->increments('id'); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->timestamps();
        });
        $s->create('crm_phone_numbers', function ($t) {
            $t->increments('id'); $t->string('phoneable_type'); $t->integer('phoneable_id'); $t->string('raw_input')->nullable(); $t->string('international')->nullable();
            $t->boolean('is_active')->default(true); $t->boolean('is_primary')->default(true); $t->timestamps();
        });
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        Facade::clearResolvedInstances();
        Container::getInstance()->forgetInstance(AuthFactory::class);
        Carbon::setTestNow();
    }

    private static function coreRoot(): string
    {
        $dir = dirname((string) (new \ReflectionClass(\Platform\Core\Models\CoreLookup::class))->getFileName());
        while (!file_exists($dir . '/composer.json')) {
            $dir = dirname($dir);
        }

        return $dir;
    }

    private static function seed(): void
    {
        $ts = ['created_at' => self::HEUTE, 'updated_at' => self::HEUTE];
        $pos = fn (int $id, string $titel, string $ort) => ['id' => $id, 'uuid' => 'p' . $id, 'team_id' => self::TEAM, 'title' => $titel, 'location' => $ort, 'beschaftigungsort_lookup_value' => $ort, 'is_active' => 1] + $ts;
        Capsule::table('rec_positions')->insert([
            $pos(1, 'Düsseldorf allgemein', 'duesseldorf'),
            $pos(2, 'Köln allgemein', 'koeln'),
            $pos(3, 'Köln bis 22.05.26', 'koeln'),
            $pos(4, 'Bonn bis 22.05.26', 'bonn'),
        ]);
        $ph = fn (int $id, int $p, int $order, string $type) => ['id' => $id, 'uuid' => 'ph' . $id, 'team_id' => self::TEAM, 'rec_position_id' => $p, 'name' => 'Phase ' . $order, 'order' => $order, 'completion_type' => $type, 'is_active' => 1] + $ts;
        Capsule::table('rec_phases')->insert([
            $ph(1, 1, 1, 'fields'), $ph(2, 1, 2, 'booking'), $ph(3, 1, 3, 'fields'),
            $ph(4, 2, 1, 'fields'), $ph(5, 2, 2, 'booking'),
        ]);
        $iv = fn (int $id, int $p, string $start, ?int $max, int $aktiv = 1) => ['id' => $id, 'uuid' => 'iv' . $id, 'team_id' => self::TEAM, 'rec_position_id' => $p, 'title' => 'T', 'starts_at' => $start, 'max_participants' => $max, 'status' => 'planned', 'is_active' => $aktiv] + $ts;
        Capsule::table('rec_interviews')->insert([
            $iv(10, 2, '2027-01-10 10:00:00', 5),          // Koeln frei
            $iv(14, 4, '2027-01-10 10:00:00', 5),          // Bonn frei, aber ALTE Stelle
            $iv(11, 1, '2027-01-11 10:00:00', 1),          // Duesseldorf voll
            $iv(12, 1, '2026-11-13 10:00:00', 5),          // vergangen
            $iv(13, 1, '2027-01-12 10:00:00', 5, 0),       // inaktiv
        ]);
        $app = fn (int $id, int $phase, int $p) => ['id' => $id, 'uuid' => 'a' . $id, 'team_id' => self::TEAM, 'applied_at' => '2026-12-01', 'rec_phase_id' => $phase, 'rec_position_id' => $p, 'is_active' => 1, 'is_test' => 0, 'is_parked' => 0] + $ts;
        Capsule::table('rec_applicants')->insert([
            $app(101, 2, 1), // Wunsch Duesseldorf
            $app(102, 2, 1), // Wunsch Duesseldorf + Koeln
            $app(103, 5, 2), // Anzeige Koeln, Wunsch Duesseldorf
            $app(104, 1, 1), // keine Angaben
            $app(105, 3, 1), // festgelegt auf Duesseldorf, Wunsch Koeln
            $app(106, 2, 1), // Wunsch Bonn: dort nur eine alte Stelle
            ['team_id' => 6] + $app(107, 2, 1), // fremdes Team
            $app(199, 2, 1), // belegt den Platz in 11
        ]);
        Capsule::table('rec_interview_bookings')->insert(['id' => 1, 'uuid' => 'b1', 'team_id' => self::TEAM, 'rec_interview_id' => 11, 'rec_applicant_id' => 199, 'status' => 'confirmed', 'is_active' => 1] + $ts);
        $wl = fn (int $a, ?int $iv, ?string $zu) => ['uuid' => 'w' . $a . $iv, 'rec_applicant_id' => $a, 'team_id' => self::TEAM, 'rec_interview_id' => $iv, 'wunschorte' => '[]', 'enrolled_at' => self::HEUTE, 'cancelled_at' => $zu] + $ts;
        Capsule::table('rec_interview_waitlist')->insert([$wl(101, null, null), $wl(102, 11, null), $wl(103, null, self::HEUTE)]);

        $def = fn (int $id, string $name, int $ctx) => ['id' => $id, 'team_id' => self::TEAM, 'context_type' => 'rec_position', 'context_id' => $ctx, 'name' => $name, 'label' => $name, 'type' => 'lookup'] + $ts;
        Capsule::table('core_extra_field_definitions')->insert([$def(1, 'beschaftigungsort', 1), $def(2, 'art_der_tatigkeit', 1), $def(3, 'art_der_tatigkeit', 2)]);
        $val = fn (int $d, int $a, string $v, string $at = self::HEUTE, string $type = 'rec_applicant') => ['definition_id' => $d, 'fieldable_type' => $type, 'fieldable_id' => $a, 'value' => $v, 'created_at' => $at, 'updated_at' => $at];
        Capsule::table('core_extra_field_values')->insert([
            $val(1, 101, '["duesseldorf"]'), $val(2, 101, '["thekenkraft","kellner"]'),
            $val(1, 102, '["duesseldorf","koeln"]'), $val(2, 102, 'logistiker'),
            $val(1, 103, '["duesseldorf"]'), $val(2, 103, '["kellner"]', '2026-01-01 00:00:00'), $val(3, 103, '["thekenkraft"]'),
            $val(1, 105, '["koeln"]'), $val(1, 106, '["bonn"]'), $val(1, 107, '["duesseldorf"]'),
            $val(1, 104, '["koeln"]', self::HEUTE, 'rec_employee'),
        ]);
        foreach ([101, 102, 103, 104, 105] as $id) {
            Capsule::table('crm_contacts')->insert(['id' => $id, 'first_name' => 'N', 'last_name' => (string) $id]);
            Capsule::table('crm_contact_links')->insert(['contact_id' => $id, 'linkable_id' => $id, 'linkable_type' => (new RecApplicant())->getMorphClass()]);
            Capsule::table('crm_phone_numbers')->insert(['phoneable_type' => (new \Platform\Crm\Models\CrmContact())->getMorphClass(), 'phoneable_id' => $id, 'raw_input' => '0176' . $id, 'international' => '+49176' . $id]);
        }
        $lk = fn (int $id, string $name) => ['id' => $id, 'team_id' => self::TEAM, 'name' => $name, 'label' => $name] + $ts;
        Capsule::table('core_lookups')->insert([$lk(1, 'beschaeftigungsort'), $lk(3, 'art_taetigkeit')]);
        Capsule::table('core_lookup_values')->insert([
            ['lookup_id' => 1, 'value' => 'duesseldorf', 'label' => 'Düsseldorf', 'order' => 1, 'is_active' => 1],
            ['lookup_id' => 3, 'value' => 'thekenkraft', 'label' => 'Thekenkraft', 'order' => 1, 'is_active' => 1],
        ]);
    }

    public function testMerkmaleKommenAusFormularWartelisteUndTerminen(): void
    {
        $m = (new CampaignMerkmale())->load(self::TEAM, [101, 102, 103, 104, 105, 106, 107]);

        $this->assertArrayNotHasKey(107, $m, 'fremdes Team');
        $this->assertSame([], (new CampaignMerkmale())->mitWunschort(self::TEAM, [107], 'duesseldorf'));
        $this->assertFalse($m[106]['freier_termin'], 'neue Bewerber sehen keine alten Stellen');

        $this->assertSame(['duesseldorf'], $m[101]['wunschorte']);
        $this->assertSame(['thekenkraft', 'kellner'], $m[101]['taetigkeiten']);
        $this->assertSame(['logistiker'], $m[102]['taetigkeiten'], 'Einzelwert ohne JSON');
        $this->assertSame(['thekenkraft'], $m[103]['taetigkeiten'], 'nach Stellenwechsel gilt die juengste Angabe');
        $this->assertSame(['duesseldorf'], $m[104]['wunschorte'], 'ohne Angabe gilt der Ort der Stelle — wie bei der Warteliste');
        $this->assertSame([], $m[104]['taetigkeiten']);

        $this->assertTrue($m[101]['auf_warteliste']);
        $this->assertTrue($m[102]['auf_warteliste'], 'Termin-Abo zaehlt auch');
        $this->assertFalse($m[103]['auf_warteliste'], 'geschlossener Eintrag zaehlt nicht');

        $this->assertFalse($m[101]['freier_termin'], 'Duesseldorf: voll, vergangen oder inaktiv');
        $this->assertTrue($m[102]['freier_termin'], 'Zweitwunsch Koeln hat Platz');
        $this->assertTrue($m[103]['freier_termin'], 'eigene Stelle zaehlt zusaetzlich zum Wunschort');
        $this->assertFalse($m[105]['freier_termin'], 'festgelegt: nur die eigene Stelle');
    }

    private function component(): CampaignFilterProbe
    {
        $c = new CampaignFilterProbe();
        $c->drillScopeName = 'type_all';
        $c->drillScopeType = 'ohne_schulung';
        $c->drillIds = [101, 102, 104];
        $c->campaignPoolIds = [101, 102, 103, 104];

        return $c;
    }

    public function testAusgefilterteBekommenNichtsAuchMitHaken(): void
    {
        $c = $this->component();
        $c->campaignSelection = [101 => true, 102 => true, 104 => true];
        $this->assertSame([101, 102, 104], $c->neu()->campaignSelectedIds());

        $c->campaignFilter['taetigkeit'] = 'thekenkraft';
        $this->assertSame([101], $c->neu()->campaignSelectedIds());
        $this->assertSame(['A' => 0, 'B' => 1, 'total' => 1], $c->campaignCounts());

        $c->campaignSelectAll(false);
        $c->campaignFilter['taetigkeit'] = '';
        $this->assertSame([102, 104], $c->neu()->campaignSelectedIds(), '„keine“ wirkt nur auf die sichtbare Liste');
    }

    public function testWunschortFindetAuchBewerberAndererAnzeigen(): void
    {
        $c = $this->component();
        $c->campaignFilter['wunschort'] = 'duesseldorf';
        $c->updatedCampaignFilter();

        $ids = array_keys($c->campaignRows);
        sort($ids);
        $this->assertSame([101, 102, 103, 104], $ids);
        $this->assertContains(103, $c->campaignSelectedIds(), 'neu dazugekommene Zeilen bekommen ihre Vorauswahl');

        $c->campaignFilter['wunschort'] = '';
        $this->assertNotContains(103, $c->neu()->campaignSelectedIds());
    }

    public function testKeineGiltAuchFuerSpaeterDazugeholte(): void
    {
        $c = $this->component()->neu();
        $c->campaignSelectAll(false);
        $c->campaignFilter['wunschort'] = 'duesseldorf';
        $c->updatedCampaignFilter();

        $this->assertArrayHasKey(103, $c->campaignRows);
        $this->assertSame([], $c->campaignSelectedIds());
    }

    public function testVeralteteAnzeigeSendetNicht(): void
    {
        $c = $this->component();
        $c->campaignSelection = [101 => true, 102 => true];
        $alt = $c->neu()->campaignAuswahlKennung();
        $c->campaignFilter['taetigkeit'] = 'thekenkraft';
        $c->neu();

        $this->assertNotSame($alt, $c->campaignAuswahlKennung());
        $c->startCampaign($alt);
        $this->assertNull($c->campaignUuid);
        $this->assertStringContainsString('Auswahl hat sich geändert', $c->campaignError);
    }

    public function testNachDemStartZeigtDieListeDieEmpfaengerOhneFilter(): void
    {
        $c = $this->component();
        $c->campaignFilter['bis'] = '2020-01-01';
        $this->assertSame([], $c->campaignRows());

        $c->campaignUuid = 'x';
        $c->campaignEmpfaengerIds = [102];
        $this->assertSame([102], array_keys($c->campaignRows()), 'Angeschriebene verschwinden nicht waehrend des Versands');
    }

    public function testWunschortErweitertNichtImModusSchulungVoll(): void
    {
        $c = $this->component();
        $c->drillScopeName = 'posting_type';
        $c->campaignFilter['wunschort'] = 'duesseldorf';

        $this->assertArrayNotHasKey(103, $c->campaignRows());
    }

    public function testOptionenTragenDieBeschriftungAusDerListe(): void
    {
        $o = $this->component()->campaignFilterOptions();

        $this->assertSame(['duesseldorf' => 'Düsseldorf'], $o['wunschorte']);
        $this->assertSame(['thekenkraft' => 'Thekenkraft'], $o['taetigkeiten']);
    }

    public function testFensterZeigtFilterWarnungUndPassendenKnopf(): void
    {
        $c = $this->component();
        $c->campaignSelection = [101 => true, 102 => true, 104 => true];
        $html = $this->fenster($c->neu());

        foreach (['nachricht', 'von', 'bis', 'wunschort', 'taetigkeit', 'kontakt', 'warteliste', 'freier_termin'] as $feld) {
            $this->assertStringContainsString('"campaignFilter.' . $feld . '"', $html);
        }
        $this->assertStringContainsString("startCampaign('" . $c->campaignAuswahlKennung() . "')", html_entity_decode($html, ENT_QUOTES));
        $this->assertStringContainsString('3 von 3', $html);
        $this->assertStringContainsString('WhatsApp an 3 Personen senden', $html);
        $this->assertMatchesRegularExpression('#<strong>1 von 2</strong>\s+Personen mit „Termine ansehen“ finden gerade keinen freien Termin#u', $html);
        $this->assertStringContainsString('ACHTUNG: 1 von 2 finden gerade keinen freien Termin', $html);
        $this->assertStringContainsString('Thekenkraft, Kellner', $html, 'Taetigkeiten stehen an der Zeile');
        $this->assertStringNotContainsString('Filter zurücksetzen', $html);

        $c->campaignFilter['freier_termin'] = true;
        $html = $this->fenster($c->neu());
        $this->assertStringContainsString('WhatsApp an 2 Personen senden', $html);
        $this->assertStringNotContainsString('keinen freien Termin. Besser', $html);
        $this->assertStringContainsString('Filter zurücksetzen', $html);
        $this->assertStringNotContainsString('kampagne-zeile-101', $html);

        $c->campaignFilter['bis'] = '2020-01-01';
        $html = $this->fenster($c->neu());
        $this->assertStringContainsString('Niemand passt zu diesen Filtern', $html);
        $this->assertStringContainsString('WhatsApp an 0 Personen senden', $html);
    }

    /** Kampagnen-Fenster aus der ECHTEN Vorlage, Komponenten-Tags neutralisiert. */
    private function fenster(CampaignFilterProbe $c): string
    {
        $dir = dirname(__DIR__, 2) . '/resources/views/livewire/statistics/';
        $blade = (string) file_get_contents($dir . 'index.blade.php');
        $blade = substr($blade, (int) strrpos(substr($blade, 0, (int) strpos($blade, '$campaignEnabled = $this->campaignEnabled();')), '@php'));
        $blade = str_replace("@include('recruiting::livewire.statistics.campaign-filter')", (string) file_get_contents($dir . 'campaign-filter.blade.php'), $blade);
        $blade = (string) preg_replace('/@include\([^)]*\)/', '', $blade);
        $blade = (string) preg_replace('#<(/?)x-[\w.-]+#', '<$1div', $blade);

        $container = Container::getInstance();
        $container->instance('url', new class { public function route($name, $p = [], $abs = true) { return '/' . $name; } });
        $php = (new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), sys_get_temp_dir()))->compileString($blade);
        $__env = new \Illuminate\View\Factory(new \Illuminate\View\Engines\EngineResolver(), new \Illuminate\View\FileViewFinder(new \Illuminate\Filesystem\Filesystem(), []), new \Illuminate\Events\Dispatcher($container));

        $level = ob_get_level();
        ob_start();
        try {
            (function () use ($php, $__env) {
                eval('?>' . $php);
            })->call($c);

            return (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public function testPoolFolgtStatusUndTaetigkeitDerSeiteAberNichtDemOrt(): void
    {
        $r = fn (string $type, array $ids, string $t = 'Service', bool $zu = false) => ['type' => $type, 'ids' => $ids, 'group' => ['ort' => 'x', 'taetigkeit' => $t], 'posting_closed' => $zu];
        $rows = [$r('ohne_schulung', [1, 2]), $r('schulung', [3]), $r('ohne_schulung', [4], 'Logistik'), $r('ohne_schulung', [5], 'Service', true)];

        $this->assertSame([1, 2, 4], Index::campaignPoolFrom($rows, null, true));
        $this->assertSame([1, 2, 4, 5], Index::campaignPoolFrom($rows, null, false));
        $this->assertSame([1, 2], Index::campaignPoolFrom($rows, 'Service', true));
    }
}

/** #[Computed] gibt es nur im Livewire-Lebenszyklus — hier als echte Property. */
final class CampaignFilterProbe extends Index
{
    public array $campaignRows = [];
    public ?array $campaignProgress = null;
    public array $campaignTemplates = [];
    public array $campaignTemplatePreviews = [];

    protected function forgetCampaignRows(): void
    {
        $this->neu();
    }

    public function neu(): self
    {
        $this->campaignRows = $this->campaignRows();

        return $this;
    }
}

<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\PortalAppStand;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Psr\Log\NullLogger;

/**
 * Portal als App (Baustein D): was der Server sich merkt. Die App meldet sich selbst („läuft als App“),
 * der Browser nie; „Trotzdem weiter im Browser“ wird je Person gezählt.
 */
final class PortalAppStandTest extends TestCase
{
    private const TEAM = 3;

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
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();

        $own = dirname(__DIR__, 2);
        (require $own . '/database/migrations/2026_02_09_000008_create_rec_applicant_settings_table.php')->up();
        (require $own . '/database/migrations/2026_12_17_000004_create_rec_portal_app_tables.php')->up();
        $this->capsule->schema()->create('rec_employees', function ($t) {
            $t->increments('id');
            $t->integer('team_id')->nullable();
            $t->integer('rec_person_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('personnel_number')->nullable();
        });
        Carbon::setTestNow('2026-12-18 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $container = Container::getInstance();
        $container->forgetInstance('log');
        unset($container['log']);
        unset($container[ZeitSchalter::class]);
        Facade::clearResolvedInstances();
        Model::unsetConnectionResolver();
        Model::clearBootedModels();
        parent::tearDown();
    }

    private function dienst(int $team = self::TEAM): PortalAppStand
    {
        return new PortalAppStand(new class($team) extends ZeitSchalter {
            public function __construct(private int $team) {}

            public function teamId(): int
            {
                return $this->team;
            }
        });
    }

    private function schalter(mixed $wert): void
    {
        DB::table('rec_applicant_settings')->where('team_id', self::TEAM)->delete();
        DB::table('rec_applicant_settings')->insert(['team_id' => self::TEAM, 'settings' => json_encode(['portal_app_pflicht' => $wert])]);
    }

    public function test_schalter_ist_per_vorgabe_aus(): void
    {
        $this->assertFalse($this->dienst()->aktiv());
        $this->schalter(false);
        $this->assertFalse($this->dienst()->aktiv());
        $this->schalter(true);
        $this->assertTrue($this->dienst()->aktiv());
        $this->assertFalse($this->dienst(0)->aktiv(), 'ohne Team: aus');
    }

    public function test_ohne_tabellen_ist_es_aus_und_nichts_wirft(): void
    {
        $this->schalter(true);
        $this->capsule->schema()->drop('rec_portal_app_meldungen');
        $d = $this->dienst();

        $this->assertFalse($d->aktiv());
        $this->assertSame('aus', $d->fuer([5])['stand']);
        $this->assertFalse($d->weiterImBrowser(self::TEAM, 5, [5], 'anderes', 'iphone'));
        $d->appGemeldet(self::TEAM, 5, true, 'an');
        $this->assertSame(0, $d->uebersicht(self::TEAM)['meldungen']);
        $this->assertSame([], $d->meldungen(self::TEAM));
    }

    public function test_frisch_heisst_pflicht(): void
    {
        $this->schalter(true);
        $s = $this->dienst()->fuer([5]);

        $this->assertSame('pflicht', $s['stand']);
        $this->assertFalse($s['je_als_app']);
        $this->assertFalse($s['befreit']);
    }

    public function test_schalter_aus_heisst_aus_ohne_abfrage_der_meldungen(): void
    {
        $this->schalter(false);
        DB::table('rec_portal_app_meldungen')->insert(['team_id' => self::TEAM, 'rec_employee_id' => 5, 'grund' => 'kein_handy', 'geraet' => 'iphone', 'created_at' => now()]);

        $this->assertSame('aus', $this->dienst()->fuer([5])['stand']);
    }

    public function test_dreimal_weiter_im_browser_befreit(): void
    {
        $this->schalter(true);
        $d = $this->dienst();
        foreach (['2026-12-18 10:00:00', '2026-12-18 12:00:00'] as $wann) {
            Carbon::setTestNow($wann);
            $this->assertTrue($d->weiterImBrowser(self::TEAM, 5, [5], 'finde_nicht', 'iphone'));
        }
        $this->assertSame('pflicht', $d->fuer([5])['stand']);

        Carbon::setTestNow('2026-12-19 09:00:00');
        $this->assertTrue($d->weiterImBrowser(self::TEAM, 5, [5], 'gibt_es_nicht', 'iphone'));

        $this->assertSame('frei', $d->fuer([5])['stand']);
        $this->assertSame(3, DB::table('rec_portal_app_meldungen')->count());
    }

    /** Doppel-Tipp: zwei Meldungen innerhalb einer Minute zählen einmal. */
    public function test_doppel_tipp_zaehlt_einmal(): void
    {
        $this->schalter(true);
        $d = $this->dienst();
        $this->assertTrue($d->weiterImBrowser(self::TEAM, 5, [5], 'finde_nicht', 'iphone'));
        Carbon::setTestNow('2026-12-18 10:00:30');
        $this->assertTrue($d->weiterImBrowser(self::TEAM, 5, [5], 'finde_nicht', 'iphone'));

        $this->assertSame(1, DB::table('rec_portal_app_meldungen')->count());
    }

    /** Prüf-Lauf 17.12.: ein ANDERER Grund kurz danach ist kein Doppel-Tipp — „kein eigenes Handy“ muss ankommen. */
    public function test_anderer_grund_kurz_danach_wird_gespeichert(): void
    {
        $this->schalter(true);
        $d = $this->dienst();
        $this->assertTrue($d->weiterImBrowser(self::TEAM, 5, [5], 'anderes', 'iphone'));
        Carbon::setTestNow('2026-12-18 10:00:20');
        $this->assertTrue($d->weiterImBrowser(self::TEAM, 5, [5], 'kein_handy', 'iphone'));

        $this->assertSame(2, DB::table('rec_portal_app_meldungen')->count());
        $this->assertSame('frei', $d->fuer([5])['stand']);
    }

    public function test_kein_handy_befreit_sofort(): void
    {
        $this->schalter(true);
        $d = $this->dienst();
        $this->assertTrue($d->weiterImBrowser(self::TEAM, 5, [5], 'kein_handy', 'sonstiges'));

        $this->assertSame('frei', $d->fuer([5])['stand']);
    }

    public function test_unbekannter_grund_wird_nicht_gespeichert(): void
    {
        $this->schalter(true);
        $this->assertFalse($this->dienst()->weiterImBrowser(self::TEAM, 5, [5], 'DROP TABLE', 'iphone'));
        $this->assertSame(0, DB::table('rec_portal_app_meldungen')->count());
    }

    public function test_schalter_aus_speichert_keine_meldung(): void
    {
        $this->schalter(false);
        $this->assertFalse($this->dienst()->weiterImBrowser(self::TEAM, 5, [5], 'anderes', 'iphone'));
        $this->assertSame(0, DB::table('rec_portal_app_meldungen')->count());
    }

    /** RG + MA sind ein Mensch: gezählt und befreit wird über alle Anstellungen der Person. */
    public function test_meldungen_zaehlen_ueber_alle_anstellungen_der_person(): void
    {
        $this->schalter(true);
        $d = $this->dienst();
        $d->weiterImBrowser(self::TEAM, 5, [5, 6], 'finde_nicht', 'iphone');
        Carbon::setTestNow('2026-12-18 11:00:00');
        $d->weiterImBrowser(self::TEAM, 6, [5, 6], 'finde_nicht', 'iphone');
        Carbon::setTestNow('2026-12-18 12:00:00');
        $d->weiterImBrowser(self::TEAM, 6, [5, 6], 'finde_nicht', 'iphone');

        $this->assertSame('frei', $d->fuer([5, 6])['stand']);
        $this->assertSame('pflicht', $d->fuer([7])['stand'], 'ein anderer Mensch');
    }

    public function test_als_app_gemeldet_bleibt_fuer_immer_und_merkt_den_push_stand(): void
    {
        $this->schalter(true);
        $d = $this->dienst();
        $d->appGemeldet(self::TEAM, 5, true, 'offen');

        $z = DB::table('rec_portal_app_stand')->where('rec_employee_id', 5)->first();
        $this->assertSame('2026-12-18 10:00:00', (string) $z->app_seit);
        $this->assertSame('offen', $z->push_stand);
        $this->assertSame('hinweis', $d->fuer([5, 6])['stand'], 'gilt für die ganze Person');
        $this->assertTrue($d->fuer([6, 5])['je_als_app']);

        Carbon::setTestNow('2026-12-20 08:00:00');
        $d->appGemeldet(self::TEAM, 5, true, 'an');
        $z = DB::table('rec_portal_app_stand')->where('rec_employee_id', 5)->first();
        $this->assertSame('2026-12-18 10:00:00', (string) $z->app_seit, 'das erste Mal bleibt');
        $this->assertSame('2026-12-20 08:00:00', (string) $z->app_zuletzt_at);
        $this->assertSame('an', $z->push_stand);
        $this->assertSame(1, DB::table('rec_portal_app_stand')->count());
    }

    /** Besuche im Browser ändern nichts — sonst stünde nach jedem WhatsApp-Link „Benachrichtigungen offen“. */
    public function test_besuch_im_browser_aendert_nichts(): void
    {
        $this->schalter(true);
        $d = $this->dienst();
        $d->appGemeldet(self::TEAM, 5, false, 'abgelehnt');
        $this->assertSame(0, DB::table('rec_portal_app_stand')->count());

        $d->appGemeldet(self::TEAM, 5, true, 'an');
        $d->appGemeldet(self::TEAM, 5, false, 'abgelehnt');
        $this->assertSame('an', DB::table('rec_portal_app_stand')->value('push_stand'));
    }

    public function test_unbekannter_push_stand_laesst_den_alten_stehen(): void
    {
        $this->schalter(true);
        $d = $this->dienst();
        $d->appGemeldet(self::TEAM, 5, true, 'an');
        $d->appGemeldet(self::TEAM, 5, true, 'quatsch');

        $this->assertSame('an', DB::table('rec_portal_app_stand')->value('push_stand'));
    }

    public function test_uebersicht_zaehlt_je_person_und_nennt_die_meldungen(): void
    {
        $this->schalter(true);
        DB::table('rec_employees')->insert([
            ['id' => 5, 'team_id' => self::TEAM, 'rec_person_id' => 50, 'first_name' => 'Erika', 'last_name' => 'Muster', 'personnel_number' => 'RG100'],
            ['id' => 6, 'team_id' => self::TEAM, 'rec_person_id' => 50, 'first_name' => 'Erika', 'last_name' => 'Muster', 'personnel_number' => 'MA100'],
            ['id' => 7, 'team_id' => self::TEAM, 'rec_person_id' => null, 'first_name' => 'Tom', 'last_name' => 'Beispiel', 'personnel_number' => 'RG200'],
            ['id' => 8, 'team_id' => 99, 'rec_person_id' => null, 'first_name' => 'Fremd', 'last_name' => 'Team', 'personnel_number' => 'X1'],
        ]);
        $d = $this->dienst();
        $d->appGemeldet(self::TEAM, 5, true, 'an');
        $d->appGemeldet(self::TEAM, 6, true, 'abgelehnt');
        $d->appGemeldet(99, 8, true, 'an');
        $d->weiterImBrowser(self::TEAM, 7, [7], 'kein_handy', 'android');
        Carbon::setTestNow('2026-12-18 11:00:00');
        $d->weiterImBrowser(self::TEAM, 6, [5, 6], 'finde_nicht', 'iphone');

        $u = $d->uebersicht(self::TEAM);

        $this->assertSame(1, $u['als_app'], 'Erika zählt einmal, das fremde Team gar nicht');
        $this->assertSame(1, $u['push_an']);
        $this->assertSame(0, $u['push_abgelehnt'], 'an auf einem Gerät schlägt abgelehnt auf dem anderen');
        $this->assertSame(['finde_nicht' => 1, 'gibt_es_nicht' => 0, 'kein_handy' => 1, 'anderes' => 0], $u['gruende']);
        $this->assertSame(1, $u['befreit']);
        $this->assertSame(2, $u['meldungen']);
        $this->assertArrayNotHasKey('liste', $u, 'die Liste steht im HR-Schreibtisch, nicht mehr in den Einstellungen');

        $liste = $d->meldungen(self::TEAM);
        $this->assertCount(2, $liste);
        $this->assertSame(
            ['employee_id' => 6, 'name' => 'Erika Muster', 'nummer' => 'MA100', 'grund' => 'Findet das Symbol nicht', 'geraet' => 'iPhone', 'am' => '18.12.2026 11:00', 'befreit' => false],
            $liste[0],
        );
        $this->assertSame('Tom Beispiel', $liste[1]['name']);
        $this->assertTrue($liste[1]['befreit']);
        $this->assertSame('Kein eigenes Handy', $liste[1]['grund']);

        // Suche nach Name oder Personalnummer; das fremde Team taucht nie auf.
        $this->assertSame(['Tom Beispiel'], array_column($d->meldungen(self::TEAM, 'beisp'), 'name'));
        $this->assertSame(['Erika Muster'], array_column($d->meldungen(self::TEAM, 'ma100'), 'name'));
        $this->assertSame([], $d->meldungen(self::TEAM, 'fremd'));
        $this->assertSame([], $d->meldungen(0));
    }

    /** Sebastian 21.12.2026: die Liste war bei 200 gekappt — im HR-Schreibtisch wird geblaettert, nichts faellt weg. */
    public function test_meldungen_sind_nicht_gekappt(): void
    {
        $this->schalter(true);
        $akten = [];
        for ($i = 1; $i <= 230; $i++) {
            $akten[] = ['id' => 1000 + $i, 'team_id' => self::TEAM, 'rec_person_id' => null, 'first_name' => 'M', 'last_name' => (string) $i, 'personnel_number' => 'RG' . $i];
        }
        DB::table('rec_employees')->insert($akten);
        $d = $this->dienst();
        foreach ($akten as $a) {
            $d->weiterImBrowser(self::TEAM, $a['id'], [$a['id']], 'anderes', 'android');
        }

        $this->assertCount(230, $d->meldungen(self::TEAM));
        $this->assertSame(230, $d->uebersicht(self::TEAM)['meldungen']);
    }
}

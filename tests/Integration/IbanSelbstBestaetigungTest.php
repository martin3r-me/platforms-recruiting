<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\KontoWriter;
use Platform\Recruiting\Services\Vorschuss\IbanHinweisSender;
use Platform\Recruiting\Services\Vorschuss\IbanSelbstBestaetigung;
use Platform\Recruiting\Services\Vorschuss\IbanWache;
use Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen;

/**
 * Neue Bankverbindung im Portal mit dem Passwort bestätigen (Sebastian 08.12.2026): nur wer das Passwort der
 * Person kennt, macht eine IBAN sofort vertraut — und nur die IBAN, die er bestätigt hat.
 */
class IbanSelbstBestaetigungTest extends TestCase
{
    private const PASSWORT = 'Sommer-Regen-2026!';
    private const IBAN = 'DE89370400440532013000';
    private const ANDERE = 'AT611904300234573201';

    private Repository $cache;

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
        $container->instance('hash', new BcryptHasher(['rounds' => 4]));
        $own = dirname(__DIR__, 2);
        foreach ([
            '2026_05_20_000001_create_rec_employees_table',
            '2026_05_22_000001_add_personnel_number_to_rec_employees',
            '2026_11_30_000001_create_rec_vorschuss_tables',
            '2026_11_30_000002_create_rec_iban_beobachtungen',
            '2026_12_08_000001_add_selbst_bestaetigt_to_rec_iban_beobachtungen',
            '2026_02_09_000008_create_rec_applicant_settings_table',
        ] as $name) {
            (require "{$own}/database/migrations/{$name}.php")->up();
        }
        $schema = $capsule->schema();
        if (!$schema->hasColumn('rec_employees', 'rec_person_id')) {
            $schema->table('rec_employees', fn ($t) => $t->integer('rec_person_id')->nullable());
        }
        if (!$schema->hasColumn('rec_employees', 'person_key')) {
            $schema->table('rec_employees', fn ($t) => $t->string('person_key', 64)->nullable());
        }
        $schema->create('rec_persons', function ($t) {
            $t->increments('id');
            $t->string('password_hash')->nullable();
            $t->integer('merged_into_person_id')->nullable();
            $t->timestamp('registered_at')->nullable();
            $t->timestamp('sitzungen_ungueltig_ab')->nullable();
        });
    }

    public static function tearDownAfterClass(): void
    {
        Capsule::schema()->dropIfExists('rec_persons');
        Container::getInstance()->forgetInstance('config');
        Container::getInstance()->forgetInstance('log');
        Container::getInstance()->forgetInstance('hash');
        Facade::clearResolvedInstances();
    }

    protected function setUp(): void
    {
        Capsule::table('rec_iban_beobachtungen')->delete();
        Capsule::table('rec_employees')->delete();
        Capsule::table('rec_persons')->delete();
        Carbon::setTestNow('2026-12-08 10:00:00');
        Container::getInstance()->instance('log', new class {
            public function __call($m, $a) {}
        });
        Facade::clearResolvedInstance('log');
        Facade::clearResolvedInstance('hash');
        $this->cache = new Repository(new ArrayStore());
        // Konto seit einem Monat eingerichtet — das Passwort ist älter als die Frist (7 Tage).
        Capsule::table('rec_persons')->insert(['id' => 7, 'password_hash' => (new BcryptHasher(['rounds' => 4]))->make(self::PASSWORT),
            'registered_at' => '2026-11-08 10:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    private function wache(): IbanWache
    {
        $einst = new class extends VorschussEinstellungen {
            public function ganzzahl(string $key, int $standard, int $min, int $max): int { return 7; }
            public function teamId(): int { return 1; }
        };
        $sender = new class extends IbanHinweisSender {
            public function sende(RecEmployee $employee): string { return 'sent'; }
        };

        return new IbanWache($einst, $sender);
    }

    private function dienst(): IbanSelbstBestaetigung
    {
        return new IbanSelbstBestaetigung($this->wache(), $this->cache);
    }

    private function ma(int $id, ?string $iban, ?int $person = 7): RecEmployee
    {
        Capsule::table('rec_employees')->insert(['id' => $id, 'uuid' => 'u' . $id, 'team_id' => 1, 'first_name' => 'E', 'last_name' => 'M',
            'is_active' => true, 'iban' => $iban, 'rec_person_id' => $person, 'created_at' => now(), 'updated_at' => now()]);

        return RecEmployee::query()->findOrFail($id);
    }

    public function test_aendert_iban_nur_bei_anderer_nicht_leerer_iban(): void
    {
        $e = $this->ma(1, self::IBAN);
        $this->assertFalse(IbanSelbstBestaetigung::aendertIban($e, ['city' => 'Köln']), 'Blatt ohne IBAN');
        $this->assertFalse(IbanSelbstBestaetigung::aendertIban($e, ['iban' => 'DE89 3704 0044 0532 0130 00']), 'dieselbe, nur anders geschrieben');
        $this->assertFalse(IbanSelbstBestaetigung::aendertIban($e, ['iban' => '']), 'Leeren braucht kein Passwort');
        $this->assertTrue(IbanSelbstBestaetigung::aendertIban($e, ['iban' => self::ANDERE]));
        $this->assertTrue(IbanSelbstBestaetigung::aendertIban($this->ma(2, null), ['iban' => self::IBAN]), 'erste IBAN zählt als Änderung');
    }

    public function test_passwort_pruefen_ok_fehlt_falsch(): void
    {
        $e = $this->ma(1, self::IBAN);
        $d = $this->dienst();
        $this->assertTrue($d->kannBestaetigen($e, now()));
        $this->assertSame(IbanSelbstBestaetigung::FEHLT, $d->pruefe($e, ''));
        $this->assertSame(IbanSelbstBestaetigung::FALSCH, $d->pruefe($e, 'falsch'));
        $this->assertSame(IbanSelbstBestaetigung::OK, $d->pruefe($e, self::PASSWORT));
    }

    public function test_ohne_konto_oder_bei_zusammengefuehrter_person_gibt_es_nichts_zu_bestaetigen(): void
    {
        $d = $this->dienst();
        $this->assertFalse($d->kannBestaetigen($this->ma(1, self::IBAN, null), now()), 'Anstellung ohne Person');
        Capsule::table('rec_persons')->insert(['id' => 8, 'password_hash' => null, 'registered_at' => '2026-11-08 10:00:00']);
        $this->assertFalse($d->kannBestaetigen($this->ma(2, self::IBAN, 8), now()), 'Konto nicht eingerichtet');
        Capsule::table('rec_persons')->where('id', 7)->update(['merged_into_person_id' => 8]);
        $e = $this->ma(3, self::IBAN, 7);
        $this->assertFalse($d->kannBestaetigen($e, now()), 'zusammengeführt: kein Konto mehr');
        $this->assertFalse(KontoWriter::passwortStimmt(7, self::PASSWORT), 'auch das richtige Passwort zählt dann nicht');
    }

    /**
     * Review 08.12.2026: das Büro kann ein Konto zurücksetzen und sich über den angezeigten Einladungslink
     * selbst ein Passwort ausstellen. Ein frisches Passwort darf die Frist deshalb nicht abkürzen.
     */
    public function test_ein_frisches_passwort_kann_nichts_bestaetigen(): void
    {
        $d = $this->dienst();
        $e = $this->ma(1, self::IBAN);

        // Gerade erst registriert (z. B. nach „Konto zurücksetzen“ + neuer Einladung).
        Capsule::table('rec_persons')->where('id', 7)->update(['registered_at' => '2026-12-08 09:00:00']);
        $this->assertFalse($d->kannBestaetigen($e, now()), 'eine Stunde alt');

        // Alt registriert, aber Passwort gestern neu gesetzt („Passwort vergessen“ setzt sitzungen_ungueltig_ab).
        Capsule::table('rec_persons')->where('id', 7)->update(['registered_at' => '2026-10-01 09:00:00', 'sitzungen_ungueltig_ab' => '2026-12-07 09:00:00']);
        $this->assertFalse($d->kannBestaetigen($e, now()), 'gestern neu gesetzt');

        // Genau an der Frist und danach.
        Capsule::table('rec_persons')->where('id', 7)->update(['sitzungen_ungueltig_ab' => '2026-12-01 10:00:01']);
        $this->assertFalse($d->kannBestaetigen($e, now()), 'eine Sekunde vor Ablauf der 7 Tage');
        Capsule::table('rec_persons')->where('id', 7)->update(['sitzungen_ungueltig_ab' => '2026-12-01 10:00:00']);
        $this->assertTrue($d->kannBestaetigen($e, now()), 'genau 7 Tage alt');

        // Kein Zeitpunkt bekannt: kein Vertrauen.
        Capsule::table('rec_persons')->where('id', 7)->update(['registered_at' => null, 'sitzungen_ungueltig_ab' => null]);
        $this->assertFalse($d->kannBestaetigen($e, now()));
    }

    public function test_ein_leeres_passwort_zaehlt_nicht_als_fehlversuch(): void
    {
        $e = $this->ma(1, self::IBAN);
        $d = $this->dienst();
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(IbanSelbstBestaetigung::FEHLT, $d->pruefe($e, ''));
        }
        $this->assertSame(IbanSelbstBestaetigung::OK, $d->pruefe($e, self::PASSWORT));
    }

    public function test_nach_fuenf_fehlversuchen_ist_auch_das_richtige_passwort_gesperrt(): void
    {
        $e = $this->ma(1, self::IBAN);
        $d = $this->dienst();
        for ($i = 1; $i < IbanSelbstBestaetigung::MAX_VERSUCHE; $i++) {
            $this->assertSame(IbanSelbstBestaetigung::FALSCH, $d->pruefe($e, 'falsch' . $i));
        }
        $this->assertSame(IbanSelbstBestaetigung::GESPERRT, $d->pruefe($e, 'falsch'), 'der fünfte Fehlversuch sperrt');
        $this->assertSame(IbanSelbstBestaetigung::GESPERRT, $d->pruefe($e, self::PASSWORT), 'Sperre gilt auch für das richtige');

        Carbon::setTestNow('2026-12-08 10:16:00');
        $this->assertSame(IbanSelbstBestaetigung::OK, $d->pruefe($e, self::PASSWORT), 'nach 15 Minuten wieder frei');
    }

    public function test_ein_treffer_setzt_den_zaehler_zurueck(): void
    {
        $e = $this->ma(1, self::IBAN);
        $d = $this->dienst();
        for ($i = 1; $i < IbanSelbstBestaetigung::MAX_VERSUCHE; $i++) {
            $d->pruefe($e, 'falsch' . $i);
        }
        $this->assertSame(IbanSelbstBestaetigung::OK, $d->pruefe($e, self::PASSWORT));
        $this->assertSame(IbanSelbstBestaetigung::FALSCH, $d->pruefe($e, 'falsch'), 'zählt wieder von vorn');
    }

    public function test_vermerke_trifft_nur_akten_mit_genau_der_bestaetigten_iban(): void
    {
        $rg = $this->ma(1, self::IBAN);
        $ma = $this->ma(2, self::IBAN);          // Schwester mit gespiegelter IBAN
        $dritte = $this->ma(3, self::ANDERE);    // dieselbe Person, andere IBAN
        $fremd = $this->ma(4, self::IBAN, 99);   // anderer Mensch, zufällig dieselbe IBAN
        $w = $this->wache();
        foreach ([$rg, $ma, $dritte, $fremd] as $e) {
            $w->beobachte($e, now());
        }

        $this->assertSame(2, $this->dienst()->vermerke($rg, self::IBAN, now()));

        $this->assertTrue($w->vertraut(IbanWache::aktuelle(1), now()));
        $this->assertTrue($w->vertraut(IbanWache::aktuelle(2), now()), 'gespiegelte Schwester-Akte ist mit bestätigt');
        $this->assertFalse($w->vertraut(IbanWache::aktuelle(3), now()), 'andere IBAN bleibt in der Frist');
        $this->assertFalse($w->vertraut(IbanWache::aktuelle(4), now()), 'fremder Mensch bleibt unberührt');
    }

    public function test_vermerke_tut_nichts_wenn_die_akte_eine_andere_iban_traegt(): void
    {
        $e = $this->ma(1, self::ANDERE);
        $w = $this->wache();
        $w->beobachte($e, now());

        $this->assertSame(0, $this->dienst()->vermerke($e, self::IBAN, now()), 'bestätigt wurde eine IBAN, die nicht in der Akte steht');
        $this->assertFalse($w->vertraut(IbanWache::aktuelle(1), now()));
    }
}

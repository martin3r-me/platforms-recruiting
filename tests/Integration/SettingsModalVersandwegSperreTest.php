<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Crm\Models\CommsChannel;
use Platform\Recruiting\Livewire\Applicant\ApplicantSettingsModal;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVersandweg;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;

/**
 * Jobs anbieten (Gesamtpruefung C1, 13.11.2026): Schalter und Freigeber sind in
 * Dispo → Einstellungen gesperrt — das Einstellungsfenster der Bewerberliste
 * schreibt aber das ganze settings-JSON zurueck. Beide Schluessel kommen beim
 * Speichern IMMER aus dem gespeicherten Stand: kein gefaelschtes
 * settings[...] aendert sie, ein veraltetes Fenster loescht sie nicht.
 * Harness wie SettingsModalThemenTest.
 */
class SettingsModalVersandwegSperreTest extends TestCase
{
    private const TEAM = 4713;

    public static function setUpBeforeClass(): void
    {
        $container = Container::getInstance();
        $container->instance('config', new ConfigRepository(['activity-log' => ['events' => []]]));

        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setEventDispatcher(new Dispatcher($container));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        Model::unguard();

        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        $container->instance('auth', self::authStub());
        $container->instance('log', new class {
            public function __call($m, $a) {}
        });
        // addError() holt die geteilten Fehler ueber app('view'), der Beutel liegt
        // in Livewires DataStore (Muster DispoDressSendFormTest).
        $container->instance('view', new class {
            public function getShared(): array
            {
                return [];
            }
        });
        $container->singleton(\Livewire\Mechanisms\DataStore::class);
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstance('log');

        self::runRealMigrations();
    }

    public static function tearDownAfterClass(): void
    {
        $c = Container::getInstance();
        $c->forgetInstance('log');
        $c->forgetInstance('view');
        $c->forgetInstance(\Livewire\Mechanisms\DataStore::class);
        Facade::clearResolvedInstances();
    }

    protected function setUp(): void
    {
        Capsule::table('rec_applicant_settings')->delete();
        Capsule::table('rec_applicant_settings')->insert(['team_id' => self::TEAM, 'settings' => json_encode([])]);
    }

    public function test_gefaelschte_werte_aendern_schalter_und_freigeber_nicht(): void
    {
        $this->speichereRoh([DispoJobVersandweg::SETTING_AKTIV => true, DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);

        $m = $this->offen();
        $m->settings[DispoJobVersandweg::SETTING_AKTIV] = false;
        $m->settings[DispoJobVersandweg::SETTING_FREIGEBER] = 'anna@rg.de';
        $m->settings['comms_topic_text_ask'] = 'Worum geht es?';
        $m->save();

        $roh = $this->roh();
        $this->assertTrue($roh[DispoJobVersandweg::SETTING_AKTIV], 'Schalter bleibt an');
        $this->assertSame('markus@rg.de', $roh[DispoJobVersandweg::SETTING_FREIGEBER], 'Freigeber bleibt');
        $this->assertSame('Worum geht es?', $roh['comms_topic_text_ask'], 'andere Schluessel werden weiter gespeichert');
    }

    public function test_fehlen_beide_schluessel_legt_ein_gefaelschtes_settings_sie_nicht_an(): void
    {
        $m = $this->offen();
        $m->settings[DispoJobVersandweg::SETTING_AKTIV] = true;
        $m->settings[DispoJobVersandweg::SETTING_FREIGEBER] = 'anna@rg.de';
        $m->save();

        $roh = $this->roh();
        $this->assertArrayNotHasKey(DispoJobVersandweg::SETTING_AKTIV, $roh);
        $this->assertArrayNotHasKey(DispoJobVersandweg::SETTING_FREIGEBER, $roh);
    }

    public function test_veraltetes_fenster_loescht_die_schluessel_nicht(): void
    {
        // Fenster geoeffnet, BEVOR der Freigeber eingetragen wurde ...
        $m = $this->offen();
        // ... dann in Dispo → Einstellungen eingetragen ...
        $this->speichereRoh([DispoJobVersandweg::SETTING_AKTIV => true, DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        // ... und das alte Fenster gespeichert.
        $m->settings['comms_topic_text_ask'] = 'Neu';
        $m->save();

        $roh = $this->roh();
        $this->assertTrue($roh[DispoJobVersandweg::SETTING_AKTIV]);
        $this->assertSame('markus@rg.de', $roh[DispoJobVersandweg::SETTING_FREIGEBER]);
        $this->assertSame('Neu', $roh['comms_topic_text_ask']);
    }

    public function test_vorschuss_und_waesche_schluessel_sind_nicht_faelschbar_und_nicht_im_fenster(): void
    {
        // IBAN-Schutz 30.11.2026: das zahlende Konto hat eine eigene, gesperrte Maske. Über dieses Fenster
        // (z. B. $wire.set) darf es sich nicht umlenken lassen — und die Firmen-IBAN gehört nicht in den Browser.
        $konto = ['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']];
        $this->speichereRoh(['vorschuss_konten' => $konto, 'vorschuss_aktiv' => true, 'waesche_preise' => ['hemd' => ['preis_cent' => 2500, 'reinigung_cent' => 400]]]);

        $m = $this->offen();
        $this->assertArrayNotHasKey('vorschuss_konten', $m->settings, 'Firmenkonto nicht im Fenster');
        $this->assertArrayNotHasKey('waesche_preise', $m->settings);
        $m->settings['vorschuss_konten'] = ['RG' => ['inhaber' => 'Dieb', 'iban' => 'AT611904300234573201', 'bic' => '']];
        $m->settings['vorschuss_aktiv'] = false;
        $m->settings['vorschuss_iban_frist_tage'] = 1;
        $m->settings['waesche_preise'] = [];
        $m->settings['comms_topic_text_ask'] = 'Neu';
        $m->save();

        $roh = $this->roh();
        $this->assertSame($konto, $roh['vorschuss_konten']);
        $this->assertTrue($roh['vorschuss_aktiv']);
        $this->assertArrayNotHasKey('vorschuss_iban_frist_tage', $roh, 'auch neue Vorschuss-Schlüssel werden nicht angelegt');
        $this->assertSame(2500, $roh['waesche_preise']['hemd']['preis_cent']);
        $this->assertSame('Neu', $roh['comms_topic_text_ask']);
        $this->assertArrayNotHasKey('vorschuss_konten', $m->settings, 'auch nach dem Speichern nicht im Fenster');
    }

    public function test_veraltetes_fenster_loescht_die_vorschuss_schluessel_nicht(): void
    {
        $m = $this->offen();
        $this->speichereRoh(['vorschuss_konten' => ['RG' => ['inhaber' => 'RG', 'iban' => 'DE89370400440532013000', 'bic' => '']], 'vorschuss_mail_emails' => ['chef@rg.de']]);
        $m->settings['comms_topic_text_ask'] = 'Neu';
        $m->save();

        $roh = $this->roh();
        $this->assertSame('DE89370400440532013000', $roh['vorschuss_konten']['RG']['iban']);
        $this->assertSame(['chef@rg.de'], $roh['vorschuss_mail_emails']);
    }

    public function test_zeit_schluessel_bleiben_erhalten_und_sind_nicht_faelschbar(): void
    {
        $this->speichereRoh([ZeitSchalter::SETTING_AKTIV => true, ZeitSchalter::SETTING_ENTSPERREN => ['chef@rg.de']]);

        $m = $this->offen();
        $m->settings[ZeitSchalter::SETTING_AKTIV] = false;
        $m->settings[ZeitSchalter::SETTING_ENTSPERREN] = ['fremd@rg.de'];
        $m->settings['comms_topic_text_ask'] = 'Neu';
        $m->save();

        $roh = $this->roh();
        $this->assertTrue($roh[ZeitSchalter::SETTING_AKTIV]);
        $this->assertSame(['chef@rg.de'], $roh[ZeitSchalter::SETTING_ENTSPERREN]);
        $this->assertSame('Neu', $roh['comms_topic_text_ask']);
    }

    public function test_veraltetes_fenster_loescht_die_zeit_schluessel_nicht_und_legt_keine_an(): void
    {
        $m = $this->offen();
        $this->speichereRoh([ZeitSchalter::SETTING_AKTIV => true, ZeitSchalter::SETTING_ENTSPERREN => ['chef@rg.de']]);
        $m->save();
        $this->assertTrue($this->roh()[ZeitSchalter::SETTING_AKTIV]);
        $this->assertSame(['chef@rg.de'], $this->roh()[ZeitSchalter::SETTING_ENTSPERREN]);

        Capsule::table('rec_applicant_settings')->where('team_id', self::TEAM)->update(['settings' => json_encode([])]);
        $m2 = $this->offen();
        $m2->settings[ZeitSchalter::SETTING_AKTIV] = true;
        $m2->save();
        $this->assertArrayNotHasKey(ZeitSchalter::SETTING_AKTIV, $this->roh());
    }

    private function speichereRoh(array $werte): void
    {
        Capsule::table('rec_applicant_settings')->where('team_id', self::TEAM)
            ->update(['settings' => json_encode(array_merge($this->roh(), $werte))]);
    }

    private function offen(): ApplicantSettingsModal
    {
        $m = new ApplicantSettingsModal();
        $m->openSettings();
        $m->modalShow = true;

        return $m;
    }

    private function roh(): array
    {
        return (array) json_decode((string) Capsule::table('rec_applicant_settings')->where('team_id', self::TEAM)->value('settings'), true);
    }

    private static function authStub(): object
    {
        $benutzerListe = new class {
            public function orderBy(string $spalte): self
            {
                return $this;
            }

            public function get(): \Illuminate\Support\Collection
            {
                return new \Illuminate\Support\Collection();
            }
        };

        $team = new class (self::TEAM, $benutzerListe) {
            public function __construct(public int $id, private object $benutzerListe)
            {
            }

            public function users(): object
            {
                return $this->benutzerListe;
            }
        };

        $benutzer = new class ($team) {
            public function __construct(public object $currentTeam)
            {
            }
        };

        return new class ($benutzer) {
            public function __construct(private object $benutzer)
            {
            }

            public function user(): object
            {
                return $this->benutzer;
            }

            public function id(): ?int
            {
                return 42;
            }
        };
    }

    private static function runRealMigrations(): void
    {
        $own = dirname(__DIR__, 2);
        $crm = self::packageRootOf(CommsChannel::class);

        $files = [
            [$own, 'database/migrations/2026_02_09_000008_create_rec_applicant_settings_table.php'],
            [$own, 'database/migrations/2026_02_12_000002_create_rec_service_hours_table.php'],
            [$own, 'database/migrations/2026_04_29_000001_create_rec_source_platforms_table.php'],
            [$crm, 'database/migrations/2026_01_14_000003_create_comms_channels_table.php'],
            [$own, 'database/migrations/2026_06_12_000001_create_rec_intake_channels_table.php'],
        ];

        foreach ($files as [$root, $relative]) {
            $path = $root . '/' . $relative;
            if (!file_exists($path)) {
                throw new \RuntimeException("Migration fehlt: {$path}");
            }
            $migration = require $path;
            $migration->up();
        }
    }

    private static function packageRootOf(string $class): string
    {
        $file = (new \ReflectionClass($class))->getFileName();
        if ($file === false) {
            throw new \RuntimeException("Keine Datei fuer {$class}");
        }

        $dir = dirname($file);
        while ($dir !== '/' && $dir !== '' && !file_exists($dir . '/composer.json')) {
            $dir = dirname($dir);
        }

        if (!file_exists($dir . '/composer.json')) {
            throw new \RuntimeException("Paketwurzel von {$class} nicht gefunden");
        }

        return $dir;
    }
}

<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\Dispo\Settings;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVersandweg;

/**
 * Schalter + Freigeber (Spec 2026-11-13, 6.1/6.3) GEGEN DIE KOMPONENTE: save() laeuft echt,
 * nur der angemeldete Nutzer wird ueber nutzer() gesetzt. Plus die Zaehlung ohneNeuesPortal.
 */
class DispoSettingsVersandwegTest extends TestCase
{
    private const TEAM = 7;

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
        $container->instance('config', new ConfigRepository(['recruiting' => ['zas' => ['inbound_team_id' => self::TEAM]]]));
        // addError() holt die geteilten Fehler ueber app('view'), der Beutel liegt
        // in Livewires DataStore (Muster SettingsModalThemenTest).
        $container->instance('view', new class {
            public function getShared(): array
            {
                return [];
            }
        });
        $container->singleton(\Livewire\Mechanisms\DataStore::class);

        $own = dirname(__DIR__, 2);
        foreach ([
            'database/migrations/2026_02_09_000008_create_rec_applicant_settings_table.php',
            'database/migrations/2026_02_09_000001_create_rec_positions_table.php',
            'database/migrations/2026_05_20_000001_create_rec_employees_table.php',
            'database/migrations/2026_10_21_000001_add_is_test_to_rec_employees.php',
            'database/migrations/2026_05_21_000002_create_rec_employee_hr_data_table.php',
            'database/migrations/2026_05_21_000003_add_full_hr_field_set_to_rec_employees_and_hr_data.php',
            'database/migrations/2026_09_24_000001_add_portal_v2_since_to_rec_employees.php',
        ] as $rel) {
            (require $own . '/' . $rel)->up();
        }
    }

    public static function tearDownAfterClass(): void
    {
        Container::getInstance()->forgetInstance('config');
        Container::getInstance()->forgetInstance('view');
        Container::getInstance()->forgetInstance(\Livewire\Mechanisms\DataStore::class);
        Facade::clearResolvedInstances();
    }

    protected function setUp(): void
    {
        foreach (['rec_applicant_settings', 'rec_employee_hr_data', 'rec_employees'] as $t) {
            Capsule::table($t)->delete();
        }
    }

    private static function komponente(?string $email, array $props = [], ?array $plattformNutzer = null): Settings
    {
        $c = new class extends Settings {
            public mixed $testNutzer = null;
            /** null = jede Adresse gilt als vorhandener Nutzer (aeltere Tests). */
            public ?array $plattformNutzer = null;

            protected function nutzer(): mixed
            {
                return $this->testNutzer;
            }

            protected function istPlattformNutzer(string $email): bool
            {
                return $this->plattformNutzer === null || in_array($email, $this->plattformNutzer, true);
            }

            /** Die Validierung braucht die Livewire-Laufzeit und ist nicht Gegenstand dieses Tests. */
            public function validate($rules = null, $messages = [], $attributes = [], $dataOverrides = [])
            {
                return [];
            }

            public function __get($name)
            {
                return method_exists($this, $name) ? $this->{$name}() : parent::__get($name);
            }

            public function __unset($name)
            {
            }
        };
        $c->testNutzer = $email === null ? null : (object) ['email' => $email];
        $c->plattformNutzer = $plattformNutzer;
        $c->escalationTime1 = '14:00';
        $c->escalationTime2 = '15:00';
        $c->escalationTime3 = '16:00';
        foreach ($props as $k => $v) {
            $c->{$k} = $v;
        }

        return $c;
    }

    private static function einstellungen(array $werte = []): RecApplicantSettings
    {
        $s = RecApplicantSettings::getOrCreateForTeam(self::TEAM);
        foreach ($werte as $k => $v) {
            $s->setSetting($k, $v);
        }
        $s->save();

        return $s;
    }

    private static function frisch(): RecApplicantSettings
    {
        return RecApplicantSettings::where('team_id', self::TEAM)->first();
    }

    public function test_ohne_freigeber_darf_jeder_aendern(): void
    {
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['versandwegAktiv' => '1', 'freigeberEmail' => ' Markus@RG.de ', 'escalationTime1' => '13:30']);
        $this->assertFalse($c->versandwegGesperrt());
        $c->save();

        $s = self::frisch();
        $this->assertTrue(DispoJobVersandweg::aktiv($s));
        $this->assertSame('markus@rg.de', DispoJobVersandweg::freigeberEmail($s));
        $this->assertSame('13:30', $s->getSetting('dispo_escalation_time_1'));
    }

    public function test_zeit_schalter_und_liste_werden_normalisiert_gespeichert_und_geladen(): void
    {
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['zeitStempelnAktiv' => '1', 'zeitEntsperrenEmails' => " Chef@RG.de \r\nchef@rg.de\n\nanna@rg.de"]);
        $c->save();

        $s = self::frisch();
        $this->assertTrue($s->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_AKTIV));
        $this->assertSame(['chef@rg.de', 'anna@rg.de'], $s->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_ENTSPERREN));
        $this->assertSame("chef@rg.de\nanna@rg.de", $c->zeitEntsperrenEmails);

        $neu = self::komponente('anna@rg.de');
        $neu->mount();
        $this->assertSame('1', $neu->zeitStempelnAktiv);
        $this->assertSame("chef@rg.de\nanna@rg.de", $neu->zeitEntsperrenEmails);
    }

    public function test_vorschuss_und_waesche_preise_speichern_und_laden(): void
    {
        self::einstellungen();
        $c = self::komponente('anna@rg.de');
        $c->mount();
        $this->assertSame(['preis' => '25,00', 'reinigung' => '4,00'], $c->waeschePreise['hemd'], 'Standard nach Markus');
        $this->assertSame('80', $c->vorschussProzent);
        $this->assertSame('70', $c->vorschussProzentStkl6);

        $c->waeschePreise['hemd'] = ['preis' => '27,5', 'reinigung' => '4,50'];
        $c->vorschussAktiv = '1';
        $c->vorschussProzentStkl6 = '65';
        $c->vorschussMail = "Markus@RG.de\nkaputt";
        $c->vorschussKonten['RG'] = ['inhaber' => ' RheinGedeck  GmbH ', 'iban' => 'de89 3704 0044 0532 0130 00', 'bic' => ''];
        $c->save();

        $s = self::frisch();
        $V = \Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::class;
        $this->assertSame(['preis_cent' => 2750, 'reinigung_cent' => 450], $s->getSetting('waesche_preise')['hemd']);
        $this->assertTrue($s->getSetting($V::SETTING_AKTIV));
        $this->assertFalse($s->getSetting($V::SETTING_OHNE_FREIGABE));
        $this->assertSame(65, $s->getSetting($V::SETTING_PROZENT_STKL6));
        $this->assertSame(['markus@rg.de'], $s->getSetting($V::SETTING_MAIL));
        $this->assertSame(['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']], $s->getSetting($V::SETTING_KONTEN), 'leeres MA-Konto wird nicht gespeichert');

        $neu = self::komponente('anna@rg.de');
        $neu->mount();
        $this->assertSame(['preis' => '27,50', 'reinigung' => '4,50'], $neu->waeschePreise['hemd']);
        $this->assertSame('DE89370400440532013000', $neu->vorschussKonten['RG']['iban']);
    }

    public function test_ungueltige_iban_speichert_aus_dem_vorschuss_block_nichts(): void
    {
        self::einstellungen();
        $c = self::komponente('anna@rg.de');
        $c->mount();
        $c->vorschussAktiv = '1';
        $c->vorschussKonten['MA'] = ['inhaber' => 'MA UG', 'iban' => 'DE89370400440532013001', 'bic' => ''];
        $c->escalationTime1 = '13:30';
        $c->save();

        $s = self::frisch();
        $this->assertNull($s->getSetting(\Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::SETTING_AKTIV), 'Schalter nicht übernommen');
        $this->assertNull($s->getSetting(\Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::SETTING_KONTEN));
        $this->assertSame('13:30', $s->getSetting('dispo_escalation_time_1'), 'der Rest wird gespeichert');
        $this->assertSame('DE89370400440532013001', $c->vorschussKonten['MA']['iban'], 'Eingabe bleibt zum Korrigieren stehen');
    }

    public function test_vorschuss_konten_nicht_berechtigt_bleiben_unveraendert(): void
    {
        $V = \Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::class;
        self::einstellungen([
            DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de',
            $V::SETTING_KONTEN => ['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']],
        ]);
        $c = self::komponente('anna@rg.de');
        $c->mount();
        $c->vorschussKonten['RG'] = ['inhaber' => 'Betrüger', 'iban' => 'AT611904300234573201', 'bic' => ''];
        $c->vorschussAktiv = '1';
        $c->save();

        $s = self::frisch();
        $this->assertSame('RheinGedeck GmbH', $s->getSetting($V::SETTING_KONTEN)['RG']['inhaber']);
        $this->assertNull($s->getSetting($V::SETTING_AKTIV));
        $this->assertSame('RheinGedeck GmbH', $c->vorschussKonten['RG']['inhaber'], 'Ansicht zeigt den gespeicherten Stand');
    }

    public function test_zeit_felder_berechtigt_gespeichert(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente('markus@rg.de', ['zeitStempelnAktiv' => '1', 'zeitEntsperrenEmails' => 'chef@rg.de']);
        $this->assertFalse($c->zeitGesperrt());
        $c->save();

        $s = self::frisch();
        $this->assertTrue($s->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_AKTIV));
        $this->assertSame(['chef@rg.de'], $s->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_ENTSPERREN));
    }

    public function test_zeit_felder_nicht_berechtigt_bleiben_unveraendert_auch_bei_direktem_setzen(): void
    {
        self::einstellungen([
            DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de',
            \Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_AKTIV => true,
            \Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_ENTSPERREN => ['chef@rg.de'],
        ]);
        $c = self::komponente('anna@rg.de', ['zeitStempelnAktiv' => '', 'zeitEntsperrenEmails' => 'anna@rg.de', 'escalationTime1' => '13:30']);
        $this->assertTrue($c->zeitGesperrt());
        $c->save();

        $s = self::frisch();
        $this->assertTrue($s->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_AKTIV));
        $this->assertSame(['chef@rg.de'], $s->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_ENTSPERREN));
        $this->assertSame('13:30', $s->getSetting('dispo_escalation_time_1'), 'Rest wird gespeichert');
        $this->assertSame('1', $c->zeitStempelnAktiv, 'Ansicht zeigt den gespeicherten Stand');
        $this->assertSame('chef@rg.de', $c->zeitEntsperrenEmails);
    }

    public function test_zeit_liste_trennt_an_komma_semikolon_leerzeichen_und_verwirft_ohne_at(): void
    {
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['zeitEntsperrenEmails' => "a@x.de, B@x.de;c@x.de  kaputt\nA@x.de"]);
        $c->save();
        $this->assertSame(['a@x.de', 'b@x.de', 'c@x.de'], self::frisch()->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_ENTSPERREN));
    }

    public function test_fremder_aendert_schalter_und_freigeber_nicht_den_rest_schon(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_AKTIV => true, DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente('anna@rg.de', ['versandwegAktiv' => '', 'freigeberEmail' => 'anna@rg.de', 'escalationTime1' => '13:30']);
        $this->assertTrue($c->versandwegGesperrt());
        $c->save();

        $s = self::frisch();
        $this->assertTrue(DispoJobVersandweg::aktiv($s), 'Schalter bleibt an');
        $this->assertSame('markus@rg.de', DispoJobVersandweg::freigeberEmail($s), 'Freigeber bleibt');
        $this->assertSame('13:30', $s->getSetting('dispo_escalation_time_1'), 'uebrige Einstellungen werden gespeichert');
        $this->assertSame('1', $c->versandwegAktiv);
        $this->assertSame('markus@rg.de', $c->freigeberEmail, 'Ansicht zeigt wieder den gespeicherten Stand');
    }

    public function test_freigeber_aendert_beides(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_AKTIV => true, DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente(' MARKUS@rg.de ', ['versandwegAktiv' => '', 'freigeberEmail' => 'clara@rg.de']);
        $this->assertFalse($c->versandwegGesperrt());
        $c->save();

        $s = self::frisch();
        $this->assertFalse(DispoJobVersandweg::aktiv($s));
        $this->assertSame('clara@rg.de', DispoJobVersandweg::freigeberEmail($s));
    }

    public function test_freigeber_leeren_gibt_die_einstellung_wieder_frei(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        self::komponente('markus@rg.de', ['freigeberEmail' => '  '])->save();

        $s = self::frisch();
        $this->assertNull(DispoJobVersandweg::freigeberEmail($s));
        $this->assertTrue(DispoJobVersandweg::darfEinstellungenAendern(DispoJobVersandweg::freigeberEmail($s), (object) ['email' => 'jeder@rg.de']));
    }

    public function test_freigeber_muss_gueltige_adresse_sein_rest_wird_gespeichert(): void
    {
        foreach (['markus(at)rg.de', 'markus@', 'kein text mit leerzeichen@rg.de'] as $falsch) {
            self::einstellungen([DispoJobVersandweg::SETTING_AKTIV => false]);
            $c = self::komponente('anna@rg.de', ['versandwegAktiv' => '1', 'freigeberEmail' => $falsch, 'escalationTime1' => '13:30'], ['markus@rg.de']);
            $c->save();

            $s = self::frisch();
            $this->assertFalse(DispoJobVersandweg::aktiv($s), $falsch . ': Schalter wird nicht gespeichert');
            $this->assertNull(DispoJobVersandweg::freigeberEmail($s), $falsch);
            $this->assertSame('13:30', $s->getSetting('dispo_escalation_time_1'), $falsch . ': der Rest wird gespeichert');
            $this->assertStringContainsString('gültige E-Mail', (string) $c->getErrorBag()->first('freigeberEmail'), $falsch);
            $this->assertSame($falsch, $c->freigeberEmail, $falsch . ': Eingabe bleibt zum Korrigieren stehen');
        }
    }

    public function test_freigeber_muss_vorhandener_nutzer_sein(): void
    {
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['versandwegAktiv' => '1', 'freigeberEmail' => 'markus@rg.dee'], ['markus@rg.de']);
        $c->save();

        $s = self::frisch();
        $this->assertFalse(DispoJobVersandweg::aktiv($s));
        $this->assertNull(DispoJobVersandweg::freigeberEmail($s));
        $this->assertStringContainsString('Kein Nutzer', (string) $c->getErrorBag()->first('freigeberEmail'));
    }

    public function test_vorhandener_nutzer_wird_klein_und_ohne_leerzeichen_verglichen(): void
    {
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['versandwegAktiv' => '1', 'freigeberEmail' => '  Markus@RG.de '], ['markus@rg.de']);
        $c->save();

        $this->assertSame('markus@rg.de', DispoJobVersandweg::freigeberEmail(self::frisch()));
        $this->assertFalse($c->getErrorBag()->any());
    }

    public function test_gesperrter_nutzer_mit_altem_feldinhalt_speichert_den_rest_ohne_fehler(): void
    {
        // Gespeicherter Freigeber ist (inzwischen) kein Nutzer mehr — der Gesperrte
        // darf trotzdem den Rest speichern, die Pruefung der zwei Felder greift nicht.
        self::einstellungen([DispoJobVersandweg::SETTING_AKTIV => true, DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente('anna@rg.de', ['versandwegAktiv' => '1', 'freigeberEmail' => 'markus@rg.de', 'escalationTime1' => '13:30'], []);
        $c->save();

        $s = self::frisch();
        $this->assertSame('13:30', $s->getSetting('dispo_escalation_time_1'));
        $this->assertSame('markus@rg.de', DispoJobVersandweg::freigeberEmail($s));
        $this->assertFalse($c->getErrorBag()->any());
    }

    public function test_fehler_steht_am_feld(): void
    {
        $blade = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/settings.blade.php');
        $feld = strpos($blade, 'wire:model="freigeberEmail"');
        $fehler = strpos($blade, "@error('freigeberEmail')");
        $this->assertNotFalse($fehler);
        $this->assertGreaterThan($feld, $fehler);
        $this->assertLessThan(strpos($blade, '</label>', (int) $feld), $fehler, 'direkt am Feld');
    }

    private function mitarbeiter(array $o = [], ?string $status = null): int
    {
        $id = (int) Capsule::table('rec_employees')->insertGetId($o + [
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'team_id' => self::TEAM, 'first_name' => 'E', 'last_name' => 'M',
            'is_active' => true, 'portal_token' => 't' . uniqid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($status !== null) {
            Capsule::table('rec_employee_hr_data')->insert(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'team_id' => $o['team_id'] ?? self::TEAM,
                'rec_employee_id' => $id, 'export_status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    public function test_ohne_neues_portal_zaehlt_nur_aktiv_go_ma_und_leeres_portal_v2_since(): void
    {
        $this->mitarbeiter([], 'GO');                                                    // zaehlt
        $this->mitarbeiter([], 'MA');                                                    // zaehlt
        $this->mitarbeiter([]);                                                          // ohne HR-Datensatz = GO, zaehlt
        $this->mitarbeiter(['portal_v2_since' => '2026-10-01 00:00:00'], 'GO');          // umgestellt
        $this->mitarbeiter(['is_active' => false], 'GO');                                // inaktiv
        $this->mitarbeiter([], 'INAKTIV');                                               // anderer Status
        $this->mitarbeiter(['team_id' => 99], 'GO');                                     // anderes Team

        $this->assertSame(3, DispoJobVersandweg::ohneNeuesPortal(self::TEAM));
    }
}

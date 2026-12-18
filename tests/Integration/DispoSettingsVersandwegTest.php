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
        Container::getInstance()->instance('log', new class {
            public function __call($m, $a) {}
        });
        Facade::clearResolvedInstance('log');
        $this->mails = new class extends \Platform\Recruiting\Services\Vorschuss\SicherheitsMail {
            public array $gesendet = [];
            public function senden(int $teamId, array $an, string $betreff, string $text, string $tag): int
            {
                $this->gesendet[] = compact('an', 'betreff', 'text', 'tag');

                return count($an);
            }
        };
        Container::getInstance()->instance(\Platform\Recruiting\Services\Vorschuss\SicherheitsMail::class, $this->mails);
    }

    private object $mails;

    protected function tearDown(): void
    {
        Container::getInstance()->forgetInstance(\Platform\Recruiting\Services\Vorschuss\SicherheitsMail::class);
        Container::getInstance()->forgetInstance('log');
        Facade::clearResolvedInstance('log');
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
        // Wie mount(): das Feld zeigt den gespeicherten Eintrag, und die Seite merkt sich diesen Stand
        // (freigeberGeladen) — erst danach kommen die Eingaben des Tests.
        $gespeichert = RecApplicantSettings::where('team_id', self::TEAM)->first();
        if ($gespeichert !== null) {
            $c->freigeberEmail = (string) ($gespeichert->getSetting(DispoJobVersandweg::SETTING_FREIGEBER) ?? '');
            $c->freigeberGeladen = (string) (DispoJobVersandweg::freigeberEmail($gespeichert) ?? '');
        }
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

    public function test_ueberhang_schalter_wird_gespeichert_geladen_und_bleibt_sonst_aus(): void
    {
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['zeitStempelnAktiv' => '1']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting(\Platform\Recruiting\Services\Zeit\DispoUeberhang::SETTING_AKTIV), 'Standard: aus');

        $c = self::komponente('anna@rg.de', ['zeitStempelnAktiv' => '1', 'zeitUeberhangAktiv' => '1']);
        $c->save();
        $this->assertTrue(self::frisch()->getSetting(\Platform\Recruiting\Services\Zeit\DispoUeberhang::SETTING_AKTIV));

        $neu = self::komponente('anna@rg.de');
        $neu->mount();
        $this->assertSame('1', $neu->zeitUeberhangAktiv);
    }

    /** Markus 16.12.2026: Erinnerung ans Auschecken — eigener Schalter, Vorgabe aus, im Modal vor Ueberschreiben geschuetzt. */
    public function test_auscheck_erinnerung_schalter_wird_gespeichert_geladen_und_bleibt_sonst_aus(): void
    {
        $k = \Platform\Recruiting\Services\Zeit\AuscheckErinnerung::SETTING_AKTIV;
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['zeitStempelnAktiv' => '1']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting($k), 'Standard: aus');

        $c = self::komponente('anna@rg.de', ['zeitStempelnAktiv' => '1', 'zeitAuscheckErinnerung' => '1']);
        $c->save();
        $this->assertTrue(self::frisch()->getSetting($k));

        $neu = self::komponente('anna@rg.de');
        $neu->mount();
        $this->assertSame('1', $neu->zeitAuscheckErinnerung);

        $this->assertContains($k, \Platform\Recruiting\Livewire\Applicant\ApplicantSettingsModal::gesperrteSchluessel([]));
        $view = file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/settings.blade.php');
        $this->assertStringContainsString('wire:model="zeitAuscheckErinnerung"', $view);
        $this->assertStringContainsString('Ans Auschecken erinnern (Benachrichtigung)', $view);
    }

    /** Markus 16.12.2026: Ende nachmelden — eigener Schalter, Vorgabe aus, im Modal vor Ueberschreiben geschuetzt. */
    public function test_nachmelden_schalter_wird_gespeichert_geladen_und_bleibt_sonst_aus(): void
    {
        $k = \Platform\Recruiting\Services\Zeit\ZeitNachmelden::SETTING_AKTIV;
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['zeitStempelnAktiv' => '1', 'zeitAuscheckErinnerung' => '1']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting($k), 'Standard: aus — auch wenn die Erinnerung an ist');

        $c = self::komponente('anna@rg.de', ['zeitStempelnAktiv' => '1', 'zeitNachmelden' => '1']);
        $c->save();
        $this->assertTrue(self::frisch()->getSetting($k));
        $this->assertFalse((bool) self::frisch()->getSetting(\Platform\Recruiting\Services\Zeit\AuscheckErinnerung::SETTING_AKTIV), 'die Schalter haengen nicht aneinander');

        $neu = self::komponente('anna@rg.de');
        $neu->mount();
        $this->assertSame('1', $neu->zeitNachmelden);

        $this->assertContains($k, \Platform\Recruiting\Livewire\Applicant\ApplicantSettingsModal::gesperrteSchluessel([]));
        $view = file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/settings.blade.php');
        $this->assertStringContainsString('wire:model="zeitNachmelden"', $view);
        $this->assertStringContainsString('Ende nachmelden nach dem Zeitfenster', $view);
        $this->assertStringContainsString('Der Mitarbeiter meldet sein Ende, die Projektleitung gibt es frei.', $view);
    }

    /** Baustein D (12/2026): Portal als App am Handy — eigener Schalter, Vorgabe aus, geschuetzt, mit Uebersicht. */
    public function test_portal_app_pflicht_schalter_wird_gespeichert_geladen_und_ist_geschuetzt(): void
    {
        $k = \Platform\Recruiting\Services\PortalAppStand::SETTING_AKTIV;
        $this->assertSame('portal_app_pflicht', $k);
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['zeitStempelnAktiv' => '1']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting($k), 'Standard: aus');

        $c = self::komponente('anna@rg.de', ['portalAppPflicht' => '1']);
        $c->save();
        $this->assertTrue(self::frisch()->getSetting($k));
        $this->assertFalse((bool) self::frisch()->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_AKTIV), 'hängt nicht am Stempeln');

        $neu = self::komponente('anna@rg.de');
        $neu->mount();
        $this->assertSame('1', $neu->portalAppPflicht);

        $this->assertContains($k, \Platform\Recruiting\Livewire\Applicant\ApplicantSettingsModal::gesperrteSchluessel([]));
    }

    public function test_portal_app_pflicht_nur_der_freigeber_schaltet(): void
    {
        $k = \Platform\Recruiting\Services\PortalAppStand::SETTING_AKTIV;
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente('anna@rg.de', ['portalAppPflicht' => '1']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting($k));
        $this->assertSame('', $c->portalAppPflicht, 'das Feld zeigt wieder den gespeicherten Stand');
    }

    public function test_portal_app_kasten_steht_nur_im_bereich_mitarbeiter_und_zeigt_die_uebersicht(): void
    {
        self::einstellungen();
        foreach (['alle' => true, 'mitarbeiter' => true, 'disposition' => false, 'zugriffe' => false] as $bereich => $da) {
            $html = self::rendere($bereich);
            $this->assertSame($da, str_contains($html, 'Portal als App am Handy'), $bereich);
            $this->assertSame($da, str_contains($html, 'wire:model="portalAppPflicht"'), $bereich);
        }
        $html = self::rendere('mitarbeiter');
        foreach (['Erst einschalten, wenn Ablage und Benachrichtigung auf einem echten iPhone und einem echten Android-Handy ausprobiert sind.',
                  'Haben die App', 'Benachrichtigungen an', 'Benachrichtigungen abgelehnt', 'In Ruhe gelassen', 'Noch keine Meldungen.'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        // Sebastian 21.12.2026: die Liste der Meldungen steht im HR-Schreibtisch, hier nur Zahl und Verweis.
        $blade = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/settings.blade.php');
        $this->assertStringNotContainsString("\$appUebersicht['liste']", $blade);
        $this->assertStringContainsString("route('recruiting.dashboard.hr-desk', ['tab' => 'mitarbeiter', 'liste' => 'app'])", $blade);
        $this->assertStringContainsString('recruiting.dashboard.hr-desk', (string) file_get_contents(dirname(__DIR__, 2) . '/routes/web.php'));
    }

    /** Sebastian 17.12.2026: Tour abgenommen — Schalter „für alle“, Vorgabe aus, geschuetzt, nur Freigeber. */
    public function test_tour_fuer_alle_schalter_wird_gespeichert_geladen_und_ist_geschuetzt(): void
    {
        $k = \Platform\Recruiting\Services\PortalTour::SETTING_ALLE;
        $this->assertSame('portal_tour_fuer_alle', $k);
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['portalAppPflicht' => '1']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting($k), 'Standard: aus');

        $c = self::komponente('anna@rg.de', ['portalTourFuerAlle' => '1']);
        $c->save();
        $this->assertTrue(self::frisch()->getSetting($k));
        $this->assertFalse((bool) self::frisch()->getSetting(\Platform\Recruiting\Services\PortalAppStand::SETTING_AKTIV), 'hängt nicht an der App-Pflicht');

        $neu = self::komponente('anna@rg.de');
        $neu->mount();
        $this->assertSame('1', $neu->portalTourFuerAlle);

        $this->assertContains($k, \Platform\Recruiting\Livewire\Applicant\ApplicantSettingsModal::gesperrteSchluessel([]));
        $this->assertFalse(\Platform\Recruiting\Models\RecApplicantSettings::DEFAULT_SETTINGS[$k]);
    }

    public function test_tour_fuer_alle_nur_der_freigeber_schaltet(): void
    {
        $k = \Platform\Recruiting\Services\PortalTour::SETTING_ALLE;
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente('anna@rg.de', ['portalTourFuerAlle' => '1']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting($k));
        $this->assertSame('', $c->portalTourFuerAlle);
    }

    public function test_tour_kasten_steht_nur_im_bereich_mitarbeiter(): void
    {
        self::einstellungen();
        foreach (['alle' => true, 'mitarbeiter' => true, 'disposition' => false, 'zugriffe' => false] as $bereich => $da) {
            $html = self::rendere($bereich);
            $this->assertSame($da, str_contains($html, 'Kurze Tour im Portal'), $bereich);
            $this->assertSame($da, str_contains($html, 'wire:model="portalTourFuerAlle"'), $bereich);
        }
        $this->assertStringContainsString('Wer sie schon gesehen hat, findet sie im Profil unter „Kurze Tour ansehen“.', self::rendere('mitarbeiter'));
    }

    /** Sebastian 17.12.2026: Hauptschalter „Alle aktiven Mitarbeiter nutzen das neue Portal“ — Vorgabe aus, geschuetzt, nur Freigeber. */
    public function test_portal_neu_fuer_alle_schalter_wird_gespeichert_geladen_und_ist_geschuetzt(): void
    {
        $k = \Platform\Recruiting\Services\PortalNeuFuerAlle::SETTING;
        self::einstellungen();
        $c = self::komponente('anna@rg.de', ['portalTourFuerAlle' => '1']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting($k), 'Standard: aus, hängt nicht am Tour-Schalter');

        $c = self::komponente('anna@rg.de', ['portalNeuFuerAlle' => '1']);
        $c->save();
        $this->assertTrue(self::frisch()->getSetting($k));
        $this->assertFalse((bool) self::frisch()->getSetting(\Platform\Recruiting\Services\PortalTour::SETTING_ALLE), 'schaltet die Tour nicht mit');

        $neu = self::komponente('anna@rg.de');
        $neu->mount();
        $this->assertSame('1', $neu->portalNeuFuerAlle);

        $c = self::komponente('anna@rg.de', ['portalNeuFuerAlle' => '']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting($k), 'lässt sich wieder ausschalten');

        $this->assertContains($k, \Platform\Recruiting\Livewire\Applicant\ApplicantSettingsModal::gesperrteSchluessel([]));
    }

    /** Sebastian 18.12.2026: Karte „Jobangebote“ im neuen Portal führt ins bisherige Portal der Webseite — Adresse hier, leer = aus. */
    public function test_jobangebote_adresse_wird_gespeichert_geladen_und_ist_geschuetzt(): void
    {
        $k = \Platform\Recruiting\Services\PortalJobangebote::SETTING;
        self::einstellungen();
        $c = self::komponente('anna@rg.de');
        $c->save();
        $this->assertNull(self::frisch()->getSetting($k), 'Standard: leer, keine Karte');

        $c = self::komponente('anna@rg.de', ['jobangeboteUrl' => '  https://rheingedeck.de/intern/admin/ ']);
        $c->save();
        $this->assertSame('https://rheingedeck.de/intern/admin/', self::frisch()->getSetting($k));
        $this->assertSame('https://rheingedeck.de/intern/admin/', $c->jobangeboteUrl);
        $this->assertFalse($c->getErrorBag()->has('jobangeboteUrl'));

        $neu = self::komponente('anna@rg.de');
        $neu->mount();
        $this->assertSame('https://rheingedeck.de/intern/admin/', $neu->jobangeboteUrl);

        $c = self::komponente('anna@rg.de', ['jobangeboteUrl' => '']);
        $c->save();
        $this->assertNull(self::frisch()->getSetting($k), 'leeren schaltet die Karte ab');

        $this->assertContains($k, \Platform\Recruiting\Livewire\Applicant\ApplicantSettingsModal::gesperrteSchluessel([]));
    }

    public function test_jobangebote_adresse_ohne_https_wird_nicht_gespeichert(): void
    {
        $k = \Platform\Recruiting\Services\PortalJobangebote::SETTING;
        self::einstellungen([$k => 'https://alt.example/']);
        $c = self::komponente('anna@rg.de', ['jobangeboteUrl' => 'javascript:alert(1)']);
        $c->save();

        $this->assertSame('https://alt.example/', self::frisch()->getSetting($k), 'der gespeicherte Wert bleibt');
        $this->assertTrue($c->getErrorBag()->has('jobangeboteUrl'));
        $this->assertSame('javascript:alert(1)', $c->jobangeboteUrl, 'die Eingabe bleibt zum Korrigieren stehen');
    }

    public function test_jobangebote_adresse_nur_der_freigeber_aendert(): void
    {
        $k = \Platform\Recruiting\Services\PortalJobangebote::SETTING;
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de', $k => 'https://alt.example/']);
        $c = self::komponente('anna@rg.de', ['jobangeboteUrl' => 'https://boese.example/']);
        $c->save();

        $this->assertSame('https://alt.example/', self::frisch()->getSetting($k));
        $this->assertSame('https://alt.example/', $c->jobangeboteUrl);
    }

    public function test_jobangebote_kasten_steht_nur_im_bereich_mitarbeiter(): void
    {
        self::einstellungen();
        foreach (['alle' => true, 'mitarbeiter' => true, 'disposition' => false, 'zugriffe' => false] as $bereich => $da) {
            $html = self::rendere($bereich);
            $this->assertSame($da, str_contains($html, 'Jobangebote im bisherigen Portal'), $bereich);
            $this->assertSame($da, str_contains($html, 'wire:model="jobangeboteUrl"'), $bereich);
        }
        $this->assertStringContainsString('Leer lassen, dann gibt es die Karte nicht.', self::rendere('mitarbeiter'));
    }

    public function test_portal_neu_fuer_alle_nur_der_freigeber_schaltet(): void
    {
        $k = \Platform\Recruiting\Services\PortalNeuFuerAlle::SETTING;
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente('anna@rg.de', ['portalNeuFuerAlle' => '1']);
        $c->save();
        $this->assertFalse((bool) self::frisch()->getSetting($k));
        $this->assertSame('', $c->portalNeuFuerAlle);
    }

    public function test_portal_neu_kasten_steht_nur_im_bereich_mitarbeiter_und_sagt_was_passiert(): void
    {
        self::einstellungen();
        foreach (['alle' => true, 'mitarbeiter' => true, 'disposition' => false, 'zugriffe' => false] as $bereich => $da) {
            $html = self::rendere($bereich);
            $this->assertSame($da, str_contains($html, 'Neues Mitarbeiterportal für alle'), $bereich);
            $this->assertSame($da, str_contains($html, 'wire:model="portalNeuFuerAlle"'), $bereich);
        }
        $html = self::rendere('mitarbeiter');
        $this->assertStringContainsString('Wer heute noch im alten Portal ist, wird nach dem Einschalten innerhalb von zehn Minuten ebenfalls umgestellt.', $html);
        $this->assertStringContainsString('Ausschalten stellt niemanden zurück.', $html);
        $this->assertStringContainsString('gilt danach für alle', $html);
        $this->assertStringNotContainsString('verschickt wird dabei nichts', $html, 'stimmte nur für den Umstellvorgang selbst (Prüf-Lauf 17.12.)');
        $this->assertStringContainsString('Noch im alten Portal:', $html);
    }

    public function test_auscheck_erinnerung_laeuft_alle_zehn_minuten(): void
    {
        $provider = file_get_contents(dirname(__DIR__, 2) . '/src/RecruitingServiceProvider.php');
        $this->assertStringContainsString('\\Platform\\Recruiting\\Console\\Commands\\AuscheckErinnerungSenden::class', $provider);
        $this->assertMatchesRegularExpression("/Schedule::command\\('recruiting:auscheck-erinnerung'\\)\\s*->everyTenMinutes\\(\\)/", $provider);
        $this->assertSame('recruiting:auscheck-erinnerung', (new \Platform\Recruiting\Console\Commands\AuscheckErinnerungSenden())->getName());
    }

    /** Markus 16.12.2026: je Filiale eine Adresse fuer die Sammelmeldung „nachgemeldete Zeiten“. */
    public function test_filiale_speichert_die_adresse_fuer_zeit_meldungen_und_weist_ungueltige_ab(): void
    {
        $own = dirname(__DIR__, 2) . '/database/migrations/';
        if (!Capsule::schema()->hasTable('rec_dispo_filiale_settings')) {
            (require $own . '2026_08_24_000001_create_rec_dispo_filiale_settings_table.php')->up();
            (require $own . '2026_10_08_000002_add_decline_check_to_rec_dispo_filiale_settings.php')->up();
        }
        (require $own . '2026_12_17_000003_add_zeit_meldung_email_to_rec_dispo_filiale_settings.php')->up();
        Capsule::table('rec_dispo_filiale_settings')->delete();
        $zeile = fn () => Capsule::table('rec_dispo_filiale_settings')->where('team_id', self::TEAM)->where('filial_nr', 100)->first();

        $c = self::komponente('anna@rg.de', ['filialeDutyPhone' => [100 => '0170 1'], 'filialeZeitMeldungEmail' => [100 => ' Sheran@RG.de ']]);
        $c->saveFiliale(100);
        $this->assertSame(['sheran@rg.de', '0170 1'], [$zeile()->zeit_meldung_email, $zeile()->duty_phone]);
        $this->assertSame('sheran@rg.de', $c->filialeZeitMeldungEmail[100]);
        $this->assertSame(100, $c->savedFilialNr);

        // Ungueltig: nichts wird gespeichert, auch das Diensthandy nicht.
        $c = self::komponente('anna@rg.de', ['filialeDutyPhone' => [100 => '0170 2'], 'filialeZeitMeldungEmail' => [100 => 'sheran, janine']]);
        $c->saveFiliale(100);
        $this->assertSame(['sheran@rg.de', '0170 1'], [$zeile()->zeit_meldung_email, $zeile()->duty_phone]);
        $this->assertNotSame(100, $c->savedFilialNr);
        $this->assertTrue($c->getErrorBag()->has('filialeZeitMeldungEmail.100'));

        // Leer: Adresse weg.
        $c = self::komponente('anna@rg.de', ['filialeDutyPhone' => [100 => '0170 1'], 'filialeZeitMeldungEmail' => [100 => '']]);
        $c->saveFiliale(100);
        $this->assertNull($zeile()->zeit_meldung_email);
    }

    public function test_speichern_aus_einem_teilbereich_laesst_den_rest_stehen(): void
    {
        self::einstellungen([
            'dispo_escalation_time_1' => '13:15',
            'dispo_confirmation_template_id' => 42,
            'dispo_training_leader_emails' => ['tl@rg.de'],
            \Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_AKTIV => true,
        ]);
        $c = self::komponente('anna@rg.de');
        $c->mount(true, 'zugriffe');
        $this->assertSame('zugriffe', $c->bereich);
        $c->eventOnlyEmails = 'event@rg.de';
        $c->save();

        $s = self::frisch();
        $this->assertSame(['event@rg.de'], $s->getSetting('dispo_event_only_emails'));
        $this->assertSame('13:15', $s->getSetting('dispo_escalation_time_1'), 'Disposition unverändert');
        $this->assertSame(42, $s->getSetting('dispo_confirmation_template_id'));
        $this->assertSame(['tl@rg.de'], $s->getSetting('dispo_training_leader_emails'));
        $this->assertTrue($s->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_AKTIV), 'Zeiterfassung unverändert');

        $unbekannt = self::komponente('anna@rg.de');
        $unbekannt->mount(true, 'irgendwas');
        $this->assertSame('alle', $unbekannt->bereich);
    }

    /**
     * Einstellungen-Seite (30.11.2026): jeder Kasten der Dispo-Einstellungen erscheint in genau einem Bereich,
     * jeder Bereich hat einen Speichern-Knopf — gerendert mit der ECHTEN Vorlage.
     */
    public function test_jeder_kasten_erscheint_nur_in_seinem_bereich(): void
    {
        self::einstellungen();
        $marken = [
            'Bestätigungs-Template (WhatsApp, freigegeben)' => ['alle', 'disposition'],
            'Eskalation aktiv' => ['alle', 'disposition'],
            'Filial-Konfiguration' => ['alle', 'disposition'],
            'Jobs anbieten: Versandweg' => ['alle', 'disposition'],
            'CRM-Zuordnung offen' => ['alle', 'disposition'],
            'Stempeln im Mitarbeiter-Portal (Test)' => ['alle', 'mitarbeiter'],
            'E-Mail-Adressen der Freigeber' => ['alle', 'zugriffe'],
            'Zugriff „Nur Veranstaltungen"' => ['alle', 'zugriffe'],
            'Zugriff „Schulungsbewertung"' => ['alle', 'zugriffe'],
            'Erledigte Zeiten wieder öffnen: auf diese Adressen' => ['alle', 'zugriffe'],
        ];
        foreach (['alle', 'disposition', 'mitarbeiter', 'zugriffe'] as $bereich) {
            $html = self::rendere($bereich);
            foreach ($marken as $text => $soll) {
                $this->assertSame(in_array($bereich, $soll, true), str_contains($html, $text),
                    "Bereich {$bereich}: „{$text}“ " . (in_array($bereich, $soll, true) ? 'fehlt' : 'erscheint fälschlich'));
            }
            $this->assertGreaterThanOrEqual(1, substr_count($html, 'wire:click="save"'), "Bereich {$bereich}: Speichern-Knopf fehlt");
            $this->assertSame(in_array($bereich, ['alle', 'zugriffe'], true) ? 1 : 0, substr_count($html, 'wire:model="freigeberEmail"'), "Bereich {$bereich}: Freigeber-Feld");
        }
    }

    public function test_speichern_aus_mitarbeiter_schaltet_die_zeiterfassung_und_laesst_den_rest(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de', 'dispo_event_only_emails' => ['event@rg.de'], 'dispo_escalation_time_2' => '15:30']);
        $c = self::komponente('markus@rg.de');
        $c->mount(true, 'mitarbeiter');
        $c->zeitStempelnAktiv = '1';
        $c->save();

        $s = self::frisch();
        $this->assertTrue($s->getSetting(\Platform\Recruiting\Services\Zeit\ZeitSchalter::SETTING_AKTIV));
        $this->assertSame(['event@rg.de'], $s->getSetting('dispo_event_only_emails'));
        $this->assertSame('15:30', $s->getSetting('dispo_escalation_time_2'));
        $this->assertSame('markus@rg.de', DispoJobVersandweg::freigeberEmail($s), 'Freigeber bleibt, obwohl sein Feld hier nicht zu sehen ist');
        $this->assertTrue($c->saved);
    }

    public function test_speichern_aus_disposition_aendert_den_freigeber_nicht(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente('markus@rg.de');
        $c->mount(true, 'disposition');
        $c->escalationTime1 = '12:00';
        $c->save();

        $s = self::frisch();
        $this->assertSame('12:00', $s->getSetting('dispo_escalation_time_1'));
        $this->assertSame('markus@rg.de', DispoJobVersandweg::freigeberEmail($s));
    }

    private static function rendere(string $bereich): string
    {
        $c = new class extends Settings {
            public mixed $testNutzer = null;
            public array $templates = [];
            public array $filialen = [200 => 'DUS'];
            public array $whatsappChannels = [];
            public array $declineCheckCounts = [];
            public array $contactLinkReport = ['total' => 0, 'rows' => []];
            public bool $versandwegGesperrt = false;
            public int $ohneNeuesPortal = 0;
            public \Illuminate\Support\Collection $filialeSettings;
            protected function nutzer(): mixed
            {
                return $this->testNutzer;
            }
            public function validate($rules = null, $messages = [], $attributes = [], $dataOverrides = [])
            {
                return [];
            }
        };
        $c->filialeSettings = new \Illuminate\Support\Collection();
        $c->testNutzer = (object) ['email' => 'anna@rg.de'];
        $c->escalationTime1 = '14:00';
        $c->escalationTime2 = '15:00';
        $c->escalationTime3 = '16:00';
        $c->eingebettet = true;
        $c->bereich = $bereich;
        $c->filialeChannelId = [200 => ''];
        $c->filialeDutyPhone = [200 => ''];
        $c->filialeDeclineCheck = [200 => false];

        $compiler = new class(new \Illuminate\Filesystem\Filesystem(), sys_get_temp_dir()) extends \Illuminate\View\Compilers\BladeCompiler {
            protected function compileComponentTags($value)
            {
                return $value;
            }
        };
        $php = $compiler->compileString((string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/settings.blade.php'));
        // Hilfe-Knopf (@include) braucht die View-Fabrik — für die Bereichsprüfung ohne Belang.
        $php = (string) preg_replace('/<\?php echo \$__env->make\(\'recruiting::anleitungen\._hilfe\'.*?\?>/s', '', $php);
        $datei = sys_get_temp_dir() . '/dispo-bereich-' . getmypid() . '-' . uniqid() . '.php';
        file_put_contents($datei, $php);

        $daten = [
            '__env'  => new \Illuminate\View\Factory(new \Illuminate\View\Engines\EngineResolver(), new \Illuminate\View\FileViewFinder(new \Illuminate\Filesystem\Filesystem(), []), new \Illuminate\Events\Dispatcher()),
            'errors' => new \Illuminate\Support\ViewErrorBag(),
        ];
        foreach ((new \ReflectionObject($c))->getProperties(\ReflectionProperty::IS_PUBLIC) as $eig) {
            if (!$eig->isStatic() && $eig->isInitialized($c)) {
                $daten[$eig->getName()] = $eig->getValue($c);
            }
        }
        $lauf = function (string $__pfad, array $__daten): string {
            extract($__daten);
            ob_start();
            try {
                include $__pfad;
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }

            return (string) ob_get_clean();
        };
        try {
            return \Closure::bind($lauf, $c, get_class($c))($datei, $daten);
        } finally {
            @unlink($datei);
        }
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

    /** Sebastian 09.12.2026: Markus UND Clara als Freigeber — das Feld nimmt mehrere Adressen. */
    public function test_mehrere_freigeber_werden_gespeichert_und_beide_duerfen_aendern(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'sebastian@bhg.de']);
        $c = self::komponente('sebastian@bhg.de', ['freigeberEmail' => ' Markus@rg.de ;  CLARA@rg.de, markus@rg.de']);
        $c->save();

        $s = self::frisch();
        $this->assertSame('markus@rg.de, clara@rg.de', $s->getSetting(DispoJobVersandweg::SETTING_FREIGEBER), 'einheitlich gespeichert, ohne Doppelte');
        $this->assertTrue(DispoJobVersandweg::istFreigeber($s, (object) ['email' => 'clara@rg.de']));
        $this->assertTrue(DispoJobVersandweg::istFreigeber($s, (object) ['email' => 'MARKUS@rg.de']));
        $this->assertFalse(DispoJobVersandweg::istFreigeber($s, (object) ['email' => 'sebastian@bhg.de']), 'wer sich austrägt, ist raus');

        // Die Meldung geht an JEDE beteiligte Adresse einzeln — auch an den, der gerade ausgetragen wurde.
        $this->assertCount(1, $this->mails->gesendet);
        $an = $this->mails->gesendet[0]['an'];
        foreach (['sebastian@bhg.de', 'markus@rg.de', 'clara@rg.de'] as $adresse) {
            $this->assertContains($adresse, $an);
        }
        $this->assertNotContains('markus@rg.de, clara@rg.de', $an, 'nie der ganze Text als eine Adresse');

        // Clara ändert etwas, Anna nicht.
        $this->assertFalse(self::komponente('clara@rg.de')->versandwegGesperrt());
        $this->assertFalse(self::komponente('markus@rg.de')->versandwegGesperrt());
        $this->assertTrue(self::komponente('anna@rg.de')->versandwegGesperrt());
    }

    /**
     * Review 09.12.2026: zwei Freigeber, zwei offene Fenster. Wer in einem ALTEN Fenster etwas anderes speichert,
     * dreht die inzwischen geänderte Freigeber-Liste nicht zurück.
     */
    public function test_altes_fenster_ueberschreibt_die_inzwischen_geaenderte_liste_nicht(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de, clara@rg.de']);
        $clara = self::komponente('clara@rg.de');           // Claras Fenster zeigt „markus, clara“
        $markus = self::komponente('markus@rg.de');
        $markus->freigeberEmail = 'markus@rg.de, clara@rg.de, dora@rg.de';
        $markus->save();                                    // Markus trägt Dora dazu
        $this->mails->gesendet = [];

        $clara->escalationTime1 = '13:30';                  // Clara ändert nur etwas anderes
        $clara->save();

        $s = self::frisch();
        $this->assertSame('markus@rg.de, clara@rg.de, dora@rg.de', $s->getSetting(DispoJobVersandweg::SETTING_FREIGEBER), 'Dora bleibt drin');
        $this->assertSame('13:30', $s->getSetting('dispo_escalation_time_1'), 'Claras eigentliche Änderung ist gespeichert');
        $this->assertSame([], $this->mails->gesendet, 'kein Wechsel, keine Meldung');
    }

    public function test_altes_fenster_mit_eigener_listen_aenderung_wird_abgewiesen(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de, clara@rg.de']);
        $clara = self::komponente('clara@rg.de');
        $markus = self::komponente('markus@rg.de');
        $markus->freigeberEmail = 'markus@rg.de, clara@rg.de, dora@rg.de';
        $markus->save();

        $clara->freigeberEmail = 'clara@rg.de';             // Clara will Markus austragen — auf altem Stand
        $clara->save();

        $this->assertTrue($clara->getErrorBag()->has('freigeberEmail'));
        $this->assertStringContainsString('inzwischen von jemand anderem geändert', $clara->getErrorBag()->first('freigeberEmail'));
        $this->assertSame('markus@rg.de, clara@rg.de, dora@rg.de', self::frisch()->getSetting(DispoJobVersandweg::SETTING_FREIGEBER));
    }

    public function test_die_fehlermeldung_nennt_die_falsche_adresse(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente('markus@rg.de', ['freigeberEmail' => 'markus@rg.de, clara-ohne-at'], ['markus@rg.de']);
        $c->save();
        $this->assertStringContainsString('clara-ohne-at', $c->getErrorBag()->first('freigeberEmail'));

        $c = self::komponente('markus@rg.de', ['freigeberEmail' => 'markus@rg.de, fremd@rg.de'], ['markus@rg.de']);
        $c->save();
        $this->assertStringContainsString('fremd@rg.de', $c->getErrorBag()->first('freigeberEmail'));
        $this->assertSame('markus@rg.de', self::frisch()->getSetting(DispoJobVersandweg::SETTING_FREIGEBER));
    }

    public function test_eine_ungueltige_adresse_in_der_liste_speichert_gar_nichts(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);
        $c = self::komponente('markus@rg.de', ['freigeberEmail' => 'markus@rg.de, tippfehler@rg.de'], ['markus@rg.de', 'clara@rg.de']);
        $c->save();

        $this->assertTrue($c->getErrorBag()->has('freigeberEmail'));
        $this->assertSame('markus@rg.de', self::frisch()->getSetting(DispoJobVersandweg::SETTING_FREIGEBER), 'unbekannter Nutzer: Liste bleibt wie vorher');
        $this->assertSame([], $this->mails->gesendet);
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
        $this->assertCount(1, $this->mails->gesendet, 'Freigeber-Wechsel wird gemeldet');
        $this->assertContains('markus@rg.de', $this->mails->gesendet[0]['an'], 'der alte Freigeber erfährt es');
        $this->assertContains('clara@rg.de', $this->mails->gesendet[0]['an']);

        $this->mails->gesendet = [];
        self::komponente('clara@rg.de', ['versandwegAktiv' => '', 'freigeberEmail' => 'clara@rg.de'])->save();
        $this->assertSame([], $this->mails->gesendet, 'unverändert: keine Mail');
    }

    public function test_sich_selbst_als_freigeber_eintragen_wird_gemeldet(): void
    {
        self::einstellungen([\Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::SETTING_MAIL => ['buero@rg.de']]);
        self::komponente('dieb@rg.de', ['freigeberEmail' => 'dieb@rg.de'], ['dieb@rg.de'])->save();

        $this->assertSame('dieb@rg.de', DispoJobVersandweg::freigeberEmail(self::frisch()));
        $this->assertCount(1, $this->mails->gesendet);
        $this->assertContains('buero@rg.de', $this->mails->gesendet[0]['an'], 'die Vorschuss-Empfänger erfahren es');
        $this->assertStringContainsString('jetzt: dieb@rg.de', $this->mails->gesendet[0]['text']);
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

    public function test_austragen_schalter_merkt_den_einschaltzeitpunkt_und_nur_der_freigeber_schaltet(): void
    {
        $k = \Platform\Recruiting\Services\Zas\Dispo\Jobs\ZasAustragenSchalter::SETTING_AB;
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de']);

        self::komponente('anna@rg.de', ['zasAustragenAktiv' => '1', 'freigeberEmail' => 'markus@rg.de'])->save();
        $this->assertNull(self::frisch()->getSetting($k), 'Fremder schaltet nicht ein');

        $c = self::komponente('markus@rg.de', ['zasAustragenAktiv' => '1', 'freigeberEmail' => 'markus@rg.de']);
        $c->save();
        $ab = self::frisch()->getSetting($k);
        $this->assertNotNull(\Platform\Recruiting\Services\Zas\Dispo\Jobs\ZasAustragenSchalter::lesen($ab));
        $this->assertSame('1', $c->zasAustragenAktiv);

        self::komponente('markus@rg.de', ['zasAustragenAktiv' => '1', 'freigeberEmail' => 'markus@rg.de'])->save();
        $this->assertSame($ab, self::frisch()->getSetting($k), 'erneutes Speichern verschiebt den Zeitpunkt nicht');

        self::komponente('anna@rg.de', ['zasAustragenAktiv' => '', 'freigeberEmail' => 'markus@rg.de'])->save();
        $this->assertSame($ab, self::frisch()->getSetting($k), 'Fremder schaltet nicht aus');

        self::komponente('markus@rg.de', ['zasAustragenAktiv' => '', 'freigeberEmail' => 'markus@rg.de'])->save();
        $this->assertNull(self::frisch()->getSetting($k));
        $this->assertContains($k, \Platform\Recruiting\Livewire\Applicant\ApplicantSettingsModal::gesperrteSchluessel([]), 'im Bewerber-Fenster gesperrt');
    }
}

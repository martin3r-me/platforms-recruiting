<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\Vorschuss\Einstellungen;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVersandweg;

/**
 * Einstellungen Vorschuss + Wäsche-Preise auf der Seite „Vorschüsse“ (Sebastian 30.11.2026: raus aus
 * den Dispo-Einstellungen) — echte Komponente, nur der Nutzer wird über nutzer() gesetzt.
 */
class VorschussEinstellungenTest extends TestCase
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
        $container->instance('view', new class {
            public function getShared(): array
            {
                return [];
            }
        });
        $container->singleton(\Livewire\Mechanisms\DataStore::class);
        (require dirname(__DIR__, 2) . '/database/migrations/2026_02_09_000008_create_rec_applicant_settings_table.php')->up();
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
        Capsule::table('rec_applicant_settings')->delete();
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
    }

    private static function komponente(?string $email): Einstellungen
    {
        $c = new class extends Einstellungen {
            public mixed $testNutzer = null;
            protected function nutzer(): mixed
            {
                return $this->testNutzer;
            }
        };
        $c->testNutzer = $email === null ? null : (object) ['email' => $email];
        $c->mount();

        return $c;
    }

    private static function einstellungen(array $werte = []): void
    {
        $s = RecApplicantSettings::getOrCreateForTeam(self::TEAM);
        foreach ($werte as $k => $v) {
            $s->setSetting($k, $v);
        }
        $s->save();
    }

    private static function frisch(): RecApplicantSettings
    {
        return RecApplicantSettings::where('team_id', self::TEAM)->first();
    }

    public function test_speichern_und_laden(): void
    {
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'anna@rg.de']);
        $c = self::komponente('anna@rg.de');
        $this->assertSame(['preis' => '25,00', 'reinigung' => '4,00'], $c->waeschePreise['hemd'], 'Standard nach Markus');
        $this->assertSame('80', $c->vorschussProzent);
        $this->assertSame('70', $c->vorschussProzentStkl6);

        $c->waeschePreise['hemd'] = ['preis' => '27,5', 'reinigung' => '4,50'];
        $c->vorschussAktiv = '1';
        $c->vorschussProzentStkl6 = '65';
        $c->vorschussMail = "Markus@RG.de\nkaputt";
        $c->vorschussKonten['RG'] = ['inhaber' => ' RheinGedeck  GmbH ', 'iban' => 'de89 3704 0044 0532 0130 00', 'bic' => ''];
        $c->save();
        $this->assertTrue($c->saved);

        $s = self::frisch();
        $V = VorschussEinstellungen::class;
        $this->assertSame(['preis_cent' => 2750, 'reinigung_cent' => 450], $s->getSetting('waesche_preise')['hemd']);
        $this->assertTrue($s->getSetting($V::SETTING_AKTIV));
        $this->assertFalse($s->getSetting($V::SETTING_OHNE_FREIGABE));
        $this->assertSame(65, $s->getSetting($V::SETTING_PROZENT_STKL6));
        $this->assertSame(['markus@rg.de'], $s->getSetting($V::SETTING_MAIL));
        $this->assertSame(['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']], $s->getSetting($V::SETTING_KONTEN), 'leeres MA-Konto wird nicht gespeichert');

        $neu = self::komponente('anna@rg.de');
        $this->assertSame(['preis' => '27,50', 'reinigung' => '4,50'], $neu->waeschePreise['hemd']);
        $this->assertSame('DE89370400440532013000', $neu->vorschussKonten['RG']['iban']);
    }

    public function test_ungueltige_iban_speichert_nichts(): void
    {
        self::einstellungen();
        $c = self::komponente('anna@rg.de');
        $c->vorschussAktiv = '1';
        $c->vorschussKonten['MA'] = ['inhaber' => 'MA UG', 'iban' => 'DE89370400440532013001', 'bic' => ''];
        $c->save();

        $s = self::frisch();
        $this->assertFalse($c->saved);
        $this->assertNull($s->getSetting(VorschussEinstellungen::SETTING_AKTIV), 'Schalter nicht übernommen');
        $this->assertNull($s->getSetting(VorschussEinstellungen::SETTING_KONTEN));
        $this->assertSame('DE89370400440532013001', $c->vorschussKonten['MA']['iban'], 'Eingabe bleibt zum Korrigieren stehen');
    }

    public function test_nicht_freigeber_aendert_nichts(): void
    {
        $V = VorschussEinstellungen::class;
        self::einstellungen([
            DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de',
            $V::SETTING_KONTEN => ['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']],
        ]);
        $c = self::komponente('anna@rg.de');
        $this->assertTrue($c->gesperrt());
        $c->vorschussKonten['RG'] = ['inhaber' => 'Betrüger', 'iban' => 'AT611904300234573201', 'bic' => ''];
        $c->vorschussAktiv = '1';
        $c->save();

        $s = self::frisch();
        $this->assertSame('RheinGedeck GmbH', $s->getSetting($V::SETTING_KONTEN)['RG']['inhaber']);
        $this->assertNull($s->getSetting($V::SETTING_AKTIV));
        $this->assertSame('RheinGedeck GmbH', $c->vorschussKonten['RG']['inhaber'], 'Ansicht zeigt den gespeicherten Stand');

        $freigeber = self::komponente('Markus@RG.de');
        $this->assertFalse($freigeber->gesperrt());
        $freigeber->vorschussAktiv = '1';
        $freigeber->save();
        $this->assertTrue(self::frisch()->getSetting($V::SETTING_AKTIV));
    }

    public function test_eventzugang_kommt_nicht_hinein(): void
    {
        self::einstellungen(['dispo_event_only_emails' => ['event@rg.de']]);
        \Platform\Recruiting\Services\Zas\Dispo\DispoAccess::flush();
        try {
            self::komponente('event@rg.de');
            $this->fail('403 erwartet');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        } finally {
            \Platform\Recruiting\Services\Zas\Dispo\DispoAccess::flush();
        }
    }

    private static function seite(?string $email, string $tab = 'bewerbung'): \Platform\Recruiting\Livewire\Einstellungen\Index
    {
        $c = new class extends \Platform\Recruiting\Livewire\Einstellungen\Index {
            public mixed $testNutzer = null;
            protected function nutzer(): mixed
            {
                return $this->testNutzer;
            }
        };
        $c->testNutzer = $email === null ? null : (object) ['email' => $email];
        $c->tab = $tab;
        $c->mount();

        return $c;
    }

    public function test_einstellungen_seite_sperrt_eingeschraenkte_konten(): void
    {
        self::einstellungen(['dispo_event_only_emails' => ['event@rg.de'], 'dispo_training_leader_emails' => ['tl@rg.de']]);
        \Platform\Recruiting\Services\Zas\Dispo\DispoAccess::flush();
        try {
            foreach (['event@rg.de', 'tl@rg.de', null] as $email) {
                try {
                    self::seite($email);
                    $this->fail('403 erwartet für ' . var_export($email, true));
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    $this->assertSame(403, $e->getStatusCode());
                }
            }
            $this->assertSame('mitarbeiter', self::seite('anna@rg.de', 'mitarbeiter')->tab);
            $this->assertSame('bewerbung', self::seite('anna@rg.de', 'unbekannt')->tab, 'unbekannter Reiter → Bewerbung');
        } finally {
            \Platform\Recruiting\Services\Zas\Dispo\DispoAccess::flush();
        }
    }

    public function test_jeder_reiter_bindet_die_richtigen_kaesten_ein(): void
    {
        $quelle = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/einstellungen/index.blade.php');
        $php = (new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), sys_get_temp_dir()))->compileString($quelle);
        $php = (string) preg_replace('/<\?php echo \$__env->make\(\'recruiting::anleitungen\._hilfe\'.*?\?>/s', '', $php);
        $erwartet = [
            'bewerbung'   => ['applicant-settings-modal :eingebettet="true" bereich="bewerbung"'],
            'disposition' => ['dispo.settings :eingebettet="true" bereich="disposition"'],
            'mitarbeiter' => ['applicant-settings-modal :eingebettet="true" bereich="mitarbeiter"', 'dispo.settings :eingebettet="true" bereich="mitarbeiter"', 'recruiting.vorschuss.einstellungen'],
            'zugriffe'    => ['dispo.settings :eingebettet="true" bereich="zugriffe"'],
        ];
        foreach ($erwartet as $tab => $kaesten) {
            $datei = sys_get_temp_dir() . '/einst-seite-' . getmypid() . '-' . uniqid() . '.php';
            file_put_contents($datei, $php);
            ob_start();
            (function () use ($datei, $tab) {
                $__env = new \Illuminate\View\Factory(new \Illuminate\View\Engines\EngineResolver(), new \Illuminate\View\FileViewFinder(new \Illuminate\Filesystem\Filesystem(), []), new \Illuminate\Events\Dispatcher());
                include $datei;
            })();
            $html = (string) ob_get_clean();
            @unlink($datei);
            foreach ($kaesten as $k) {
                $this->assertStringContainsString($k, $html, "Reiter {$tab}");
            }
            $this->assertSame(count($kaesten), substr_count($html, '<livewire:'), "Reiter {$tab}: genau diese Kästen");
        }
    }

    public function test_iban_schutz_einstellungen_und_meldung_bei_kontowechsel(): void
    {
        $log = new class {
            public array $zeilen = [];
            public function __call($m, $a) { $this->zeilen[] = [$m, $a]; }
        };
        Container::getInstance()->instance('log', $log);
        Facade::clearResolvedInstance('log');
        self::einstellungen([
            VorschussEinstellungen::SETTING_KONTEN => ['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']],
            VorschussEinstellungen::SETTING_MAIL => ['alt@rg.de'],
            DispoJobVersandweg::SETTING_FREIGEBER => 'anna@rg.de',
        ]);

        $c = self::komponente('anna@rg.de');
        $this->assertSame('7', $c->ibanFristTage);
        $c->ibanFristTage = '0';
        $c->save();
        $this->assertFalse($c->saved, 'Frist 0 ist ungültig');

        $c->ibanFristTage = '10';
        $c->ibanHinweisVorlage = '55';
        $c->vorschussKonten['RG']['iban'] = 'AT611904300234573201';
        $c->vorschussMail = 'neu@rg.de'; // gleichzeitig die Empfänger ausgetauscht
        $c->save();
        $this->assertTrue($c->saved);
        $this->assertCount(1, $this->mails->gesendet, 'eine Mail über den Kontowechsel');
        $mail = $this->mails->gesendet[0];
        foreach (['alt@rg.de', 'neu@rg.de', 'anna@rg.de'] as $an) {
            $this->assertContains($an, $mail['an'], 'alte und neue Empfänger und der Freigeber');
        }
        $this->assertStringContainsString('DE89 •••• •••• 3000 → AT61 •••• •••• 3201', $mail['text']);
        $this->assertStringNotContainsString('1904300234', $mail['text'], 'nur maskiert');
        $s = self::frisch();
        $this->assertSame(10, $s->getSetting(\Platform\Recruiting\Services\Vorschuss\IbanWache::SETTING_FRIST_TAGE));
        $this->assertSame(55, $s->getSetting(\Platform\Recruiting\Services\Vorschuss\IbanHinweisSender::SETTINGS_KEY));

        $meldung = collect($log->zeilen)->first(fn ($z) => ($z[1][0] ?? '') === 'recruiting.vorschuss.firmenkonto_geaendert');
        $this->assertNotNull($meldung, 'Kontowechsel wird gemeldet');
        $text = json_encode($meldung);
        $this->assertStringContainsString('anna@rg.de', $text);
        $this->assertStringContainsString('DE89 •••• •••• 3000', json_decode($text, true)[1][1]['aenderungen'][0]);
        $this->assertStringNotContainsString('370400440532', $text, 'nur maskiert');

        $log->zeilen = [];
        $this->mails->gesendet = [];
        $c->save();
        $this->assertSame([], $this->mails->gesendet);
        $this->assertNull(collect($log->zeilen)->first(fn ($z) => ($z[1][0] ?? '') === 'recruiting.vorschuss.firmenkonto_geaendert'), 'ohne Änderung keine Meldung');
        Container::getInstance()->forgetInstance('log');
        Facade::clearResolvedInstance('log');
    }

    /** Mehrere Freigeber (09.12.2026): jeder Eingetragene darf das Firmenkonto ändern und gilt beim Vorschuss als Freigeber. */
    public function test_bei_mehreren_freigebern_darf_jeder_das_firmenkonto_aendern(): void
    {
        $konto = ['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']];
        self::einstellungen([VorschussEinstellungen::SETTING_KONTEN => $konto, DispoJobVersandweg::SETTING_FREIGEBER => 'markus@rg.de, clara@rg.de']);

        $c = self::komponente('anna@rg.de');
        $c->vorschussKonten['RG']['iban'] = 'AT611904300234573201';
        $c->save();
        $this->assertFalse($c->saved, 'nicht eingetragen: gesperrt');
        $this->assertSame($konto, self::frisch()->getSetting(VorschussEinstellungen::SETTING_KONTEN));

        $c = self::komponente('Clara@rg.de');
        $c->vorschussKonten['RG']['iban'] = 'AT611904300234573201';
        $c->save();
        $this->assertTrue($c->saved, 'die zweite Freigeberin darf');
        $this->assertSame('AT611904300234573201', self::frisch()->getSetting(VorschussEinstellungen::SETTING_KONTEN)['RG']['iban']);
        $an = $this->mails->gesendet[0]['an'];
        $this->assertContains('markus@rg.de', $an, 'der andere Freigeber erfährt die Kontoänderung');
        $this->assertContains('clara@rg.de', $an);
    }

    /**
     * Review 09.12.2026: die ECHTE Prüfung, die im VorschussDienst über Freigabe und Büro-Anlage auf eine neue
     * Bankverbindung entscheidet — bisher lief dort in allen Tests nur eine Attrappe.
     */
    public function test_vorschuss_freigeber_pruefung_mit_mehreren_adressen(): void
    {
        $echt = new class extends VorschussEinstellungen {
            public function teamId(): int { return 7; }
        };

        self::einstellungen();
        $this->assertFalse($echt->istFreigeber('markus@rg.de'), 'kein Freigeber eingetragen: niemand');

        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => ' Markus@RG.de , clara@rg.de']);
        $this->assertTrue($echt->istFreigeber('markus@rg.de'));
        $this->assertTrue($echt->istFreigeber(' CLARA@rg.de '), 'zweite Adresse, Schreibweise egal');
        $this->assertFalse($echt->istFreigeber('anna@rg.de'));
        $this->assertFalse($echt->istFreigeber('lara@rg.de'), 'kein Teilstring-Treffer');
        $this->assertFalse($echt->istFreigeber('markus@rg.de, clara@rg.de'), 'der ganze Eintrag ist keine Adresse');
        $this->assertFalse($echt->istFreigeber(''));
        $this->assertFalse($echt->istFreigeber(null));

        // Alter Einzel-Eintrag gilt unverändert.
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'Markus@rg.de']);
        $this->assertTrue($echt->istFreigeber('markus@rg.de'));
        $this->assertFalse($echt->istFreigeber('clara@rg.de'));
    }

    public function test_firmenkonto_nur_durch_den_freigeber(): void
    {
        $konto = ['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']];
        self::einstellungen([VorschussEinstellungen::SETTING_KONTEN => $konto]);

        // Ohne Freigeber darf jeder die übrigen Einstellungen ändern — das Konto nicht.
        $c = self::komponente('anna@rg.de');
        $c->vorschussKonten['RG']['iban'] = 'AT611904300234573201';
        $c->vorschussProzent = '75';
        $c->save();
        $this->assertFalse($c->saved);
        $this->assertTrue($c->getErrorBag()->has('vorschussKonten'));
        $this->assertSame($konto, self::frisch()->getSetting(VorschussEinstellungen::SETTING_KONTEN));
        $this->assertNull(self::frisch()->getSetting(VorschussEinstellungen::SETTING_PROZENT), 'nichts gespeichert');
        $this->assertSame([], $this->mails->gesendet);

        $c = self::komponente('anna@rg.de');
        $c->vorschussProzent = '75';
        $c->save();
        $this->assertTrue($c->saved, 'ohne Kontoänderung geht es');
        $this->assertSame(75, self::frisch()->getSetting(VorschussEinstellungen::SETTING_PROZENT));

        // Schreibweise der IBAN zählt nicht als Änderung
        $c = self::komponente('anna@rg.de');
        $c->vorschussKonten['RG']['iban'] = 'de89 3704 0044 0532 0130 00';
        $c->save();
        $this->assertTrue($c->saved);

        // Mit Freigeber: nur er.
        self::einstellungen([DispoJobVersandweg::SETTING_FREIGEBER => 'chef@rg.de']);
        $c = self::komponente('chef@rg.de');
        $c->vorschussKonten['RG']['iban'] = 'AT611904300234573201';
        $c->save();
        $this->assertTrue($c->saved);
        $this->assertSame('AT611904300234573201', self::frisch()->getSetting(VorschussEinstellungen::SETTING_KONTEN)['RG']['iban']);
    }

    public function test_empfaengerliste_leeren_wird_den_alten_empfaengern_gemeldet(): void
    {
        self::einstellungen([VorschussEinstellungen::SETTING_MAIL => ['buero@rg.de']]);
        $c = self::komponente('dieb@rg.de');
        $c->vorschussMail = '';
        $c->save();

        $this->assertTrue($c->saved);
        $this->assertCount(1, $this->mails->gesendet);
        $this->assertContains('buero@rg.de', $this->mails->gesendet[0]['an']);
        $this->assertStringContainsString('Hinweis-Empfänger: buero@rg.de → (keine)', $this->mails->gesendet[0]['text']);
        $this->assertStringContainsString('dieb@rg.de', $this->mails->gesendet[0]['text']);
    }
}

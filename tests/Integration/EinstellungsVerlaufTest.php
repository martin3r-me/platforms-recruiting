<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen;
use Platform\Recruiting\Support\EinstellungsVerlauf;

/**
 * Verlauf der Team-Einstellungen (Sebastian 09.12.2026): wer hat wann welche Einstellung von was auf was geändert —
 * festgehalten am Modell, also für jede Seite, die Einstellungen speichert.
 */
class EinstellungsVerlaufTest extends TestCase
{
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
        $capsule->schema()->create('rec_applicant_settings', function ($t) {
            $t->increments('id');
            $t->integer('team_id')->unique();
            $t->text('settings')->nullable();
            $t->timestamps();
        });
        (require dirname(__DIR__, 2) . '/database/migrations/2026_12_09_000001_create_rec_settings_changes.php')->up();
    }

    public static function tearDownAfterClass(): void
    {
        Container::getInstance()->forgetInstance('config');
        Container::getInstance()->forgetInstance('log');
        Container::getInstance()->forgetInstance('auth');
        Facade::clearResolvedInstances();
        Model::clearBootedModels();
    }

    protected function setUp(): void
    {
        Capsule::table('rec_settings_changes')->delete();
        Capsule::table('rec_applicant_settings')->delete();
        Container::getInstance()->instance('log', new class {
            public array $zeilen = [];
            public function __call($m, $a) { $this->zeilen[] = [$m, $a]; }
        });
        Facade::clearResolvedInstance('log');
        $this->anmelden((object) ['id' => 42, 'email' => 'Clara@RG.de']);
    }

    private function anmelden(?object $nutzer): void
    {
        Container::getInstance()->instance('auth', new class($nutzer) {
            public function __construct(private ?object $nutzer) {}
            public function user() { return $this->nutzer; }
            public function __call($m, $a) { return $this; }
        });
        Facade::clearResolvedInstance('auth'); // die Fassade merkt sich sonst die erste Attrappe
    }

    private function einstellungen(array $werte = []): RecApplicantSettings
    {
        return RecApplicantSettings::create(['team_id' => 7, 'settings' => $werte]);
    }

    /** @return list<object> */
    private function zeilen(): array
    {
        return Capsule::table('rec_settings_changes')->orderBy('id')->get()->all();
    }

    public function test_unterschiede_nennt_nur_was_sich_wirklich_geaendert_hat(): void
    {
        $u = EinstellungsVerlauf::unterschiede(
            ['a' => 1, 'b' => true, 'c' => ['x' => 1, 'y' => 2], 'd' => null, 'weg' => 'alt'],
            ['a' => 1, 'b' => false, 'c' => ['y' => 2, 'x' => 1], 'neu' => 'da', 'e' => null],
        );

        $this->assertSame(['b', 'neu', 'weg'], array_column($u, 'key'), 'gleiches Array in anderer Reihenfolge und null/fehlend zählen nicht');
        $this->assertSame(['key' => 'b', 'alt' => 'true', 'neu' => 'false'], $u[0]);
        $this->assertSame(['key' => 'neu', 'alt' => null, 'neu' => 'da'], $u[1]);
        $this->assertSame(['key' => 'weg', 'alt' => 'alt', 'neu' => null], $u[2]);
    }

    public function test_speichern_haelt_schalter_mit_nutzer_und_werten_fest(): void
    {
        $s = $this->einstellungen([VorschussEinstellungen::SETTING_AKTIV => false, 'zeit_stempeln_aktiv' => false]);
        $this->assertSame([], $this->zeilen(), 'Anlegen ist keine Änderung');

        $s->setSetting(VorschussEinstellungen::SETTING_AKTIV, true);
        $s->setSetting('vorschuss_prozent', 75);
        $s->save();

        $z = $this->zeilen();
        $this->assertCount(2, $z);
        $this->assertSame([7, 'vorschuss_aktiv', 'false', 'true', 42, 'clara@rg.de'],
            [(int) $z[0]->team_id, $z[0]->setting_key, $z[0]->old_value, $z[0]->new_value, (int) $z[0]->user_id, $z[0]->user_email]);
        $this->assertSame(['vorschuss_prozent', null, '75'], [$z[1]->setting_key, $z[1]->old_value, $z[1]->new_value]);
        $this->assertNotNull($z[0]->created_at);
    }

    public function test_speichern_ohne_aenderung_schreibt_nichts(): void
    {
        $s = $this->einstellungen(['vorschuss_prozent' => 80]);
        $s->setSetting('vorschuss_prozent', 80);
        $s->save();
        $s->touch();

        $this->assertSame([], $this->zeilen());
    }

    public function test_freigeber_liste_steht_lesbar_im_verlauf(): void
    {
        $s = $this->einstellungen(['dispo_job_freigeber_email' => 'sebastian@bhg.de']);
        $s->setSetting('dispo_job_freigeber_email', 'markus@rg.de, clara@rg.de');
        $s->save();

        $z = $this->zeilen();
        $this->assertSame(['dispo_job_freigeber_email', 'sebastian@bhg.de', 'markus@rg.de, clara@rg.de'], [$z[0]->setting_key, $z[0]->old_value, $z[0]->new_value]);
    }

    public function test_firmenkonto_steht_nur_maskiert_im_verlauf(): void
    {
        $s = $this->einstellungen([VorschussEinstellungen::SETTING_KONTEN => ['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'DE89370400440532013000', 'bic' => '']]]);
        $s->setSetting(VorschussEinstellungen::SETTING_KONTEN, ['RG' => ['inhaber' => 'RheinGedeck GmbH', 'iban' => 'AT611904300234573201', 'bic' => '']]);
        $s->save();

        $alles = json_encode($this->zeilen(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('370400440532013000', $alles, 'nie die volle alte Kontonummer');
        $this->assertStringNotContainsString('1904300234573201', $alles, 'nie die volle neue Kontonummer');
        $this->assertStringContainsString('DE89 •••• •••• 3000', $alles);
        $this->assertStringContainsString('AT61 •••• •••• 3201', $alles);
    }

    public function test_geheimnisse_stehen_ohne_wert_im_verlauf(): void
    {
        $s = $this->einstellungen(['irgendein_api_key' => 'alt-geheim', 'webhook_token' => null]);
        $s->setSetting('irgendein_api_key', 'neu-geheim');
        $s->setSetting('webhook_token', 'abc123');
        $s->save();

        $alles = json_encode($this->zeilen());
        $this->assertStringNotContainsString('geheim', $alles);
        $this->assertStringNotContainsString('abc123', $alles);
        $z = $this->zeilen();
        $this->assertSame(['irgendein_api_key', EinstellungsVerlauf::GEHEIM, EinstellungsVerlauf::GEHEIM], [$z[0]->setting_key, $z[0]->old_value, $z[0]->new_value]);
        $this->assertSame(['webhook_token', null, EinstellungsVerlauf::GEHEIM], [$z[1]->setting_key, $z[1]->old_value, $z[1]->new_value]);
    }

    public function test_ohne_angemeldeten_nutzer_steht_system_da(): void
    {
        $this->anmelden(null);
        $s = $this->einstellungen(['vorschuss_prozent' => 80]);
        $s->setSetting('vorschuss_prozent', 70);
        $s->save();

        $z = $this->zeilen();
        $this->assertSame(['system', null], [$z[0]->user_email, $z[0]->user_id]);
    }

    public function test_lange_werte_werden_gekuerzt(): void
    {
        $s = $this->einstellungen(['langer_text' => 'kurz']);
        $s->setSetting('langer_text', str_repeat('x', 5000));
        $s->save();

        $this->assertSame(EinstellungsVerlauf::MAX_LAENGE + 1, mb_strlen($this->zeilen()[0]->new_value));
    }

    /** Fehlt die Tabelle (Code vor dem migrate), wird die Einstellung trotzdem gespeichert — der Fehler steht im Log. */
    public function test_ein_fehler_beim_festhalten_haelt_das_speichern_nicht_auf(): void
    {
        $s = $this->einstellungen(['vorschuss_prozent' => 80]);
        Capsule::schema()->rename('rec_settings_changes', 'rec_settings_changes_weg');
        try {
            $s->setSetting('vorschuss_prozent', 70);
            $this->assertTrue($s->save());
            $this->assertSame(70, RecApplicantSettings::query()->find($s->id)->getSetting('vorschuss_prozent'));
            $log = Container::getInstance()->make('log');
            $this->assertSame('recruiting.einstellungen.verlauf_fehler', $log->zeilen[0][1][0] ?? null);
        } finally {
            Capsule::schema()->rename('rec_settings_changes_weg', 'rec_settings_changes');
        }
    }
}

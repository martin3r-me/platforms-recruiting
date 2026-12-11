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
            '2026_12_08_000001_add_selbst_bestaetigt_to_rec_iban_beobachtungen',
            '2026_02_09_000008_create_rec_applicant_settings_table',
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
        Capsule::table('rec_applicant_settings')->delete();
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
            public function teamId(): int { return 1; }
            public function mailEmpfaenger(): array { return ['buero@rg.de']; }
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

        $erst = $w->beobachte($e, now(), false, true);
        $this->assertSame('DE89 •••• •••• 3000', $erst->iban_maske);
        $this->assertSame(IbanWache::ERSTE, $erst->benachrichtigung, 'keine Nachricht, aber Büro-Meldung');
        $this->assertSame([], $this->sender->an, 'erste IBAN einer Anstellung: keine Nachricht');
        $this->assertSame($erst->id, $w->beobachte($e, now(), false, true)->id, 'dieselbe IBAN: dieselbe Zeile');

        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $neu = $w->beobachte($e->fresh(), now(), false, true);
        $this->assertNotSame($erst->id, $neu->id);
        $this->assertSame([1], $this->sender->an, 'Wechsel: Nachricht an den Mitarbeiter');
        $this->assertSame('sent', $neu->fresh()->benachrichtigung);
        $this->assertNotNull($neu->fresh()->benachrichtigt_at);
        $this->assertStringNotContainsString('AT61190430', json_encode(Capsule::table('rec_iban_beobachtungen')->get()), 'nie die IBAN speichern');
    }

    public function test_selbst_bestaetigt_ist_sofort_vertraut_ohne_frist(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $b = $w->beobachte($e, now());
        $this->assertFalse($w->vertraut($b, now()), 'Vorflug: neu und noch in der Frist');

        $this->assertTrue($w->bestaetigeSelbst($e, now()));
        $this->assertTrue($w->vertraut($b->fresh(), now()), 'mit Passwort bestätigt: sofort vertraut');
        $this->assertTrue($w->nurSelbstBestaetigt($b->fresh(), now()));
        $this->assertSame('IBAN neu seit 30.11. – vom Mitarbeiter mit Passwort bestätigt', $w->hinweis($b->fresh(), now()),
            'vertraut, aber in Liste und Akte weiter als neu sichtbar');

        // Nach Ablauf der Frist ist sie eine IBAN wie jede andere.
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->assertFalse($w->nurSelbstBestaetigt($b->fresh(), now()));
        $this->assertNull($w->hinweis($b->fresh(), now()));
    }

    public function test_selbst_bestaetigen_schickt_die_wechsel_nachricht_sofort(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $w->beobachte($e, now(), true); // Bestand, keine Nachricht
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);

        $this->assertTrue($w->bestaetigeSelbst($e->fresh(), now()->addMinute()));
        $this->assertSame([1], $this->sender->an, 'nicht erst mit dem nächsten Stundenlauf');
    }

    /** Ein paralleler Lauf (Eindeutigkeit) bleibt still — nur ANDERE Datenbankfehler scheitern laut. */
    public function test_eindeutigkeits_verletzung_wird_weiter_als_paralleler_lauf_behandelt(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        $ex = new \Illuminate\Database\UniqueConstraintViolationException('sqlite', 'insert …', [], new \Exception('UNIQUE constraint failed'));
        $istEindeutig = new \ReflectionMethod(IbanWache::class, 'istEindeutigkeitsFehler');
        $this->assertTrue($istEindeutig->invoke(null, $ex));
        $this->assertFalse($istEindeutig->invoke(null, new \Illuminate\Database\QueryException('sqlite', 'update …', [], new \Exception('no such column'))));

        // Und echt: dieselbe (Anstellung, IBAN) zweimal anlegen wirft genau diese Ausnahme.
        $w = $this->wache();
        $b = $w->beobachte($e, now());
        try {
            RecIbanBeobachtung::create(['rec_employee_id' => 1, 'iban_hash' => $b->iban_hash, 'iban_maske' => 'x', 'zuerst_gesehen_at' => now(), 'aktuell_seit' => now()]);
            $this->fail('Eindeutigkeit hätte greifen müssen');
        } catch (\Illuminate\Database\QueryException $doppelt) {
            $this->assertTrue($istEindeutig->invoke(null, $doppelt), 'die Datenbank meldet es als Eindeutigkeits-Verletzung');
        }
    }

    public function test_ein_wechsel_hebt_die_bestaetigung_auf_auch_bei_der_rueckkehr(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $w->bestaetigeSelbst($e, now());
        $alt = IbanWache::aktuelle(1);
        $this->assertTrue($w->vertraut($alt, now()));

        // Das Büro (oder ein Import) schreibt eine andere IBAN in die Akte: die ist NICHT bestätigt.
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $fremd = $w->beobachte($e->fresh(), now()->addMinute());
        $this->assertFalse($w->vertraut($fremd, now()->addMinute()), 'neue IBAN ohne Passwort: Frist');
        $this->assertFalse($w->vertraut($alt->fresh(), now()->addMinute()), 'die bestätigte ist nicht mehr die aktuelle');

        // Zurück auf die früher bestätigte: die alte Bestätigung zählt nicht mehr.
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'DE89370400440532013000']);
        $zurueck = $w->beobachte($e->fresh(), now()->addMinutes(2));
        $this->assertSame($alt->id, $zurueck->id);
        $this->assertNull($zurueck->selbst_bestaetigt_at, 'Rückkehr: wieder unbestätigt');
        $this->assertFalse($w->vertraut($zurueck, now()->addMinutes(2)));
    }

    /**
     * Review 08.12.2026: fehlt die Spalte (Code vor dem migrate), darf der Wechsel nicht still geschluckt werden —
     * sonst bliebe die alte Zeile die aktuelle und eine kurz eingetragene IBAN käme „vorgealtert“ zurück.
     */
    public function test_ein_anderer_datenbankfehler_als_die_eindeutigkeit_scheitert_laut(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $w->beobachte($e, now());
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $w->beobachte($e->fresh(), now()->addMinute());
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'DE89370400440532013000']);

        Capsule::schema()->table('rec_iban_beobachtungen', fn ($t) => $t->dropColumn('selbst_bestaetigt_at'));
        try {
            $this->expectException(\Illuminate\Database\QueryException::class);
            $w->beobachte($e->fresh(), now()->addMinutes(2));
        } finally {
            Capsule::schema()->table('rec_iban_beobachtungen', fn ($t) => $t->dateTime('selbst_bestaetigt_at')->nullable());
        }
    }

    public function test_ohne_gueltige_iban_gibt_es_nichts_zu_bestaetigen(): void
    {
        $e = $this->ma(1, 'DE02');
        $this->assertFalse($this->wache()->bestaetigeSelbst($e, now()));
        $this->assertSame(0, Capsule::table('rec_iban_beobachtungen')->count());
    }

    public function test_ohne_senden_bleibt_die_nachricht_offen_und_geht_beim_lauf_raus(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $w->beobachte($e, now());
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);

        $neu = $w->beobachte($e->fresh(), now()); // z. B. innerhalb einer Datenbank-Sperre
        $this->assertSame(IbanWache::OFFEN, $neu->benachrichtigung);
        $this->assertSame([], $this->sender->an);

        $this->assertSame(1, $w->offeneSenden());
        $this->assertSame([1], $this->sender->an);
        $this->assertSame('sent', $neu->fresh()->benachrichtigung);
        $this->assertSame(0, $w->offeneSenden(), 'nichts doppelt');
    }

    public function test_fehlgeschlagene_nachricht_wird_wiederholt_ueberholte_nicht(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $w->beobachte($e, now());
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $this->sender->status = 'failed';
        $neu = $w->beobachte($e->fresh(), now(), false, true);
        $this->assertSame(IbanWache::OFFEN, $neu->fresh()->benachrichtigung, 'Fehler: bleibt offen');

        // Inzwischen eine dritte IBAN: die offene Nachricht zur zweiten ist überholt, die dritte geht raus.
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'GB82WEST12345698765432']);
        $dritte = $w->beobachte($e->fresh(), now()->addMinute());
        $this->sender->status = 'sent';
        $this->sender->an = [];
        $this->assertSame(1, $w->offeneSenden());
        $this->assertSame('ueberholt', $neu->fresh()->benachrichtigung);
        $this->assertSame('sent', $dritte->fresh()->benachrichtigung);
    }

    public function test_ohne_vorlage_wird_der_status_festgehalten(): void
    {
        $this->sender->status = 'nicht_konfiguriert';
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $w->beobachte($e, now());
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $neu = $w->beobachte($e->fresh(), now(), false, true);

        $this->assertSame('nicht_konfiguriert', $neu->fresh()->benachrichtigung);
        $this->assertNull($neu->fresh()->benachrichtigt_at);
    }

    public function test_zuruecktauschen_startet_die_uhr_neu(): void
    {
        $w = $this->wache();
        $e = $this->ma(1, 'DE89370400440532013000');
        $alt = $w->beobachte($e, now(), true); // Bestand
        $this->assertTrue($w->vertraut($alt, now()));

        // Angreifer-IBAN kurz eingetragen und über die Frist liegen gelassen …
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $fremd = $w->beobachte($e->fresh(), now());
        $this->assertFalse($w->vertraut($alt->fresh(), now()), 'die alte ist nicht mehr die aktuelle');
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->assertTrue($w->vertraut($fremd->fresh(), now()), 'nach der Frist vertraut — solange sie gilt');

        // … dann zurück auf die alte und wieder auf die fremde: beide fangen von vorn an.
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'DE89370400440532013000']);
        $zurueck = $w->beobachte($e->fresh(), now());
        $this->assertSame($alt->id, $zurueck->id);
        $this->assertFalse((bool) $zurueck->bestand, 'Bestand gilt nach einem Wechsel nicht mehr');
        $this->assertFalse($w->vertraut($zurueck, now()));
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $wieder = $w->beobachte($e->fresh(), now()->addMinute());
        $this->assertSame($fremd->id, $wieder->id);
        $this->assertFalse($w->vertraut($wieder, now()->addDays(6)), 'keine vorgealterte Frist');
        $this->assertTrue($w->vertraut($wieder, now()->addDays(7)->addMinute()));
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

    /** Kommando wie vom Scheduler: echte Command-Klasse, Abhängigkeiten aus dem Container. */
    private function lauf(array $optionen, ?object $mails = null): array
    {
        $c = Container::getInstance();
        $laravel = new class extends Container {
            public function runningUnitTests(): bool { return true; }
        };
        $laravel->instance(VorschussEinstellungen::class, $this->einst);
        $laravel->instance(IbanWache::class, $this->wache());
        $mails ??= new class extends \Platform\Recruiting\Services\Vorschuss\SicherheitsMail {
            public array $gesendet = [];
            public function senden(int $teamId, array $an, string $betreff, string $text, string $tag): int
            {
                $this->gesendet[] = compact('an', 'betreff', 'text', 'tag');

                return count($an);
            }
        };
        $c->instance(\Platform\Recruiting\Services\Vorschuss\SicherheitsMail::class, $mails);
        $cmd = new \Platform\Recruiting\Console\Commands\IbanWacheLauf();
        $cmd->setLaravel($laravel);
        $out = new \Symfony\Component\Console\Output\BufferedOutput();
        try {
            $code = $cmd->run(new \Symfony\Component\Console\Input\ArrayInput($optionen), $out);
        } finally {
            $c->forgetInstance(\Platform\Recruiting\Services\Vorschuss\SicherheitsMail::class);
        }

        return [$code, $out->fetch(), $mails];
    }

    public function test_bestand_nur_einmal(): void
    {
        $this->ma(1, 'DE89370400440532013000');
        [$code] = $this->lauf(['--bestand' => true]);
        $this->assertSame(0, $code);
        $this->assertTrue((bool) IbanWache::aktuelle(1)->bestand);

        // Neuer Mitarbeiter später: ein zweiter --bestand würde ihm die Frist schenken.
        $this->ma(2, 'AT611904300234573201');
        [$code, $text] = $this->lauf(['--bestand' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--force', $text);
        $this->assertNull(IbanWache::aktuelle(2), 'nichts aufgenommen');

        [$code] = $this->lauf([]);
        $this->assertSame(0, $code);
        $this->assertFalse((bool) IbanWache::aktuelle(2)->bestand, 'normaler Lauf: mit Frist');
    }

    public function test_bueromeldung_nur_wechsel_und_nur_einmal(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        Capsule::table('rec_employees')->where('id', 1)->update(['personnel_number' => 'RG1']);
        $this->ma(2, 'DE89370400440532013000'); // nur erste IBAN, kein Wechsel
        $this->lauf([]);
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);

        [$code, , $mails] = $this->lauf(['--buero' => true]);
        $this->assertSame(0, $code);
        $this->assertSame([1], $this->sender->an, 'Mitarbeiter benachrichtigt (offene Nachricht im Lauf)');
        $this->assertCount(1, $mails->gesendet);
        $this->assertSame(['buero@rg.de'], $mails->gesendet[0]['an'], 'Büro + Freigeber (hier keiner; seit 09.12.2026 je Adresse einzeln, ohne Leer-Eintrag)');
        $this->assertStringContainsString('RG1: neue IBAN AT61 •••• •••• 3201', $mails->gesendet[0]['text']);
        $this->assertStringContainsString('Mitarbeiter benachrichtigt', $mails->gesendet[0]['text']);
        $this->assertStringNotContainsString('1904300234', $mails->gesendet[0]['text']);
        $this->assertSame(1, substr_count($mails->gesendet[0]['text'], ': neue IBAN '), 'Anstellung 2 ohne Wechsel nicht drin');

        [, , $mails] = $this->lauf(['--buero' => true]);
        $this->assertSame([], $mails->gesendet, 'schon gemeldet');
    }

    public function test_bueromeldung_bleibt_offen_wenn_nichts_rausging(): void
    {
        $this->ma(1, 'DE89370400440532013000');
        $this->lauf([]);
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $kaputt = new class extends \Platform\Recruiting\Services\Vorschuss\SicherheitsMail {
            public array $gesendet = [];
            public function senden(int $teamId, array $an, string $betreff, string $text, string $tag): int { return 0; }
        };
        [$code] = $this->lauf(['--buero' => true], $kaputt);
        $this->assertSame(1, $code);
        [, , $mails] = $this->lauf(['--buero' => true]);
        $this->assertCount(1, $mails->gesendet, 'beim nächsten Lauf erneut');
    }

    public function test_bestand_greift_auch_nach_einer_frueheren_beobachtung(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $vorher = $w->beobachte($e, now()); // Lauf/Liste/Akte schneller als --bestand
        $this->assertFalse($w->vertraut($vorher, now()));
        [$code] = $this->lauf(['--bestand' => true]);
        $this->assertSame(0, $code);
        $this->assertTrue($w->vertraut($vorher->fresh(), now()), 'trotzdem als Bestand aufgenommen');

        // Wer schon gewechselt hat, wird nie nachträglich Bestand.
        $e2 = $this->ma(2, 'DE89370400440532013000');
        $w->beobachte($e2, now());
        Capsule::table('rec_employees')->where('id', 2)->update(['iban' => 'AT611904300234573201']);
        $w->beobachte($e2->fresh(), now());
        $this->lauf(['--bestand' => true, '--force' => true]);
        $this->assertFalse((bool) IbanWache::aktuelle(2)->bestand);
    }

    public function test_inaktive_bekommen_grundlage_und_erste_iban_geht_ins_buero(): void
    {
        $this->ma(1, 'DE89370400440532013000');
        Capsule::table('rec_employees')->where('id', 1)->update(['is_active' => false]);
        $this->ma(2, null);
        $this->lauf(['--bestand' => true]);
        $this->assertTrue((bool) IbanWache::aktuelle(1)->bestand, 'inaktive auch');

        // Fremde IBAN während der Pause; ohne gültige IBAN zum Start: erste IBAN später.
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        Capsule::table('rec_employees')->where('id', 2)->update(['iban' => 'GB82WEST12345698765432', 'personnel_number' => 'RG2']);
        [, , $mails] = $this->lauf(['--buero' => true]);
        $text = $mails->gesendet[0]['text'];
        $this->assertStringContainsString('neue IBAN AT61', $text);
        $this->assertStringContainsString('RG2: erste IBAN GB82', $text);
        $this->assertSame([1], $this->sender->an, 'nur der echte Wechsel bekommt WhatsApp');
    }

    public function test_vor_der_bestandsaufnahme_keine_flut_von_ersten_ibans(): void
    {
        $this->ma(1, 'DE89370400440532013000');
        $this->lauf([]);
        [, , $mails] = $this->lauf(['--buero' => true]);
        $this->assertSame([], $mails->gesendet);
    }

    public function test_wiederholung_hoert_nach_drei_versuchen_auf(): void
    {
        $e = $this->ma(1, 'DE89370400440532013000');
        $w = $this->wache();
        $w->beobachte($e, now());
        Capsule::table('rec_employees')->where('id', 1)->update(['iban' => 'AT611904300234573201']);
        $this->sender->status = 'failed';
        $b = $w->beobachte($e->fresh(), now(), false, true);
        $w->offeneSenden();
        $w->offeneSenden();
        $this->assertSame(0, $w->offeneSenden(), 'nach drei Versuchen Schluss');
        $this->assertSame([1, 1, 1], $this->sender->an);
        $this->assertSame('failed', $b->fresh()->benachrichtigung);
    }

    public function test_die_sammel_mail_ans_buero_laeuft_nicht_mehr_automatisch(): void
    {
        // Sebastian 11.12.2026: die Wechsel stehen unter Mitarbeiter → Lohnänderungen; die tägliche Mail an alle
        // Freigeber war doppelt. Der stündliche Abgleich (Schutz der Vorschüsse) bleibt.
        $quelle = (string) file_get_contents(dirname(__DIR__, 2) . '/src/RecruitingServiceProvider.php');
        $this->assertStringContainsString("Schedule::command('recruiting:iban-wache')", $quelle);
        $this->assertStringNotContainsString("Schedule::command('recruiting:iban-wache --buero')", $quelle);
    }
}

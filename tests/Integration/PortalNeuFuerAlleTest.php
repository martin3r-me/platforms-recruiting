<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Console\Commands\PortalNeuNachziehen;
use Platform\Recruiting\Console\Commands\SwitchPortalVersion;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\PortalNeuFuerAlle;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Support\ProofTypes;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Hauptschalter „Alle aktiven Mitarbeiter nutzen das neue Portal“ (Sebastian 17.12.2026: „das sie
 * dann direkt im neuen portal landen und nicht mehr im alten. das ich das dann via schalter
 * anstellen kann“).
 *
 * Gemessen wird am echten Modell (RecEmployee::create feuert das Ereignis) und an der echten
 * Datenbank: Stempel, Nachweis-Zeilen, ganze Menschen, anderes Team, ausgeschalteter Schalter.
 */
final class PortalNeuFuerAlleTest extends TestCase
{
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
        $container->instance(ZeitSchalter::class, new class extends ZeitSchalter {
            public function teamId(): int
            {
                return 3;
            }
        });
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();

        (require dirname(__DIR__, 2) . '/database/migrations/2026_02_09_000008_create_rec_applicant_settings_table.php')->up();
        $this->capsule->schema()->create('rec_employees', function ($t) {
            $t->increments('id');
            $t->integer('team_id')->nullable();
            $t->string('uuid', 64)->nullable();
            $t->string('portal_token', 64)->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('person_key', 64)->nullable();
            $t->integer('rec_person_id')->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('health_insurance_real')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamp('portal_v2_since')->nullable();
            foreach (array_unique(ProofTypes::legacyFileColumnsAll()) as $spalte) {
                $t->integer($spalte)->nullable();
            }
            foreach (ProofTypes::legacyExpiryColumnsAll() as $spalte) {
                $t->date($spalte)->nullable();
            }
            $t->softDeletes();
            $t->timestamps();
        });
        $this->capsule->schema()->create('rec_employee_proofs', function ($t) {
            $t->increments('id');
            $t->string('uuid', 64);
            $t->integer('team_id')->nullable();
            $t->integer('rec_employee_id');
            $t->string('person_key', 64)->nullable();
            $t->string('proof_type_code', 40);
            $t->integer('file_id')->nullable();
            $t->integer('file_back_id')->nullable();
            $t->date('valid_until')->nullable();
            $t->integer('version')->default(1);
            $t->timestamp('superseded_at')->nullable();
            $t->string('uploaded_via', 20)->default('employee');
            $t->timestamps();
        });
        $this->schalter(true);
    }

    protected function tearDown(): void
    {
        $container = Container::getInstance();
        foreach (['log', ZeitSchalter::class, PortalNeuFuerAlle::class] as $k) {
            $container->forgetInstance($k);
            unset($container[$k]);
        }
        Facade::clearResolvedInstances();
        Model::unsetConnectionResolver();
        Model::clearBootedModels();
        parent::tearDown();
    }

    private function schalter(bool $an, int $team = 3): void
    {
        DB::table('rec_applicant_settings')->where('team_id', $team)->delete();
        DB::table('rec_applicant_settings')->insert(['team_id' => $team, 'settings' => json_encode([PortalNeuFuerAlle::SETTING => $an])]);
    }

    /** Zeile direkt in die Tabelle — so reaktiviert und importiert ZAS, an jedem Modell-Ereignis vorbei. */
    private function zeile(array $attr = []): int
    {
        return (int) DB::table('rec_employees')->insertGetId(array_merge(['team_id' => 3, 'is_active' => true], $attr));
    }

    private function seit(int $id): ?string
    {
        return DB::table('rec_employees')->where('id', $id)->value('portal_v2_since');
    }

    private function dienst(): PortalNeuFuerAlle
    {
        return Container::getInstance()->make(PortalNeuFuerAlle::class);
    }

    /** @return array{0:int,1:string} */
    private function kommando(object $kommando, array $optionen = []): array
    {
        $laravel = new PortalNeuFuerAlleFakeLaravel();
        $laravel->instance(ZeitSchalter::class, Container::getInstance()->make(ZeitSchalter::class));
        $kommando->setLaravel($laravel);
        $aus = new BufferedOutput();
        $code = $kommando->run(new ArrayInput($optionen, $kommando->getDefinition()), $aus);

        return [$code, $aus->fetch()];
    }

    // ---------------------------------------------------------------- Schalter

    public function test_schluessel_und_vorgabe(): void
    {
        $this->assertSame('portal_neu_fuer_alle', PortalNeuFuerAlle::SETTING);
        $this->assertFalse(\Platform\Recruiting\Models\RecApplicantSettings::DEFAULT_SETTINGS[PortalNeuFuerAlle::SETTING]);
        $this->assertTrue($this->dienst()->aktiv());
        $this->schalter(false);
        $this->assertFalse($this->dienst()->aktiv());
        DB::table('rec_applicant_settings')->delete();
        $this->assertFalse($this->dienst()->aktiv(), 'ohne Einstellungs-Zeile: aus');
    }

    public function test_ohne_anker_team_ist_der_schalter_aus(): void
    {
        Container::getInstance()->instance(ZeitSchalter::class, new class extends ZeitSchalter {
            public function teamId(): int
            {
                return 0;
            }
        });
        $this->assertFalse($this->dienst()->aktiv());
        $id = $this->zeile();
        $this->assertSame([], $this->dienst()->nachziehen()['umgestellt']);
        $this->assertNull($this->seit($id));
    }

    // ---------------------------------------------------------------- Anlage

    public function test_neue_anstellung_startet_im_neuen_portal(): void
    {
        $e = RecEmployee::create(['team_id' => 3, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true]);

        $this->assertNotNull($this->seit((int) $e->id), 'Stempel steht in der Datenbank');
        $this->assertNotNull($e->portal_v2_since, 'und am Modell im Speicher');
        $this->assertFalse($e->isDirty('portal_v2_since'), 'aber nicht als geändert — sonst schriebe das nächste save() ihn per Eloquent');
        $this->assertSame((string) $this->seit((int) $e->id), RecEmployee::find($e->id)->getRawOriginal('portal_v2_since'));
    }

    public function test_schalter_aus_neue_anstellung_bleibt_im_alten_portal(): void
    {
        $this->schalter(false);
        $e = RecEmployee::create(['team_id' => 3, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true]);

        $this->assertNull($this->seit((int) $e->id));
        $this->assertNull($e->portal_v2_since);
        $this->assertSame(0, DB::table('rec_employee_proofs')->count());
    }

    public function test_anderes_team_und_inaktive_anlage_bleiben_unberuehrt(): void
    {
        $fremd = RecEmployee::create(['team_id' => 9, 'first_name' => 'A', 'last_name' => 'B', 'is_active' => true]);
        $inaktiv = RecEmployee::create(['team_id' => 3, 'first_name' => 'C', 'last_name' => 'D', 'is_active' => false]);

        $this->assertNull($this->seit((int) $fremd->id), 'anderes Team');
        $this->assertNull($this->seit((int) $inaktiv->id), 'inaktiv angelegt');
    }

    public function test_neue_anstellung_bekommt_ihre_nachweise_aus_den_altspalten(): void
    {
        [$vorne, $hinten] = ProofTypes::legacyFileColumns('ausweis');
        $ablauf = ProofTypes::legacyExpiryColumn('ausweis');
        [$foto] = ProofTypes::legacyFileColumns('selfie');

        $e = RecEmployee::create([
            'team_id' => 3, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true,
            $vorne => 501, $hinten => 502, $ablauf => '2030-05-01', $foto => 601,
        ]);

        $n = DB::table('rec_employee_proofs')->where('rec_employee_id', $e->id)->orderBy('proof_type_code')->get()->keyBy('proof_type_code');
        $this->assertSame(['ausweis', 'selfie'], $n->keys()->all());
        $this->assertSame(501, (int) $n['ausweis']->file_id);
        $this->assertSame(502, (int) $n['ausweis']->file_back_id);
        $this->assertSame('2030-05-01', substr((string) $n['ausweis']->valid_until, 0, 10));
        $this->assertSame('import', $n['ausweis']->uploaded_via);
        $this->assertSame(3, (int) $n['ausweis']->team_id);
        $this->assertSame(601, (int) $n['selfie']->file_id);
    }

    public function test_ein_fehler_im_portal_dienst_laesst_die_anlage_durch(): void
    {
        Container::getInstance()->instance(PortalNeuFuerAlle::class, new class(new ZeitSchalter()) extends PortalNeuFuerAlle {
            public function fuerNeue(RecEmployee $employee): ?string
            {
                throw new \RuntimeException('kaputt');
            }
        });

        $e = RecEmployee::create(['team_id' => 3, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true]);

        $this->assertTrue($e->exists);
        $this->assertNull($this->seit((int) $e->id));
    }

    public function test_fehler_beim_umstellen_reisst_die_transaktion_der_anlage_nicht_mit(): void
    {
        // Nachweis-Tabelle fehlt: das Umstellen scheitert, die Anlage in der Transaktion des Aufrufers bleibt.
        [$vorne] = ProofTypes::legacyFileColumns('selfie');
        $this->capsule->schema()->drop('rec_employee_proofs');

        $id = DB::transaction(function () use ($vorne) {
            return (int) RecEmployee::create(['team_id' => 3, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true, $vorne => 601])->id;
        });

        $this->assertSame(1, DB::table('rec_employees')->where('id', $id)->count());
        $this->assertNull($this->seit($id), 'ohne Nachweise auch kein Stempel — beides oder nichts');
    }

    public function test_scheitert_der_stempel_bleibt_auch_kein_nachweis_zurueck(): void
    {
        // Eigener Savepoint: erst die Nachweise, dann der Stempel. Scheitert der Stempel, darf die Transaktion
        // des Aufrufers keinen halben Stand festschreiben (Nachweis da, aber altes Portal).
        [$foto] = ProofTypes::legacyFileColumns('selfie');
        DB::connection()->beforeExecuting(function (string $sql) {
            if (str_contains($sql, 'update "rec_employees" set "portal_v2_since"')) {
                throw new \RuntimeException('Stempel scheitert');
            }
        });

        $id = DB::transaction(function () use ($foto) {
            return (int) RecEmployee::create(['team_id' => 3, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true, $foto => 601])->id;
        });

        $this->assertSame(1, DB::table('rec_employees')->where('id', $id)->count(), 'die Anlage steht');
        $this->assertNull($this->seit($id));
        $this->assertSame(0, DB::table('rec_employee_proofs')->count(), 'kein Nachweis ohne Stempel');
    }

    public function test_ein_deadlock_wird_nie_geschluckt(): void
    {
        // Beim Deadlock ist die Transaktion des Aufrufers verworfen: die Anlage muss als Ganzes scheitern.
        DB::connection()->beforeExecuting(function (string $sql) {
            if (str_contains($sql, 'update "rec_employees" set "portal_v2_since"')) {
                throw new \Illuminate\Database\DeadlockException('Deadlock found');
            }
        });

        $this->expectException(\Illuminate\Database\DeadlockException::class);
        RecEmployee::create(['team_id' => 3, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true]);
    }

    // ---------------------------------------------------------------- Nachzug

    public function test_nachzug_stellt_aktive_im_alten_portal_um_und_nur_die(): void
    {
        $alt      = $this->zeile();
        $inaktiv  = $this->zeile(['is_active' => false]);
        $fremd    = $this->zeile(['team_id' => 9]);
        $schon    = $this->zeile(['portal_v2_since' => '2026-10-29 14:55:27']);

        $e = $this->dienst()->nachziehen();

        $this->assertTrue($e['aktiv']);
        $this->assertSame([$alt], $e['umgestellt']);
        $this->assertNotNull($this->seit($alt));
        $this->assertNull($this->seit($inaktiv), 'inaktiv ohne aktive Geschwister bleibt');
        $this->assertNull($this->seit($fremd), 'anderes Team bleibt');
        $this->assertSame('2026-10-29 14:55:27', $this->seit($schon), 'wer schon umgestellt ist, behält sein Datum');
    }

    public function test_nachzug_bei_ausgeschaltetem_schalter_tut_nichts(): void
    {
        $this->schalter(false);
        $alt = $this->zeile();

        $e = $this->dienst()->nachziehen();

        $this->assertFalse($e['aktiv']);
        $this->assertSame([], $e['umgestellt']);
        $this->assertNull($this->seit($alt));
    }

    public function test_nachzug_nimmt_den_ganzen_menschen_mit_auch_die_inaktive_anstellung(): void
    {
        $aktiv   = $this->zeile(['rec_person_id' => 77]);
        $inaktiv = $this->zeile(['rec_person_id' => 77, 'is_active' => false]);
        $anderer = $this->zeile(['rec_person_id' => 78, 'is_active' => false]);

        $e = $this->dienst()->nachziehen();

        $this->assertSame([$aktiv, $inaktiv], $e['umgestellt']);
        $this->assertNotNull($this->seit($inaktiv));
        $this->assertNull($this->seit($anderer));
    }

    public function test_anstellung_derselben_person_in_einem_anderen_team_zieht_nicht_mit(): void
    {
        $aktiv = $this->zeile(['rec_person_id' => 77]);
        $fremd = $this->zeile(['rec_person_id' => 77, 'team_id' => 9]);

        $e = $this->dienst()->nachziehen();

        $this->assertSame([$aktiv], $e['umgestellt']);
        $this->assertNull($this->seit($fremd), 'der Schalter gilt nur für das eigene Team');
    }

    public function test_nachzug_nimmt_zweifelsfaelle_nicht_mit_und_nennt_sie(): void
    {
        // Gleicher Marker, andere Nummer: nie stillschweigend zusammenziehen.
        $aktiv   = $this->zeile(['person_key' => 'K1', 'phone' => '+491701111111']);
        $zweifel = $this->zeile(['person_key' => 'K1', 'phone' => '+491702222222', 'is_active' => false]);

        $e = $this->dienst()->nachziehen();

        $this->assertSame([$aktiv], $e['umgestellt']);
        $this->assertSame([$zweifel], $e['zweifel']);
        $this->assertNull($this->seit($zweifel));
    }

    public function test_nachzug_zieht_nachweise_um_und_legt_nichts_doppelt_an(): void
    {
        [$foto] = ProofTypes::legacyFileColumns('selfie');
        [$vorne] = ProofTypes::legacyFileColumns('ausweis');
        $ablauf = ProofTypes::legacyExpiryColumn('ausweis');
        $a = $this->zeile([$foto => 601, $vorne => 501, $ablauf => '2031-01-01']);
        // Den Ausweis hat die Person schon als Nachweis: nicht noch einmal.
        DB::table('rec_employee_proofs')->insert(['uuid' => 'p1', 'team_id' => 3, 'rec_employee_id' => $a, 'proof_type_code' => 'ausweis', 'file_id' => 9001, 'version' => 1, 'uploaded_via' => 'employee']);

        $e = $this->dienst()->nachziehen();

        $this->assertSame(1, $e['nachweise']);
        $this->assertSame(1, DB::table('rec_employee_proofs')->where('proof_type_code', 'selfie')->count());
        $this->assertSame(1, DB::table('rec_employee_proofs')->where('proof_type_code', 'ausweis')->count());
        $this->assertSame(9001, (int) DB::table('rec_employee_proofs')->where('proof_type_code', 'ausweis')->value('file_id'), 'der vorhandene Nachweis bleibt, wie er ist');

        // Zweiter Lauf: niemand mehr im alten Portal, nichts Neues.
        $zwei = $this->dienst()->nachziehen();
        $this->assertSame([], $zwei['umgestellt']);
        $this->assertSame(2, DB::table('rec_employee_proofs')->count());
    }

    public function test_nachweis_an_der_geschwister_anstellung_derselben_person_zaehlt_als_vorhanden(): void
    {
        [$foto] = ProofTypes::legacyFileColumns('selfie');
        $schon = $this->zeile(['person_key' => 'K7', 'phone' => '+491701111111', 'portal_v2_since' => '2026-10-29 14:55:27']);
        $neu   = $this->zeile(['person_key' => 'K7', 'phone' => '+491701111111', $foto => 601]);
        DB::table('rec_employee_proofs')->insert(['uuid' => 'p1', 'team_id' => 3, 'rec_employee_id' => $schon, 'person_key' => 'K7', 'proof_type_code' => 'selfie', 'file_id' => 9001, 'version' => 1, 'uploaded_via' => 'employee']);

        $e = $this->dienst()->nachziehen();

        $this->assertSame([$neu], $e['umgestellt']);
        $this->assertSame(0, $e['nachweise']);
        $this->assertSame(1, DB::table('rec_employee_proofs')->count());
    }

    public function test_unterlage_an_schon_umgestellter_geschwister_anstellung_wird_mitgenommen(): void
    {
        // Y ist schon im neuen Portal, hat das Foto nur in der Altspalte; X zieht jetzt nach. Ohne Y im Planer
        // bliebe der Mensch bei „Fehlt noch“ — nachweise-umziehen legte den Nachweis an, also auch hier.
        [$foto] = ProofTypes::legacyFileColumns('selfie');
        $y = $this->zeile(['rec_person_id' => 77, 'person_key' => 'K9', 'portal_v2_since' => '2026-10-29 14:55:27', $foto => 601]);
        $x = $this->zeile(['rec_person_id' => 77, 'person_key' => 'K9']);

        $e = $this->dienst()->nachziehen();

        $this->assertSame([$x], $e['umgestellt']);
        $this->assertSame(1, $e['nachweise']);
        $n = DB::table('rec_employee_proofs')->get();
        $this->assertCount(1, $n);
        $this->assertSame($y, (int) $n[0]->rec_employee_id);
        $this->assertSame(601, (int) $n[0]->file_id);
        $this->assertSame('2026-10-29 14:55:27', $this->seit($y), 'das Datum der Geschwister-Anstellung bleibt');
    }

    public function test_probelauf_schreibt_nichts(): void
    {
        [$foto] = ProofTypes::legacyFileColumns('selfie');
        $alt = $this->zeile([$foto => 601]);

        $e = $this->dienst()->nachziehen(true);

        $this->assertSame([$alt], $e['umgestellt']);
        $this->assertSame(1, $e['nachweise']);
        $this->assertNull($this->seit($alt));
        $this->assertSame(0, DB::table('rec_employee_proofs')->count());
    }

    public function test_umstellen_setzt_keinen_aenderungsstempel_an_der_anstellung(): void
    {
        // Geschrieben wird über den Query-Builder: updated_at bleibt, kein Modell-Ereignis, kein ZAS-Marker.
        $alt = $this->zeile(['updated_at' => '2026-01-01 00:00:00']);
        $ereignisse = 0;
        RecEmployee::updated(function () use (&$ereignisse) {
            $ereignisse++;
        });
        RecEmployee::saved(function () use (&$ereignisse) {
            $ereignisse++;
        });

        $this->dienst()->nachziehen();

        $this->assertNotNull($this->seit($alt));
        $this->assertSame('2026-01-01 00:00:00', DB::table('rec_employees')->where('id', $alt)->value('updated_at'));
        $this->assertSame(0, $ereignisse);
    }

    // ---------------------------------------------------------------- Kommandos

    public function test_kommando_nachziehen_meldet_kennungen_und_schreibt(): void
    {
        $alt = $this->zeile(['first_name' => 'Erika', 'last_name' => 'Geheimname']);

        [$code, $aus] = $this->kommando(new PortalNeuNachziehen());

        $this->assertSame(0, $code);
        $this->assertStringContainsString('1 Anstellungen auf das neue Portal gestellt', $aus);
        $this->assertStringContainsString((string) $alt, $aus);
        $this->assertStringNotContainsString('Geheimname', $aus);
        $this->assertNotNull($this->seit($alt));
    }

    public function test_kommando_probelauf_und_ausgeschalteter_schalter(): void
    {
        $alt = $this->zeile();

        [$code, $aus] = $this->kommando(new PortalNeuNachziehen(), ['--dry-run' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Trockenlauf: 1 Anstellungen würden umgestellt', $aus);
        $this->assertNull($this->seit($alt));

        $this->schalter(false);
        [$code, $aus] = $this->kommando(new PortalNeuNachziehen());
        $this->assertSame(0, $code);
        $this->assertStringContainsString('ist aus – nichts zu tun', $aus);
        $this->assertNull($this->seit($alt));
    }

    public function test_zurueckstellen_warnt_solange_der_schalter_an_ist(): void
    {
        $id = $this->zeile(['portal_v2_since' => '2026-10-29 14:55:27']);

        [$code, $aus] = $this->kommando(new SwitchPortalVersion(), ['--ids' => (string) $id, '--zurueck' => true]);
        $this->assertSame(0, $code, 'die Notbremse klemmt nie');
        $this->assertStringContainsString('ist AN', $aus);
        $this->assertStringContainsString('Zuerst den Schalter', $aus);
        $this->assertNull($this->seit($id));

        $this->schalter(false);
        $id2 = $this->zeile(['portal_v2_since' => '2026-10-29 14:55:27']);
        [, $aus] = $this->kommando(new SwitchPortalVersion(), ['--ids' => (string) $id2, '--zurueck' => true]);
        $this->assertStringNotContainsString('ist AN', $aus);
    }

    public function test_einstellungen_zaehlen_nur_aktive_des_teams_im_alten_portal(): void
    {
        $this->zeile();
        $this->zeile();
        $this->zeile(['is_active' => false]);
        $this->zeile(['team_id' => 9]);
        $this->zeile(['portal_v2_since' => '2026-10-29 14:55:27']);

        $this->assertSame(2, (new \Platform\Recruiting\Livewire\Dispo\Settings())->nochImAltenPortal());
    }

    public function test_nachzug_laeuft_alle_zehn_minuten_und_ist_angemeldet(): void
    {
        $provider = file_get_contents(dirname(__DIR__, 2) . '/src/RecruitingServiceProvider.php');
        $this->assertStringContainsString('\\Platform\\Recruiting\\Console\\Commands\\PortalNeuNachziehen::class', $provider);
        $this->assertMatchesRegularExpression("/Schedule::command\\('recruiting:portal-neu-nachziehen'\\)\\s*->everyTenMinutes\\(\\)\\s*->withoutOverlapping\\(30\\)/", $provider);
    }
}

final class PortalNeuFuerAlleFakeLaravel extends Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}

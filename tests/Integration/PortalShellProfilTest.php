<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\Public\PortalShell;
use Platform\Recruiting\Models\RecEmployee;

/**
 * `PortalShell` gruppenweise: Gruppe oeffnen, ausfuellen, speichern,
 * schliessen (Aufgabe 6, Portal-Gleichstand).
 *
 * Muster wie PortalShellEmployerTest/PortalShellUploadTest: echte Modelle
 * auf SQLite via Capsule, kein Testbench (die Livewire-Komponente laesst
 * sich in dieser Suite nicht rendern -- render() wird deshalb NICHT
 * aufgerufen, nur oeffneGruppe()/speichereGruppe()/schliesseGruppe()
 * direkt).
 */
final class PortalShellProfilTest extends TestCase
{
    private Capsule $capsule;

    protected function setUp(): void
    {
        parent::setUp();
        $container = Container::getInstance();
        Container::setInstance($container);

        $this->capsule = new Capsule($container);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->capsule->setEventDispatcher(new Dispatcher($container));
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();
        Model::clearBootedModels();

        $container->instance('db', $this->capsule->getDatabaseManager());
        $container->instance('db.schema', $this->capsule->getConnection()->getSchemaBuilder());
        $container->instance('cache', new Repository(new ArrayStore()));
        $container->instance('session', new Store('test', new ArraySessionHandler(60)));

        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();

        $this->capsule->schema()->create('rec_employees', function ($t) {
            $t->increments('id');
            $t->string('uuid', 64)->nullable();
            $t->string('portal_token', 64)->nullable();
            $t->integer('team_id')->nullable();
            $t->string('person_key', 64)->nullable();
            $t->string('phone')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->boolean('is_active')->default(true);
            // Die echte Tabelle hat diese Spalten, dieses Schema hatte sie
            // nicht — und PortalShell ruft ProofReader::checklist(), dessen
            // Abfrage genau sie waehlt. SQLite wirft bei einer fehlenden
            // Spalte in doppelten Anfuehrungszeichen keinen Fehler, sondern
            // liefert ein String-Literal zurueck: die Pflicht-Dimension waere
            // hier still unbeweglich gewesen.
            $t->integer('rec_person_id')->nullable();
            $t->string('employment_type')->nullable();
            $t->boolean('is_first_aider')->nullable();
            $t->timestamp('portal_locked_at')->nullable();
            $t->timestamp('portal_v2_since')->nullable();
            $t->timestamp('portal_verified_at')->nullable();
            $t->timestamp('zas_changed_at')->nullable();

            // Adresse -- ALLE Felder der Gruppe, nicht nur die im jeweiligen
            // Test gelesenen: speichereGruppe() schreibt beim Erfolg die
            // GANZE offene Gruppe (PortalProfileWriter setzt auch leere
            // Felder auf NULL), eine fehlende Spalte waere ein SQL-Fehler.
            $t->string('street')->nullable();
            $t->string('house_number')->nullable();
            $t->string('zip')->nullable();
            $t->string('city')->nullable();
            $t->string('country_code')->nullable();
            $t->string('birth_country')->nullable();
            $t->string('nationality')->nullable();

            $t->boolean('is_eu_citizen')->nullable();

            // Bankdaten
            $t->string('iban')->nullable();
            $t->string('bic')->nullable();
            $t->string('bank_institute')->nullable();
            $t->string('account_holder')->nullable();

            // Arbeitgeber
            $t->boolean('is_main_employer')->nullable();
            $t->string('other_employer', 128)->nullable();

            // Ausweis
            $t->date('identity_card_valid_until')->nullable();
            $t->unsignedBigInteger('identity_card_front_file_id')->nullable();
            $t->unsignedBigInteger('identity_card_back_file_id')->nullable();
            $t->unsignedBigInteger('selfie_file_id')->nullable();

            // Arbeitskleidung
            $t->string('shirt_size', 8)->nullable();
            $t->unsignedSmallInteger('pants_size')->nullable();
            $t->unsignedSmallInteger('shoe_size')->nullable();

            $t->timestamps();
        });

        // usesInformalAddress() (ResolvesPublicAddressStyle) liest die
        // Team-Einstellungen -- ohne die Tabelle scheitert schon mount().
        $this->capsule->schema()->create('rec_applicant_settings', function ($t) {
            $t->increments('id');
            $t->integer('team_id')->unique();
            $t->text('settings')->nullable();
            $t->timestamps();
        });

        // Nachweise aus der alten Akte (30.10.2026): datensatzWerte() liest
        // die aktuellen Nachweise der Person.
        (require dirname(__DIR__, 2) . '/database/migrations/2026_09_23_000001_create_rec_employee_proofs_table.php')->up();
    }

    protected function tearDown(): void
    {
        TestPortalSitzung::aufraeumen();
        Facade::clearResolvedInstances();
        Model::unsetConnectionResolver();
        Model::clearBootedModels();
        parent::tearDown();
    }

    private function mitarbeiter(array $attr = []): RecEmployee
    {
        return RecEmployee::create(array_merge([
            'uuid'            => 'u-' . bin2hex(random_bytes(4)),
            'team_id'         => 3,
            'first_name'      => 'Kevin',
            'last_name'       => 'Muster',
            'is_active'       => true,
            'employment_type' => 'aushilfe',
            'is_first_aider'  => false,
            'nationality'     => 'deutsch',
            // EU-Bürger beantwortet (Pflichtangabe seit 17.12.2026) — hier nie das Thema.
            'is_eu_citizen'   => true,
            'portal_v2_since' => '2026-09-24 08:00:00',
        ], $attr));
    }

    private function shell(RecEmployee $ma, bool $angemeldet = true): PortalShell
    {
        $shell = new PortalShell();
        $shell->employeeId = $ma->id;
        $shell->state = $angemeldet ? 'verified' : 'unverified';
        if ($angemeldet) {
            TestPortalSitzung::oeffne((int) $ma->id);
        }

        return $shell;
    }

    // -----------------------------------------------------------------
    // Aus dem Brief, Schritt 1
    // -----------------------------------------------------------------

    public function test_ohne_anmeldung_wird_keine_gruppe_geoeffnet(): void
    {
        // R3/R12: kein Feldladen ohne gueltigen Zustand. Anders als im alten
        // Portal, das loadFieldValues() schon in mount() ruft (§6).
        $shell = $this->shell($ma = $this->mitarbeiter(), angemeldet: false);

        $shell->oeffneGruppe('Bankdaten');

        $this->assertNull($shell->profilGruppe);
        $this->assertSame([], $shell->profilWerte);
    }

    public function test_unbekannte_gruppe_laeuft_still_ins_leere(): void
    {
        $shell = $this->shell($this->mitarbeiter());

        $shell->oeffneGruppe('Gibtesnicht');

        $this->assertNull($shell->profilGruppe);
    }

    public function test_nicht_sichtbare_gruppe_laesst_sich_nicht_oeffnen(): void
    {
        // R30: Non-EU-Gruppe nur bei is_eu_citizen === false. Bei null gibt es
        // sie nicht — auch nicht ueber $wire.call('oeffneGruppe', …).
        $shell = $this->shell($this->mitarbeiter(['is_eu_citizen' => null]));

        $shell->oeffneGruppe('Aufenthalt (Non-EU)');

        $this->assertNull($shell->profilGruppe);
    }

    public function test_oeffnen_belegt_die_felder_der_gruppe_vor(): void
    {
        $shell = $this->shell($this->mitarbeiter(['iban' => 'DE02', 'city' => 'Koeln']));

        $shell->oeffneGruppe('Bankdaten');

        $this->assertSame('Bankdaten', $shell->profilGruppe);
        $this->assertSame('DE02', $shell->profilWerte['iban']);
        // Nichts aus anderen Gruppen faehrt mit.
        $this->assertArrayNotHasKey('city', $shell->profilWerte);
    }

    public function test_datei_felder_stehen_nicht_im_formular(): void
    {
        // R20/E8 und §1.4 Punkt 2: kein zweiter Upload-Weg, keine zweite Liste.
        $shell = $this->shell($this->mitarbeiter());

        $shell->oeffneGruppe('Ausweis');

        $this->assertArrayNotHasKey('identity_card_front_file_id', $shell->profilWerte);

        // GEDREHT am 26.09.2026 (Schlussfix F4): das Ablaufdatum stand hier
        // bis dahin IM Formular. Es gehoert zum Nachweis, nicht zum Profil --
        // wer es hier aenderte, bekam "Gespeichert.", waehrend der
        // Start-Bildschirm weiter "Abgelaufen" sagte.
        $this->assertArrayNotHasKey('identity_card_valid_until', $shell->profilWerte);
    }

    // -----------------------------------------------------------------
    // F4 -- ein Datum, zwei Tueren: ab jetzt nur noch eine
    // -----------------------------------------------------------------

    public function test_das_ablaufdatum_steht_als_fester_wert_im_blatt(): void
    {
        // Es verschwindet nicht -- an dieser Stelle beantwortet es die Frage,
        // die der Mensch hier hat ("bis wann gilt mein Ausweis?"). Es nimmt
        // nur keine Eingabe mehr entgegen.
        $ma = $this->mitarbeiter(['identity_card_valid_until' => '2032-01-01']);
        $shell = $this->shell($ma);
        $shell->oeffneGruppe('Ausweis');

        $methode = new \ReflectionMethod($shell, 'profilDaten');
        $methode->setAccessible(true);
        $felder = $methode->invoke($shell, $ma)['felder'];

        $this->assertArrayHasKey('identity_card_valid_until', $felder);
        $this->assertTrue($felder['identity_card_valid_until']['fest']);
        $this->assertSame('01.01.2032', $felder['identity_card_valid_until']['wert']);
        // Ein festes Feld bekommt keinen roten Pflicht-Rand: der Mensch kann
        // hier nichts nachtragen, der Weg fuehrt ueber den Nachweis.
        $this->assertFalse($felder['identity_card_valid_until']['fehlt']);
    }

    public function test_ein_untergeschobenes_ablaufdatum_wird_nicht_geschrieben(): void
    {
        // Ueber die Oberflaeche gibt es kein Eingabefeld mehr -- ueber
        // $wire.set aber sehr wohl einen Weg, einen Wert in $profilWerte zu
        // legen. Der Schreibweg muss ihn wegwerfen, nicht die Ansicht.
        $ma = $this->mitarbeiter(['identity_card_valid_until' => '2032-01-01']);
        $shell = $this->shell($ma);
        $shell->oeffneGruppe('Ausweis');

        $shell->profilWerte['identity_card_valid_until'] = '2040-01-01';
        $shell->speichereGruppe();

        $this->assertSame(
            '2032-01-01',
            $ma->fresh()->identity_card_valid_until?->format('Y-m-d'),
            'F4: das Profil schreibt wieder in die Ablaufspalte des Nachweises',
        );
    }

    // -----------------------------------------------------------------
    // F5 -- die Rueckmeldung kommt an
    // -----------------------------------------------------------------

    public function test_beide_erfolgsmeldungen_erreichen_den_bildschirm(): void
    {
        // PortalProfileWriter unterscheidet drei Ergebnisse. Der Fehlertext
        // wurde gezeigt, die beiden anderen nie: $profilMeldung kam in keiner
        // Blade-Datei vor, das Blatt schloss kommentarlos. "Gespeichert." und
        // "Keine Änderungen." waren damit nicht zu unterscheiden — obwohl
        // "Keine Änderungen." einen echten Verlust bedeuten kann.
        $ma = $this->mitarbeiter(['nationality' => 'DE', 'is_main_employer' => true, 'iban' => 'DE02']);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Bankdaten');
        $shell->profilWerte['iban'] = 'DE89370400440532013000';
        $shell->speichereGruppe();

        $this->assertSame('Gespeichert.', $shell->profilMeldung);
        $this->assertStringContainsString('Gespeichert.', $this->rendereMeldung($shell->profilMeldung));

        // Zweiter Durchgang, nichts geaendert.
        $shell->oeffneGruppe('Bankdaten');
        $shell->speichereGruppe();

        $this->assertSame('Keine Änderungen.', $shell->profilMeldung);
        $this->assertStringContainsString('Keine Änderungen.', $this->rendereMeldung($shell->profilMeldung));
    }

    public function test_ohne_meldung_steht_nichts_auf_der_seite(): void
    {
        // Gegenprobe: sonst waere der Test oben auch gruen, wenn der Block
        // immer erschiene — und der Mensch saehe nach jedem Seitenaufruf
        // eine Meldung, die zu nichts gehoert.
        $this->assertSame('', trim($this->rendereMeldung('')));
    }

    /** Den Meldungs-Block aus dem Blade schneiden, uebersetzen und ausfuehren. */
    private function rendereMeldung(string $meldung): string
    {
        $blade = (string) file_get_contents(
            dirname(__DIR__, 2) . '/resources/views/livewire/public/portal-shell.blade.php',
        );

        $von = strpos($blade, "@if (\$profilMeldung !== '')");
        $this->assertNotFalse($von, 'Der Meldungs-Block steht nicht mehr im Blade.');
        $bis = strpos($blade, '@endif', $von);
        $this->assertNotFalse($bis);
        $ausschnitt = substr($blade, $von, $bis + strlen('@endif') - $von);

        $verzeichnis = sys_get_temp_dir() . '/portal-meldung-' . getmypid();
        if (!is_dir($verzeichnis)) {
            mkdir($verzeichnis, 0777, true);
        }
        $compiler = new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), $verzeichnis);
        $datei = $verzeichnis . '/meldung.php';
        file_put_contents($datei, $compiler->compileString($ausschnitt));

        $lauf = static function (string $__datei, string $profilMeldung): string {
            ob_start();
            include $__datei;

            return (string) ob_get_clean();
        };

        return $lauf($datei, $meldung);
    }

    public function test_speichern_schreibt_und_schliesst(): void
    {
        $ma = $this->mitarbeiter(['nationality' => 'DE', 'is_main_employer' => true]);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Bankdaten');
        $shell->profilWerte['iban'] = 'DE89370400440532013000';
        $shell->speichereGruppe();

        $this->assertSame('DE89370400440532013000', $ma->fresh()->iban);
        $this->assertNull($shell->profilGruppe);
        $this->assertSame('', $shell->profilFehler);
    }

    // -----------------------------------------------------------------
    // Neue Bankverbindung mit dem Portal-Passwort bestaetigen (08.12.2026)
    // -----------------------------------------------------------------

    private const KONTO_PASSWORT = 'Sommer-Regen-2026!';

    /** Konto mit Passwort + IBAN-Beobachtung: nur fuer die Tests, die sie brauchen. */
    private function kontoMitPasswort(int $personId = 7, string $registriertAm = '2026-01-15 09:00:00'): void
    {
        $container = Container::getInstance();
        $container->instance('hash', new \Illuminate\Hashing\BcryptHasher(['rounds' => 4]));
        $container->instance('log', new class {
            public function __call($m, $a) {}
        });
        Facade::clearResolvedInstance('hash');
        Facade::clearResolvedInstance('log');
        $this->capsule->schema()->create('rec_persons', function ($t) {
            $t->increments('id');
            $t->string('password_hash')->nullable();
            $t->integer('merged_into_person_id')->nullable();
            $t->timestamp('sitzungen_ungueltig_ab')->nullable();
            $t->timestamp('registered_at')->nullable();
        });
        DB::table('rec_persons')->insert([
            'id' => $personId,
            // Standard: Konto seit langem eingerichtet — das Passwort ist älter als die Frist.
            'registered_at' => $registriertAm,
            'password_hash' => (new \Illuminate\Hashing\BcryptHasher(['rounds' => 4]))->make(self::KONTO_PASSWORT),
        ]);
        $own = dirname(__DIR__, 2);
        (require "{$own}/database/migrations/2026_11_30_000002_create_rec_iban_beobachtungen.php")->up();
        (require "{$own}/database/migrations/2026_12_08_000001_add_selbst_bestaetigt_to_rec_iban_beobachtungen.php")->up();
    }

    /** rec_person_id ist nicht massenzuweisbar — direkt setzen, dann frisch laden. */
    private function mitarbeiterMitKonto(array $attr = [], int $personId = 7): RecEmployee
    {
        $ma = $this->mitarbeiter($attr);
        DB::table('rec_employees')->where('id', $ma->id)->update(['rec_person_id' => $personId]);

        return $ma->fresh();
    }

    private function ibanVertraut(int $employeeId): bool
    {
        $wache = new \Platform\Recruiting\Services\Vorschuss\IbanWache(new \Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen());
        $b = \Platform\Recruiting\Services\Vorschuss\IbanWache::aktuelle($employeeId);

        return $b !== null && $wache->vertraut($b, now());
    }

    public function test_neue_iban_ohne_passwort_wird_bei_konto_nicht_gespeichert(): void
    {
        $this->kontoMitPasswort();
        $ma = $this->mitarbeiterMitKonto(['nationality' => 'DE', 'is_main_employer' => true, 'iban' => 'AT611904300234573201']);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Bankdaten');
        $this->assertTrue($shell->ibanPasswortFeld(), 'Blatt mit IBAN + Konto: Passwort-Feld da');
        $shell->profilWerte['iban'] = 'DE89370400440532013000';
        $shell->speichereGruppe();

        $this->assertSame('AT611904300234573201', $ma->fresh()->iban, 'nichts gespeichert');
        $this->assertSame('Bankdaten', $shell->profilGruppe, 'Blatt bleibt offen');
        $this->assertStringContainsString('Portal-Passwort', $shell->profilFehler);
        $this->assertSame('DE89370400440532013000', $shell->profilWerte['iban'], 'Eingabe bleibt stehen');
    }

    public function test_neue_iban_mit_falschem_passwort_wird_nicht_gespeichert(): void
    {
        $this->kontoMitPasswort();
        $ma = $this->mitarbeiterMitKonto(['nationality' => 'DE', 'is_main_employer' => true]);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Bankdaten');
        $shell->profilWerte['iban'] = 'DE89370400440532013000';
        $shell->profilPasswort = 'geraten';
        $shell->speichereGruppe();

        $this->assertNull($ma->fresh()->iban);
        $this->assertStringContainsString('stimmt nicht', $shell->profilFehler);
        $this->assertSame('', $shell->profilPasswort, 'Passwort steht nie im Schnappschuss der Antwort');
    }

    public function test_neue_iban_mit_richtigem_passwort_ist_gespeichert_und_sofort_vertraut(): void
    {
        $this->kontoMitPasswort();
        $ma = $this->mitarbeiterMitKonto(['nationality' => 'DE', 'is_main_employer' => true]);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Bankdaten');
        $shell->profilWerte['iban'] = 'DE89 3704 0044 0532 0130 00';
        $shell->profilPasswort = self::KONTO_PASSWORT;
        $shell->speichereGruppe();

        $this->assertSame('', $shell->profilFehler);
        $this->assertNull($shell->profilGruppe, 'gespeichert und geschlossen');
        $this->assertSame('', $shell->profilPasswort);
        $this->assertNotNull($ma->fresh()->iban);
        $this->assertTrue($this->ibanVertraut((int) $ma->id), 'ohne Frist, ohne Freigeber');
    }

    public function test_anderes_feld_im_bank_blatt_braucht_kein_passwort(): void
    {
        $this->kontoMitPasswort();
        $ma = $this->mitarbeiterMitKonto(['nationality' => 'DE', 'is_main_employer' => true, 'iban' => 'DE89370400440532013000']);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Bankdaten');
        $shell->profilWerte['account_holder'] = 'Kevin Muster';
        $shell->speichereGruppe();

        $this->assertSame('', $shell->profilFehler);
        $this->assertSame('Kevin Muster', $ma->fresh()->account_holder);
        $this->assertFalse($this->ibanVertraut((int) $ma->id), 'unveränderte IBAN ohne Passwort: nichts bestätigt');
    }

    /** Der Browser füllt das Passwortfeld gern von selbst: das darf eine schon eingetragene IBAN nicht bestätigen. */
    public function test_passwort_ohne_iban_aenderung_bestaetigt_die_vorhandene_iban_nicht(): void
    {
        $this->kontoMitPasswort();
        $ma = $this->mitarbeiterMitKonto(['nationality' => 'DE', 'is_main_employer' => true, 'iban' => 'AT611904300234573201']);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Bankdaten');
        $shell->profilWerte['account_holder'] = 'Kevin Muster';
        $shell->profilPasswort = self::KONTO_PASSWORT;
        $shell->speichereGruppe();

        $this->assertSame('', $shell->profilFehler);
        $this->assertSame('Kevin Muster', $ma->fresh()->account_holder);
        $this->assertFalse($this->ibanVertraut((int) $ma->id), 'die (z. B. vom Büro eingetragene) IBAN bleibt in der Frist');
    }

    /** Review 08.12.2026: Konto gerade (neu) eingerichtet — das Passwort kürzt die Frist nicht ab. */
    public function test_frisches_passwort_speichert_wie_bisher_und_bestaetigt_nichts(): void
    {
        $this->kontoMitPasswort(7, now()->subDay()->format('Y-m-d H:i:s'));
        $ma = $this->mitarbeiterMitKonto(['nationality' => 'DE', 'is_main_employer' => true]);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Bankdaten');
        $this->assertFalse($shell->ibanPasswortFeld(), 'kein Passwort-Feld: es gäbe nichts zu bestätigen');
        $shell->profilWerte['iban'] = 'DE89370400440532013000';
        $shell->profilPasswort = self::KONTO_PASSWORT;
        $shell->speichereGruppe();

        $this->assertSame('', $shell->profilFehler);
        $this->assertSame('DE89370400440532013000', $ma->fresh()->iban, 'gespeichert wie bisher');
        $this->assertFalse($this->ibanVertraut((int) $ma->id), 'aber nicht vertraut');
    }

    public function test_nach_fuenf_falschen_passwoertern_ist_die_bestaetigung_gesperrt(): void
    {
        $this->kontoMitPasswort();
        $ma = $this->mitarbeiterMitKonto(['nationality' => 'DE', 'is_main_employer' => true]);
        $shell = $this->shell($ma);

        for ($i = 0; $i < 5; $i++) {
            $shell->oeffneGruppe('Bankdaten');
            $shell->profilWerte['iban'] = 'DE89370400440532013000';
            $shell->profilPasswort = 'geraten' . $i;
            $shell->speichereGruppe();
        }
        $this->assertStringContainsString('Zu viele falsche Versuche', $shell->profilFehler);

        $shell->profilPasswort = self::KONTO_PASSWORT;
        $shell->speichereGruppe();
        $this->assertStringContainsString('Zu viele falsche Versuche', $shell->profilFehler, 'auch das richtige Passwort ist jetzt gesperrt');
        $this->assertNull($ma->fresh()->iban);
    }

    public function test_ohne_konto_speichert_die_iban_wie_bisher_und_bleibt_in_der_frist(): void
    {
        $this->kontoMitPasswort(8);
        $ma = $this->mitarbeiter(['nationality' => 'DE', 'is_main_employer' => true]);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Bankdaten');
        $this->assertFalse($shell->ibanPasswortFeld(), 'ohne Konto kein Passwort-Feld');
        $shell->profilWerte['iban'] = 'DE89370400440532013000';
        $shell->speichereGruppe();

        $this->assertSame('DE89370400440532013000', $ma->fresh()->iban);
        $this->assertFalse($this->ibanVertraut((int) $ma->id));
    }

    public function test_iban_ueber_ein_fremdes_blatt_untergeschoben_wird_nicht_bestaetigt(): void
    {
        $this->kontoMitPasswort();
        $ma = $this->mitarbeiterMitKonto(['nationality' => 'DE', 'is_main_employer' => true, 'iban' => 'AT611904300234573201']);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Adresse');
        $shell->profilWerte['iban'] = 'DE89370400440532013000';
        $shell->profilPasswort = self::KONTO_PASSWORT;
        $shell->speichereGruppe();

        $this->assertSame('AT611904300234573201', $ma->fresh()->iban, 'fremdes Blatt schreibt die IBAN nicht');
        $this->assertFalse($this->ibanVertraut((int) $ma->id), 'und bestätigt auch nichts');
    }

    public function test_waechter_haelt_das_blatt_offen_und_die_eingaben_stehen(): void
    {
        // GEDREHT 25.09.2026, Fixrunde 1 zu Aufgabe 6 (Ruling C1): eine
        // fremde Verletzung (Staatsangehoerigkeit) blockt eine Gruppe wie
        // Arbeitskleidung nicht mehr, siehe
        // PortalShellEmployerTest::test_fehlende_staatsangehoerigkeit_blockt_dieses_formular_nicht_mehr.
        // Die Absicht des Tests bleibt aber richtig: verletzt die offene
        // Gruppe IHRE EIGENE Regel, bleibt das Blatt offen und die Eingaben
        // stehen — Early-Return OHNE Neuladen (EmployeePortal.php:288). Hier
        // mit einer Verletzung, die zur offenen Gruppe ("Arbeitgeber")
        // gehoert: "nein" ohne Namen.
        $ma = $this->mitarbeiter(['nationality' => 'DE', 'is_main_employer' => true]);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Arbeitgeber');
        $shell->profilWerte['is_main_employer'] = '0';
        $shell->profilWerte['other_employer'] = '';
        $shell->speichereGruppe();

        $this->assertSame('Arbeitgeber', $shell->profilGruppe);
        $this->assertSame('0', $shell->profilWerte['is_main_employer']);
        $this->assertStringContainsString('Hauptarbeitgeber', $shell->profilFehler);
        $this->assertTrue((bool) $ma->fresh()->is_main_employer);
    }

    public function test_gesperrter_zugang_speichert_nicht(): void
    {
        // R14: frisch aus der DB, nicht aus dem Sitzungszustand.
        $ma = $this->mitarbeiter(['nationality' => 'DE', 'is_main_employer' => true]);
        $shell = $this->shell($ma);
        $shell->oeffneGruppe('Bankdaten');
        $shell->profilWerte['iban'] = 'DE02';

        DB::table('rec_employees')->where('id', $ma->id)->update(['portal_locked_at' => now()]);
        $shell->speichereGruppe();

        $this->assertNull($ma->fresh()->iban);
        $this->assertSame('gesperrt', $shell->state);
    }

    public function test_hauptarbeitgeber_ist_eine_gruppe_wie_jede_andere(): void
    {
        $ma = $this->mitarbeiter(['nationality' => 'DE', 'is_main_employer' => null]);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Arbeitgeber');
        $shell->profilWerte['is_main_employer'] = '0';
        $shell->profilWerte['other_employer'] = 'Mueller GmbH';
        $shell->speichereGruppe();

        $this->assertFalse($ma->fresh()->is_main_employer);
        $this->assertSame('Mueller GmbH', $ma->fresh()->other_employer);
    }

    public function test_die_synthetische_aufgabe_verschwindet_nach_der_antwort(): void
    {
        $ma = $this->mitarbeiter(['nationality' => 'DE', 'is_main_employer' => null]);
        $shell = $this->shell($ma);

        $shell->oeffneGruppe('Arbeitgeber');
        $shell->profilWerte['is_main_employer'] = '1';
        $shell->speichereGruppe();

        $this->assertNotNull($ma->fresh()->is_main_employer);
    }

    // -----------------------------------------------------------------
    // Punkt 1 (Koordinator-Auftrag): Seit Aufgabe 4 laeuft die volle
    // Waechter-Kaskade auch am Arbeitgeber-Knopf. Wer keine
    // Staatsangehoerigkeit hinterlegt hat, konnte die Arbeitgeber-Frage im
    // neuen Portal bislang NICHT beantworten -- und hatte KEIN Feld, um die
    // Staatsangehoerigkeit nachzutragen (siehe
    // PortalShellEmployerTest::test_fehlende_staatsangehoerigkeit_blockt_auch_dieses_formular,
    // die die Bremse zeigt, aber keinen Ausweg). Diese Aufgabe schliesst das
    // Fenster, weil sie die Gruppen bringt: 'nationality' steckt in der
    // GLEICHEN Gruppe, die auch 'Adresse' anzeigt (RecEmployee::
    // editableFieldGroups()). Der Gruppenname wird bewusst NICHT von Hand
    // eingegeben, sondern aus der Quelle gesucht -- derselbe Grund wie beim
    // kaufmaennischen Und in "Steuer & Versicherung".
    // -----------------------------------------------------------------

    public function test_fenster_geht_zu_staatsangehoerigkeit_nachtragen_oeffnet_die_arbeitgeber_frage(): void
    {
        // GEDREHT 25.09.2026, Fixrunde 1 zu Aufgabe 6 (Ruling C1): der Weg
        // (Staatsangehoerigkeit ueber ihre EIGENE Gruppe nachtragen) bleibt
        // gueltig, nur ohne den Umweg ueber eine vorherige Blockade -- die
        // Arbeitgeber-Gruppe ist seit C1 nicht mehr blockiert, solange die
        // Staatsangehoerigkeit fehlt, weil sie ausserhalb ihrer Reichweite
        // liegt (siehe PortalShellEmployerTest::
        // test_fehlende_staatsangehoerigkeit_blockt_dieses_formular_nicht_mehr).
        //
        // Ergaenzt um den Fall, der VOR C1 unmoeglich war: Doppel-Null
        // (nationality UND is_main_employer GLEICHZEITIG null) -- vorher ein
        // echter Ping-Pong-Deadlock, der GAR KEINE der beiden Gruppen mehr
        // speichern liess, nicht mal eine voellig unbeteiligte wie Bankdaten
        // (PortalProfileGuards-Docblock). Jetzt: Adresse mit
        // Staatsangehoerigkeit speichern GEHT, dazwischen geht auch
        // Bankdaten (unbeteiligte Gruppe, is_main_employer ist zu diesem
        // Zeitpunkt IMMER NOCH null), und danach laesst sich auch die
        // Arbeitgeber-Frage beantworten.
        $ma = $this->mitarbeiter([
            'nationality'      => null,
            'is_main_employer' => null,
        ]);
        $shell = $this->shell($ma);

        $nationalitaetsGruppe = $this->gruppeMitFeld($ma, 'nationality');
        $this->assertNotNull($nationalitaetsGruppe, 'Kein editierbares Feld heisst nationality -- die Quelle hat sich geaendert.');

        // 1. Staatsangehoerigkeit ueber die Gruppe nachtragen, in der sie
        //    tatsaechlich steht -- geht trotz Doppel-Null, weil
        //    is_main_employer ausserhalb der Reichweite dieser Gruppe liegt.
        $shell->oeffneGruppe($nationalitaetsGruppe);
        $this->assertSame($nationalitaetsGruppe, $shell->profilGruppe);
        $this->assertArrayHasKey('nationality', $shell->profilWerte, 'Die Gruppe muss das Feld auch wirklich anbieten.');
        $shell->profilWerte['nationality'] = 'deutsch';
        $shell->speichereGruppe();
        $this->assertSame('', $shell->profilFehler);
        $this->assertSame('deutsch', $ma->fresh()->nationality);

        // 2. Dazwischen: eine voellig unbeteiligte Gruppe (Bankdaten)
        //    speichert ebenfalls, obwohl is_main_employer noch immer null
        //    ist -- vor C1 waere auch das blockiert gewesen.
        $shell->oeffneGruppe('Bankdaten');
        $shell->profilWerte['iban'] = 'DE89370400440532013000';
        $shell->speichereGruppe();
        $this->assertSame('', $shell->profilFehler);
        $this->assertSame('DE89370400440532013000', $ma->fresh()->iban);

        // 3. Jetzt laesst sich auch die Arbeitgeber-Frage beantworten.
        $shell->oeffneGruppe('Arbeitgeber');
        $shell->profilWerte['is_main_employer'] = '1';
        $shell->speichereGruppe();
        $this->assertSame('', $shell->profilFehler);
        $this->assertTrue($ma->fresh()->is_main_employer);
        $this->assertNull($ma->fresh()->other_employer, '"Ja" leert den anderen Arbeitgeber (R21).');
    }

    private function gruppeMitFeld(RecEmployee $employee, string $feld): ?string
    {
        foreach ($employee->editableFieldGroups() as $name => $felder) {
            if (array_key_exists($feld, $felder)) {
                return $name;
            }
        }

        return null;
    }

    // -----------------------------------------------------------------
    // Punkt 3 (Koordinator-Auftrag): Gruppennamen kommen IMMER aus
    // RecEmployee::editableFieldGroups() -- auch in diesem Test, nicht per
    // Hand abgetippt. Belegt ausdruecklich, dass "Steuer & Versicherung"
    // (kaufmaennisches Und) genauso oeffnet wie jede andere Gruppe.
    // -----------------------------------------------------------------

    public function test_jede_gruppe_aus_der_quelle_laesst_sich_oeffnen_inklusive_kaufmaennischem_und(): void
    {
        $ma = $this->mitarbeiter([
            'nationality'     => 'deutsch',
            'is_eu_citizen'   => false,   // damit auch "Aufenthalt (Non-EU)" mitgeprueft wird
            'is_main_employer' => true,
        ]);
        $shell = $this->shell($ma);

        $gruppennamen = array_keys($ma->editableFieldGroups());
        $this->assertContains('Steuer & Versicherung', $gruppennamen, 'Testvoraussetzung: die Quelle hat weiterhin das kaufmaennische Und.');
        $this->assertContains('Aufenthalt (Non-EU)', $gruppennamen);

        foreach ($gruppennamen as $gruppe) {
            $shell->oeffneGruppe($gruppe);
            $this->assertSame($gruppe, $shell->profilGruppe, "Gruppe '{$gruppe}' aus der Quelle liess sich nicht oeffnen.");
            $shell->schliesseGruppe();
        }
    }

    // -----------------------------------------------------------------
    // 13.10.2026 (Demo-Rundgang): "Das fehlt noch" springt direkt ins
    // passende Fenster -- ohne Umweg ueber den Profil-Reiter. oeffneAngabe()
    // sucht die Gruppe des Felds in derselben Quelle wie oeffneGruppe()
    // (editableFieldGroups) und laesst das Oeffnen selbst bei oeffneGruppe:
    // dieselben Waechter, kein zweiter Weg.
    // -----------------------------------------------------------------

    public function test_angabe_staatsangehoerigkeit_oeffnet_die_gruppe_mit_dem_feld(): void
    {
        $ma = $this->mitarbeiter(['nationality' => null]);
        $shell = $this->shell($ma);

        $shell->oeffneAngabe('nationality');

        $this->assertSame('Adresse', $this->gruppeMitFeld($ma, 'nationality'), 'Testvoraussetzung: nationality steht in der Gruppe Adresse.');
        $this->assertSame('Adresse', $shell->profilGruppe);
        $this->assertArrayHasKey('nationality', $shell->profilWerte);
        $this->assertSame('nationality', $shell->profilFokus);
        $this->assertNull($shell->uploadCode, 'Eine Angabe ist kein Nachweis.');
    }

    public function test_angabe_hauptarbeitgeber_oeffnet_die_arbeitgeber_gruppe(): void
    {
        $ma = $this->mitarbeiter(['is_main_employer' => null]);
        $shell = $this->shell($ma);

        $shell->oeffneAngabe('is_main_employer');

        $this->assertSame('Arbeitgeber', $this->gruppeMitFeld($ma, 'is_main_employer'));
        $this->assertSame('Arbeitgeber', $shell->profilGruppe);
        $this->assertSame('is_main_employer', $shell->profilFokus);
    }

    public function test_angabe_ohne_anmeldung_oeffnet_nichts(): void
    {
        $shell = $this->shell($this->mitarbeiter(['nationality' => null]), angemeldet: false);

        $shell->oeffneAngabe('nationality');

        $this->assertNull($shell->profilGruppe);
        $this->assertNull($shell->profilFokus);
        $this->assertSame([], $shell->profilWerte);
    }

    public function test_unbekannte_angabe_laeuft_still_ins_leere(): void
    {
        $shell = $this->shell($this->mitarbeiter());

        $shell->oeffneAngabe('gibtesnicht');

        $this->assertNull($shell->profilGruppe);
        $this->assertNull($shell->profilFokus);
        $this->assertNull($shell->uploadCode);
    }

    public function test_angabe_aus_einer_fremden_gruppe_oeffnet_nichts(): void
    {
        // Die Gruppe wird im Katalog DIESES Menschen gesucht: fuer einen
        // EU-Buerger gibt es "Aufenthalt (Non-EU)" nicht, also oeffnet ein
        // Feld daraus weder ein Blatt noch das Nachweis-Blatt.
        $shell = $this->shell($this->mitarbeiter(['is_eu_citizen' => true]));

        $shell->oeffneAngabe('residence_permit_valid_until');

        $this->assertNull($shell->profilGruppe);
        $this->assertNull($shell->uploadCode);
        $this->assertNull($shell->profilFokus);
    }

    public function test_nachweis_angabe_oeffnet_das_upload_blatt(): void
    {
        // Haengt eine Pflichtangabe an einer Datei (Ersthelfer-Schein) oder
        // ihrem Ablaufdatum, fuehrt der Klick ins Nachweis-Blatt -- dasselbe
        // oeffneUpload() wie ueberall.
        $shell = $this->shell($this->mitarbeiter(['is_first_aider' => true]));
        $code = \Platform\Recruiting\Support\ProofTypes::codeForLegacyColumn('first_aider_certificate_file_id');
        $this->assertNotNull($code);

        $shell->oeffneAngabe('first_aider_certificate_file_id');
        $this->assertSame($code, $shell->uploadCode);
        $this->assertNull($shell->profilGruppe);

        $shell->schliesseUpload();
        $shell->oeffneAngabe('first_aider_valid_until');
        $this->assertSame($code, $shell->uploadCode);
        $this->assertNull($shell->profilGruppe);
    }

    public function test_nach_dem_speichern_ist_die_angabe_erledigt_und_der_fokus_weg(): void
    {
        $ma = $this->mitarbeiter(['nationality' => null, 'is_main_employer' => true]);
        $shell = $this->shell($ma);
        $vorher = array_column($this->pflicht($shell, $ma), 'feld');
        $this->assertContains('nationality', $vorher, 'Testvoraussetzung: Staatsangehoerigkeit fehlt.');

        $shell->oeffneAngabe('nationality');
        $shell->profilWerte['nationality'] = 'deutsch';
        $shell->speichereGruppe();

        $this->assertSame('', $shell->profilFehler);
        $this->assertNull($shell->profilGruppe);
        $this->assertNull($shell->profilFokus);
        $this->assertNotContains('nationality', array_column($this->pflicht($shell, $ma->fresh()), 'feld'));
    }

    public function test_schliessen_raeumt_den_fokus_ab(): void
    {
        $shell = $this->shell($this->mitarbeiter(['nationality' => null]));

        $shell->oeffneAngabe('nationality');
        $shell->schliesseGruppe();

        $this->assertNull($shell->profilFokus);
    }

    public function test_pflicht_zeilen_tragen_ihr_feld(): void
    {
        $zeilen = PortalShell::pflichtAufgaben([
            ['feld' => 'nationality', 'gruppe' => 'Adresse', 'label' => 'Staatsangehörigkeit'],
            ['feld' => 'is_main_employer', 'gruppe' => 'Arbeitgeber', 'label' => 'Hauptarbeitgeber'],
        ], true);

        $this->assertSame('nationality', $zeilen[0]['feld']);
        $this->assertSame('is_main_employer', $zeilen[1]['feld']);
    }

    /** @return list<array{feld:string, gruppe:string, label:string}> */
    private function pflicht(PortalShell $shell, RecEmployee $ma): array
    {
        $methode = new \ReflectionMethod($shell, 'profilDaten');
        $methode->setAccessible(true);

        return $methode->invoke($shell, $ma)['pflicht'];
    }
}

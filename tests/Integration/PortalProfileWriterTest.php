<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Observers\RecEmployeeExportObserver;
use Platform\Recruiting\Observers\RecEmployeePhoneSyncObserver;
use Platform\Recruiting\Services\PortalProfileWriter;
use Platform\Recruiting\Services\Zas\ContactPhoneSync;

/**
 * Der Schreibweg des Mitarbeiterportals — gemessen, nicht behauptet.
 *
 * Am Speichern haengen fuenf Nebenwirkungen, und jede kann still ausfallen
 * oder still zu viel tun. Deshalb laeuft dieser Test gegen die ECHTEN
 * Migrationen und mit REGISTRIERTEN Beobachtern (Muster:
 * EmployerFieldsNoExportMarkerTest). Ein Test ohne Beobachter waere gruen,
 * ohne irgendetwas davon geprueft zu haben:
 *
 *   N1  ZAS-Export-Marker fuer die relevanten Spalten (§3.2)
 *   N2  Lohn-Trigger fuer die 13 lohnrelevanten Spalten (§3.3)
 *   N5  CRM-Telefonabgleich bei phone (Vorfall RG19734)
 *   N7  Leerraum raus aus steuer_id und sozialversicherungsnummer
 *   R15-R18 die Waechter-Kaskade VOR jedem Schreiben
 *
 * Die drei Spalten mit Marker-VERBOT werden einzeln gemessen, nicht
 * gesammelt: phone, erstbescheinigung_file_id,
 * first_aider_certificate_file_id. Hinter jeder steht ein Vorfall; am
 * 02.09.2026 hat ein Massenlauf 505 volle Akten in die Aktualisierungsdatei
 * gespuelt und dort gepflegte Daten ueberschrieben.
 *
 * BIS ZUM 30.09.2026 WAREN ES FUENF. is_main_employer und other_employer
 * standen damals ebenfalls unter Verbot, und das war richtig: die beiden
 * Spalten standen gar nicht in der Exportdatei, ein Marker haette also eine
 * VOLLE ZEILE nach ZAS geschoben, in der kein einziger neuer Wert steht —
 * Risiko ohne Nutzen. Seit Commit b01fbc1 sind sie im Export (Spalten
 * Hauptarbeitgeber/AndererArbeitgeber, mit Olaf abgestimmt), und damit dreht
 * sich die Regel um: eine Korrektur MUSS jetzt ankommen. Gemessen wird das
 * in den beiden Tests …_setzt_den_marker weiter unten.
 */
class PortalProfileWriterTest extends TestCase
{
    private const TEAM = 771;

    /** Attrappe des CRM-Abgleichs — die echte braucht CRM-Tabellen. */
    private static object $telefonAbgleich;

    public static function setUpBeforeClass(): void
    {
        // \Log:: im Observer nutzt den globalen Alias, den es ausserhalb einer
        // gebooteten Laravel-App nicht gibt. Ohne ihn verdeckt ein
        // "Class Log not found" im catch-Zweig den eigentlichen Fehler.
        if (!class_exists('Log', false)) {
            class_alias(\Illuminate\Support\Facades\Log::class, 'Log');
        }

        $container = Container::getInstance();
        Container::setInstance($container);

        $container->instance('config', new ConfigRepository([]));
        $container->instance('log', new class {
            public function __call($m, $a) {}
        });

        $dispatcher = new Dispatcher($container);
        $capsule = new Capsule($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setEventDispatcher($dispatcher);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $container->instance('events', $dispatcher);
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();

        Model::unguard();
        Model::clearBootedModels();

        self::migrationen();

        // Der Telefonabgleich schreibt im Betrieb CRM-Kontakte. Hier zaehlt
        // nur, DASS er gerufen wird — die Regel selbst haengt in
        // ContactPhoneSyncTest.
        self::$telefonAbgleich = new class extends ContactPhoneSync {
            /** @var list<int> */
            public array $gerufenFuer = [];

            public function syncEmployee(RecEmployee $employee, bool $dryRun = false): array
            {
                $this->gerufenFuer[] = (int) $employee->id;

                return ['status' => 'synced', 'contacts' => 1];
            }
        };
        $container->instance(ContactPhoneSync::class, self::$telefonAbgleich);

        RecEmployeeExportObserver::register();
        RecEmployee::observe(RecEmployeePhoneSyncObserver::class);
    }

    private static function migrationen(): void
    {
        $eigen = dirname(__DIR__, 2);
        foreach ([
            'database/migrations/2026_05_20_000001_create_rec_employees_table.php',
            'database/migrations/2026_05_21_000001_add_full_field_set_to_rec_employees.php',
            'database/migrations/2026_05_21_000002_create_rec_employee_hr_data_table.php',
            'database/migrations/2026_05_21_000003_add_full_hr_field_set_to_rec_employees_and_hr_data.php',
            'database/migrations/2026_05_21_000005_add_zas_export_markers_to_rec_employees.php',
            'database/migrations/2026_10_21_000001_add_is_test_to_rec_employees.php',
            // Geschwister-Anstellung desselben Menschen (EU-Bürger-Test, 17.12.2026).
            'database/migrations/2026_09_10_000001_add_person_key_to_rec_employees.php',
            'database/migrations/2026_05_21_000007_add_fiktion_file_ids_to_rec_employees.php',
            'database/migrations/2026_05_21_000010_add_schulbescheinigung_file_id_to_rec_employees.php',
            'database/migrations/2026_05_22_000001_add_personnel_number_to_rec_employees.php',
            // Ohne diese Spalten scheitert das Lohn-Tracking still (safelyRun)
            // — der Test pruefte den Trigger, ohne ihn gelaufen zu sein.
            'database/migrations/2026_06_05_000001_add_payroll_tracking_to_rec_employees.php',
            'database/migrations/2026_07_07_000001_add_cost_center_to_rec_employees.php',
            'database/migrations/2026_07_17_000001_add_arbeitsschutz_fields_to_rec_employees.php',
            'database/migrations/2026_08_06_000001_add_erstbescheinigung_file_id_to_rec_employees.php',
            'database/migrations/2026_08_24_000004_add_portal_lock_to_rec_employees.php',
            'database/migrations/2026_08_26_000002_add_company_to_rec_employees.php',
            'database/migrations/2026_09_01_000001_add_first_aider_certificate_file_id_to_rec_employees.php',
            'database/migrations/2026_09_23_000001_add_nationality_to_rec_employees.php',
            'database/migrations/2026_09_23_000002_add_employer_fields_to_rec_employees.php',
            'database/migrations/2026_09_24_000001_add_portal_v2_since_to_rec_employees.php',
        ] as $datei) {
            (require $eigen . '/' . $datei)->up();
        }

        // Das Lohn-Tracking liest die Team-Einstellungen; ohne die Tabelle
        // liefe es in den stillen Fehlerzweig.
        Capsule::schema()->create('rec_applicant_settings', function ($t) {
            $t->increments('id');
            $t->integer('team_id')->unique();
            $t->text('settings')->nullable();
            $t->timestamps();
        });
    }

    public static function tearDownAfterClass(): void
    {
        Capsule::schema()->dropAllTables();
        Model::unsetEventDispatcher();
        Model::clearBootedModels();
        Container::getInstance()->forgetInstance('config');
        Container::getInstance()->forgetInstance('log');
        Container::getInstance()->forgetInstance(ContactPhoneSync::class);
        Facade::clearResolvedInstances();
    }

    protected function setUp(): void
    {
        Capsule::table('rec_employees')->delete();
        Capsule::table('rec_applicant_settings')->delete();
        self::$telefonAbgleich->gerufenFuer = [];
    }

    /**
     * Ein Mitarbeiter, der die Waechter-Kaskade passiert: Staatsangehoerigkeit
     * gesetzt, Arbeitgeber-Frage beantwortet, kein Ersthelfer. Alles andere
     * wuerde JEDEN Speichervorgang blocken — und der Test pruefte nichts.
     */
    private function mitarbeiter(array $attr = []): RecEmployee
    {
        $ma = RecEmployee::create(array_merge([
            'team_id'          => self::TEAM,
            'first_name'       => 'Kevin',
            'last_name'        => 'Muster',
            'portal_token'     => 'tok-' . uniqid('', true),
            'is_active'        => true,
            'nationality'      => 'deutsch',
            'is_main_employer' => true,
            // EU-Bürger beantwortet (Pflichtangabe seit 17.12.2026) — hier nie das Thema.
            'is_eu_citizen'    => true,
        ], $attr));

        // Der Marker des Anlegens interessiert hier nie — gemessen wird
        // ausschliesslich, was das Speichern ausloest.
        Capsule::table('rec_employees')->where('id', $ma->id)->update([
            'zas_changed_at'              => null,
            'payroll_data_changed_at'     => null,
            'payroll_data_changed_fields' => null,
        ]);

        return $ma->fresh();
    }

    private function frisch(RecEmployee $ma): object
    {
        return Capsule::table('rec_employees')->where('id', $ma->id)->first();
    }

    // -----------------------------------------------------------------
    // Der Pruefstand selbst
    // -----------------------------------------------------------------

    public function test_der_pruefstand_kennt_alle_bearbeitbaren_spalten(): void
    {
        // Ohne diese Gegenprobe waere jeder Test unten gruen, der eine
        // fehlende Spalte nur nicht anfasst.
        $spalten = Capsule::schema()->getColumnListing('rec_employees');

        foreach ([[true, 'student'], [false, 'schueler']] as [$eu, $art]) {
            $ma = new RecEmployee(['is_eu_citizen' => $eu, 'employment_type' => $art]);
            foreach (array_keys($ma->editableFieldsFlat()) as $feld) {
                $this->assertContains($feld, $spalten, "Spalte {$feld} fehlt im Pruefstand");
            }
        }
    }

    // -----------------------------------------------------------------
    // Werte-Umwandlung (R22)
    // -----------------------------------------------------------------

    public function test_text_und_lookup_werden_getrimmt_und_leer_wird_null(): void
    {
        $ma = $this->mitarbeiter(['city' => 'Koeln', 'zip' => '50667']);

        $ergebnis = (new PortalProfileWriter())->speichere($ma, ['city' => '  Duesseldorf  ', 'zip' => '']);

        $this->assertTrue($ergebnis['ok']);
        $this->assertSame('Gespeichert.', $ergebnis['meldung']);
        $this->assertSame('Duesseldorf', $ma->fresh()->city);
        $this->assertNull($ma->fresh()->zip);
    }

    /**
     * EU-Bürger ja/nein, Prüf-Lauf 17.12.2026: zwei Anstellungen, die andere hat schon eine Antwort. Die
     * eigene Akte übernimmt sie — eine abweichende Auswahl aus dem Browser setzt sich nicht durch
     * (sonst stünde bei RG „ja“ und bei MA „nein“, und beide meldeten Verschiedenes an ZAS).
     */
    public function test_eu_antwort_der_anderen_anstellung_gilt_und_laesst_sich_nicht_widersprechen(): void
    {
        foreach ([[false, '1'], [true, '0']] as $i => [$steht, $versuch]) {
            $paar = ['person_key' => 'k-' . $i, 'phone' => '+4917012345' . $i];
            $eigen = $this->mitarbeiter(['is_eu_citizen' => null, 'city' => 'Koeln'] + $paar);
            $andere = $this->mitarbeiter(['is_eu_citizen' => $steht, 'is_main_employer' => false] + $paar);
            Capsule::table('rec_employees')->whereIn('id', [$eigen->id, $andere->id])->update($paar + ['is_test' => false]);
            $eigen = $eigen->fresh();
            $this->assertArrayHasKey('is_eu_citizen', $eigen->editableFieldsFlat(), 'eigene Akte leer: Feld steht im Blatt');

            $e = (new PortalProfileWriter())->speichere($eigen, ['is_eu_citizen' => $versuch, 'city' => 'Bonn'], 'Adresse');

            $this->assertTrue($e['ok'], (string) $e['fehler']);
            $this->assertSame('Bonn', $eigen->fresh()->city);
            $this->assertSame($steht, $eigen->fresh()->is_eu_citizen, 'die eigene Akte übernimmt die stehende Antwort');
            $this->assertSame($steht, $andere->fresh()->is_eu_citizen, 'die andere bleibt, wie sie ist');
        }
    }

    /** Ohne zweite Anstellung zählt die eigene Auswahl — „nein“ wird false, nicht null. */
    public function test_eu_antwort_ohne_zweite_anstellung_wird_wie_gewaehlt_gespeichert(): void
    {
        foreach (['0' => false, '1' => true] as $auswahl => $erwartet) {
            $ma = $this->mitarbeiter(['is_eu_citizen' => null]);

            $e = (new PortalProfileWriter())->speichere($ma, ['is_eu_citizen' => (string) $auswahl], 'Adresse');

            $this->assertTrue($e['ok']);
            $this->assertSame($erwartet, $ma->fresh()->is_eu_citizen);
            $this->assertNotNull($ma->fresh()->zas_changed_at, 'die Antwort geht mit der nächsten Datei an ZAS');
        }
    }

    public function test_ja_nein_laeuft_ueber_PortalBoolValue(): void
    {
        $ma = $this->mitarbeiter();

        (new PortalProfileWriter())->speichere($ma, ['has_car' => 'ja']);

        $this->assertTrue($ma->fresh()->has_car);
    }

    public function test_datei_felder_werden_beim_speichern_uebersprungen(): void
    {
        // R20/E8: ein manipulierter POST darf keine fremde File-Id setzen und
        // keinen gerade geprueften Nachweis im selben Zug leeren.
        $ma = $this->mitarbeiter(['selfie_file_id' => 7]);

        (new PortalProfileWriter())->speichere($ma, ['selfie_file_id' => '0', 'city' => 'Bonn']);

        $this->assertSame(7, (int) $ma->fresh()->selfie_file_id);
        $this->assertSame('Bonn', $ma->fresh()->city);
    }

    public function test_unbekannte_schluessel_werden_uebersprungen(): void
    {
        // R19: Schutz gegen manipulierten POST.
        $ma = $this->mitarbeiter();

        (new PortalProfileWriter())->speichere($ma, ['personnel_number' => 'MA99999', 'city' => 'Bonn']);

        $this->assertNull($ma->fresh()->personnel_number);
        $this->assertSame('Bonn', $ma->fresh()->city);
    }

    // -----------------------------------------------------------------
    // Gruppenweises Speichern (Verschaerfung von R19)
    // -----------------------------------------------------------------

    /** 20.10.2026: Steuerklasse 'P' (pauschal) ist im Portal nicht aenderbar — auch nicht per $wire.set. */
    public function test_steuerklasse_p_bleibt_beim_speichern(): void
    {
        $ma = $this->mitarbeiter(['tax_class' => 'P', 'steuer_id' => '111']);

        $ergebnis = (new PortalProfileWriter())->speichere($ma, ['tax_class' => '1', 'steuer_id' => '222'], 'Steuer & Versicherung');

        $this->assertTrue($ergebnis['ok']);
        $this->assertSame('P', $ma->fresh()->tax_class);
        $this->assertSame('222', $ma->fresh()->steuer_id, 'der Rest des Blatts speichert weiter');

        (new PortalProfileWriter())->speichere($ma->fresh(), ['tax_class' => ''], 'Steuer & Versicherung');
        $this->assertSame('P', $ma->fresh()->tax_class, 'auch Leeren geht nicht');
    }

    /** Controller-Ruling 20.10.: aus dem Browser nur 1-6 oder leer. */
    public function test_steuerklasse_ausserhalb_1_bis_6_wird_ignoriert(): void
    {
        $ma = $this->mitarbeiter(['tax_class' => '1']);

        foreach (['P', 'p', 'X', '9'] as $wert) {
            (new PortalProfileWriter())->speichere($ma->fresh(), ['tax_class' => $wert], 'Steuer & Versicherung');
            $this->assertSame('1', $ma->fresh()->tax_class, $wert);
        }
        (new PortalProfileWriter())->speichere($ma->fresh(), ['tax_class' => ''], 'Steuer & Versicherung');
        $this->assertNull($ma->fresh()->tax_class, 'leer bleibt erlaubt wie bisher');
    }

    public function test_steuerklasse_1_laesst_sich_weiter_auf_6_aendern(): void
    {
        $ma = $this->mitarbeiter(['tax_class' => '1']);

        (new PortalProfileWriter())->speichere($ma, ['tax_class' => '6'], 'Steuer & Versicherung');

        $this->assertSame('6', $ma->fresh()->tax_class);
    }

    public function test_nur_die_offene_gruppe_wird_geschrieben(): void
    {
        // Aus dem Blatt "Arbeitskleidung" darf niemand die
        // Hauptarbeitgeber-Angabe umstellen.
        $ma = $this->mitarbeiter(['is_main_employer' => true]);

        (new PortalProfileWriter())->speichere($ma, ['shirt_size' => 'L', 'is_main_employer' => '0'], 'Arbeitskleidung');

        $this->assertSame('L', $ma->fresh()->shirt_size);
        $this->assertTrue($ma->fresh()->is_main_employer);
    }

    public function test_eine_fremde_gruppe_raeumt_den_anderen_arbeitgeber_nicht_ab(): void
    {
        // R21 gilt nur, soweit die offene Gruppe reicht. Sonst wuerde ein
        // Speichern der Schuhgroesse eine Angabe aus einem anderen Blatt
        // veraendern — genau das, was "nur die offene Gruppe" ausschliesst.
        // (Der Zustand ja + Name ist in sich widerspruechlich, aber genau
        // deshalb taugt er als Messpunkt.)
        $ma = $this->mitarbeiter(['is_main_employer' => true, 'other_employer' => 'Mueller GmbH']);

        (new PortalProfileWriter())->speichere($ma, ['shoe_size' => '43'], 'Arbeitskleidung');

        $this->assertSame('Mueller GmbH', $ma->fresh()->other_employer);
    }

    public function test_ja_leert_den_anderen_arbeitgeber(): void
    {
        // R21: die Spalte ist ausschliesslich die Antwort auf "wenn nicht wir,
        // wer dann" — sonst stuende Mueller als Hauptarbeitgeber.
        $ma = $this->mitarbeiter(['is_main_employer' => false, 'other_employer' => 'Mueller GmbH']);

        (new PortalProfileWriter())->speichere($ma, ['is_main_employer' => '1'], 'Arbeitgeber');

        $this->assertTrue($ma->fresh()->is_main_employer);
        $this->assertNull($ma->fresh()->other_employer);
    }

    // -----------------------------------------------------------------
    // Leerer Diff (R23)
    // -----------------------------------------------------------------

    public function test_leerer_diff_meldet_keine_aenderungen_und_schreibt_nicht(): void
    {
        $ma = $this->mitarbeiter(['city' => 'Koeln']);
        Capsule::table('rec_employees')->where('id', $ma->id)
            ->update(['updated_at' => '2020-01-01 00:00:00']);
        $ma = $ma->fresh();

        $ergebnis = (new PortalProfileWriter())->speichere($ma, ['city' => 'Koeln']);

        $this->assertTrue($ergebnis['ok']);
        $this->assertSame('Keine Änderungen.', $ergebnis['meldung']);
        $this->assertSame('2020-01-01 00:00:00', (string) $this->frisch($ma)->updated_at);
    }

    public function test_eine_gruppe_ohne_bekannte_felder_schreibt_nichts(): void
    {
        $ma = $this->mitarbeiter(['city' => 'Koeln']);

        $ergebnis = (new PortalProfileWriter())->speichere($ma, ['city' => 'Bonn'], 'Arbeitskleidung');

        $this->assertSame('Keine Änderungen.', $ergebnis['meldung']);
        $this->assertSame('Koeln', $ma->fresh()->city);
    }

    // -----------------------------------------------------------------
    // Die Waechter-Kaskade blockt VOR dem Schreiben (R15-R18)
    // -----------------------------------------------------------------

    public function test_waechter_blockt_und_es_wird_gar_nichts_geschrieben(): void
    {
        // Endzustandspruefung: auch ein Speichern, das nur den Ort aendert,
        // wird abgewiesen.
        $ma = $this->mitarbeiter(['nationality' => null, 'city' => 'Koeln']);

        $ergebnis = (new PortalProfileWriter())->speichere($ma, ['city' => 'Bonn']);

        $this->assertFalse($ergebnis['ok']);
        $this->assertStringContainsString('Staatsangeh', $ergebnis['fehler']);
        $this->assertNull($ergebnis['meldung']);
        $this->assertSame('Koeln', $ma->fresh()->city);
        $this->assertNull($this->frisch($ma)->zas_changed_at, 'Ein geblockter Save darf keinen Marker hinterlassen.');
    }

    public function test_ersthelfer_waechter_blockt_die_arbeitskleidung_nicht_mehr(): void
    {
        // GEDREHT 25.09.2026, Fixrunde 1 zu Aufgabe 6 (Ruling C1): vorher
        // blockte der Ersthelfer-Waechter JEDE Gruppe, auch eine, die mit ihm
        // nichts zu tun hat -- das fror bei zwei gleichzeitig fehlenden
        // Pflichtangaben (z.B. Ersthelfer-Datum UND Staatsangehoerigkeit) das
        // GANZE Profil ein, weil sich keine der beiden betroffenen Gruppen
        // mehr einzeln speichern liess (Ping-Pong-Deadlock, siehe
        // PortalProfileGuards-Docblock). Jetzt blockt ein Waechter nur noch,
        // wenn eines SEINER Felder in der Reichweite der offenen Gruppe
        // liegt -- Arbeitskleidung (shirt_size/pants_size/shoe_size) hat
        // damit nichts zu tun.
        $ma = $this->mitarbeiter(['is_first_aider' => true, 'first_aider_valid_until' => null]);

        $ergebnis = (new PortalProfileWriter())->speichere($ma, ['shirt_size' => 'L'], 'Arbeitskleidung');

        $this->assertTrue($ergebnis['ok']);
        $this->assertSame('L', $ma->fresh()->shirt_size);
    }

    public function test_der_waechter_liest_die_form_vor_dem_datensatz(): void
    {
        // Wer "nein" antwortet, kommt durch — obwohl der Datensatz die Frage
        // noch als unbeantwortet fuehrt.
        $ma = $this->mitarbeiter(['is_main_employer' => null]);

        $ergebnis = (new PortalProfileWriter())->speichere(
            $ma,
            ['is_main_employer' => '0', 'other_employer' => 'Mueller GmbH'],
            'Arbeitgeber',
        );

        $this->assertTrue($ergebnis['ok']);
        $this->assertFalse($ma->fresh()->is_main_employer);
        $this->assertSame('Mueller GmbH', $ma->fresh()->other_employer);
    }

    // -----------------------------------------------------------------
    // C1 — ein ausdrueckliches null ist ein geleertes Feld, keine Auslassung
    // -----------------------------------------------------------------
    //
    // Die beiden Haelften des Schreibwegs lasen denselben Wert verschieden:
    // die Waechter mit ?? (Schluessel mit Wert null gilt als NICHT uebergeben
    // und faellt auf den Datensatz zurueck), die Schreibschleife mit
    // array_key_exists (derselbe Wert gilt als uebergeben und schreibt NULL).
    // Damit kam ein null an jedem Waechter vorbei und leerte die Spalte.
    // Mit '' war alles richtig -- deshalb war das Loch unsichtbar.

    public function test_ein_ausdrueckliches_null_umgeht_den_nationalitaets_waechter_nicht(): void
    {
        // Der teuerste der drei: nationality steht in
        // RELEVANT_EMPLOYEE_FIELDS. Eine geleerte Nation haette den Marker
        // gesetzt, und die naechste Aktualisierungsdatei haette den in ZAS
        // gepflegten Wert mit einer leeren Zelle ueberschrieben.
        $ma = $this->mitarbeiter(['nationality' => 'deutsch']);

        $ergebnis = (new PortalProfileWriter())->speichere($ma, ['nationality' => null], 'Adresse');

        $this->assertFalse($ergebnis['ok']);
        $this->assertStringContainsString('Staatsangeh', (string) $ergebnis['fehler']);
        $this->assertSame('deutsch', $ma->fresh()->nationality);
        $this->assertNull($this->frisch($ma)->zas_changed_at);
    }

    public function test_ein_ausdrueckliches_null_erzeugt_keinen_ersthelfer_ohne_datum(): void
    {
        // R15 verhindert den Zustand "Ersthelfer=Ja ohne Datum". Ueber ein
        // null waere er DURCH das Speichern entstanden.
        //
        // NACHGEZOGEN am 26.09.2026 (Schlussfix F4): seither kann dieser Weg
        // das Datum gar nicht mehr anfassen -- first_aider_valid_until ist die
        // Ablaufspalte der Nachweisart "ersthelfer" und wird im Profil nur
        // noch gelesen. Der Waechter blockt deshalb nicht mehr (er sieht den
        // unveraenderten Datensatz); die ZUSICHERUNG ist dieselbe und sogar
        // haerter: das Datum ueberlebt.
        $ma = $this->mitarbeiter([
            'is_first_aider'                  => true,
            'first_aider_valid_until'         => '2027-01-01',
            'first_aider_certificate_file_id' => 99,
        ]);

        $ergebnis = (new PortalProfileWriter())->speichere(
            $ma,
            ['first_aider_valid_until' => null],
            'Arbeitsschutz',
        );

        $this->assertSame('2027-01-01', $ma->fresh()->first_aider_valid_until?->format('Y-m-d'));
        $this->assertSame('Keine Änderungen.', $ergebnis['meldung']);
    }

    public function test_ein_ausdrueckliches_null_setzt_die_pflichtantwort_nicht_zurueck(): void
    {
        // Sonst stuende die Arbeitgeber-Frage wieder auf "unbeantwortet",
        // waehrend die Oberflaeche "Gespeichert." meldet.
        $ma = $this->mitarbeiter(['is_main_employer' => true]);

        $ergebnis = (new PortalProfileWriter())->speichere($ma, ['is_main_employer' => null], 'Arbeitgeber');

        $this->assertFalse($ergebnis['ok']);
        $this->assertStringContainsString('Hauptarbeitgeber', (string) $ergebnis['fehler']);
        $this->assertTrue($ma->fresh()->is_main_employer);
    }

    public function test_ein_null_in_einem_freien_feld_leert_es_wie_ein_leerstring(): void
    {
        // Gegenprobe: die Normalisierung darf nicht das Leeren an sich
        // verhindern -- nur das Leeren an den Waechtern vorbei.
        $ma = $this->mitarbeiter(['bank_institute' => 'Sparkasse']);

        $ergebnis = (new PortalProfileWriter())->speichere($ma, ['bank_institute' => null], 'Bankdaten');

        $this->assertTrue($ergebnis['ok']);
        $this->assertNull($ma->fresh()->bank_institute);
    }

    // -----------------------------------------------------------------
    // I3 — ein unbekannter Gruppenname ist ein Fehler, kein Nichts
    // -----------------------------------------------------------------

    public function test_ein_unbekannter_gruppenname_meldet_einen_fehler(): void
    {
        // Ein Tippfehler im Aufruf ("Steuer und Versicherung" statt
        // "Steuer & Versicherung") haette sonst eine leere Reichweite ergeben:
        // nichts geschrieben, Rueckgabe ok=true, "Keine Änderungen." -- der
        // Mensch sieht eine unauffaellige Meldung, seine Steuer-ID ist weg.
        $ma = $this->mitarbeiter(['steuer_id' => '12345678901']);

        $ergebnis = (new PortalProfileWriter())->speichere(
            $ma,
            ['steuer_id' => '99999999999'],
            'Steuer und Versicherung',
        );

        $this->assertFalse($ergebnis['ok']);
        $this->assertNotNull($ergebnis['fehler']);
        $this->assertSame('12345678901', $ma->fresh()->steuer_id);
    }

    public function test_eine_gruppe_die_dieser_mensch_nicht_hat_meldet_ebenfalls(): void
    {
        // Nicht nur Tippfehler: die Gruppen sind vom Datensatz abhaengig.
        // "Aufenthalt (Non-EU)" gibt es fuer einen EU-Buerger nicht -- wird
        // sie trotzdem gespeichert, ist etwas auseinandergelaufen.
        $ma = $this->mitarbeiter(['is_eu_citizen' => true]);

        $ergebnis = (new PortalProfileWriter())->speichere(
            $ma,
            ['work_permit_valid_until' => '2027-01-01'],
            'Aufenthalt (Non-EU)',
        );

        $this->assertFalse($ergebnis['ok']);
        $this->assertNull($ma->fresh()->work_permit_valid_until);
    }

    // -----------------------------------------------------------------
    // N7 — Leerraum raus (Clara 28.08.2026)
    // -----------------------------------------------------------------

    public function test_leerraum_wird_aus_steuer_id_und_sv_nummer_entfernt(): void
    {
        // Faellt ueber die Eloquent-Mutatoren von selbst an. Genau deshalb
        // schreibt dieser Weg nicht ueber den Query Builder.
        $ma = $this->mitarbeiter();

        (new PortalProfileWriter())->speichere($ma, [
            'steuer_id'                 => '12 345 678 901',
            'sozialversicherungsnummer' => '65 170 839 K 003',
        ]);

        $this->assertSame('12345678901', $ma->fresh()->steuer_id);
        $this->assertSame('65170839K003', $ma->fresh()->sozialversicherungsnummer);
    }

    // -----------------------------------------------------------------
    // N1 — ZAS-Export-Marker
    // -----------------------------------------------------------------

    public function test_relevantes_feld_setzt_den_zas_marker(): void
    {
        $ma = $this->mitarbeiter();

        (new PortalProfileWriter())->speichere($ma, ['city' => 'Bonn']);

        $this->assertNotNull($this->frisch($ma)->zas_changed_at);
    }

    public function test_auch_ein_ja_nein_feld_aus_der_liste_setzt_den_marker(): void
    {
        $ma = $this->mitarbeiter();

        (new PortalProfileWriter())->speichere($ma, ['has_car' => '1'], 'Sonstiges');

        $this->assertNotNull($this->frisch($ma)->zas_changed_at);
    }

    // -----------------------------------------------------------------
    // §3.2 — die drei Spalten mit Marker-VERBOT, einzeln gemessen
    // (bis zum 30.09.2026 waren es fuenf — siehe Klassen-Docblock)
    // -----------------------------------------------------------------

    public function test_telefon_setzt_keinen_marker(): void
    {
        // Vorfall Katona RG999999: fuehrend ist ZAS, ein Rueck-Export wuerde
        // per PNr-Match dortige Akten ueberschreiben.
        $ma = $this->mitarbeiter(['phone' => '+4917612345678']);

        (new PortalProfileWriter())->speichere($ma, ['phone' => '+4917699999999'], 'Kontakt');

        $this->assertSame('+4917699999999', $ma->fresh()->phone);
        $this->assertNull($this->frisch($ma)->zas_changed_at);
    }

    /**
     * Der Hauptarbeitgeber MUSS den ZAS-Update-Marker setzen — seit die
     * beiden Arbeitgeber-Spalten am 30.09.2026 in den Export gewandert sind
     * (Commit b01fbc1, Spalten Hauptarbeitgeber/AndererArbeitgeber, mit Olaf
     * abgestimmt).
     *
     * BIS DAHIN GALT HIER DAS GEGENTEIL, und zwar aus gutem Grund. Der alte
     * Kommentar an genau dieser Stelle lautete: "Vorfall 02.09.2026: unsere
     * Aktualisierungsdatei liefert VOLLE ZEILEN — ein Marker wuerde die in
     * ZAS gepflegte Akte ueberschreiben." Das stimmte, solange die beiden
     * Felder gar nicht in der Datei standen: der Marker haette eine volle
     * Zeile ohne einen einzigen neuen Wert nach ZAS geschoben — Risiko ohne
     * Nutzen. Jetzt ist es umgekehrt. Ohne Marker bliebe eine Korrektur des
     * Hauptarbeitgebers bei uns liegen, obwohl ZAS die Spalte bekommt.
     *
     * Kein Massen-Effekt: markiert wird beim AENDERN, nicht rueckwirkend,
     * und der einzige Massen-Schreibweg
     * (recruiting:backfill-employer-declaration) schreibt ueber
     * DB::table()->update() am Eloquent-Ereignis vorbei.
     *
     * Die Gegenprobe zur Feldliste steht in PortalEmployerFieldsTest, das
     * Ergebnis an einem Schreibvorgang ohne Portal in
     * EmployerFieldsExportMarkerTest. Hier wird der PORTAL-Schreibweg
     * gemessen — der ist es, der bisher an der Feldliste vorbeischrieb.
     *
     * DER AUSGANGSDATENSATZ TRAEGT DEN NAMEN SCHON, den das Formular
     * mitschickt. Das sieht nach einem Widerspruch aus (bei "ja" leert R21
     * die Spalte), ist aber Absicht: nur so aendert dieser Speichervorgang
     * AUSSCHLIESSLICH is_main_employer. Mit einem leeren Ausgangswert wechselt
     * other_employer mit, und der Test bliebe gruen, wenn man is_main_employer
     * aus RELEVANT_EMPLOYEE_FIELDS herausnimmt — er wuerde dann gar nicht
     * messen, was sein Name sagt. Genau diese Mutation wurde gefahren.
     */
    public function test_hauptarbeitgeber_setzt_den_marker(): void
    {
        $ma = $this->mitarbeiter(['is_main_employer' => true, 'other_employer' => 'Mueller GmbH']);

        (new PortalProfileWriter())->speichere($ma, ['is_main_employer' => '0', 'other_employer' => 'Mueller GmbH'], 'Arbeitgeber');

        $this->assertFalse($ma->fresh()->is_main_employer);
        $this->assertSame('Mueller GmbH', $ma->fresh()->other_employer, 'Der Test misst nicht mehr is_main_employer allein');
        $this->assertNotNull($this->frisch($ma)->zas_changed_at);
    }

    /**
     * Dasselbe fuer die zweite der beiden Spalten, und zwar ALLEIN: die
     * Ja/Nein-Antwort bleibt hier unveraendert auf "nein", nur der Name des
     * anderen Arbeitgebers wechselt. Sonst wuerde dieser Test bloss noch
     * einmal is_main_employer messen.
     *
     * Deshalb faellt dieser Test bei der Mutation "is_main_employer aus
     * RELEVANT_EMPLOYEE_FIELDS herausnehmen" NICHT um — er haengt an der
     * anderen Spalte. Seine Mutation ist "other_employer herausnehmen", und
     * die wurde gefahren.
     *
     * Begruendung und Vorgeschichte: siehe den Test darueber. Bis zum
     * 30.09.2026 stand hier "setzt keinen Marker".
     */
    public function test_anderer_arbeitgeber_setzt_den_marker(): void
    {
        $ma = $this->mitarbeiter(['is_main_employer' => false, 'other_employer' => 'Alt GmbH']);

        (new PortalProfileWriter())->speichere($ma, ['is_main_employer' => '0', 'other_employer' => 'Neu GmbH'], 'Arbeitgeber');

        $this->assertSame('Neu GmbH', $ma->fresh()->other_employer);
        $this->assertNotNull($this->frisch($ma)->zas_changed_at);
    }

    public function test_erstbescheinigung_datei_setzt_keinen_marker(): void
    {
        // Diese beiden Spalten erreicht der Schreibweg gar nicht (R20: 'file'
        // wird uebersprungen). Gemessen wird trotzdem der Eloquent-Weg, denn
        // das ist die Stelle, an der ProofWriter und die HR-Akte schreiben —
        // der Schutz sitzt in der Feldliste, nicht in der Schreibart.
        $ma = $this->mitarbeiter();

        $ma->update(['erstbescheinigung_file_id' => 4711]);

        $this->assertNull($this->frisch($ma)->zas_changed_at);
    }

    public function test_ersthelfer_schein_datei_setzt_keinen_marker(): void
    {
        $ma = $this->mitarbeiter();

        $ma->update(['first_aider_certificate_file_id' => 4712]);

        $this->assertNull($this->frisch($ma)->zas_changed_at);
    }

    public function test_die_verbotenen_spalten_stehen_nicht_in_der_feldliste(): void
    {
        // Die Absicht neben der Messung — wer eine der drei spaeter
        // aufnimmt, faellt hier auf und muss die Frage an ZAS geklaert haben.
        //
        // Jeder verbliebene Eintrag am 30.09.2026 einzeln nachgeprueft:
        //
        //   phone — steht nicht in RELEVANT_EMPLOYEE_FIELDS, die Begruendung
        //     steht an Ort und Stelle im Observer (:47-51): fuehrend ist ZAS,
        //     ein Rueck-Export wuerde per PNr-Match dortige Akten
        //     ueberschreiben (Vorfall Katona RG999999). Unveraendert gueltig.
        //     Der Konto-Zweig haengt daran: PersonLinker::setzeNummer()
        //     schiebt die neue Nummer beim Nummernwechsel ueber den Query
        //     Builder auf alle Anstellungen, also ohnehin observer-frei — die
        //     Abwesenheit hier ist die zweite Sicherung.
        //
        //   erstbescheinigung_file_id — steht nicht in der Liste, bewusst
        //     nicht im ZAS-Export (Commit 8095dad). Unveraendert gueltig.
        //
        //   first_aider_certificate_file_id — steht nicht in der Liste;
        //     exportiert werden aus dem Arbeitsschutz nur is_first_aider und
        //     first_aider_valid_until. Unveraendert gueltig.
        //
        // HERAUSGENOMMEN am 30.09.2026: is_main_employer und other_employer.
        // Sie stehen seit b01fbc1 im Export und MUESSEN den Marker setzen;
        // gemessen in test_hauptarbeitgeber_setzt_den_marker und
        // test_anderer_arbeitgeber_setzt_den_marker, die Zugehoerigkeit zur
        // Feldliste prueft PortalEmployerFieldsTest.
        foreach ([
            'phone',
            'erstbescheinigung_file_id',
            'first_aider_certificate_file_id',
        ] as $spalte) {
            $this->assertNotContains($spalte, RecEmployeeExportObserver::RELEVANT_EMPLOYEE_FIELDS, $spalte);
        }
    }

    // -----------------------------------------------------------------
    // N2 — Lohn-Trigger (§3.3)
    // -----------------------------------------------------------------

    public function test_wechsel_beim_hauptarbeitgeber_setzt_den_lohn_trigger(): void
    {
        // is_main_employer steht in
        // RecApplicantSettings::DEFAULT_SETTINGS['employee_payroll_tracked_fields'].
        // Das alte Portal loest ihn aus, das neue tat es nicht, weil es ueber
        // den Query Builder schrieb. Genau diese Abweichung schliesst der
        // gemeinsame Schreibweg.
        // Ausgangswert des Namens wie im Test des ZAS-Markers: so aendert
        // sich hier nur is_main_employer, und die Schluss-Zeile haengt an
        // keiner zweiten Spalte.
        $ma = $this->mitarbeiter(['is_main_employer' => true, 'other_employer' => 'Mueller GmbH']);

        (new PortalProfileWriter())->speichere($ma, ['is_main_employer' => '0', 'other_employer' => 'Mueller GmbH'], 'Arbeitgeber');

        $frisch = $this->frisch($ma);
        $this->assertNotNull($frisch->payroll_data_changed_at);
        $this->assertStringContainsString('is_main_employer', (string) $frisch->payroll_data_changed_fields);
        // ... und seit dem 30.09.2026 (b01fbc1) zusaetzlich der ZAS-Marker:
        // die beiden Arbeitgeber-Spalten stehen jetzt im Export, eine
        // Korrektur muss dort ankommen. Bis dahin stand hier die Gegenprobe
        // "und trotzdem kein ZAS-Marker" — der Lohn-Teil darueber ist davon
        // unberuehrt und gilt unveraendert weiter.
        $this->assertNotNull($frisch->zas_changed_at);
    }

    public function test_die_erste_antwort_ist_eine_erstbefuellung_und_loest_nichts_aus(): void
    {
        // RecEmployeeExportObserver::trackPayrollChanges: old === null zaehlt
        // nicht. Gilt im alten wie im neuen Portal — hier festgehalten, damit
        // niemand den fehlenden Trigger spaeter fuer einen Fehler haelt.
        $ma = $this->mitarbeiter(['is_main_employer' => null]);

        (new PortalProfileWriter())->speichere($ma, ['is_main_employer' => '1'], 'Arbeitgeber');

        $this->assertTrue($ma->fresh()->is_main_employer);
        $this->assertNull($this->frisch($ma)->payroll_data_changed_at);
    }

    public function test_auch_der_wechsel_zurueck_meldet_sich(): void
    {
        // Gegenprobe zur Erstbefuellung: nein -> ja ist ein Wechsel.
        $ma = $this->mitarbeiter(['is_main_employer' => false, 'other_employer' => 'Mueller GmbH']);

        (new PortalProfileWriter())->speichere($ma, ['is_main_employer' => '1'], 'Arbeitgeber');

        $this->assertNotNull($this->frisch($ma)->payroll_data_changed_at);
    }

    public function test_erstbefuellung_der_bankdaten_loest_ebenfalls_nichts_aus(): void
    {
        // Dieselbe Regel jenseits des Ja/Nein-Feldes: leer -> Wert ist keine
        // Aenderung, sonst flutete jedes Onboarding die Lohnliste.
        $ma = $this->mitarbeiter(['iban' => null]);

        (new PortalProfileWriter())->speichere($ma, ['iban' => 'DE02120300000000202051'], 'Bankdaten');

        $this->assertNull($this->frisch($ma)->payroll_data_changed_at);
    }

    public function test_wechsel_der_bankdaten_meldet_sich(): void
    {
        $ma = $this->mitarbeiter(['iban' => 'DE02120300000000202051']);

        (new PortalProfileWriter())->speichere($ma, ['iban' => 'DE02500105170137075030'], 'Bankdaten');

        $frisch = $this->frisch($ma);
        $this->assertNotNull($frisch->payroll_data_changed_at);
        $this->assertStringContainsString('iban', (string) $frisch->payroll_data_changed_fields);
    }

    // -----------------------------------------------------------------
    // N5 — CRM-Telefonabgleich (Vorfall RG19734)
    // -----------------------------------------------------------------

    public function test_telefonabgleich_laeuft_bei_einer_neuen_nummer(): void
    {
        // Ohne ihn ordnet der WhatsApp-Eingang Antworten von der neuen Nummer
        // keinem Kontakt mehr zu, und der Chat der Person bleibt leer.
        $ma = $this->mitarbeiter(['phone' => '+4917612345678']);

        (new PortalProfileWriter())->speichere($ma, ['phone' => '+4917699999999'], 'Kontakt');

        $this->assertSame([$ma->id], self::$telefonAbgleich->gerufenFuer);
    }

    public function test_ohne_telefonaenderung_laeuft_kein_abgleich(): void
    {
        $ma = $this->mitarbeiter(['phone' => '+4917612345678']);

        (new PortalProfileWriter())->speichere($ma, ['city' => 'Bonn'], 'Adresse');

        $this->assertSame([], self::$telefonAbgleich->gerufenFuer);
    }
}

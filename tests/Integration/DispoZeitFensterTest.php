<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Container\Container;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Services\Zas\Dispo\DispoAccess;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Fenster „Zeit“ in der Veranstaltungs-Seite (Spec 2026-11-16 §4): die echte
 * Show-Komponente ohne Livewire-Mount (Muster DispoInfoImSendefensterTest),
 * Zeitdatensaetze echt in SQLite. Einsatz 01.10.2026 14:00–22:00 Berliner Zeit.
 */
class DispoZeitFensterTest extends ZeitTestCase
{
    private object $schalter;
    private object $auth;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!\Illuminate\Database\Capsule\Manager::schema()->hasTable('rec_employees')) {
            \Illuminate\Database\Capsule\Manager::schema()->create('rec_employees', function ($t) {
                $t->id();
                $t->string('first_name')->nullable();
                $t->string('last_name')->nullable();
                $t->softDeletes();
                $t->timestamps();
            });
        }
        // addError() braucht View-Schicht und gemeinsamen DataStore (Muster DispoDressSendFormTest).
        Container::getInstance()->instance('view', new class {
            public function getShared(): array
            {
                return [];
            }
        });
        Container::getInstance()->singleton(\Livewire\Mechanisms\DataStore::class);
    }

    public static function tearDownAfterClass(): void
    {
        Container::getInstance()->forgetInstance('view');
        Container::getInstance()->forgetInstance(\Livewire\Mechanisms\DataStore::class);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Database\Capsule\Manager::table('rec_employees')->delete();
        Carbon::setTestNow('2026-10-01 11:00:00');
        $this->schalter = new class extends ZeitSchalter {
            public bool $an = true;

            public function aktiv(): bool
            {
                return $this->an;
            }

            public function teamId(): int
            {
                return 1101;
            }
        };
        Container::getInstance()->instance(ZeitSchalter::class, $this->schalter);
        $this->auth = new class implements \Illuminate\Contracts\Auth\Factory {
            public object $nutzer;

            public function __construct()
            {
                $this->nutzer = (object) ['id' => 7, 'name' => 'Sebastian Test', 'email' => 'sebastian@test.de'];
            }

            public function guard($name = null)
            {
                return $this;
            }

            public function shouldUse($name)
            {
            }

            public function user(): object
            {
                return $this->nutzer;
            }

            public function id(): int
            {
                return $this->nutzer->id;
            }
        };
        Container::getInstance()->instance('auth', $this->auth);
        Container::getInstance()->instance(\Illuminate\Contracts\Auth\Factory::class, $this->auth);
        $this->eventOnlyListe([]);
    }

    protected function tearDown(): void
    {
        $this->eventOnlyListe([]);
        $c = Container::getInstance();
        $c->forgetInstance(ZeitSchalter::class);
        unset($c[ZeitSchalter::class]);
        $c->forgetInstance('auth');
        $c->forgetInstance(\Illuminate\Contracts\Auth\Factory::class);
        unset($c['auth']);
        parent::tearDown();
    }

    /** @param list<string> $emails */
    private function eventOnlyListe(array $emails): void
    {
        DispoAccess::flush();
        if ($emails !== []) {
            $ref = new \ReflectionProperty(DispoAccess::class, 'memo');
            $ref->setAccessible(true);
            $ref->setValue(null, [DispoAccess::SETTING_EVENT_ONLY => $emails]);
        }
    }

    private function einbuchung(?object $event = null, array $attrs = []): RecDispoAssignment
    {
        return $this->assignment($event ?? $this->event(), array_merge(['rec_employee_id' => 901, 'von' => '14:00', 'bis' => '22:00'], $attrs));
    }

    private function eintrag(RecDispoAssignment $a, array $felder = []): ZeitEintrag
    {
        return ZeitEintrag::create(array_merge([
            'team_id' => self::TEAM, 'person_typ' => 'rec_employee', 'person_id' => (int) $a->rec_employee_id,
            'bezug_typ' => 'rec_dispo_assignment', 'bezug_id' => $a->id, 'tag' => '2026-10-01',
            'soll_von_at' => '2026-10-01 12:00:00', 'soll_bis_at' => '2026-10-01 20:00:00',
        ], $felder));
    }

    private function gespeichert(RecDispoAssignment $a): ?ZeitEintrag
    {
        return ZeitEintrag::finde('rec_employee', (int) $a->rec_employee_id, 'rec_dispo_assignment', (int) $a->id);
    }

    private function offen(RecDispoAssignment $a): \Platform\Recruiting\Livewire\Dispo\Events\Show
    {
        $c = $this->dispoComponent((int) $a->rec_dispo_event_id);
        $c->openZeit((int) $a->id);

        return $c;
    }

    public function test_oeffnen_fuellt_formular_in_ortszeit(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:37', 'bemerkung' => 'Stau']);

        $c = $this->offen($a);

        $this->assertTrue($c->showZeitModal);
        $this->assertSame((int) $a->id, $c->zeitAssignmentId);
        $this->assertSame('2026-10-01T14:00', $c->zeitKommen);
        $this->assertSame('', $c->zeitGehen);
        $this->assertSame('', $c->zeitPause);
        $this->assertSame('Stau', $c->zeitBemerkung);
        $this->assertSame('14:00–22:00', $c->zeitFenster['soll']);
        $c->closeZeit();
        $this->assertFalse($c->showZeitModal);
        $this->assertNull($c->zeitFenster);
    }

    public function test_speichern_ortszeit_wird_utc_und_schreibt_verlauf_mit_nutzer(): void
    {
        $a = $this->einbuchung();
        $c = $this->offen($a);
        $c->zeitKommen = '2026-10-01T13:55';
        $c->zeitGehen = '2026-10-01T22:30';
        $c->zeitGrund = 'Nachtrag';

        $c->zeitSpeichern();

        $e = $this->gespeichert($a);
        $this->assertSame('2026-10-01 11:55:00', $e->kommen_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-01 20:30:00', $e->gehen_at->format('Y-m-d H:i:s'));
        $v = ZeitVerlauf::query()->orderBy('id')->get();
        $this->assertCount(2, $v);
        $this->assertSame(['user', 7, 'Sebastian Test', 'korrektur', 'Nachtrag'], [$v[0]->akteur_typ, (int) $v[0]->akteur_id, $v[0]->akteur_name, $v[0]->art, $v[0]->grund]);
        $this->assertSame('', $c->zeitGrund, 'Grund wird nach dem Speichern geleert');
        $this->assertSame('2026-10-01T22:30', $c->zeitGehen, 'Formular aus dem Datensatz neu gefuellt');
    }

    public function test_speichern_ohne_grund_meldet_und_schreibt_nichts(): void
    {
        $a = $this->einbuchung();
        $c = $this->offen($a);
        $c->zeitKommen = '2026-10-01T13:55';
        $c->zeitGrund = '   ';

        $c->zeitSpeichern();

        $this->assertSame(0, ZeitEintrag::query()->count());
        $this->assertSame(0, ZeitVerlauf::query()->count());
        $this->assertSame('Bitte Grund angeben und Zeiten prüfen (Gehen nicht vor Kommen).', $c->zeitMeldung);
    }

    public function test_ungueltige_eingabe_speichert_nichts_und_meldet_am_feld(): void
    {
        $a = $this->einbuchung();
        $c = $this->offen($a);
        $c->zeitKommen = 'gestern abend';
        $c->zeitGrund = 'x';

        $c->zeitSpeichern();

        $this->assertSame(0, ZeitEintrag::query()->count());
        $this->assertTrue($c->getErrorBag()->has('zeitKommen'));

        $c->resetErrorBag();
        $c->zeitKommen = '2026-10-01T13:55';
        $c->zeitPause = 'abc';
        $c->zeitSpeichern();
        $this->assertSame(0, ZeitEintrag::query()->count());
        $this->assertTrue($c->getErrorBag()->has('zeitPause'));
    }

    public function test_gehen_vor_kommen_wird_abgelehnt(): void
    {
        $a = $this->einbuchung();
        $c = $this->offen($a);
        $c->zeitKommen = '2026-10-01T15:00';
        $c->zeitGehen = '2026-10-01T14:00';
        $c->zeitGrund = 'x';

        $c->zeitSpeichern();

        $this->assertSame(0, ZeitEintrag::query()->count());
        $this->assertSame('Gehen liegt vor Kommen.', $c->zeitMeldung);
    }

    public function test_unveraenderte_zeiten_werden_nicht_neu_geschrieben(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:37']);
        $c = $this->offen($a);
        $c->zeitBemerkung = 'Stau';
        $c->zeitGrund = 'Notiz';

        $c->zeitSpeichern();

        $this->assertSame('2026-10-01 12:00:37', $this->gespeichert($a)->kommen_at->format('Y-m-d H:i:s'), 'Sekunden bleiben');
        $this->assertSame(['bemerkung'], ZeitVerlauf::query()->pluck('feld')->all());
    }

    public function test_nichts_geaendert_meldet(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']);
        $c = $this->offen($a);
        $c->zeitGrund = 'x';

        $c->zeitSpeichern();

        $this->assertSame('Nichts geändert.', $c->zeitMeldung);
    }

    public function test_pause_wird_als_zahl_gespeichert_leer_heisst_nach_regel(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00', 'pause_minuten' => 15]);
        $c = $this->offen($a);
        $this->assertSame('15', $c->zeitPause);
        $c->zeitPause = '';
        $c->zeitGrund = 'zurueck auf Regel';

        $c->zeitSpeichern();

        $this->assertNull($this->gespeichert($a)->pause_minuten);
    }

    public function test_jetzt_kommen_und_gehen_stellvertretend_und_cache_wird_verworfen(): void
    {
        $a = $this->einbuchung();
        $c = $this->offen($a);
        $this->assertSame('offen', $c->zeitFenster['zustand']);
        $this->assertSame([], $c->zeitEintraege);

        $c->zeitJetztKommen();

        $this->assertSame('eingecheckt', $c->zeitFenster['zustand']);
        $this->assertSame('eingecheckt', $c->zeitEintraege[(int) $a->id]->zustand());
        $this->assertNotSame('', $c->zeitKommen, 'Formular gefuellt');
        Carbon::setTestNow('2026-10-01 18:00:00');
        $c->zeitJetztGehen();
        $this->assertSame('ausgecheckt', $c->zeitEintraege[(int) $a->id]->zustand());
        $this->assertSame(['stellvertretend', 'stellvertretend'], ZeitVerlauf::query()->pluck('art')->all());
        $c->zeitJetztGehen();
        $this->assertSame('Schon ausgecheckt.', $c->zeitMeldung);
    }

    public function test_gesperrter_datensatz_meldet_beim_speichern(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00', 'gesperrt_at' => '2026-10-01 21:00:00']);
        $c = $this->offen($a);
        $this->assertTrue($c->zeitFenster['gesperrt']);
        $c->zeitBemerkung = 'neu';
        $c->zeitGrund = 'x';

        $c->zeitSpeichern();

        $this->assertSame('Der Eintrag ist erledigt und gesperrt.', $c->zeitMeldung);
        $this->assertNull($this->gespeichert($a)->bemerkung);
    }

    public function test_einbuchung_einer_anderen_veranstaltung_wird_ignoriert(): void
    {
        $meine = $this->einbuchung();
        $fremde = $this->einbuchung(null, ['rec_employee_id' => 902]);
        $c = $this->dispoComponent((int) $meine->rec_dispo_event_id);

        $c->openZeit((int) $fremde->id);
        $this->assertFalse($c->showZeitModal);
        $this->assertNull($c->zeitAssignmentId);

        // Manipulierte Property: Aktionen laden die Zeile neu und finden sie nicht.
        $c->zeitAssignmentId = (int) $fremde->id;
        $c->zeitKommen = '2026-10-01T13:55';
        $c->zeitGrund = 'x';
        $c->zeitSpeichern();
        $c->zeitJetztKommen();
        $c->zeitJetztGehen();

        $this->assertSame(0, ZeitEintrag::query()->count());
    }

    public function test_zeile_ohne_person_oeffnet_nicht(): void
    {
        $a = $this->einbuchung(null, ['rec_employee_id' => null]);
        $c = $this->dispoComponent((int) $a->rec_dispo_event_id);

        $c->openZeit((int) $a->id);
        $c->zeitAssignmentId = (int) $a->id;
        $c->zeitJetztKommen();

        $this->assertFalse($c->showZeitModal);
        $this->assertSame(0, ZeitEintrag::query()->count());
    }

    public function test_schalter_aus_verweigert_alles(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']);
        $this->schalter->an = false;
        $c = $this->dispoComponent((int) $a->rec_dispo_event_id);

        $this->assertFalse($c->zeitAktiv);
        $this->assertSame([], $c->zeitEintraege);
        $c->openZeit((int) $a->id);
        $this->assertFalse($c->showZeitModal);
        $c->zeitAssignmentId = (int) $a->id;
        $c->zeitKommen = '2026-10-01T13:00';
        $c->zeitBemerkung = 'x';
        $c->zeitGrund = 'x';
        $c->zeitSpeichern();
        $c->zeitJetztGehen();
        $c->zeitJetztKommen();

        $this->assertSame(0, ZeitVerlauf::query()->count());
        $this->assertNull($this->gespeichert($a)->bemerkung);
        $this->assertNull($c->zeitFenster);
    }

    public function test_eventzugang_ohne_gewaehlten_namen_aendert_nichts(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']);
        $this->eventOnlyListe(['sebastian@test.de']);
        Carbon::setTestNow('2026-10-01 18:00:00'); // nach dem Kommen: ohne Riegel waere Gehen gueltig
        $c = $this->dispoComponent((int) $a->rec_dispo_event_id);

        $this->assertTrue($c->zeitAktiv);
        $this->assertCount(1, $c->zeitEintraege, 'die Spalte ist sichtbar');
        $c->openZeit((int) $a->id);
        $this->assertTrue($c->showZeitModal);

        $c->zeitBemerkung = 'x';
        $c->zeitGrund = 'x';
        $c->zeitSpeichern();
        $this->assertSame(\Platform\Recruiting\Livewire\Dispo\Events\Show::ZEIT_NAME_FEHLT, $c->zeitMeldung);
        $this->assertTrue($c->getErrorBag()->has('zeitTeamleiter'));
        $c->zeitJetztGehen();
        $c->zeitJetztKommen();
        $c->zeitErledigt();
        // Nur Leerraum und Steuerzeichen sind kein Name.
        $c->zeitTeamleiter = " \t\u{200B} ";
        $c->zeitJetztGehen();

        $this->assertSame(0, ZeitVerlauf::query()->count());
        $this->assertNull($this->gespeichert($a)->gehen_at);
        $this->assertNull($this->gespeichert($a)->bemerkung);

        $b = $this->einbuchung(null, ['rec_employee_id' => 905]);
        $c2 = $this->dispoComponent((int) $b->rec_dispo_event_id);
        $c2->openZeit((int) $b->id);
        $c2->zeitJetztKommen();
        $this->assertNull($this->gespeichert($b), 'auch Jetzt kommen verweigert');
    }

    /**
     * Schreibende Aktionen: Schalter-Riegel zuerst; danach muss feststehen, WER bucht — der Eventzugang
     * ohne gewaehlten Namen (zeitAkteur() === null) kommt nicht bis zum Dienst.
     */
    public function test_alle_schreibenden_aktionen_pruefen_schalter_und_akteur_im_quelltext(): void
    {
        $quelle = file_get_contents(dirname(__DIR__, 2) . '/src/Livewire/Dispo/Events/Show.php');
        foreach (['zeitSpeichern', 'zeitJetztKommen', 'zeitJetztGehen', 'zeitErledigt', 'zeitAlleErledigt'] as $methode) {
            $this->assertMatchesRegularExpression(
                '/function ' . $methode . '\(\): void\s*\{\s*if \(!\$this->zeitAktiv\) \{\s*return;/',
                $quelle,
                "{$methode} muss mit dem Schalter-Riegel beginnen"
            );
            $start = strpos($quelle, 'function ' . $methode . '(): void');
            $rumpf = substr($quelle, $start, strpos($quelle, "\n    }\n", $start) - $start);
            $wache = strpos($rumpf, 'if ($akteur === null) {');
            $this->assertNotFalse($wache, "{$methode} prueft den Akteur");
            foreach (['->korrigieren(', '->jetztKommen(', '->jetztGehen(', '->erledigt(', '->alleErledigt('] as $aufruf) {
                $stelle = strpos($rumpf, $aufruf);
                if ($stelle !== false) {
                    $this->assertGreaterThan($wache, $stelle, "{$methode}: Dienst-Aufruf erst nach der Akteur-Pruefung");
                }
            }
            $this->assertStringNotContainsString('$this->zeitAkteur())', $rumpf, "{$methode}: kein ungeprüfter Akteur im Aufruf");
        }
        // Nur mit eigener Anmeldung: Wieder oeffnen und der Haken an der Veranstaltung.
        foreach (['zeitOeffnen\(\)', 'zeitNurTeamleiterSetzen\(bool \$an\)'] as $methode) {
            $this->assertMatchesRegularExpression(
                '/function ' . $methode . ': void\s*\{\s*if \(!\$this->zeitAktiv \|\| \$this->blockedForEventOnly\(\)\)/',
                $quelle,
                "{$methode} muss mit dem vollen Riegel beginnen"
            );
        }
    }

    public function test_kommt_spaeter_auch_mit_dem_eventzugang(): void
    {
        // Markus 20.11.2026: der Teamleiter markiert vor Ort, wer sich gemeldet hat, dass er später kommt.
        $a = $this->einbuchung();
        $this->eventOnlyListe(['sebastian@test.de']);
        $c = $this->offen($a);

        $c->toggleLate((int) $a->id);
        $this->assertNotNull(RecDispoAssignment::query()->find($a->id)->late_marked_at);

        $c->toggleLate((int) $a->id);
        $this->assertNull(RecDispoAssignment::query()->find($a->id)->late_marked_at);
    }

    public function test_fehlt_noch_zaehlt_wer_spaeter_kommt(): void
    {
        $event = $this->event();
        $spaet = $this->einbuchung($event, ['late_marked_at' => '2026-10-01 07:00:00']);
        $this->einbuchung($event, ['rec_employee_id' => 902]);
        $schonDa = $this->einbuchung($event, ['rec_employee_id' => 903, 'late_marked_at' => '2026-10-01 07:00:00']);
        $this->eintrag($schonDa, ['kommen_at' => '2026-10-01 06:30:00']);

        $c = $this->offen($spaet);
        $offen = collect($c->rowStempelOptions)->firstWhere('value', 'offen');
        $this->assertSame(2, $offen['count']);
        $this->assertSame('fehlt noch · davon 1 kommt später', $offen['label'], 'wer schon da ist, zählt nicht mehr');
    }

    public function test_waesche_im_fenster_ausgeben_rueckgabe_und_sperre(): void
    {
        $a = $this->einbuchung();
        $c = $this->offen($a);

        $c->waescheArtikel = 'weste';
        $c->waescheAnzahl = '2';
        $c->waescheAusgeben();
        $c->waescheArtikel = 'sonstiges';
        $c->waescheName = 'Hose';
        $c->waescheEuro = '19,90';
        $c->waescheAusgeben();
        $this->assertNull($c->zeitMeldung);
        $this->assertSame('', $c->waescheName, 'Eingabe nach dem Ausgeben geleert');

        $w = $c->zeitWaesche;
        $this->assertSame(['Weste', 'Hose'], array_column($w['posten'], 'name'));
        $this->assertSame('79,90', $w['abzug']);

        $c->waescheZurueck($w['posten'][0]['id'], '1'); // kommt als Text aus der Auswahl
        $this->assertSame('49,90', $c->zeitWaesche['abzug']);

        $c->waescheEuro = 'abc';
        $c->waescheAusgeben();
        $this->assertNotNull($c->zeitMeldung, 'falscher Preis wird gemeldet');
        $c->waescheEuro = '1000,01';
        $c->waescheAusgeben();
        $this->assertSame('Bitte einen Preis bis 1.000 € angeben, z. B. 19,90.', $c->zeitMeldung);
        $this->assertCount(2, $c->zeitWaesche['posten']);

        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00', 'gesperrt_at' => '2026-10-01 21:00:00', 'gesperrt_grund' => 'erledigt']);
        $c->waescheEntfernen($w['posten'][1]['id']);
        $this->assertSame('Die Zeit ist erledigt – die Wäsche ist damit gesperrt.', $c->zeitMeldung);
        $this->assertCount(2, $c->zeitWaesche['posten']);
    }

    public function test_waesche_am_eventzugang_nur_mit_teamleiter_namen(): void
    {
        $a = $this->einbuchung();
        $this->eventOnlyListe(['sebastian@test.de']);
        $c = $this->offen($a);
        $c->zeitTeamleiter = '';
        $c->zeitTeamleiterFrei = true;

        $stand = $c->waescheStand;
        $c->waescheAusgeben();
        $this->assertSame(\Platform\Recruiting\Livewire\Dispo\Events\Show::ZEIT_NAME_FEHLT, $c->zeitMeldung);
        $this->assertGreaterThan($stand, $c->waescheStand, 'auch ein abgelehnter Versuch baut die Auswahl neu');
        $this->assertSame([], $c->zeitWaesche['posten']);

        $c->zeitTeamleiter = 'Anna Leiter';
        $c->waescheAusgeben();
        $this->assertCount(1, $c->zeitWaesche['posten']);
        $this->assertSame('Anna Leiter (Eventzugang)', \Platform\Recruiting\Models\RecZeitWaesche::query()->value('ausgegeben_von'));
    }

    // ---- Fix-Runde 1 ----

    public function test_portal_stempelt_gehen_waehrend_das_fenster_offen_ist(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']);
        $c = $this->offen($a);
        // Der Mitarbeiter stempelt im Portal „Gehen“.
        ZeitEintrag::query()->update(['gehen_at' => '2026-10-01 20:00:00']);
        $c->zeitBemerkung = 'Stau';
        $c->zeitGrund = 'Notiz';

        $c->zeitSpeichern();

        $e = $this->gespeichert($a);
        $this->assertSame('2026-10-01 20:00:00', $e->gehen_at->format('Y-m-d H:i:s'), 'Gehen bleibt');
        $this->assertNull($e->bemerkung, 'nichts geschrieben');
        $this->assertSame('Der Eintrag wurde inzwischen geändert – bitte prüfen und erneut speichern.', $c->zeitMeldung);
        $this->assertSame('Notiz', $c->zeitGrund, 'Grund bleibt stehen');
        $this->assertSame('2026-10-01T22:00', $c->zeitGehen, 'Formular neu gefuellt');
    }

    public function test_zwei_disponenten_der_zweite_ueberschreibt_nicht_still(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00']);
        $ersterA = $this->offen($a);
        $zweiterB = $this->offen($a);

        $ersterA->zeitGehen = '2026-10-01T22:30';
        $ersterA->zeitGrund = 'A';
        $ersterA->zeitSpeichern();
        $this->assertSame('2026-10-01 20:30:00', $this->gespeichert($a)->gehen_at->format('Y-m-d H:i:s'));

        $zweiterB->zeitBemerkung = 'Stau';
        $zweiterB->zeitGrund = 'B';
        $zweiterB->zeitSpeichern();

        $this->assertSame('2026-10-01 20:30:00', $this->gespeichert($a)->gehen_at->format('Y-m-d H:i:s'), 'A bleibt');
        $this->assertNull($this->gespeichert($a)->bemerkung);
        $this->assertStringContainsString('inzwischen geändert', (string) $zweiterB->zeitMeldung);

        // Nach dem Neu-Fuellen geht auch ein bewusster Schritt zurueck auf den alten Wert.
        $zweiterB->zeitGehen = '2026-10-01T22:00';
        $zweiterB->zeitSpeichern();
        $this->assertSame('2026-10-01 20:00:00', $this->gespeichert($a)->gehen_at->format('Y-m-d H:i:s'));
    }

    public function test_nur_bemerkung_geaendert_schreibt_nur_bemerkung(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:37', 'gehen_at' => '2026-10-01 20:00:00', 'pause_minuten' => 15]);
        $c = $this->offen($a);
        $c->zeitBemerkung = 'Stau';
        $c->zeitGrund = 'Notiz';

        $c->zeitSpeichern();

        $this->assertSame(['bemerkung'], ZeitVerlauf::query()->pluck('feld')->all());
        $this->assertSame(15, (int) $this->gespeichert($a)->pause_minuten);
    }

    public function test_personenwechsel_bei_offenem_fenster_schreibt_nichts_auf_die_neue_person(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']);
        $c = $this->offen($a);
        RecDispoAssignment::query()->whereKey($a->id)->update(['rec_employee_id' => 955]);
        $c->zeitGehen = '2026-10-01T22:30';
        $c->zeitGrund = 'x';

        $c->zeitSpeichern();

        $this->assertNull(ZeitEintrag::finde('rec_employee', 955, 'rec_dispo_assignment', (int) $a->id));
        $this->assertSame(1, ZeitEintrag::query()->count());
        $this->assertFalse($c->showZeitModal);
        $this->assertSame('Die Einbuchung hat sich geändert – bitte neu öffnen.', $c->zeitHinweis);
        $c->zeitAssignmentId = (int) $a->id;
        $c->zeitJetztKommen();
        $this->assertNull(ZeitEintrag::finde('rec_employee', 955, 'rec_dispo_assignment', (int) $a->id));
    }

    public function test_weggefallene_einbuchung_schliesst_das_fenster_beim_rendern(): void
    {
        foreach ([
            fn (RecDispoAssignment $a) => RecDispoAssignment::query()->whereKey($a->id)->delete(),
            fn (RecDispoAssignment $a) => RecDispoAssignment::query()->whereKey($a->id)->update(['rec_employee_id' => null]),
        ] as $weg) {
            $a = $this->einbuchung();
            $c = $this->offen($a);
            $this->callPrivate($c, 'zeitPruefeFenster');
            $this->assertTrue($c->showZeitModal, 'unveraendert: bleibt offen');

            $weg($a);
            $this->callPrivate($c, 'zeitPruefeFenster');

            $this->assertFalse($c->showZeitModal, 'sonst bleibt der Poll dauerhaft aus');
            $this->assertSame('Die Einbuchung hat sich geändert – bitte neu öffnen.', $c->zeitHinweis);
        }
    }

    public function test_render_ruft_die_pruefung_auf(): void
    {
        $quelle = file_get_contents(dirname(__DIR__, 2) . '/src/Livewire/Dispo/Events/Show.php');
        $this->assertMatchesRegularExpression('/public function render\(\)\s*\{\s*\$this->zeitPruefeFenster\(\);/', $quelle);
    }

    public function test_fenster_kopf_traegt_name_und_tag(): void
    {
        \Illuminate\Database\Capsule\Manager::table('rec_employees')->insert(['id' => 901, 'first_name' => 'Anna', 'last_name' => 'Beispiel']);
        $a = $this->einbuchung();
        $c = $this->offen($a);

        $this->assertSame('Beispiel, Anna', $c->zeitFenster['name']);
        $this->assertSame('01.10.2026', $c->zeitFenster['tag']);
    }

    public function test_k2_meldungen_sind_getrennt(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00']);
        $c = $this->offen($a);
        $c->zeitGrund = 'x';

        foreach (['abc', '601', '-5'] as $pause) {
            $c->resetErrorBag();
            $c->zeitPause = $pause;
            $c->zeitSpeichern();
            $this->assertSame('Bitte eine ganze Zahl zwischen 0 und 600 eingeben.', $c->zeitMeldung, "Pause {$pause}");
            $this->assertTrue($c->getErrorBag()->has('zeitPause'));
        }
        $c->zeitPause = '';

        $c->resetErrorBag();
        $c->zeitGrund = str_repeat('a', 256);
        $c->zeitBemerkung = 'neu';
        $c->zeitSpeichern();
        $this->assertSame('Bitte höchstens 255 Zeichen.', $c->zeitMeldung);
        $this->assertTrue($c->getErrorBag()->has('zeitGrund'));
        $c->zeitGrund = 'x';
        $c->zeitBemerkung = '';

        $c->zeitKommen = '';
        $c->zeitSpeichern();
        $this->assertSame('Kommen kann nur zusammen mit Gehen geleert werden.', $c->zeitMeldung);

        $c->zeitKommen = '2026-10-01T23:00';
        $c->zeitSpeichern();
        $this->assertSame('Gehen liegt vor Kommen.', $c->zeitMeldung);
        $this->assertSame(0, ZeitVerlauf::query()->count());
    }

    public function test_jetzt_gehen_vor_dem_kommen_hat_eigene_meldung(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']); // jetzt = 11:00 UTC
        $c = $this->offen($a);

        $c->zeitJetztGehen();

        $this->assertSame('Gehen liegt vor dem eingetragenen Kommen – bitte die Zeiten prüfen.', $c->zeitMeldung);
    }

    public function test_eventzugang_sieht_den_verlauf(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']);
        $normal = $this->offen($a);
        $normal->zeitBemerkung = 'Stau';
        $normal->zeitGrund = 'gemeldet';
        $normal->zeitSpeichern();

        $this->eventOnlyListe(['sebastian@test.de']);
        $c = $this->offen($a);

        $this->assertCount(1, $c->zeitFenster['verlauf'], 'der Teamleiter sieht die Bearbeitungshistorie (Folie 9)');
        $this->assertSame('Sebastian Test', $c->zeitFenster['verlauf'][0]['wer']);
    }

    // ---- Eventzugang bucht mit Namen, Haken an der Veranstaltung, Stempel-Filter (Markus 17./18.11.2026) ----

    private function mensch(int $id, string $vor, string $nach): void
    {
        \Illuminate\Database\Capsule\Manager::table('rec_employees')->where('id', $id)->delete();
        \Illuminate\Database\Capsule\Manager::table('rec_employees')->insert(['id' => $id, 'first_name' => $vor, 'last_name' => $nach]);
    }

    public function test_eventzugang_bucht_mit_gewaehltem_namen_bis_erledigt_und_darf_nicht_wieder_oeffnen(): void
    {
        $a = $this->einbuchung();
        $this->eventOnlyListe(['sebastian@test.de']);
        Carbon::setTestNow('2026-10-01 12:00:00');
        $c = $this->offen($a);
        $c->zeitTeamleiter = "  Tina \n Teamleiterin ";

        $c->zeitJetztKommen();
        $this->assertNull($c->zeitMeldung);
        $this->assertNotNull($this->gespeichert($a)->kommen_at);
        $v = ZeitVerlauf::query()->orderBy('id')->get();
        $this->assertSame('Tina Teamleiterin (Eventzugang)', $v[0]->akteur_name, 'bereinigt, mit Zusatz');
        $this->assertSame('stellvertretend', $v[0]->art);
        $this->assertSame(7, (int) $v[0]->akteur_id);

        $c->zeitBemerkung = 'kam mit dem Bus';
        $c->zeitGrund = 'Nachtrag';
        $c->zeitSpeichern();
        $this->assertSame('kam mit dem Bus', $this->gespeichert($a)->bemerkung);

        Carbon::setTestNow('2026-10-01 20:00:00');
        $c->zeitJetztGehen();
        $this->assertSame('ausgecheckt', $this->gespeichert($a)->zustand());
        $this->assertSame(1, $c->zeitErledigbar);
        $c->zeitErledigt();
        $this->assertSame('erledigt', $this->gespeichert($a)->zustand());
        $this->assertSame(
            ['Tina Teamleiterin (Eventzugang)'],
            ZeitVerlauf::query()->distinct()->pluck('akteur_name')->all(),
            'jede Zeile nennt den Teamleiter'
        );

        // Erledigt ist auch fuer ihn zu — und wieder oeffnen darf der Eventzugang nie.
        $this->assertFalse($c->zeitDarfOeffnen);
        $c->zeitOeffnenGrund = 'doch nicht';
        $c->zeitOeffnen();
        $this->assertNotNull($this->gespeichert($a)->gesperrt_at);
        $c->zeitBemerkung = 'nachtraeglich';
        $c->zeitGrund = 'x';
        $c->zeitSpeichern();
        $this->assertSame('kam mit dem Bus', $this->gespeichert($a)->bemerkung);
    }

    public function test_eigene_anmeldung_bucht_weiter_unter_dem_kontonamen_auch_mit_gefuelltem_namensfeld(): void
    {
        $a = $this->einbuchung();
        $c = $this->offen($a);
        $c->zeitTeamleiter = 'Jemand Anderes';
        $c->zeitJetztKommen();

        $this->assertSame('Sebastian Test', ZeitVerlauf::query()->firstOrFail()->akteur_name);
    }

    public function test_sammel_erledigt_mit_eventzugang_braucht_den_namen(): void
    {
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00']);
        $this->eventOnlyListe(['sebastian@test.de']);
        $c = $this->dispoComponent((int) $a->rec_dispo_event_id);

        $c->zeitAlleErledigt();
        $this->assertSame(\Platform\Recruiting\Livewire\Dispo\Events\Show::ZEIT_NAME_FEHLT, $c->zeitHinweis);
        $this->assertNull($this->gespeichert($a)->gesperrt_at);

        $c->zeitTeamleiter = 'Tina Teamleiterin';
        $c->zeitAlleErledigt();
        $this->assertNotNull($this->gespeichert($a)->gesperrt_at);
        $this->assertSame('Tina Teamleiterin (Eventzugang)', ZeitVerlauf::query()->firstOrFail()->akteur_name);
    }

    public function test_namensvorschlaege_sind_die_eingebuchten_teamleiter_und_ein_einzelner_ist_vorbelegt(): void
    {
        $event = $this->event();
        $this->mensch(901, 'Erika', 'Muster');
        $this->mensch(902, 'Tina', 'Teamleiterin');
        $this->mensch(903, 'Tom', 'Zweiter');
        $this->mensch(904, 'Abgesagt', 'Leiter');
        $this->einbuchung($event, ['rec_employee_id' => 901, 'taetigkeit' => 'Service']);
        $this->einbuchung($event, ['rec_employee_id' => 902, 'taetigkeit' => 'Teamleitung Service']);
        $this->einbuchung($event, ['rec_employee_id' => 902, 'taetigkeit' => 'TL', 'datum' => '2026-10-02']);
        $this->einbuchung($event, ['rec_employee_id' => 904, 'taetigkeit' => 'Teamleiter', 'declined_at' => '2026-09-30 10:00:00']);
        Carbon::setTestNow('2026-10-01 12:00:00');

        // Eigene Anmeldung: keine Vorbelegung, kein Filter.
        $c = $this->dispoComponent((int) $event->id);
        $this->callPrivate($c, 'zeitStartEventzugang');
        $this->assertSame('', $c->zeitTeamleiter);
        $this->assertSame([], $c->rowStempel);

        $this->eventOnlyListe(['sebastian@test.de']);
        $c = $this->dispoComponent((int) $event->id);
        $this->assertSame(['Tina Teamleiterin'], $c->zeitTeamleiterVorschlaege);
        $this->callPrivate($c, 'zeitStartEventzugang');
        $this->assertSame('Tina Teamleiterin', $c->zeitTeamleiter);
        $this->assertSame(['offen'], $c->rowStempel, 'am Veranstaltungstag zuerst nur, wer noch fehlt');

        // Zwei Teamleiter: nichts vorbelegt, sonst stuende still der falsche im Verlauf.
        $this->einbuchung($event, ['rec_employee_id' => 903, 'taetigkeit' => 'Teamleiter']);
        $c = $this->dispoComponent((int) $event->id);
        $this->assertSame(['Tina Teamleiterin', 'Tom Zweiter'], $c->zeitTeamleiterVorschlaege);
        $this->callPrivate($c, 'zeitStartEventzugang');
        $this->assertSame('', $c->zeitTeamleiter);

        // Anderer Tag: kein voreingestellter Filter. Schalter aus: gar nichts.
        Carbon::setTestNow('2026-10-05 12:00:00');
        $c = $this->dispoComponent((int) $event->id);
        $this->callPrivate($c, 'zeitStartEventzugang');
        $this->assertSame([], $c->rowStempel);
        Carbon::setTestNow('2026-10-01 12:00:00');
        $this->schalter->an = false;
        $c = $this->dispoComponent((int) $event->id);
        $this->callPrivate($c, 'zeitStartEventzugang');
        $this->assertSame([], $c->rowStempel);
    }

    public function test_freies_namensfeld_umschalten_verwirft_einen_namen_ausserhalb_der_liste(): void
    {
        $event = $this->event();
        $this->mensch(902, 'Tina', 'Teamleiterin');
        $this->einbuchung($event, ['rec_employee_id' => 902, 'taetigkeit' => 'Teamleiter']);
        $c = $this->dispoComponent((int) $event->id);

        $c->zeitTeamleiterFreiUmschalten();
        $this->assertTrue($c->zeitTeamleiterFrei);
        $c->zeitTeamleiter = 'Kunde Vor Ort';
        $c->zeitTeamleiterFreiUmschalten();
        $this->assertFalse($c->zeitTeamleiterFrei);
        $this->assertSame('', $c->zeitTeamleiter);

        $c->zeitTeamleiter = 'Tina Teamleiterin';
        $c->zeitTeamleiterFreiUmschalten();
        $c->zeitTeamleiterFreiUmschalten();
        $this->assertSame('Tina Teamleiterin', $c->zeitTeamleiter, 'ein Listen-Name bleibt');
    }

    public function test_stempel_filter_zeigt_wer_fehlt_und_wer_da_ist_kombiniert_mit_den_anderen_filtern(): void
    {
        $event = $this->event();
        $fehlt = $this->einbuchung($event, ['rec_employee_id' => 901, 'taetigkeit' => 'Service']);
        $da = $this->einbuchung($event, ['rec_employee_id' => 902, 'taetigkeit' => 'Service']);
        $fertig = $this->einbuchung($event, ['rec_employee_id' => 903, 'taetigkeit' => 'Bar']);
        $weg = $this->einbuchung($event, ['rec_employee_id' => 904, 'taetigkeit' => 'Service', 'missing_since' => '2026-09-30 10:00:00']);
        $this->eintrag($da, ['kommen_at' => '2026-10-01 12:00:00']);
        $this->eintrag($fertig, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00']);

        $ids = fn ($c) => $c->filteredAssignments->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();

        $c = $this->dispoComponent((int) $event->id);
        $this->assertCount(4, $c->filteredAssignments, 'ohne Filter alles, auch die verschwundene Zeile');
        $this->assertSame(
            ['offen' => 1, 'eingecheckt' => 1, 'vergessen' => 0, 'ausgecheckt' => 1, 'erledigt' => 0],
            array_column($c->rowStempelOptions, 'count', 'value'),
            'die verschwundene Zeile zaehlt nicht als „fehlt noch“'
        );
        $this->assertSame(['fehlt noch', 'ist da', 'nicht ausgecheckt', 'ausgecheckt', 'erledigt'], array_column($c->rowStempelOptions, 'label'));

        $c = $this->dispoComponent((int) $event->id);
        $c->rowStempel = ['offen'];
        $this->assertSame([(int) $fehlt->id], $ids($c));
        $this->assertSame([['prop' => 'rowStempel', 'value' => 'offen', 'label' => 'Stempel: fehlt noch']], $c->activeRowFilters);
        $this->assertCount(1, $this->callPrivate($c, 'columnScope'), 'die Status-Pills zaehlen im selben Ausschnitt');

        $c = $this->dispoComponent((int) $event->id);
        $c->rowStempel = ['eingecheckt', 'ausgecheckt', 'quatsch'];
        $this->assertSame([(int) $da->id, (int) $fertig->id], $ids($c));

        // Doppelter Filter: Taetigkeit UND Stempel.
        $c = $this->dispoComponent((int) $event->id);
        $c->rowStempel = ['eingecheckt', 'ausgecheckt'];
        $c->rowTaetigkeiten = ['Service'];
        $this->assertSame([(int) $da->id], $ids($c));
        $this->assertSame(['offen' => 1, 'eingecheckt' => 1, 'vergessen' => 0, 'ausgecheckt' => 0, 'erledigt' => 0], array_column($c->rowStempelOptions, 'count', 'value'));

        // Chip entfernen und alles zuruecksetzen.
        $c->removeRowFilter('rowStempel', 'eingecheckt');
        $this->assertSame(['ausgecheckt'], $c->rowStempel);
        $c->resetRowFilters();
        $this->assertSame([], $c->rowStempel);

        // Schalter aus: der Filter wirkt nicht (die Spalte gibt es dann nicht).
        $this->schalter->an = false;
        $c = $this->dispoComponent((int) $event->id);
        $c->rowStempel = ['offen'];
        $this->assertCount(4, $c->filteredAssignments);
        $this->assertSame([], $c->activeRowFilters);
        $this->assertSame([], $c->rowStempelOptions);
    }

    public function test_nach_dem_einchecken_verschwindet_die_zeile_aus_dem_filter_wer_fehlt(): void
    {
        $a = $this->einbuchung();
        Carbon::setTestNow('2026-10-01 12:00:00');
        $c = $this->dispoComponent((int) $a->rec_dispo_event_id);
        $c->rowStempel = ['offen'];
        $this->assertCount(1, $c->filteredAssignments);

        $c->openZeit((int) $a->id);
        $c->zeitJetztKommen();

        $this->assertCount(0, $c->filteredAssignments, 'im selben Aufruf, nicht erst beim naechsten Nachladen');
        $this->assertSame(1, array_column($c->rowStempelOptions, 'count', 'value')['eingecheckt']);
    }

    public function test_haken_nur_teamleiter_setzt_nur_die_eigene_anmeldung(): void
    {
        $a = $this->einbuchung();
        $eventId = (int) $a->rec_dispo_event_id;
        $wert = fn () => (bool) \Platform\Recruiting\Models\RecDispoEvent::query()->findOrFail($eventId)->zeit_nur_teamleiter;

        $c = $this->dispoComponent($eventId);
        $c->zeitNurTeamleiterSetzen(true);
        $this->assertTrue($wert());
        $this->assertStringContainsString('nur noch der Teamleiter', (string) $c->zeitHinweis);
        $this->assertTrue((bool) $c->event->zeit_nur_teamleiter, 'die Seite zeigt den neuen Stand');
        // Setzen, nicht umschalten: derselbe Klick eines zweiten Disponenten laesst den Haken stehen.
        $this->dispoComponent($eventId)->zeitNurTeamleiterSetzen(true);
        $this->assertTrue($wert());
        $c->zeitNurTeamleiterSetzen(false);
        $this->assertFalse($wert());

        $this->eventOnlyListe(['sebastian@test.de']);
        $c = $this->dispoComponent($eventId);
        $c->zeitNurTeamleiterSetzen(true);
        $this->assertFalse($wert(), 'der Eventzugang setzt den Haken nicht');

        $this->eventOnlyListe([]);
        $this->schalter->an = false;
        $c = $this->dispoComponent($eventId);
        $c->zeitNurTeamleiterSetzen(true);
        $this->assertFalse($wert());
    }

    public function test_abgesagte_und_zeilen_ohne_person_zaehlen_im_stempel_filter_nicht(): void
    {
        $event = $this->event();
        $fehlt = $this->einbuchung($event, ['rec_employee_id' => 901]);
        $this->einbuchung($event, ['rec_employee_id' => 902, 'declined_at' => '2026-09-30 10:00:00']);
        $this->einbuchung($event, ['rec_employee_id' => null]);

        $c = $this->dispoComponent((int) $event->id);
        $this->assertSame(1, array_column($c->rowStempelOptions, 'count', 'value')['offen']);
        $c->rowStempel = ['offen'];
        $this->assertSame([(int) $fehlt->id], $c->filteredAssignments->pluck('id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_name_der_aus_der_vorschlagsliste_gefallen_ist_gilt_nicht_mehr(): void
    {
        $event = $this->event();
        $this->mensch(902, 'Tina', 'Teamleiterin');
        $this->mensch(903, 'Tom', 'Zweiter');
        $a = $this->einbuchung($event, ['rec_employee_id' => 901]);
        $this->einbuchung($event, ['rec_employee_id' => 902, 'taetigkeit' => 'Teamleiter']);
        $tom = $this->einbuchung($event, ['rec_employee_id' => 903, 'taetigkeit' => 'Teamleiter']);
        $this->eventOnlyListe(['sebastian@test.de']);
        Carbon::setTestNow('2026-10-01 12:00:00');

        // Tom wurde gewaehlt, sagt dann ab: im Auswahlfeld stuende „Bitte waehlen“, gebucht wuerde unter Tom.
        $tom->forceFill(['declined_at' => '2026-10-01 09:00:00'])->save();
        $c = $this->offen($a);
        $c->zeitTeamleiter = 'Tom Zweiter';
        $c->zeitJetztKommen();
        $this->assertSame(0, ZeitVerlauf::query()->count());
        $this->assertSame('', $c->zeitTeamleiter);
        $this->assertSame(\Platform\Recruiting\Livewire\Dispo\Events\Show::ZEIT_NAME_FEHLT, $c->zeitMeldung);

        // Im freien Feld darf jeder Name stehen (Kunde vor Ort).
        $c->zeitTeamleiterFrei = true;
        $c->zeitTeamleiter = 'Kunde Vor Ort';
        $c->zeitJetztKommen();
        $this->assertSame('Kunde Vor Ort (Eventzugang)', ZeitVerlauf::query()->firstOrFail()->akteur_name);
    }

    public function test_korrektur_die_auf_den_gespeicherten_wert_rundet_blockiert_das_fenster_nicht(): void
    {
        // Mit den ECHTEN Regeln (Rundung), nicht mit der Attrappe.
        $regeln = new \Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln();
        Container::getInstance()->instance(\Platform\Recruiting\Zeit\ZeitRegeln::class, $regeln);
        $a = $this->einbuchung();
        $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']); // 14:00 Ortszeit
        Carbon::setTestNow('2026-10-01 18:07:00');
        $c = $this->offen($a);

        $c->zeitKommen = '2026-10-01T14:05';
        $c->zeitGrund = 'Teamleiter';
        $c->zeitSpeichern();
        $this->assertStringContainsString('Nichts geändert', (string) $c->zeitMeldung);
        $this->assertSame('2026-10-01T14:00', $c->zeitKommen, 'Feld steht wieder auf dem gespeicherten Wert');
        $this->assertSame('Teamleiter', $c->zeitGrund, 'der Grund bleibt stehen');

        $c->zeitJetztGehen();
        $this->assertNull($c->zeitMeldung);
        $this->assertSame('2026-10-01 18:00:00', $this->gespeichert($a)->gehen_at->format('Y-m-d H:i:s'), '20:07 Ortszeit -> 20:00');
    }

    public function test_beide_ansichten_nutzen_dieselbe_stempel_zelle(): void
    {
        $blade = file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/show.blade.php');
        $this->assertSame(2, substr_count($blade, "livewire.dispo.events._stempel-zelle"), 'Tabelle und Karte');
        $this->assertStringContainsString('openZeit(', file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/_stempel-zelle.blade.php'));
    }

    // ---- Zeiten-Ansicht (Markus 19.12.2026: Start, Ende, Pause einzeln, filterbar auch mit „ist nicht“) ----

    /** Vier Zeilen: nach Plan fertig (901), zu spaet fertig (902), nur eingecheckt (903), fehlt (904) + verschwunden (905). */
    private function zeitenWelt(): array
    {
        $event = $this->event();
        $plan = $this->einbuchung($event, ['rec_employee_id' => 901, 'taetigkeit' => 'Service']);
        $spaet = $this->einbuchung($event, ['rec_employee_id' => 902, 'taetigkeit' => 'Service']);
        $da = $this->einbuchung($event, ['rec_employee_id' => 903, 'taetigkeit' => 'Bar']);
        $fehlt = $this->einbuchung($event, ['rec_employee_id' => 904, 'taetigkeit' => 'Bar']);
        $weg = $this->einbuchung($event, ['rec_employee_id' => 905, 'taetigkeit' => 'Service', 'missing_since' => '2026-09-30 10:00:00']);
        $this->eintrag($plan, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00']);
        $this->eintrag($spaet, ['kommen_at' => '2026-10-01 12:30:00', 'gehen_at' => '2026-10-01 20:00:00']);
        $this->eintrag($da, ['kommen_at' => '2026-10-01 12:00:00']);

        return [$event, ['plan' => (int) $plan->id, 'spaet' => (int) $spaet->id, 'da' => (int) $da->id, 'fehlt' => (int) $fehlt->id, 'weg' => (int) $weg->id]];
    }

    private function zeitenIds(\Platform\Recruiting\Livewire\Dispo\Events\Show $c): array
    {
        return $c->filteredAssignments->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
    }

    private function zeitenKomponente(int $eventId): \Platform\Recruiting\Livewire\Dispo\Events\Show
    {
        $c = $this->dispoComponent($eventId);
        $c->zeitenAnsichtUmschalten();

        return $c;
    }

    public function test_zeiten_ansicht_zeigt_nur_wer_stempeln_kann(): void
    {
        [$event, $id] = $this->zeitenWelt();

        $c = $this->dispoComponent((int) $event->id);
        $this->assertFalse($c->zeitenAnsicht);
        $this->assertCount(5, $c->filteredAssignments);

        $c = $this->zeitenKomponente((int) $event->id);
        $this->assertTrue($c->zeitenAnsicht);
        $this->assertSame([$id['plan'], $id['spaet'], $id['da'], $id['fehlt']], $this->zeitenIds($c), 'ohne die verschwundene Zeile');
        $z = $c->zeitenZeilen;
        $this->assertSame(['start' => '14:00', 'ende' => '22:00', 'pause' => 30, 'stunden' => '7:30'], array_intersect_key($z[$id['plan']], array_flip(['start', 'ende', 'pause', 'stunden'])));
        $this->assertArrayNotHasKey($id['weg'], $z);
    }

    public function test_zeiten_filter_ist_und_ist_nicht_und_abweichung(): void
    {
        [$event, $id] = $this->zeitenWelt();

        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztStart = ['14:00'];
        $this->assertSame([$id['plan'], $id['da']], $this->zeitenIds($c));

        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztStart = ['14:00'];
        $c->ztStartNicht = true;
        $this->assertSame([$id['spaet'], $id['fehlt']], $this->zeitenIds($c));
        $this->assertSame([['prop' => 'ztStart', 'value' => '14:00', 'label' => 'Start ist nicht: 14:00']], $c->activeRowFilters);

        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztEnde = ['22:00'];
        $c->ztPause = ['30'];
        $c->ztAbweichung = true;
        $this->assertSame([$id['spaet']], $this->zeitenIds($c));
        $this->assertSame(
            ['Ende: 22:00', 'Pause: 30 Min', 'Weicht vom Plan ab'],
            array_column($c->activeRowFilters, 'label')
        );

        // Mit den Spaltenfiltern der grossen Tabelle kombiniert.
        $c = $this->zeitenKomponente((int) $event->id);
        $c->rowTaetigkeiten = ['Bar'];
        $c->ztStart = ['14:00'];
        $this->assertSame([$id['da']], $this->zeitenIds($c));

        // Unsinn aus einer gebastelten Anfrage wirft nichts und filtert nicht.
        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztStart = [['x'], null];
        $this->assertCount(4, $c->filteredAssignments);
    }

    public function test_zeiten_optionen_zaehlen_im_ausschnitt_der_anderen_filter(): void
    {
        [$event] = $this->zeitenWelt();

        $c = $this->zeitenKomponente((int) $event->id);
        $this->assertSame(['14:00' => 2, '14:30' => 1, '' => 1], array_column($c->zeitenOptionen['start'], 'count', 'value'));
        $this->assertSame(['22:00' => 2, '' => 2], array_column($c->zeitenOptionen['ende'], 'count', 'value'));
        $this->assertSame(['30 Min', 'noch offen'], array_column($c->zeitenOptionen['pause'], 'label'));

        // Die eigenen Zeiten-Filter engen die Auswahl nicht ein (sonst verschwaende der angehakte Gegenwert).
        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztStart = ['14:30'];
        $this->assertSame(['14:00' => 2, '14:30' => 1, '' => 1], array_column($c->zeitenOptionen['start'], 'count', 'value'));

        $c = $this->zeitenKomponente((int) $event->id);
        $c->rowTaetigkeiten = ['Bar'];
        $this->assertSame(['14:00' => 1, '' => 1], array_column($c->zeitenOptionen['start'], 'count', 'value'));
    }

    public function test_zeiten_chips_entfernen_und_alles_zuruecksetzen(): void
    {
        [$event] = $this->zeitenWelt();
        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztStart = ['14:00', '14:30'];
        $c->ztStartNicht = true;
        $c->ztAbweichung = true;

        $c->removeRowFilter('ztStart', '14:00');
        $this->assertSame(['14:30'], $c->ztStart);
        $this->assertTrue($c->ztStartNicht);
        $c->removeRowFilter('ztStart', '14:30');
        $this->assertSame([], $c->ztStart);
        $this->assertFalse($c->ztStartNicht, 'ohne Werte gibt es kein „ist nicht“ mehr');
        $c->removeRowFilter('ztAbweichung', '1');
        $this->assertFalse($c->ztAbweichung);

        $c->ztEnde = ['22:00'];
        $c->ztEndeNicht = true;
        $c->ztPause = ['30'];
        $c->ztAbweichung = true;
        $c->resetRowFilters();
        $this->assertSame([[], false, [], false, false], [$c->ztEnde, $c->ztEndeNicht, $c->ztPause, $c->ztPauseNicht, $c->ztAbweichung]);
        $this->assertTrue($c->zeitenAnsicht, 'Filter loeschen verlaesst die Ansicht nicht');
    }

    public function test_zeiten_filter_gelten_nur_in_der_ansicht_und_verlassen_setzt_sie_zurueck(): void
    {
        [$event] = $this->zeitenWelt();

        // Ansicht aus, Filter trotzdem gesetzt (gebastelte Anfrage): die grosse Tabelle bleibt vollstaendig.
        $c = $this->dispoComponent((int) $event->id);
        $c->ztStart = ['14:30'];
        $c->ztAbweichung = true;
        $this->assertCount(5, $c->filteredAssignments);
        $this->assertSame([], $c->activeRowFilters);

        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztStart = ['14:30'];
        $c->ztStartNicht = true;
        $c->ztAbweichung = true;
        $c->zeitenAnsichtUmschalten();
        $this->assertFalse($c->zeitenAnsicht);
        $this->assertSame([[], false, false], [$c->ztStart, $c->ztStartNicht, $c->ztAbweichung]);
        $this->assertCount(5, $c->filteredAssignments);
    }

    public function test_zeiten_ansicht_gibt_es_nur_bei_eingeschalteter_zeiterfassung(): void
    {
        [$event] = $this->zeitenWelt();
        $this->schalter->an = false;

        $c = $this->dispoComponent((int) $event->id);
        $c->zeitenAnsichtUmschalten();
        $this->assertFalse($c->zeitenAnsicht);

        // Schalter geht aus, waehrend die Ansicht offen ist: sie wirkt nicht mehr.
        $c = $this->dispoComponent((int) $event->id);
        $c->zeitenAnsicht = true;
        $c->ztStart = ['14:30'];
        $this->assertCount(5, $c->filteredAssignments);
        $this->assertSame([], $c->zeitenZeilen);
        $this->assertSame(['start' => [], 'ende' => [], 'pause' => []], $c->zeitenOptionen);
    }

    /** „Alle ausgecheckten als erledigt markieren“ wirkt auf das, was die Ansicht zeigt — nicht auf mehr. */
    public function test_sammel_erledigt_in_der_zeiten_ansicht_trifft_nur_die_gefilterten(): void
    {
        [$event, $id] = $this->zeitenWelt();
        $c = $this->zeitenKomponente((int) $event->id);
        $this->assertSame(2, $c->zeitErledigbar);

        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztAbweichung = true;
        $this->assertSame(1, $c->zeitErledigbar);
        $c->zeitAlleErledigt();

        $this->assertNotNull(ZeitEintrag::query()->where('bezug_id', $id['spaet'])->first()->gesperrt_at);
        $this->assertNull(ZeitEintrag::query()->where('bezug_id', $id['plan'])->first()->gesperrt_at, 'nach Plan fertig, aber nicht in der gefilterten Ansicht');
    }

    public function test_zeiten_sortierung_nach_start_und_ende(): void
    {
        [$event, $id] = $this->zeitenWelt();
        $c = $this->zeitenKomponente((int) $event->id);
        $c->sortRows('start');
        $reihe = $c->filteredAssignments->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame($id['spaet'], $reihe[2], 'spaetester Start nach den puenktlichen');
        $this->assertSame($id['fehlt'], $reihe[3], 'ohne Start zuletzt');

        // Neue Anfrage: die Zeilen werden je Anfrage einmal berechnet.
        $c = $this->zeitenKomponente((int) $event->id);
        $c->sortRows('start');
        $c->sortRows('start');
        $this->assertSame('desc', $c->rowSortDir);
        $this->assertSame($id['fehlt'], (int) $c->filteredAssignments->first()->id, 'absteigend: ohne Start zuerst');

        // Ausserhalb der Ansicht gibt es diese Sortierung nicht; beim Verlassen faellt sie weg.
        $c->zeitenAnsichtUmschalten();
        $this->assertSame('', $c->rowSort);
        $c->sortRows('start');
        $this->assertSame('', $c->rowSort);

        $c = $this->zeitenKomponente((int) $event->id);
        $c->sortRows('ende');
        $reihe = $c->filteredAssignments->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->assertEqualsCanonicalizing([$id['da'], $id['fehlt']], array_slice($reihe, 2), 'ohne Ende zuletzt');
    }

    /** Nach einer Buchung zeigt die Ansicht den neuen Stand (der Zwischenspeicher wird verworfen). */
    public function test_zeiten_ansicht_zeigt_nach_dem_einchecken_den_neuen_start(): void
    {
        [$event, $id] = $this->zeitenWelt();
        Carbon::setTestNow(Carbon::parse('2026-10-01 14:30', 'Europe/Berlin'));
        $c = $this->zeitenKomponente((int) $event->id);
        $this->assertSame('', $c->zeitenZeilen[$id['fehlt']]['start']);
        $this->assertSame(1, $c->zeitenAbweichend);

        $c->openZeit($id['fehlt']);
        $c->zeitJetztKommen();

        $this->assertSame('14:30', $c->zeitenZeilen[$id['fehlt']]['start']);
        $this->assertSame(2, $c->zeitenAbweichend, 'der Zaehler am Schnellfilter zieht mit');
    }

    /** Zaehler am Knopf „weicht vom Plan ab“: im Ausschnitt aller anderen Filter, der Knopf selbst zaehlt nicht mit. */
    public function test_zeiten_zaehler_weicht_vom_plan_ab(): void
    {
        [$event] = $this->zeitenWelt();

        $c = $this->zeitenKomponente((int) $event->id);
        $this->assertSame(1, $c->zeitenAbweichend);

        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztAbweichung = true;
        $this->assertSame(1, $c->zeitenAbweichend, 'eingeschaltet bleibt die Zahl stehen');

        $c = $this->zeitenKomponente((int) $event->id);
        $c->rowTaetigkeiten = ['Bar'];
        $this->assertSame(0, $c->zeitenAbweichend);

        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztStart = ['14:00'];
        $this->assertSame(0, $c->zeitenAbweichend, 'die zu spaete Zeile ist schon weggefiltert');

        $this->assertSame(0, $this->dispoComponent((int) $event->id)->zeitenAbweichend, 'ohne Ansicht keine Zahl');

        // Prüf-Lauf 20.12.: auch Suche und Status-Auswahl zaehlen — die Zahl ist das, was nach dem Klick dasteht.
        $this->mensch(901, 'Anna', 'Beispiel');
        $this->mensch(902, 'Bert', 'Spaet');
        $c = $this->zeitenKomponente((int) $event->id);
        $c->rowSearch = 'Beispiel';
        $this->assertSame(0, $c->zeitenAbweichend);
        $c = $this->zeitenKomponente((int) $event->id);
        $c->rowSearch = 'Spaet';
        $this->assertSame(1, $c->zeitenAbweichend);
        $c->ztAbweichung = true;
        unset($c->filteredAssignments, $c->zeitenAbweichend);
        $this->assertSame(1, $c->zeitenAbweichend);
        $this->assertCount(1, $c->filteredAssignments);
    }

    /** Rendert eine Teilvorlage der Veranstaltungsseite echt — @include wird mitgerendert. */
    private function rendereTeil(string $name, array $vars): string
    {
        $compiler = new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), sys_get_temp_dir());
        $basis = dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/';
        $render = function (string $__datei, array $__vars, object $__env) use ($compiler): string {
            $__php = $compiler->compileString((string) file_get_contents($__datei));
            extract($__vars);
            ob_start();
            try {
                eval('?>' . $__php);
            } finally {
                $__html = (string) ob_get_clean();
            }

            return $__html;
        };
        $env = new class {
            use \Illuminate\View\Concerns\ManagesLoops;

            public $render;
            public string $basis;

            public function make($view, $data = [], $mergeData = [])
            {
                $datei = $this->basis . substr((string) $view, strlen('recruiting::livewire.dispo.events.')) . '.blade.php';
                // Blade reicht dem eingebundenen Teil ALLE Variablen des Aufrufers mit — auch die internen dieses
                // Helfers ($__php, $__datei …). Die duerfen den eingebundenen Teil nicht ueberschreiben.
                $vars = array_filter(array_merge($mergeData, $data), fn ($k) => !str_starts_with((string) $k, '__'), ARRAY_FILTER_USE_KEY);
                $html = ($this->render)($datei, $vars, $this);

                return new class($html) {
                    public function __construct(private string $html)
                    {
                    }

                    public function render(): string
                    {
                        return $this->html;
                    }
                };
            }
        };
        $env->render = $render;
        $env->basis = $basis;

        return $render($basis . $name . '.blade.php', $vars, $env);
    }

    private function zeitenTabelle(\Platform\Recruiting\Livewire\Dispo\Events\Show $c, array $mehr = []): string
    {
        return $this->rendereTeil('_zeiten-tabelle', array_merge([
            'rows' => $c->filteredAssignments,
            'zeilen' => $c->zeitenZeilen,
            'optionen' => $c->zeitenOptionen,
            'filter' => $this->callPrivate($c, 'zeitenFilter'),
            'abweichend' => $c->zeitenAbweichend,
            'ueberZehn' => $c->zeitenUeberZehn,
            'summe' => $c->zeitenSumme,
            'ueberhang' => [],
            'nachmeldung' => [],
            'spalten' => [
                'days' => $c->rowFilterOptions['days'], 'taetigkeiten' => $c->rowFilterOptions['taetigkeiten'], 'stempel' => $c->rowStempelOptions,
                'rowDays' => $c->rowDays, 'rowTaetigkeiten' => $c->rowTaetigkeiten, 'rowStempel' => $c->rowStempel,
            ],
            'rowSort' => $c->rowSort,
            'rowSortDir' => $c->rowSortDir,
            'leer' => 'Keine Einbuchungen für diese Auswahl.',
        ], $mehr));
    }

    public function test_zeiten_tabelle_zeigt_start_ende_pause_stunden_je_zeile(): void
    {
        [$event, $id] = $this->zeitenWelt();
        $this->mensch(901, 'Anna', 'Beispiel');
        $this->mensch(902, 'Bert', 'Spaet');
        $c = $this->zeitenKomponente((int) $event->id);
        $html = $this->zeitenTabelle($c);
        $text = preg_replace('/\s+/', ' ', strip_tags($html));

        foreach (['Mitarbeiter', 'Tätigkeit', 'Datum', 'Geplant', 'Start', 'Ende', 'Pause', 'Stunden', 'Zustand'] as $kopf) {
            $this->assertStringContainsString($kopf, $text);
        }
        $this->assertStringContainsString('Beispiel, Anna', $text);
        $this->assertMatchesRegularExpression('/Beispiel, Anna Service 01\.10\.2026 14:00–22:00 14:00 22:00 30 Min 7:30 ausgecheckt/', $text);
        $this->assertMatchesRegularExpression('/Spaet, Bert Service 01\.10\.2026 14:00–22:00 14:30 22:00 30 Min 7:00 ausgecheckt/', $text);
        $this->assertStringContainsString('ist da', $text);
        $this->assertStringContainsString('fehlt noch', $text);
        // Jede Zeile oeffnet das vorhandene Fenster „Zeit“ — dort gelten Grund, Verlauf und Namens-Pflicht.
        foreach (['plan', 'spaet', 'da', 'fehlt'] as $k) {
            $this->assertStringContainsString('wire:click="openZeit(' . $id[$k] . ')"', $html);
        }
        $this->assertSame(4, substr_count($html, 'wire:click="openZeit('));
        // Die Abweichung ist an der Zelle markiert — genau einmal (nur der spaete Start).
        $this->assertSame(1, substr_count($html, 'data-abweichung="start"'));
        $this->assertSame(0, substr_count($html, 'data-abweichung="ende"'));
    }

    public function test_zeiten_tabelle_hat_filter_mit_ist_und_ist_nicht_und_den_schnellfilter(): void
    {
        [$event] = $this->zeitenWelt();
        $c = $this->zeitenKomponente((int) $event->id);
        $html = $this->zeitenTabelle($c);

        foreach (['ztStart', 'ztEnde', 'ztPause'] as $prop) {
            $this->assertStringContainsString('wire:model.live="' . $prop . '"', $html);
            $this->assertStringContainsString("wire:click=\"\$set('" . $prop . "Nicht', true)\"", $html);
            $this->assertStringContainsString("wire:click=\"\$set('" . $prop . "Nicht', false)\"", $html);
        }
        $this->assertStringContainsString('>ist nicht</button>', $html);
        $markiert = '/data-nicht="1"[^>]*>ist nicht<\/button>/';
        $this->assertSame(0, preg_match_all($markiert, $html), 'ohne Umschalten ist ueberall „ist“ gewaehlt');
        $this->assertStringContainsString('kein Start', $html);
        $this->assertStringContainsString("wire:click=\"\$set('ztAbweichung', true)\"", $html);
        $this->assertMatchesRegularExpression('/Weicht vom Plan ab\s*<span[^>]*>1<\/span>/', $html);

        // Eingeschaltet: der Knopf schaltet wieder aus, „ist nicht“ ist als gewaehlt markiert.
        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztAbweichung = true;
        $c->ztStart = ['14:00'];
        $c->ztStartNicht = true;
        $an = $this->zeitenTabelle($c);
        $this->assertStringContainsString("wire:click=\"\$set('ztAbweichung', false)\"", $an);
        $this->assertSame(1, preg_match_all($markiert, $an), 'nur am Start-Filter');

        // Erst „ist nicht“ angeklickt, noch kein Wert angehakt: der Umschalter zeigt die Wahl schon, gefiltert wird noch nicht.
        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztEndeNicht = true;
        $this->assertCount(4, $c->filteredAssignments);
        $this->assertSame([], $c->activeRowFilters);
        $this->assertSame(1, preg_match_all($markiert, $this->zeitenTabelle($c)));
        $this->assertStringContainsString('Start ist nicht', $an, 'steht am Trichter als Hinweis');
    }

    public function test_zeiten_tabelle_leer_und_mit_marken(): void
    {
        [$event, $id] = $this->zeitenWelt();
        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztStart = ['03:00'];
        $leer = $this->zeitenTabelle($c);
        $this->assertStringContainsString('Keine Einbuchungen für diese Auswahl.', $leer);
        $this->assertStringNotContainsString('openZeit(', $leer);

        $c = $this->zeitenKomponente((int) $event->id);
        $mit = $this->zeitenTabelle($c, ['nachmeldung' => [$id['da'] => '22:15']]);
        $this->assertStringContainsString('Ende gemeldet 22:15', $mit);
    }

    /** Die grosse Tabelle bekommt KEIN „ist nicht“ — der geteilte Spaltenfilter bleibt dort, wie er war. */
    public function test_spaltenfilter_ohne_nicht_schalter_bleibt_unveraendert(): void
    {
        $html = $this->rendereTeil('_column-filter', [
            'label' => 'Datum', 'prop' => 'rowDays', 'selected' => [],
            'options' => [['value' => 'a', 'label' => 'A', 'count' => 1], ['value' => 'b', 'label' => 'B', 'count' => 2]],
        ]);
        $this->assertStringContainsString('wire:model.live="rowDays"', $html);
        $this->assertStringNotContainsString('ist nicht', $html);
        $this->assertStringNotContainsString('Nicht', $html);
    }

    /** Verdrahtung in der Seite: Knopf, Umschaltung statt beider Tabellen, Teilvorlage ohne $this. */
    public function test_zeiten_ansicht_ist_in_der_seite_verdrahtet(): void
    {
        $seite = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/show.blade.php');
        $this->assertStringContainsString('wire:click="zeitenAnsichtUmschalten"', $seite);
        $this->assertStringContainsString("@include('recruiting::livewire.dispo.events._zeiten-tabelle'", $seite);
        $this->assertSame(1, substr_count($seite, '@if ($zeitenAn)'), 'eine Weiche: Zeiten-Tabelle ODER Liste und grosse Tabelle');
        $teil = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/_zeiten-tabelle.blade.php');
        $this->assertStringNotContainsString('$this->', $teil);
    }

    /**
     * Prüf-Lauf 20.12.: Der Eventzugang startet am Veranstaltungstag mit „fehlt noch“. In der Zeiten-Ansicht
     * staenden dann nur leere Zeilen — beim Oeffnen faellt der Filter weg, beim Verlassen kommt er zurueck.
     */
    public function test_zeiten_ansicht_setzt_den_stempel_filter_aus_und_stellt_ihn_wieder_her(): void
    {
        [$event, $id] = $this->zeitenWelt();
        $c = $this->dispoComponent((int) $event->id);
        $c->rowStempel = ['offen'];
        $this->assertSame([$id['fehlt']], $this->zeitenIds($c));

        $c->zeitenAnsichtUmschalten();
        $this->assertSame([], $c->rowStempel);
        $this->assertSame([$id['plan'], $id['spaet'], $id['da'], $id['fehlt']], $this->zeitenIds($c));

        $c->zeitenAnsichtUmschalten();
        $this->assertSame(['offen'], $c->rowStempel);
        $this->assertSame([$id['fehlt']], $this->zeitenIds($c));

        // In der Ansicht selbst gewaehlt: das bleibt beim Verlassen stehen.
        $c = $this->dispoComponent((int) $event->id);
        $c->rowStempel = ['offen'];
        $c->zeitenAnsichtUmschalten();
        $c->rowStempel = ['ausgecheckt'];
        $c->zeitenAnsichtUmschalten();
        $this->assertSame(['ausgecheckt'], $c->rowStempel);
    }

    /** Wer nicht stempeln kann, steht nicht in der Zeiten-Ansicht: abgesagt, zur Loeschung gemeldet, ohne Person. */
    public function test_zeiten_ansicht_ohne_abgesagte_geloeschte_und_unbesetzte(): void
    {
        [$event, $id] = $this->zeitenWelt();
        $this->einbuchung($event, ['rec_employee_id' => 906, 'declined_at' => '2026-09-30 10:00:00']);
        $this->einbuchung($event, ['rec_employee_id' => 907, 'deletion_marked_at' => '2026-09-30 10:00:00']);
        $this->einbuchung($event, ['rec_employee_id' => null, 'pnr_raw' => '999']);

        $c = $this->zeitenKomponente((int) $event->id);
        $this->assertSame([$id['plan'], $id['spaet'], $id['da'], $id['fehlt']], $this->zeitenIds($c));
        $this->assertCount(4, $c->zeitenZeilen);
    }

    /** In der Zeiten-Tabelle lassen sich auch Datum, Taetigkeit und Zustand filtern — am Desktop gibt es sonst keinen Trichter dafuer. */
    public function test_zeiten_tabelle_hat_auch_die_filter_der_grossen_tabelle(): void
    {
        [$event] = $this->zeitenWelt();
        $c = $this->zeitenKomponente((int) $event->id);
        $html = $this->zeitenTabelle($c);
        $this->assertStringContainsString('wire:model.live="rowTaetigkeiten"', $html);
        $this->assertStringContainsString('wire:model.live="rowStempel"', $html);
        $this->assertStringNotContainsString("\$set('rowStempelNicht'", $html);
        $this->assertStringNotContainsString("\$set('rowTaetigkeitenNicht'", $html);
        // Ein Einsatztag: kein Datums-Trichter (erst ab zwei Werten).
        $this->assertStringNotContainsString('wire:model.live="rowDays"', $html);
    }

    public function test_seite_schaltet_die_zeiten_ansicht_nur_bei_laufender_zeiterfassung(): void
    {
        $seite = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/show.blade.php');
        $this->assertStringContainsString('$zeitenAn = $zeitAktiv && $zeitenAnsicht;', $seite);
        $this->assertStringContainsString("'ueberhang' => \$zeitUeberhang,", $seite);
        $this->assertStringContainsString("'nachmeldung' => \$zeitNachmeldung,", $seite);
    }

    /**
     * Sebastian 20.12.2026: Haken „Zeiten erfasst nur der Teamleiter“ und der Sammel-Knopf „erledigt“ stehen erst
     * in der Zeiten-Ansicht; der Knopf „Zeiten“ ist auffaellig (gefuellt, mit Uhr). Der Name des Teamleiters am
     * Eventzugang bleibt immer sichtbar — ohne ihn kann er aus der Liste nicht einchecken.
     */
    public function test_haken_und_sammel_knopf_stehen_nur_in_der_zeiten_ansicht(): void
    {
        $seite = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/show.blade.php');

        $this->assertStringContainsString('@if ($zeitenAn && $zeitErledigbar > 0)', $seite);
        $this->assertStringNotContainsString('@if ($zeitAktiv && $zeitErledigbar > 0)', $seite);

        $haken = strpos($seite, '<span>Zeiten erfasst nur der Teamleiter</span>');
        $weiche = strrpos(substr($seite, 0, $haken), '@elseif ($zeitenAn)');
        $this->assertNotFalse($weiche, 'der Haken haengt an der Zeiten-Ansicht');
        $this->assertLessThan(700, $haken - $weiche);
        $name = strpos($seite, "_zeit-teamleiter-name'");
        $this->assertStringNotContainsString('$zeitenAn', substr($seite, $name - 200, 200), 'Namensfeld des Eventzugangs ohne Bedingung an der Ansicht');

        $this->assertStringContainsString("'Zeiten 🕒'", $seite);
        $this->assertMatchesRegularExpression('/zeitenAnsichtUmschalten"[^>]*bg-blue-600 [^>]*text-white/s', $seite);
    }

    /** Sebastian 20.12.2026: 4 Stunden nach Schichtende noch eingecheckt = „nicht ausgecheckt“, eigener Filterwert. */
    public function test_nicht_ausgecheckt_ist_ein_eigener_zustand_und_filterwert(): void
    {
        // Die echten Regeln (4 Stunden) — die Attrappe des Test-Aufbaus rechnet mit einer Stunde.
        Container::getInstance()->instance(\Platform\Recruiting\Zeit\ZeitRegeln::class, new \Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln());
        [$event, $id] = $this->zeitenWelt();
        $this->mensch(903, 'Clara', 'Vergessen');

        // Noch im Fenster (Schicht bis 22:00 Berlin, Auschecken bis 02:00): „ist da“.
        Carbon::setTestNow('2026-10-01 23:00:00');
        $c = $this->zeitenKomponente((int) $event->id);
        $this->assertSame('eingecheckt', $c->zeitenZeilen[$id['da']]['zustand']);
        $this->assertSame(['offen' => 1, 'eingecheckt' => 1, 'vergessen' => 0, 'ausgecheckt' => 2, 'erledigt' => 0], array_column($c->rowStempelOptions, 'count', 'value'));

        Carbon::setTestNow('2026-10-02 00:30:00');
        $c = $this->zeitenKomponente((int) $event->id);
        $this->assertSame('vergessen', $c->zeitenZeilen[$id['da']]['zustand']);
        $this->assertSame(['offen' => 1, 'eingecheckt' => 0, 'vergessen' => 1, 'ausgecheckt' => 2, 'erledigt' => 0], array_column($c->rowStempelOptions, 'count', 'value'));
        $html = $this->zeitenTabelle($c);
        $this->assertMatchesRegularExpression('/Vergessen, Clara.*?nicht ausgecheckt/s', preg_replace('/\s+/', ' ', strip_tags($html)));
        // „ist da“ steht nur noch als Auswahlwert im Filter (mit 0), an keiner Zeile.
        $this->assertSame(1, substr_count($html, 'font-medium text-red-700'));
        $this->assertSame(0, substr_count($html, 'text-xs text-green-700'));

        $c = $this->zeitenKomponente((int) $event->id);
        $c->rowStempel = ['vergessen'];
        $this->assertSame([$id['da']], $this->zeitenIds($c));
        $this->assertSame([['prop' => 'rowStempel', 'value' => 'vergessen', 'label' => 'Stempel: nicht ausgecheckt']], $c->activeRowFilters);
        $c = $this->zeitenKomponente((int) $event->id);
        $c->rowStempel = ['eingecheckt'];
        $this->assertSame([], $this->zeitenIds($c), '„ist da“ zeigt die Vergessenen nicht mehr');

        // Auch in der grossen Tabelle: derselbe Filter, und an der Stempel-Zelle steht es dabei.
        $c = $this->dispoComponent((int) $event->id);
        $c->rowStempel = ['vergessen'];
        $this->assertSame([$id['da']], $this->zeitenIds($c));
        $this->assertSame([$id['da'] => true], $c->zeitVergessen);
        $seite = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/show.blade.php');
        $this->assertSame(2, substr_count($seite, "'vergessen' => isset(\$zeitVergessen[(int) \$assignment->id])"));
        $zelle = $this->rendereTeil('_stempel-zelle', [
            'assignment' => $c->filteredAssignments->first(), 'eventOnly' => false, 'vergessen' => true,
            'zelle' => ['zustand' => 'eingecheckt', 'text' => 'eingecheckt 14:00', 'verspaetung' => 0, 'gesperrt' => false],
        ]);
        $this->assertStringContainsString('nicht ausgecheckt', $zelle);
        $ohne = $this->rendereTeil('_stempel-zelle', [
            'assignment' => $c->filteredAssignments->first(), 'eventOnly' => false,
            'zelle' => ['zustand' => 'eingecheckt', 'text' => 'eingecheckt 14:00', 'verspaetung' => 0, 'gesperrt' => false],
        ]);
        $this->assertStringNotContainsString('nicht ausgecheckt', $ohne);

        // Schalter aus: nichts.
        $this->schalter->an = false;
        $this->assertSame([], $this->dispoComponent((int) $event->id)->zeitVergessen);
    }

    /** Markus 21.12.2026 (ueber 10 Stunden) + Summe der Stunden unter der Tabelle. */
    public function test_zeiten_ansicht_markiert_ueber_zehn_stunden_und_zeigt_die_summe(): void
    {
        [$event, $id] = $this->zeitenWelt();
        // Noch jemand mit 14:00–01:00 = 11 Std. anwesend, 45 Min Pause = 10:15.
        $lang = $this->einbuchung($event, ['rec_employee_id' => 908, 'taetigkeit' => 'Bar']);
        $this->eintrag($lang, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 23:00:00']);
        $this->mensch(908, 'Lars', 'Lang');

        $c = $this->zeitenKomponente((int) $event->id);
        $this->assertSame(1, $c->zeitenUeberZehn);
        // plan 7:30 + spaet 7:00 + lang 10:15 = 24:45; wer nicht ausgecheckt ist, zaehlt nicht.
        $this->assertSame('24:45', $c->zeitenSumme);
        $html = $this->zeitenTabelle($c);
        $this->assertSame(1, substr_count($html, 'data-ueber-zehn'));
        $this->assertMatchesRegularExpression('/data-ueber-zehn[^>]*>10:15</', $html);
        $this->assertMatchesRegularExpression('/Über 10 Stunden\s*<span[^>]*>1<\/span>/', $html);
        $this->assertStringContainsString("wire:click=\"\$set('ztUeberZehn', true)\"", $html);
        $this->assertMatchesRegularExpression('/Summe.*?24:45/s', strip_tags($html));

        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztUeberZehn = true;
        $this->assertSame([(int) $lang->id], $this->zeitenIds($c));
        $this->assertSame('10:15', $c->zeitenSumme, 'die Summe gilt fuer die angezeigten Zeilen');
        $this->assertSame(1, $c->zeitenUeberZehn);
        $this->assertSame([['prop' => 'ztUeberZehn', 'value' => '1', 'label' => 'Über 10 Stunden']], $c->activeRowFilters);
        $this->assertStringContainsString("wire:click=\"\$set('ztUeberZehn', false)\"", $this->zeitenTabelle($c));
        $c->removeRowFilter('ztUeberZehn', '1');
        $this->assertFalse($c->ztUeberZehn);

        $c = $this->zeitenKomponente((int) $event->id);
        $c->ztUeberZehn = true;
        $c->resetRowFilters();
        $this->assertFalse($c->ztUeberZehn);
        $c->ztUeberZehn = true;
        $c->zeitenAnsichtUmschalten();
        $this->assertFalse($c->ztUeberZehn);

        // Ohne Ansicht: nichts.
        $c = $this->dispoComponent((int) $event->id);
        $c->ztUeberZehn = true;
        $this->assertCount(6, $c->filteredAssignments);
        $this->assertSame(0, $c->zeitenUeberZehn);
        $this->assertSame('0:00', $c->zeitenSumme);

        // Niemand ausgecheckt: Summe 0:00, keine Marke.
        $leer = $this->event();
        $this->einbuchung($leer, ['rec_employee_id' => 909]);
        $c = $this->zeitenKomponente((int) $leer->id);
        $this->assertSame('0:00', $c->zeitenSumme);
        $this->assertSame(0, substr_count($this->zeitenTabelle($c), 'data-ueber-zehn'));
    }

    public function test_seite_reicht_summe_und_ueber_zehn_an_die_zeiten_tabelle(): void
    {
        $seite = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/show.blade.php');
        $this->assertStringContainsString("'ueberZehn' => \$this->zeitenUeberZehn,", $seite);
        $this->assertStringContainsString("'summe' => \$this->zeitenSumme,", $seite);
    }
}

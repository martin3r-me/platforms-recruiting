<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Models\RecZeitNachmeldung;
use Platform\Recruiting\Services\Zas\Dispo\DispoAccess;
use Platform\Recruiting\Services\Zas\Dispo\ZasZeitenExport;
use Platform\Recruiting\Services\Zeit\DispoZeiten;
use Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln;
use Platform\Recruiting\Services\Zeit\ZeitNachmelden;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Zeit\Stempeluhr;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitRegeln;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Nachgemeldetes Ende freigeben (Markus 16.12.2026: „die Freigabe erfolgt dann durch den Projektleiter … im HCM“).
 * Der Projektleiter uebernimmt die Angabe des Mitarbeiters oder traegt selbst ein Gehen ein; erst dann zaehlt
 * die Zeit. Dienst und echte Show-Komponente, alles echt in SQLite.
 * Schicht 14:00–22:00 Ortszeit am 01.10., eingecheckt 14:00, nachgemeldet am 02.10. um 09:40: Ende 22:07.
 */
class ZeitNachmeldenFreigabeTest extends ZeitTestCase
{
    private object $schalter;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!Capsule::schema()->hasTable('rec_employees')) {
            Capsule::schema()->create('rec_employees', function ($t) {
                $t->id();
                $t->string('first_name')->nullable();
                $t->string('last_name')->nullable();
                $t->softDeletes();
                $t->timestamps();
            });
        }
        if (!Capsule::schema()->hasTable('rec_applicant_settings')) {
            (require dirname(__DIR__, 2) . '/database/migrations/2026_02_09_000008_create_rec_applicant_settings_table.php')->up();
        }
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
        Capsule::table('rec_employees')->delete();
        Carbon::setTestNow('2026-10-01 12:00:00'); // 14:00 Ortszeit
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
        $auth = new class implements \Illuminate\Contracts\Auth\Factory {
            public function guard($name = null)
            {
                return $this;
            }

            public function shouldUse($name)
            {
            }

            public function user(): object
            {
                return (object) ['id' => 7, 'name' => 'Sebastian Test', 'email' => 'sebastian@test.de'];
            }

            public function id(): int
            {
                return 7;
            }
        };
        Container::getInstance()->instance('auth', $auth);
        Container::getInstance()->instance(\Illuminate\Contracts\Auth\Factory::class, $auth);
        DispoAccess::flush();
        $this->eigenerSchalter(true);
    }

    protected function tearDown(): void
    {
        DispoAccess::flush();
        $c = Container::getInstance();
        $c->forgetInstance(ZeitSchalter::class);
        unset($c[ZeitSchalter::class]);
        $c->forgetInstance('auth');
        $c->forgetInstance(\Illuminate\Contracts\Auth\Factory::class);
        unset($c['auth']);
        parent::tearDown();
    }

    private function eigenerSchalter(bool $an): void
    {
        Capsule::table('rec_applicant_settings')->delete();
        Capsule::table('rec_applicant_settings')->insert([
            'team_id' => self::TEAM,
            'settings' => json_encode([ZeitNachmelden::SETTING_AKTIV => $an]),
        ]);
    }

    private function nachmelden(): ZeitNachmelden
    {
        return new ZeitNachmelden($this->schalter);
    }

    private function zeiten(?ZeitRegeln $regeln = null): DispoZeiten
    {
        $regeln ??= $this->regeln();

        return new DispoZeiten(new Stempeluhr($regeln), $this->schalter, $regeln, null, $this->nachmelden());
    }

    private function eintrag(RecDispoAssignment $a): ?ZeitEintrag
    {
        return ZeitEintrag::finde('rec_employee', (int) $a->rec_employee_id, 'rec_dispo_assignment', (int) $a->id);
    }

    private function meldung(RecDispoAssignment $a): ?RecZeitNachmeldung
    {
        return RecZeitNachmeldung::query()->where('rec_dispo_assignment_id', $a->id)->first();
    }

    /**
     * Eingecheckt 14:00, Auschecken vergessen, am naechsten Morgen 09:40 Ende 22:07 nachgemeldet.
     * Danach ist es 10:00 (der Projektleiter schaut drauf).
     *
     * @return array{0:RecDispoEvent,1:RecDispoAssignment}
     */
    private function nachgemeldet(int $person = 941, ?RecDispoEvent $event = null, string $ende = '2026-10-01 22:07'): array
    {
        Carbon::setTestNow('2026-10-01 12:00:00');
        $event ??= $this->event();
        $a = $this->assignment($event, ['rec_employee_id' => $person, 'von' => '14:00', 'bis' => '22:00']);
        $this->assertSame('ok', $this->zeiten()->jetztKommen($a, $this->akteur()));
        $jetzt = CarbonImmutable::parse('2026-10-02 09:40', 'Europe/Berlin');
        $this->assertSame('ok', $this->nachmelden()->melden(
            $this->eintrag($a), $a, $this->akteur('rec_employee', $person, 'Erika Muster'),
            CarbonImmutable::parse($ende, 'Europe/Berlin'), $jetzt,
        ));
        Carbon::setTestNow(Carbon::parse('2026-10-02 10:00', 'Europe/Berlin'));

        return [$event, $a];
    }

    private function gehenOrt(RecDispoAssignment $a): ?string
    {
        return $this->eintrag($a)->gehen_at?->setTimezone('Europe/Berlin')->format('Y-m-d H:i');
    }

    public function test_fenster_zeigt_die_offene_nachmeldung(): void
    {
        [, $a] = $this->nachgemeldet();

        $f = $this->zeiten()->fenster($a, true);
        $this->assertSame(['gemeldet' => '02.10. um 09:40', 'gehen' => '01.10.2026 22:07', 'uhrzeit' => '22:07'], $f['nachmeldung']);
        $this->assertNull($this->zeiten()->fenster($a, false)['nachmeldung'], 'der Schnappschuss braucht sie nicht');

        $zeilen = array_values(array_filter($f['verlauf'], fn ($v) => $v['feld'] === 'Ende nachgemeldet'));
        $this->assertCount(1, $zeilen);
        $this->assertSame(['Erika Muster', '01.10.2026 22:07', 'nachgemeldet'], [$zeilen[0]['wer'], $zeilen[0]['neu'], $zeilen[0]['art']]);
    }

    public function test_uebernehmen_setzt_gehen_gerundet_mit_grund_und_verlauf(): void
    {
        [, $a] = $this->nachgemeldet();
        $echt = new RheingedeckZeitRegeln();

        $this->assertSame('ok', $this->zeiten($echt)->nachmeldungUebernehmen($a, $this->akteur('user', 7, 'Paula Projekt')));

        $this->assertSame('2026-10-01 22:00', $this->gehenOrt($a), 'gerundet wie jede Zeit: 22:07 liegt naeher an 22:00');
        $this->assertSame($echt->runde(CarbonImmutable::parse('2026-10-01 22:07', 'Europe/Berlin'))->getTimestamp(), $this->eintrag($a)->gehen_at->getTimestamp());
        $v = ZeitVerlauf::query()->where('rec_zeit_eintrag_id', $this->eintrag($a)->id)->where('feld', 'gehen_at')->sole();
        $this->assertSame([Stempeluhr::ART_KORREKTUR, 'vom Mitarbeiter nachgemeldet', 'Paula Projekt'], [$v->art, $v->grund, $v->akteur_name]);

        $n = $this->meldung($a);
        $this->assertSame(RecZeitNachmeldung::UEBERNOMMEN, $n->entscheidung);
        $this->assertSame('Paula Projekt', $n->entschieden_von);
        $this->assertSame('2026-10-02 10:00', $n->entschieden_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
        $this->assertNull($this->zeiten()->fenster($a, true)['nachmeldung']);
        $this->assertSame([], $this->nachmelden()->fuerEvent((int) $a->rec_dispo_event_id));
    }

    public function test_uebernehmen_ohne_nachmeldung_aendert_nichts(): void
    {
        $a = $this->assignment($this->event(), ['rec_employee_id' => 941, 'von' => '14:00', 'bis' => '22:00']);
        $this->zeiten()->jetztKommen($a, $this->akteur());

        $this->assertSame('keine', $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur()));
        $this->assertNull($this->eintrag($a)->gehen_at);
    }

    public function test_handeingabe_ersetzt_offene_nachmeldung(): void
    {
        [, $a] = $this->nachgemeldet();

        $this->assertSame('ok', $this->zeiten()->korrigieren($a, $this->akteur('user', 7, 'Paula Projekt'), ['gehen_at' => '2026-10-01 19:30:00'], 'laut Teamleiter'));

        $this->assertSame('2026-10-01 21:30', $this->gehenOrt($a), 'es gilt die Eingabe des Projektleiters');
        $n = $this->meldung($a);
        $this->assertSame([RecZeitNachmeldung::ERSETZT, 'Paula Projekt'], [$n->entscheidung, $n->entschieden_von]);
        $this->assertNull($this->zeiten()->fenster($a, true)['nachmeldung']);
        $v = ZeitVerlauf::query()->where('art', ZeitNachmelden::ART)->orderByDesc('id')->first();
        $this->assertSame(['01.10.2026 22:07', null, 'Paula Projekt'], [$v->alt, $v->neu, $v->akteur_name]);
    }

    public function test_jetzt_gehen_ersetzt_offene_nachmeldung(): void
    {
        [, $a] = $this->nachgemeldet();

        $this->assertSame('ok', $this->zeiten()->jetztGehen($a, $this->akteur()));

        $this->assertSame(RecZeitNachmeldung::ERSETZT, $this->meldung($a)->entscheidung);
    }

    /** Nur die Bemerkung geaendert: die Zeit ist weiter offen, die Nachmeldung wartet weiter. */
    public function test_korrektur_ohne_gehen_laesst_die_nachmeldung_offen(): void
    {
        [, $a] = $this->nachgemeldet();

        $this->assertSame('ok', $this->zeiten()->korrigieren($a, $this->akteur(), ['bemerkung' => 'kam mit dem Bus'], 'Notiz'));

        $this->assertTrue($this->meldung($a)->offen());
        $this->assertNotNull($this->zeiten()->fenster($a, true)['nachmeldung']);
    }

    /** Kommen geleert: es gibt keine Zeit mehr, zu der ein Ende passen wuerde. */
    public function test_geleertes_kommen_ersetzt_die_nachmeldung(): void
    {
        [, $a] = $this->nachgemeldet();

        $this->assertSame('ok', $this->zeiten()->korrigieren($a, $this->akteur(), ['kommen_at' => null], 'war nicht da'));

        $this->assertSame(RecZeitNachmeldung::ERSETZT, $this->meldung($a)->entscheidung);
    }

    public function test_uebernehmen_bei_gesperrter_zeit_aendert_nichts(): void
    {
        [, $a] = $this->nachgemeldet();
        Capsule::table('rec_zeit_eintraege')->where('id', $this->eintrag($a)->id)->update(['gesperrt_at' => '2026-10-02 07:00:00']);

        $this->assertSame('gesperrt', $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur()));

        $this->assertNull($this->eintrag($a)->gehen_at);
        $this->assertTrue($this->meldung($a)->offen());
    }

    /** Der Projektleiter hat das Kommen inzwischen hinter das gemeldete Ende gelegt: nichts wird geschrieben. */
    public function test_uebernehmen_mit_ende_vor_dem_kommen_aendert_nichts(): void
    {
        [, $a] = $this->nachgemeldet();
        $this->assertSame('ok', $this->zeiten()->korrigieren($a, $this->akteur(), ['kommen_at' => '2026-10-01 21:00:00'], 'spaeter gekommen'));

        $this->assertSame('ungueltig', $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur()));

        $this->assertNull($this->eintrag($a)->gehen_at);
        $this->assertTrue($this->meldung($a)->offen());
    }

    public function test_nach_uebernahme_laesst_sich_erledigen(): void
    {
        [, $a] = $this->nachgemeldet();
        $this->assertSame('nicht_ausgecheckt', $this->zeiten()->erledigt($a, $this->akteur()));

        $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur());

        $this->assertSame('ok', $this->zeiten()->erledigt($a, $this->akteur()));
        $this->assertNotNull($this->eintrag($a)->gesperrt_at);
    }

    /** Solange nicht freigegeben ist, geht nichts an ZAS — und ohne „Gehen“ rechnet auch der Vorschuss nicht. */
    public function test_vor_freigabe_keine_zas_zeile(): void
    {
        [, $a] = $this->nachgemeldet();

        $e = $this->eintrag($a);
        $this->assertNull($e->gehen_at);
        $this->assertNull($e->gesperrt_at);
        $this->assertSame(0, $this->zeiten()->alleErledigt([$a], $this->akteur()));
        $this->assertSame([], (new ZasZeitenExport())->ermitteln());
    }

    public function test_fuer_event_liefert_nur_offene_der_aktuellen_person(): void
    {
        [$event, $a1] = $this->nachgemeldet(941);
        [, $a2] = $this->nachgemeldet(942, $event, '2026-10-01 23:30');
        [, $a3] = $this->nachgemeldet(943, $event);
        [, $fremd] = $this->nachgemeldet(944);

        $this->assertSame([(int) $a1->id => '22:07', (int) $a2->id => '23:30', (int) $a3->id => '22:07'], $this->nachmelden()->fuerEvent((int) $event->id));

        $this->zeiten()->nachmeldungUebernehmen($a1, $this->akteur());
        // Die Zeile haengt inzwischen an jemand anderem: dessen Zeile bekommt keinen fremden Hinweis.
        $a3->forceFill(['rec_employee_id' => 999])->save();

        $this->assertSame([(int) $a2->id => '23:30'], $this->nachmelden()->fuerEvent((int) $event->id));
        $this->assertNull($this->zeiten()->fenster($a3->fresh(), true)['nachmeldung']);
        $this->assertSame('keine', $this->zeiten()->nachmeldungUebernehmen($a3->fresh(), $this->akteur()));
        $this->assertSame([(int) $fremd->id => '22:07'], $this->nachmelden()->fuerEvent((int) $fremd->rec_dispo_event_id));
    }

    public function test_schalter_aus_fenster_ohne_nachmeldung(): void
    {
        [$event, $a] = $this->nachgemeldet();
        $this->eigenerSchalter(false);

        $this->assertNull($this->zeiten()->fenster($a, true)['nachmeldung']);
        $this->assertSame([], $this->nachmelden()->fuerEvent((int) $event->id));
        $this->assertSame('aus', $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur()));
        $this->assertNull($this->eintrag($a)->gehen_at);
        $this->assertTrue($this->meldung($a)->offen());
    }

    public function test_hinweis_ueber_der_tabelle(): void
    {
        $this->assertNull(ZeitNachmelden::hinweis(0));
        $this->assertSame('1 nachgemeldete Zeit wartet auf Freigabe – die Veranstaltung ist noch nicht abgeschlossen.', ZeitNachmelden::hinweis(1));
        $this->assertSame('3 nachgemeldete Zeiten warten auf Freigabe – die Veranstaltung ist noch nicht abgeschlossen.', ZeitNachmelden::hinweis(3));
    }

    public function test_komponente_uebernimmt_die_nachmeldung(): void
    {
        [$event, $a] = $this->nachgemeldet();
        $c = $this->dispoComponent((int) $event->id);
        $this->assertSame([(int) $a->id => '22:07'], $c->zeitNachmeldungen);

        // Ohne offenes Fenster passiert nichts.
        $c->nachmeldungUebernehmen();
        $this->assertNull($this->eintrag($a)->gehen_at);

        $c->openZeit((int) $a->id);
        $this->assertSame('22:07', $c->zeitFenster['nachmeldung']['uhrzeit']);
        $c->nachmeldungUebernehmen($c->zeitFenster['nachmeldung']['gehen']);

        $this->assertSame('2026-10-01 22:07', $this->gehenOrt($a));
        $this->assertSame([RecZeitNachmeldung::UEBERNOMMEN, 'Sebastian Test'], [$this->meldung($a)->entscheidung, $this->meldung($a)->entschieden_von]);
        $this->assertNull($c->zeitMeldung);
        $this->assertNull($c->zeitFenster['nachmeldung']);
        $this->assertSame([], $c->zeitNachmeldungen);
        $this->assertStringStartsWith('2026-10-01T22:07', (string) $c->zeitGehen, 'das Formular zeigt die uebernommene Zeit');
    }

    public function test_komponente_meldet_wenn_nichts_zu_uebernehmen_ist(): void
    {
        [$event, $a] = $this->nachgemeldet();
        $c = $this->dispoComponent((int) $event->id);
        $c->openZeit((int) $a->id);
        // Ein Kollege hat in der Zwischenzeit schon uebernommen.
        $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur());

        $c->nachmeldungUebernehmen();

        $this->assertSame('Dazu gibt es keine offene Nachmeldung mehr.', $c->zeitMeldung);
    }

    public function test_komponente_bei_schalter_aus_zeigt_und_tut_nichts(): void
    {
        [$event, $a] = $this->nachgemeldet();
        $this->eigenerSchalter(false);
        $c = $this->dispoComponent((int) $event->id);
        $c->openZeit((int) $a->id);

        $this->assertSame([], $c->zeitNachmeldungen);
        $this->assertNull($c->zeitFenster['nachmeldung']);
        $c->nachmeldungUebernehmen();
        $this->assertNull($this->eintrag($a)->gehen_at);
    }

    public function test_ansichten_zeigen_kasten_zeichen_und_hinweis(): void
    {
        $basis = dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/';
        $fenster = file_get_contents($basis . '_zeit-fenster.blade.php');
        foreach (["wire:click=\"nachmeldungUebernehmen('{{ \$zn['gehen'] }}')\"", "\$zf['nachmeldung']", 'Ende vom Mitarbeiter nachgemeldet', 'So übernehmen', 'Oder oben selbst „Gehen“ eintragen und speichern.'] as $teil) {
            $this->assertStringContainsString($teil, $fenster);
        }
        $this->assertStringContainsString('Ende gemeldet {{ $nachgemeldet }}', file_get_contents($basis . '_stempel-zelle.blade.php'));
        $show = file_get_contents($basis . 'show.blade.php');
        $this->assertSame(2, substr_count($show, "'nachgemeldet' => \$zeitNachmeldung[(int) \$assignment->id] ?? null"));
        $this->assertStringContainsString('ZeitNachmelden::hinweis(count($zeitNachmeldung))', $show);
    }
    // ---- Funde des Pruef-Laufs 17.12.2026 ----

    /** ZAS schreibt die Zeile auf die andere Anstellung derselben Person um (RG → MA): die Nachmeldung zieht mit. */
    public function test_personenwechsel_laesst_die_nachmeldung_nicht_haengen(): void
    {
        [$event, $a] = $this->nachgemeldet(941);
        $this->assertSame('ok', (new Stempeluhr($this->regeln()))->personUmschreiben('rec_dispo_assignment', (int) $a->id, 'rec_employee', 941, 950, $this->akteur('system', 0, 'ZAS-Import')));
        $a->forceFill(['rec_employee_id' => 950])->save();
        $a = $a->fresh();

        $this->assertSame([(int) $a->id => '22:07'], $this->nachmelden()->fuerEvent((int) $event->id));
        $this->assertSame('22:07', $this->zeiten()->fenster($a, true)['nachmeldung']['uhrzeit']);
        $this->assertSame('ok', $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur()));
        $this->assertSame('2026-10-01 22:07', $this->gehenOrt($a));
        $this->assertSame(RecZeitNachmeldung::UEBERNOMMEN, RecZeitNachmeldung::query()->sole()->entscheidung);
    }

    /** Der Mitarbeiter hat seine Angabe geaendert, waehrend das Fenster offen war: uebernommen wird nur, was der Projektleiter gesehen hat. */
    public function test_geaenderte_angabe_wird_nicht_blind_uebernommen(): void
    {
        [, $a] = $this->nachgemeldet();
        $gesehen = $this->zeiten()->fenster($a, true)['nachmeldung']['gehen'];
        $this->assertSame('ok', $this->nachmelden()->melden(
            $this->eintrag($a), $a, $this->akteur('rec_employee', 941, 'Erika Muster'),
            CarbonImmutable::parse('2026-10-02 05:45', 'Europe/Berlin'), CarbonImmutable::parse('2026-10-02 10:00', 'Europe/Berlin'),
        ));

        $this->assertSame('geaendert', $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur(), $gesehen));
        $this->assertNull($this->eintrag($a)->gehen_at);
        $this->assertTrue($this->meldung($a)->offen());

        $this->assertSame('ok', $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur(), '02.10.2026 05:45'));
        $this->assertSame('2026-10-02 05:45', $this->gehenOrt($a));
    }

    public function test_komponente_meldet_die_geaenderte_angabe(): void
    {
        [$event, $a] = $this->nachgemeldet();
        $c = $this->dispoComponent((int) $event->id);
        $c->openZeit((int) $a->id);
        $gesehen = $c->zeitFenster['nachmeldung']['gehen'];
        $this->nachmelden()->melden(
            $this->eintrag($a), $a, $this->akteur('rec_employee', 941, 'Erika Muster'),
            CarbonImmutable::parse('2026-10-02 05:45', 'Europe/Berlin'), CarbonImmutable::parse('2026-10-02 10:00', 'Europe/Berlin'),
        );

        $c->nachmeldungUebernehmen($gesehen);

        $this->assertNull($this->eintrag($a)->gehen_at);
        $this->assertSame('Der Mitarbeiter hat seine Angabe inzwischen geändert – bitte neu prüfen.', $c->zeitMeldung);
        $this->assertSame('02.10.2026 05:45', $c->zeitFenster['nachmeldung']['gehen'], 'das Fenster zeigt die neue Angabe');
    }

    /** Es gibt inzwischen ein echtes Gehen (z. B. selbst ausgecheckt, weil die Schicht verlaengert wurde): die alte Angabe darf es nicht ueberschreiben. */
    public function test_vorhandenes_gehen_wird_nie_von_einer_alten_angabe_ueberschrieben(): void
    {
        [$event, $a] = $this->nachgemeldet();
        Capsule::table('rec_zeit_eintraege')->where('id', $this->eintrag($a)->id)->update(['gehen_at' => '2026-10-02 08:00:00']);

        $this->assertSame([], $this->nachmelden()->fuerEvent((int) $event->id));
        $this->assertNull($this->zeiten()->fenster($a, true)['nachmeldung']);
        $this->assertSame('keine', $this->zeiten()->nachmeldungUebernehmen($a, $this->akteur()));
        $this->assertSame('2026-10-02 10:00', $this->gehenOrt($a));
    }

    /** Markus 16.12.2026: Freigabe „durch den Projektleiter … im HCM nicht durch den Teamleiter“. */
    public function test_eventzugang_kann_nicht_uebernehmen(): void
    {
        [$event, $a] = $this->nachgemeldet();
        $ref = new \ReflectionProperty(DispoAccess::class, 'memo');
        $ref->setAccessible(true);
        $ref->setValue(null, [DispoAccess::SETTING_EVENT_ONLY => ['sebastian@test.de']]);
        $c = $this->dispoComponent((int) $event->id);
        $c->openZeit((int) $a->id);
        $c->zeitTeamleiter = 'Tina Teamleitung';
        $c->zeitTeamleiterFrei = true;

        $c->nachmeldungUebernehmen($c->zeitFenster['nachmeldung']['gehen']);

        $this->assertNull($this->eintrag($a)->gehen_at);
        $this->assertTrue($this->meldung($a)->offen());
        $this->assertSame('Nachgemeldete Zeiten gibt die Projektleitung mit eigener Anmeldung frei.', $c->zeitMeldung);

        $fenster = file_get_contents(dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/_zeit-fenster.blade.php');
        $this->assertStringContainsString('@if (!$zfNurLesen && !$eventOnly)', $fenster);
        $this->assertStringContainsString('Die Freigabe macht die Projektleitung mit eigener Anmeldung.', $fenster);
    }
}

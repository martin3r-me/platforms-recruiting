<?php

namespace Platform\Recruiting\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Livewire\HrDesk\Index;
use Platform\Recruiting\Livewire\HrDesk\Mitarbeiter;
use Platform\Recruiting\Services\HrKontoAktionen;
use Platform\Recruiting\Services\HrMitarbeiterListen;
use Platform\Recruiting\Support\HrAktionErgebnis;

final class HrDeskMitarbeiterTest extends TestCase
{
    use HrBereichHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hrWeltAufbauen();
        $c = Container::getInstance();
        $c->instance(HrKontoAktionen::class, new HrKontoAktionen($this->portalAuth()));
        $c->instance(HrMitarbeiterListen::class, new HrMitarbeiterListen($this->portalAuth()));
    }

    protected function tearDown(): void
    {
        $c = Container::getInstance();
        $c->forgetInstance(HrKontoAktionen::class);
        $c->forgetInstance(HrMitarbeiterListen::class);
        $c->forgetInstance(\Livewire\Mechanisms\DataStore::class);
        $this->hrWeltAbbauen();
        parent::tearDown();
    }

    private function mitAntrag(int $team = 7, string $alt = '+4915111111111'): int
    {
        $akte = $this->akte(['team_id' => $team, 'phone' => $alt]);

        return $this->person(['team_id' => $team, 'wechsel_neue_nummer' => '+4917098765432', 'wechsel_beantragt_at' => '2026-10-12 09:00:00',
            'wechsel_wirksam_ab' => '2026-10-13 09:00:00', 'wechsel_quelle' => 'notfall'], $akte);
    }

    /** Review Focus 2: $wire.set('aktionPersonId', …) wirft — weil die Properties #[Locked] sind. */
    public function test_aktionskontext_ist_gegen_wire_set_gesperrt(): void
    {
        foreach (['aktion', 'aktionPersonId', 'aktionEmployeeId', 'aktionBezug', 'erwartetBeantragtAt', 'aktionWarnung', 'modalFehler', 'meldung', 'meldungStufe'] as $name) {
            $attribute = (new \ReflectionProperty(Mitarbeiter::class, $name))->getAttributes(Locked::class);
            $this->assertCount(1, $attribute, "{$name} ist nicht #[Locked]");
        }
        $this->assertCount(0, (new \ReflectionProperty(Mitarbeiter::class, 'notiz'))->getAttributes(Locked::class), 'die Notiz tippt HR');
    }

    /** Review Focus 2: Methoden-Parameter sind Eingabe — die Scope-Pruefung greift. */
    public function test_oeffne_mit_person_aus_fremdem_team_meldet_nicht_gefunden(): void
    {
        $fremd = $this->mitAntrag(8);
        $c = new Mitarbeiter();

        $c->oeffne('stoppen', $fremd);

        $this->assertFalse($c->modalOffen);
        $this->assertNull($c->aktionPersonId);
        $this->assertSame(HrKontoAktionen::NICHT_GEFUNDEN, $c->meldung);
        $this->assertSame(HrAktionErgebnis::FEHLER, $c->meldungStufe);
    }

    public function test_unbekannte_aktion_oeffnet_nichts_und_bestaetige_ohne_modal_tut_nichts(): void
    {
        $id = $this->mitAntrag();
        $c = new Mitarbeiter();

        $c->oeffne('loeschen', $id);
        $this->assertFalse($c->modalOffen);

        $c->notiz = 'Eine ausreichend lange Notiz';
        $c->bestaetige();
        $this->assertCount(0, $this->vermerke());
    }

    public function test_freigeben_merkt_das_gesehene_beantragt_at_und_wirkt(): void
    {
        $id = $this->mitAntrag();
        $c = new Mitarbeiter();

        $c->oeffne('freigeben', $id);

        $this->assertTrue($c->modalOffen);
        $this->assertSame('2026-10-12 09:00:00', $c->erwartetBeantragtAt);
        $this->assertStringContainsString('…5432', $c->aktionWarnung);

        $c->notiz = 'Telefonat mit Ausweis-Abgleich.';
        $c->bestaetige();

        $this->assertFalse($c->modalOffen);
        $this->assertSame(HrAktionErgebnis::OK, $c->meldungStufe);
        $this->assertSame('+4917098765432', $this->personZeile($id)->phone);
        $this->assertSame('', $c->notiz, 'Notiz nach Erfolg geleert');
    }

    public function test_zwischenzeitlich_neu_gestellter_antrag_wird_nicht_freigegeben(): void
    {
        $id = $this->mitAntrag();
        $c = new Mitarbeiter();
        $c->oeffne('freigeben', $id);
        DB::table('rec_persons')->where('id', $id)->update(['wechsel_beantragt_at' => '2026-10-12 09:30:00', 'wechsel_neue_nummer' => '+4917011111111']);

        $c->notiz = 'Telefonat mit Ausweis-Abgleich.';
        $c->bestaetige();

        $this->assertSame(HrAktionErgebnis::HINWEIS, $c->meldungStufe);
        $this->assertSame('+4915111111111', $this->personZeile($id)->phone);
    }

    public function test_fehler_haelt_das_modal_offen(): void
    {
        $id = $this->mitAntrag();
        $c = new Mitarbeiter();
        $c->oeffne('stoppen', $id);

        $c->notiz = 'kurz';
        $c->bestaetige();

        $this->assertTrue($c->modalOffen);
        $this->assertStringContainsString('mindestens 5 Zeichen', $c->modalFehler);
        $this->assertCount(0, $this->vermerke());
    }

    public function test_portal_entsperren_ueber_die_akte_ohne_person(): void
    {
        Container::getInstance()->instance(\Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver::class, new class extends \Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver {
            public function __construct() {}
            public function groupFor(int $employeeId): array { return [$employeeId]; }
        });
        $akte = $this->akte(['portal_locked_at' => '2026-10-10 16:00:00']);
        $c = new Mitarbeiter();

        $c->oeffne('portal_entsperren', null, $akte->id);
        $c->notiz = 'Dispo hat Rückmeldung bekommen.';
        $c->bestaetige();

        $this->assertSame(HrAktionErgebnis::OK, $c->meldungStufe);
        $this->assertNull(DB::table('rec_employees')->where('id', $akte->id)->value('portal_locked_at'));
        Container::getInstance()->forgetInstance(\Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver::class);
    }

    public function test_seiten_zu_je_50_und_zahlen_je_unterreiter(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->person(['locked_at' => now()], $this->akte());
        }
        $c = new Mitarbeiter();
        $c->zeigeListe('gesperrt');

        $zeilen = $c->gesperrt();
        $this->assertCount(60, $zeilen);
        $this->assertCount(50, $c->seitenZeilen($zeilen));
        $this->assertSame(2, $c->seitenAnzahl($zeilen));
        $c->blaettern(2);
        $this->assertCount(10, $c->seitenZeilen($zeilen));
        $this->assertSame(60, $c->zahlen()['gesperrt']);

        $c->zeigeListe('quatsch');
        $this->assertSame('antraege', $c->liste);
        $this->assertSame(1, $c->seite);
    }

    /** Sebastian 21.12.2026: die App-Meldungen stehen als eigener Reiter hier, nicht mehr in den Einstellungen. */
    public function test_app_meldungen_als_eigener_reiter_mit_zahl_suche_und_nur_eigenes_team(): void
    {
        $this->assertSame('App-Meldungen', Mitarbeiter::LISTEN['app']);
        $this->assertSame('Konto-Überblick', Mitarbeiter::LISTEN['pilot']);
        $this->assertSame(0, (new Mitarbeiter())->zahlen()['app'], 'ohne die Tabellen: leer statt Fehler');
        Mitarbeiter::zaehlerVergessen(7);

        (require dirname(__DIR__, 2) . '/database/migrations/2026_12_17_000004_create_rec_portal_app_tables.php')->up();
        $eigene = $this->akte(['team_id' => 7, 'first_name' => 'Erika', 'last_name' => 'Muster']);
        $fremde = $this->akte(['team_id' => 8, 'first_name' => 'Fremd', 'last_name' => 'Team']);
        $zeile = fn (int $team, int $akte, string $am) => ['team_id' => $team, 'rec_employee_id' => $akte, 'grund' => 'finde_nicht', 'geraet' => 'iphone', 'created_at' => $am];
        DB::table('rec_portal_app_meldungen')->insert([
            $zeile(7, (int) $eigene->id, '2026-12-20 09:00:00'),
            $zeile(7, (int) $eigene->id, '2026-12-21 09:00:00'),
            $zeile(8, (int) $fremde->id, '2026-12-21 10:00:00'),
        ]);

        $c = new Mitarbeiter();
        $c->zeigeListe('app');
        $this->assertSame('app', $c->liste);
        $liste = $c->appMeldungen();
        $this->assertCount(2, $liste, 'nur das eigene Team');
        $this->assertSame(['21.12.2026 09:00', '20.12.2026 09:00'], array_column($liste, 'am'), 'neueste zuerst');
        $this->assertSame((int) $eigene->id, $liste[0]['employee_id']);
        $this->assertSame('Erika Muster', $liste[0]['name']);
        $this->assertSame(2, $c->zahlen()['app']);

        $c->suche = 'gibtesnicht';
        unset($c->appMeldungen);
        $this->assertSame([], $c->appMeldungen());
    }

    public function test_reiter_und_abzeichen_am_schreibtisch(): void
    {
        $this->mitAntrag();
        $this->person(['locked_at' => now()], $this->akte());
        $index = new Index();

        $this->assertSame('faelle', $index->tab);
        $this->assertSame(2, $index->mitarbeiterAbzeichen());

        $index->tab = 'quatsch';
        $index->updatedTab();
        $this->assertSame('faelle', $index->tab);
    }

    /** Controller-Ruling: HR aus Team A stoppt ueber die Komponente keinen Antrag aus Team B. */
    public function test_hr_aus_team_a_kann_antrag_aus_team_b_nicht_stoppen(): void
    {
        $fremd = $this->mitAntrag(8);
        $c = new Mitarbeiter();

        $c->oeffne('stoppen', $fremd);
        $c->notiz = 'Eine ausreichend lange Notiz';
        $c->bestaetige();

        $this->assertFalse($c->modalOffen);
        $this->assertSame(HrKontoAktionen::NICHT_GEFUNDEN, $c->meldung);
        $zeile = $this->personZeile($fremd);
        $this->assertSame('2026-10-12 09:00:00', $zeile->wechsel_beantragt_at, 'Antrag in Team B bleibt offen');
        $this->assertSame('+4917098765432', $zeile->wechsel_neue_nummer);
        $this->assertNull($zeile->notfall_gesperrt_bis);
        $this->assertCount(0, $this->vermerke());
    }

    /** Ruling Aufgabe 6 (M2): ein Antrag ohne Akte im Team ist sichtbar UND stoppbar — aber nicht freigebbar. */
    public function test_antrag_ohne_akte_im_team_laesst_sich_stoppen_aber_nicht_freigeben(): void
    {
        $id = $this->person(['phone' => '+4915122222222', 'wechsel_neue_nummer' => '+4917098765432', 'wechsel_beantragt_at' => '2026-10-12 09:00:00',
            'wechsel_wirksam_ab' => '2026-10-13 09:00:00', 'wechsel_quelle' => 'notfall']);
        $c = new Mitarbeiter();

        $c->oeffne('freigeben', $id);
        $this->assertFalse($c->modalOffen, 'Freigeben braucht eine Akte im Team');
        $this->assertSame(HrKontoAktionen::NICHT_GEFUNDEN, $c->meldung);

        $c->oeffne('stoppen', $id);
        $this->assertTrue($c->modalOffen);
        $c->notiz = 'Unbekannter Antrag, gestoppt.';
        $c->bestaetige();

        $this->assertSame(HrAktionErgebnis::OK, $c->meldungStufe);
        $this->assertNull($this->personZeile($id)->wechsel_beantragt_at);
        $this->assertSame('+4915122222222', $this->personZeile($id)->phone);
    }

    /** Ruling: Antrags-Zeilen ohne Akte bauen keinen Akten-Link, sondern zeigen "Person #id". */
    public function test_mensch_partial_ohne_akte_zeigt_person_ohne_link(): void
    {
        $id = $this->person(['wechsel_neue_nummer' => '+4917098765432', 'wechsel_beantragt_at' => '2026-10-12 09:00:00',
            'wechsel_wirksam_ab' => '2026-10-13 09:00:00', 'wechsel_quelle' => 'notfall']);
        $mitAkte = $this->mitAntrag();
        $zeilen = [];
        foreach ((new Mitarbeiter())->antraege() as $z) {
            $zeilen[$z['person_id']] = $z;
        }
        $this->assertNull($zeilen[$id]['employee_id']);

        $ohne = $this->rendereMensch($zeilen[$id]);
        $this->assertStringContainsString('Person #' . $id, $ohne);
        $this->assertStringNotContainsString('<a ', $ohne);

        $mit = $this->rendereMensch($zeilen[$mitAkte]);
        $this->assertStringContainsString('recruiting.employees.show', $mit);
    }

    /** #[Url]-Werte sind Eingabe; eine gemerkte Seite hinter dem Listenende zeigt die letzte Seite. */
    public function test_url_werte_werden_normalisiert_und_seite_geklemmt(): void
    {
        $c = new Mitarbeiter();
        $c->liste = 'quatsch';
        $c->pilotFilter = '<script>';
        $c->mount();
        $this->assertSame('antraege', $c->liste);
        $this->assertSame('alle', $c->pilotFilter);

        $c->blaettern(5);
        $this->assertCount(3, $c->seitenZeilen([1, 2, 3]));
    }

    // ------------------------------------------------------------ Fix-Runde 1

    /** @return list<string> Namen der Livewire-Events, die die Komponente ausgeloest hat. */
    private function ausgeloest(object $komponente): array
    {
        return array_map(fn ($e) => $e->serialize()['name'], (array) \Livewire\store($komponente)->get('dispatched', []));
    }

    /** Minor 1: nach einer Aktion meldet das Kind dem Schreibtisch die Aenderung — das Abzeichen wird neu gezaehlt. */
    public function test_aktion_meldet_die_aenderung_an_den_schreibtisch(): void
    {
        // Livewire-Datenspeicher (sonst je Aufruf neu, ohne ServiceProvider) — dort landen dispatch()-Events.
        Container::getInstance()->instance(\Livewire\Mechanisms\DataStore::class, new \Livewire\Mechanisms\DataStore());
        $id = $this->mitAntrag();
        $c = new Mitarbeiter();
        $c->oeffne('stoppen', $id);
        $c->notiz = 'kurz';
        $c->bestaetige();
        $this->assertSame([], $this->ausgeloest($c), 'Fehler aendert nichts — kein Event');

        $c->notiz = 'Telefonat, Antrag war nicht von ihr.';
        $c->bestaetige();
        $this->assertSame([Mitarbeiter::EVENT_GEAENDERT], $this->ausgeloest($c));

        $methode = new \ReflectionMethod(Index::class, 'mitarbeiterGeaendert');
        $on = $methode->getAttributes(\Livewire\Attributes\On::class);
        $this->assertCount(1, $on);
        $this->assertSame(Mitarbeiter::EVENT_GEAENDERT, $on[0]->getArguments()[0]);

        $index = new Index();
        $vorher = $index->mitarbeiterAbzeichen();
        $this->mitAntrag(7, '+4915144444444');
        $this->assertSame($vorher, $index->mitarbeiterAbzeichen(), 'zwischengespeichert');
        $index->mitarbeiterGeaendert();
        $this->assertSame($vorher + 1, $index->mitarbeiterAbzeichen(), 'Event leert den Zaehler');
    }

    /** Minor 2: ?tab=quatsch wird schon beim ersten Laden bereinigt. */
    public function test_index_mount_bereinigt_den_reiter(): void
    {
        $index = new Index();
        $index->tab = 'quatsch';
        $index->mount();
        $this->assertSame('faelle', $index->tab);

        $index->tab = 'mitarbeiter';
        $index->mount();
        $this->assertSame('mitarbeiter', $index->tab);
    }

    /** Minor 3: Zaehler kommen je Team aus dem Cache und werden nach einer Aktion geleert. */
    public function test_zaehler_sind_zwischengespeichert_und_aktionen_leeren_sie(): void
    {
        $id = $this->mitAntrag();
        $this->person(['locked_at' => now()], $this->akte());
        $c = new Mitarbeiter();
        $index = new Index();
        $this->assertSame(['antraege' => 1, 'gesperrt' => 1, 'erinnert' => 0, 'pilot' => $c->grundZahlen()['pilot'], 'lohn' => 0, 'app' => 0], $c->grundZahlen());
        $this->assertSame(2, $index->mitarbeiterAbzeichen());

        // Neue Sperre: zwischengespeichert, die Zahl bleibt (60 s) stehen ...
        $this->person(['locked_at' => now()], $this->akte());
        $this->assertSame(1, $c->grundZahlen()['gesperrt']);
        $this->assertSame(2, $index->mitarbeiterAbzeichen());
        // ... der offene Reiter zaehlt aber live aus seiner Liste.
        $c->zeigeListe('gesperrt');
        $this->assertSame(2, $c->zahlen()['gesperrt']);
        $this->person(['locked_at' => now()], $this->akte());
        $this->assertCount(2, $c->gesperrt(), 'je Request gemerkt — kein zweiter Listenbau');

        // Eine Aktion leert beide Zaehler des Teams.
        $c->oeffne('stoppen', $id);
        $c->notiz = 'Telefonat, Antrag war nicht von ihr.';
        $c->bestaetige();
        $this->assertSame(0, $c->grundZahlen()['antraege']);
        // 3 Sperren + die frische Notfallsperre des gestoppten Antrags — neu gezaehlt.
        $this->assertSame(4, $c->grundZahlen()['gesperrt']);
        $frisch = (new HrMitarbeiterListen($this->portalAuth()))->abzeichen($this->team);
        $this->assertNotSame(2, $frisch, 'Probe: der frische Wert unterscheidet sich vom alten');
        $this->assertSame($frisch, $index->mitarbeiterAbzeichen());
    }

    /** Minor 4: Muell aus dem Browser fuehrt zu "Nicht gefunden" bzw. Seite 1, nie zu einem 500er. */
    public function test_muell_parameter_aus_dem_browser(): void
    {
        $id = $this->mitAntrag();
        $c = new Mitarbeiter();

        foreach (['abc', [1], '1.5', -4, true] as $muell) {
            $c->oeffne('stoppen', $muell);
            $this->assertFalse($c->modalOffen);
            $this->assertSame(HrKontoAktionen::NICHT_GEFUNDEN, $c->meldung, var_export($muell, true));
        }
        $c->oeffne('portal_entsperren', null, 'abc');
        $this->assertSame(HrKontoAktionen::NICHT_GEFUNDEN, $c->meldung);

        $c->oeffne('stoppen', (string) $id);
        $this->assertTrue($c->modalOffen, 'Ziffern-String ist eine gueltige Id');
        $this->assertSame($id, $c->aktionPersonId);

        $c->seite = -3;
        $this->assertSame([1, 2, 3], $c->seitenZeilen([1, 2, 3]));
        $c->blaettern('abc');
        $this->assertSame(1, $c->seite);
    }

    /** Minor 5: kein Gefahren-Modal fuer einen Antrag, der gar nicht freigebbar ist. */
    public function test_freigeben_oeffnet_kein_modal_fuer_nicht_notfall_antrag(): void
    {
        $akte = $this->akte(['phone' => '+4915133333333']);
        $id = $this->person(['wechsel_neue_nummer' => '+4917098765432', 'wechsel_beantragt_at' => '2026-10-12 09:00:00',
            'wechsel_wirksam_ab' => '2026-10-13 09:00:00', 'wechsel_quelle' => 'nummernwechsel'], $akte);
        $c = new Mitarbeiter();

        $c->oeffne('freigeben', $id);

        $this->assertFalse($c->modalOffen);
        $this->assertSame('', $c->aktionWarnung);
        $this->assertSame(HrAktionErgebnis::HINWEIS, $c->meldungStufe);
        $this->assertStringContainsString('nur stoppen', $c->meldung);
    }

    private function rendereMensch(array $z): string
    {
        $dir = sys_get_temp_dir() . '/hr-mensch-' . uniqid('', true);
        @mkdir($dir);
        $compiler = new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), $dir);
        $datei = $dir . '/mensch.php';
        file_put_contents($datei, $compiler->compileString((string) file_get_contents(__DIR__ . '/../../resources/views/livewire/hr-desk/partials/mensch.blade.php')));
        $__env = new class {
            use \Illuminate\View\Concerns\ManagesLoops;
        };
        ob_start();
        include $datei;
        $html = (string) ob_get_clean();
        @unlink($datei);
        @rmdir($dir);

        return $html;
    }
}

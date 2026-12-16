<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoBedarf;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Models\RecZeitUeberhang;
use Platform\Recruiting\Services\Zas\Dispo\DispoAccess;
use Platform\Recruiting\Services\Zeit\DispoUeberhang;
use Platform\Recruiting\Services\Zeit\DispoZeiten;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Zeit\Stempeluhr;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Ueberhang beim Einchecken (Markus 18.11./02.12./14.12.2026): wer eincheckt, obwohl an dem Tag
 * schon die bestellte Gesamtmenge da ist, wird vorgemerkt; der Teamleiter haelt fest, ob der
 * Kunde zahlt. Dienst und echte Show-Komponente, alles echt in SQLite; der Schalter
 * „Über Bedarf“ kommt aus rec_applicant_settings.
 */
class DispoUeberhangTest extends ZeitTestCase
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
        $this->ueberhangSchalter(true);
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

    private function ueberhangSchalter(bool $an): void
    {
        Capsule::table('rec_applicant_settings')->delete();
        Capsule::table('rec_applicant_settings')->insert([
            'team_id' => self::TEAM,
            'settings' => json_encode([DispoUeberhang::SETTING_AKTIV => $an]),
        ]);
    }

    private function zeiten(): DispoZeiten
    {
        return new DispoZeiten(new Stempeluhr($this->regeln()), $this->schalter, $this->regeln(), $this->ueberhang());
    }

    private function ueberhang(): DispoUeberhang
    {
        return new DispoUeberhang($this->schalter);
    }

    /**
     * $bestellt = bestellte Menge (`soll_anzahl`). `anzahl` (Olaf 15.12.2026: „Anzahl der Disponierten“)
     * steht absichtlich weit darueber: zaehlte der Dienst dagegen, wuerde hier nie jemand vorgemerkt.
     */
    private function bedarf(RecDispoEvent $event, int $bestellt, array $attrs = []): RecDispoBedarf
    {
        static $n = 0;
        $n++;

        return RecDispoBedarf::create(array_merge([
            'rec_dispo_event_id' => $event->id, 'dispoposten_id' => 'B' . $n, 'datum' => '2026-10-01',
            'von' => '14:00', 'bis' => '22:00', 'taetigkeit' => 'Service', 'anzahl' => $bestellt + 50,
            'soll_anzahl' => $bestellt, 'status_id' => 1,
        ], $attrs));
    }

    private function person(RecDispoEvent $event, int $id, array $attrs = []): RecDispoAssignment
    {
        return $this->assignment($event, array_merge(['rec_employee_id' => $id, 'von' => '14:00', 'bis' => '22:00'], $attrs));
    }

    private function vormerkung(RecDispoAssignment $a): ?RecZeitUeberhang
    {
        return RecZeitUeberhang::query()->where('rec_dispo_assignment_id', $a->id)->first();
    }

    private function eintrag(RecDispoAssignment $a): ?ZeitEintrag
    {
        return ZeitEintrag::finde('rec_employee', (int) $a->rec_employee_id, 'rec_dispo_assignment', (int) $a->id);
    }

    /** Bedarf 2, drei eingeplant: liefert [event, a1, a2, a3], alle drei eingecheckt. */
    private function dreiBeiZwei(): array
    {
        $event = $this->event();
        $this->bedarf($event, 2);
        $a = [$this->person($event, 911), $this->person($event, 912), $this->person($event, 913)];
        foreach ($a as $x) {
            $this->assertSame('ok', $this->zeiten()->jetztKommen($x, $this->akteur()));
        }

        return [$event, ...$a];
    }

    // ---- Vormerken ----

    public function test_wer_ueber_dem_bedarf_eincheckt_wird_vorgemerkt_die_anderen_nicht(): void
    {
        [$event, $a1, $a2, $a3] = $this->dreiBeiZwei();

        $this->assertNull($this->vormerkung($a1));
        $this->assertNull($this->vormerkung($a2));
        $u = $this->vormerkung($a3);
        $this->assertNotNull($u);
        $this->assertSame([3, 2, 913, (int) $event->id, 'Service', null, self::TEAM], [$u->rang, $u->bedarf, (int) $u->rec_employee_id, (int) $u->rec_dispo_event_id, $u->taetigkeit, $u->entscheidung, (int) $u->team_id]);
        $this->assertSame('2026-10-01', $u->tag->format('Y-m-d'));

        $v = ZeitVerlauf::query()->where('feld', 'ueberhang')->get();
        $this->assertCount(1, $v);
        $this->assertSame((int) $this->eintrag($a3)->id, (int) $v[0]->rec_zeit_eintrag_id);
        $this->assertSame([null, 'als 3. eingecheckt, benötigt 2', 'ueberhang', 'System'], [$v[0]->alt, $v[0]->neu, $v[0]->art, $v[0]->akteur_name]);
    }

    public function test_schalter_aus_merkt_nichts_vor_und_sperrt_nichts(): void
    {
        $this->ueberhangSchalter(false);
        [, , , $a3] = $this->dreiBeiZwei();

        $this->assertSame(0, RecZeitUeberhang::query()->count());
        $this->assertSame(0, ZeitVerlauf::query()->where('feld', 'ueberhang')->count());
        $this->zeiten()->jetztGehen($a3, $this->akteur());
        $this->assertSame('ok', $this->zeiten()->erledigt($a3, $this->akteur()));
    }

    public function test_zeiterfassung_aus_heisst_auch_ueberhang_aus(): void
    {
        $this->schalter->an = false;

        $this->assertFalse($this->ueberhang()->aktiv());
    }

    public function test_ohne_bedarf_an_dem_tag_wird_nicht_nachgefragt(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1, ['datum' => '2026-10-02']);                      // anderer Tag
        $this->bedarf($event, 1, ['status_id' => RecDispoBedarf::STATUS_STORNO]); // storniert
        $this->bedarf($event, 1, ['missing_since' => '2026-09-30 10:00:00']);     // aus ZAS verschwunden
        $this->bedarf($this->event(), 1);                                         // andere Veranstaltung
        foreach ([911, 912, 913] as $id) {
            $this->zeiten()->jetztKommen($this->person($event, $id), $this->akteur());
        }

        $this->assertSame(0, RecZeitUeberhang::query()->count());
    }

    /**
     * Markus 14.12.2026: „nur die Gesamtmenge prüfen … Wenn 50 Mitarbeiter gemischt bestellt sind, muss ab
     * dem 51 Mitarbeiter der den Check in auslöst der Prozess starten.“
     */
    public function test_gezaehlt_wird_die_gesamtmenge_ueber_alle_taetigkeiten(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1, ['taetigkeit' => 'Service']);
        $this->bedarf($event, 2, ['taetigkeit' => 'Koch', 'von' => '16:00']);
        // Drei Service-Leute bei „1 Service + 2 Koch“ bestellt: gemischt reicht die Gesamtmenge 3.
        $a = [$this->person($event, 911), $this->person($event, 912), $this->person($event, 913)];
        foreach ($a as $x) {
            $this->zeiten()->jetztKommen($x, $this->akteur());
        }
        $this->assertSame(0, RecZeitUeberhang::query()->count(), 'drei bestellt, drei da — Stueckelung egal');

        // Die Vierte loest aus, auch unter einer Taetigkeit ganz ohne eigene Bedarfszeile oder ohne Taetigkeit.
        $vierte = $this->person($event, 914, ['taetigkeit' => '']);
        $this->zeiten()->jetztKommen($vierte, $this->akteur());
        $this->assertSame([4, 3], [$this->vormerkung($vierte)->rang, $this->vormerkung($vierte)->bedarf]);
    }

    public function test_gezaehlt_werden_nur_eingecheckte_am_selben_tag(): void
    {
        $event = $this->event();
        $this->bedarf($event, 2);
        $this->zeiten()->jetztKommen($this->person($event, 911), $this->akteur());
        $this->zeiten()->jetztKommen($this->person($event, 922, ['datum' => '2026-10-02']), $this->akteur());
        $this->zeiten()->jetztKommen($this->person($this->event(), 924), $this->akteur()); // andere Veranstaltung
        $this->person($event, 923); // eingeplant, nicht eingecheckt
        $zweite = $this->person($event, 912, ['taetigkeit' => 'Koch']);
        $this->zeiten()->jetztKommen($zweite, $this->akteur());

        $this->assertSame(0, RecZeitUeberhang::query()->count(), 'erst zwei an dem Tag da');
    }

    public function test_zweite_schicht_derselben_person_zaehlt_nicht_neu(): void
    {
        // 911 und 912 liegen im Bedarf, 913 ist die Dritte. Kommt 911 danach zur zweiten Schicht, sind drei
        // Koepfe da — 911 war aber schon gezaehlt und liegt weiter im Bedarf.
        [$event, , , $a3] = $this->dreiBeiZwei();
        $spaet = $this->person($event, 911, ['von' => '22:00', 'bis' => '23:30']);

        $this->assertSame('ok', $this->zeiten()->jetztKommen($spaet, $this->akteur()));

        $this->assertNull($this->vormerkung($spaet));
        $this->assertSame([(int) $a3->id], RecZeitUeberhang::query()->pluck('rec_dispo_assignment_id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_nachgetragenes_kommen_zaehlt_wie_einchecken(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1);
        $this->zeiten()->jetztKommen($this->person($event, 911), $this->akteur());
        $a2 = $this->person($event, 912);

        $this->assertSame('ok', $this->zeiten()->korrigieren($a2, $this->akteur(), ['kommen_at' => '2026-10-01T14:15'], 'nachgetragen'));

        $this->assertSame([2, 1], [$this->vormerkung($a2)->rang, $this->vormerkung($a2)->bedarf]);
    }

    public function test_vormerkung_bleibt_stehen_wenn_ein_anderer_wieder_geht_und_faellt_mit_dem_eigenen_kommen(): void
    {
        [, $a1, , $a3] = $this->dreiBeiZwei();

        $this->assertSame('ok', $this->zeiten()->korrigieren($a1, $this->akteur(), ['kommen_at' => null], 'falsch eingecheckt'));
        $this->assertNotNull($this->vormerkung($a3), 'Schnappschuss: nichts rechnet um');

        $this->ueberhang()->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT);
        $this->assertSame('ok', $this->zeiten()->korrigieren($a3, $this->akteur(), ['kommen_at' => null], 'doch nicht da'));

        $this->assertNull($this->vormerkung($a3));
        $letzte = ZeitVerlauf::query()->where('feld', 'ueberhang')->orderByDesc('id')->first();
        $this->assertSame([DispoUeberhang::TEXT_ZAHLT_NICHT, 'aufgehoben (kein Kommen mehr)'], [$letzte->alt, $letzte->neu]);
    }

    public function test_abgleich_wirft_nie_und_laesst_das_einchecken_durch(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1);
        $this->zeiten()->jetztKommen($this->person($event, 911), $this->akteur());
        $a2 = $this->person($event, 912);
        Capsule::schema()->rename('rec_zeit_ueberhaenge', 'rec_zeit_ueberhaenge_weg');
        Container::getInstance()->instance('log', new class {
            public function __call($m, $a)
            {
            }
        });
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('log');
        try {
            $this->assertSame('ok', $this->zeiten()->jetztKommen($a2, $this->akteur()));
            $this->assertNotNull($this->eintrag($a2)->kommen_at);
            $this->assertNull($this->zeiten()->fenster($a2, true)['ueberhang'] ?? null);
        } finally {
            Capsule::schema()->rename('rec_zeit_ueberhaenge_weg', 'rec_zeit_ueberhaenge');
            Container::getInstance()->forgetInstance('log');
            \Illuminate\Support\Facades\Facade::clearResolvedInstance('log');
        }
    }

    // ---- Entscheiden ----

    public function test_kunde_zahlt_braucht_den_namen_des_freigebenden(): void
    {
        [, , , $a3] = $this->dreiBeiZwei();
        $d = $this->ueberhang();

        $this->assertSame('ungueltig', $d->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT, '  '));
        $this->assertSame('ungueltig', $d->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT, 'X'));
        $this->assertSame('ungueltig', $d->entscheiden($a3, $this->akteur(), 'vielleicht', 'Frau Beispiel'));
        $this->assertTrue($this->vormerkung($a3)->offen());

        $this->assertSame('ok', $d->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT, "  Frau \n Beispiel "));

        $u = $this->vormerkung($a3);
        $this->assertSame([RecZeitUeberhang::KUNDE_ZAHLT, 'Frau Beispiel', 'Dispo Test'], [$u->entscheidung, $u->freigeber_name, $u->entschieden_von]);
        $this->assertNotNull($u->entschieden_at);
        $v = ZeitVerlauf::query()->where('feld', 'ueberhang')->orderByDesc('id')->first();
        $this->assertSame([null, 'Kunde zahlt (Freigabe: Frau Beispiel)', 'Dispo Test', 7], [$v->alt, $v->neu, $v->akteur_name, (int) $v->akteur_id]);
    }

    public function test_entscheidung_aendern_steht_mit_alt_und_neu_im_verlauf(): void
    {
        [, , , $a3] = $this->dreiBeiZwei();
        $d = $this->ueberhang();
        $d->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT, 'Frau Beispiel');

        $this->assertSame('ok', $d->entscheiden($a3, $this->akteur('user', 8, 'Zweite Dispo'), RecZeitUeberhang::KUNDE_ZAHLT_NICHT, 'egal'));
        $this->assertSame('unveraendert', $d->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT));

        $u = $this->vormerkung($a3);
        $this->assertSame([RecZeitUeberhang::KUNDE_ZAHLT_NICHT, null, 'Zweite Dispo'], [$u->entscheidung, $u->freigeber_name, $u->entschieden_von]);
        $v = ZeitVerlauf::query()->where('feld', 'ueberhang')->orderBy('id')->get();
        $this->assertCount(3, $v, 'vorgemerkt, entschieden, geaendert — „unveraendert“ schreibt nichts');
        $this->assertSame(['Kunde zahlt (Freigabe: Frau Beispiel)', 'Kunde zahlt nicht (4 Stunden)'], [$v[2]->alt, $v[2]->neu]);
    }

    public function test_entscheiden_ohne_vormerkung_bei_schalter_aus_und_nach_erledigt(): void
    {
        [, $a1, , $a3] = $this->dreiBeiZwei();
        $d = $this->ueberhang();

        $this->assertSame('keiner', $d->entscheiden($a1, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT));

        $this->ueberhangSchalter(false);
        $this->assertSame('aus', $d->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT));
        $this->ueberhangSchalter(true);

        $d->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT);
        $this->zeiten()->jetztGehen($a3, $this->akteur());
        $this->assertSame('ok', $this->zeiten()->erledigt($a3, $this->akteur()));
        $this->assertSame('gesperrt', $d->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT, 'Frau Beispiel'));
        $this->assertSame(RecZeitUeberhang::KUNDE_ZAHLT_NICHT, $this->vormerkung($a3)->entscheidung);
    }

    public function test_nach_personenwechsel_gilt_die_vormerkung_nicht_fuer_die_neue_person(): void
    {
        [$event, , , $a3] = $this->dreiBeiZwei();
        $this->ueberhang()->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT);

        $a3->update(['rec_employee_id' => 955]);
        $a3 = $a3->fresh();

        $this->assertNull($this->ueberhang()->fuer($a3));
        $this->assertSame([], $this->ueberhang()->fuerEvent((int) $event->id));
        $this->assertFalse($this->ueberhang()->offen($a3));
        $this->assertSame([(int) $a3->id => 913], $this->ueberhang()->ohneKunde([(int) $a3->id]), 'Export vergleicht selbst mit der Person des Zeiteintrags');
    }

    public function test_anstellungswechsel_derselben_person_nimmt_die_vormerkung_mit(): void
    {
        // Review 14.12.: der Import schreibt Zeiteintrag und Einbuchung auf die andere Anstellung (RG ↔ MA) um.
        [, , , $a3] = $this->dreiBeiZwei();
        $this->zeiten()->jetztGehen($a3, $this->akteur());

        $this->assertSame('ok', (new \Platform\Recruiting\Services\Zas\Dispo\DispoPersonenwechsel())->zeitPersonUmschreiben((int) $a3->id, 913, 955));
        $a3->update(['rec_employee_id' => 955]);
        $a3 = $a3->fresh();

        $this->assertSame(955, (int) $this->vormerkung($a3)->rec_employee_id);
        $this->assertSame('ueberhang_offen', $this->zeiten()->erledigt($a3, $this->akteur()), 'Entscheidung bleibt Pflicht');
        $this->assertSame('ok', $this->ueberhang()->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT));
        $this->assertSame([(int) $a3->id => 955], $this->ueberhang()->ohneKunde([(int) $a3->id]), 'Rabatt geht mit der neuen Nummer raus');
    }

    public function test_echter_personenwechsel_zieht_die_vormerkung_mit_dem_zeiteintrag_in_die_ablage(): void
    {
        [, , , $a3] = $this->dreiBeiZwei();
        $this->ueberhang()->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT);

        (new \Platform\Recruiting\Services\Zas\Dispo\DispoPersonenwechsel())->archivieren((string) $a3->ds_ref, 'RG999');

        $ablage = RecDispoAssignment::query()->where('ds_ref', $a3->ds_ref . '~alt1')->firstOrFail();
        $eintrag = ZeitEintrag::query()->where('person_id', 913)->firstOrFail();
        $this->assertSame((int) $ablage->id, (int) $eintrag->bezug_id, 'Zeiteintrag liegt an der Ablage');
        $this->assertNull($this->vormerkung($a3), 'Live-Zeile ist frei fuer die neue Person');
        $this->assertSame([(int) $ablage->id => 913], $this->ueberhang()->ohneKunde([(int) $ablage->id]), 'Rabatt haengt weiter am Eintrag der alten Person');

        // Die neue Person checkt an der Live-Zeile ein: die Entscheidung der alten bleibt unberuehrt.
        $a3->update(['rec_employee_id' => 955]);
        $this->zeiten()->jetztKommen($a3->fresh(), $this->akteur());
        $this->assertSame(RecZeitUeberhang::KUNDE_ZAHLT_NICHT, $this->vormerkung($ablage)->entscheidung);
    }

    public function test_verschwundene_abgesagte_und_zum_loeschen_markierte_zeilen_zaehlen_nicht(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1);
        foreach ([[921, ['missing_since' => '2026-10-01 11:00:00']], [922, ['declined_at' => '2026-10-01 11:00:00']], [923, ['deletion_marked_at' => '2026-10-01 11:00:00']]] as [$id, $attr]) {
            $x = $this->person($event, $id);
            $this->zeiten()->jetztKommen($x, $this->akteur());
            $x->update($attr);
        }
        $einzige = $this->person($event, 911);

        $this->zeiten()->jetztKommen($einzige, $this->akteur());

        $this->assertSame(0, RecZeitUeberhang::query()->count(), 'nur eine Person an einer Zeile, die es in ZAS noch gibt');
    }

    public function test_neu_angelegte_zeile_derselben_person_wird_trotz_altem_eintrag_vorgemerkt(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1);
        $this->zeiten()->jetztKommen($this->person($event, 911), $this->akteur());
        $alt = $this->person($event, 912);
        $alt->update(['missing_since' => '2026-10-01 11:00:00']); // ZAS hat die Zeile entfernt …
        ZeitEintrag::create(['team_id' => self::TEAM, 'person_typ' => 'rec_employee', 'person_id' => 912, 'bezug_typ' => 'rec_dispo_assignment', 'bezug_id' => $alt->id, 'tag' => '2026-10-01', 'kommen_at' => '2026-10-01 11:30:00']);
        $neu = $this->person($event, 912); // … und neu angelegt

        $this->zeiten()->jetztKommen($neu, $this->akteur());

        $this->assertSame([2, 1], [$this->vormerkung($neu)?->rang, $this->vormerkung($neu)?->bedarf]);
    }

    public function test_es_werden_nie_mehr_vorgemerkt_als_ueber_dem_bedarf_da_sind(): void
    {
        // Bedarf 2, drei da, die Dritte vorgemerkt. Geht die Erste wieder und kommt eine Vierte, sind wieder
        // drei da und eine vorgemerkt — die Vierte fuellt den Bedarf auf.
        [$event, $a1, , $a3] = $this->dreiBeiZwei();
        $this->zeiten()->korrigieren($a1, $this->akteur(), ['kommen_at' => null], 'falsch eingecheckt');
        $a4 = $this->person($event, 914);

        $this->zeiten()->jetztKommen($a4, $this->akteur());
        $this->assertNull($this->vormerkung($a4));
        $this->assertNotNull($this->vormerkung($a3));

        // Eine Fuenfte ist dann wirklich die Zweite ueber dem Bedarf.
        $a5 = $this->person($event, 915);
        $this->zeiten()->jetztKommen($a5, $this->akteur());
        $this->assertSame([4, 2], [$this->vormerkung($a5)->rang, $this->vormerkung($a5)->bedarf]);
    }

    public function test_schalter_an_aber_tabelle_fehlt_ist_wie_aus(): void
    {
        [, , , $a3] = $this->dreiBeiZwei();
        $this->zeiten()->jetztGehen($a3, $this->akteur());
        Capsule::schema()->rename('rec_zeit_ueberhaenge', 'rec_zeit_ueberhaenge_weg');
        try {
            $this->assertFalse($this->ueberhang()->aktiv());
            $this->assertSame([], $this->ueberhang()->ohneKunde([(int) $a3->id]));
            $this->assertSame('ok', $this->zeiten()->erledigt($a3, $this->akteur()), 'Erledigt wirft nicht');
            $this->assertSame(0, $this->zeiten()->alleErledigt([$a3], $this->akteur()));
        } finally {
            Capsule::schema()->rename('rec_zeit_ueberhaenge_weg', 'rec_zeit_ueberhaenge');
        }
    }

    // ---- Erledigt ----

    public function test_erledigt_geht_erst_nach_der_entscheidung(): void
    {
        [, $a1, , $a3] = $this->dreiBeiZwei();
        $z = $this->zeiten();
        $z->jetztGehen($a1, $this->akteur());
        $z->jetztGehen($a3, $this->akteur());

        $this->assertSame('ok', $z->erledigt($a1, $this->akteur()), 'im Bedarf: wie bisher');
        $this->assertSame('ueberhang_offen', $z->erledigt($a3, $this->akteur()));
        $this->assertNull($this->eintrag($a3)->gesperrt_at);

        $this->ueberhang()->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT, 'Frau Beispiel');
        $this->assertSame('ok', $z->erledigt($a3, $this->akteur()));
    }

    public function test_sammel_erledigt_ueberspringt_unentschiedene_und_zaehlt_sie(): void
    {
        [, $a1, $a2, $a3] = $this->dreiBeiZwei();
        $z = $this->zeiten();
        foreach ([$a1, $a2, $a3] as $x) {
            $z->jetztGehen($x, $this->akteur());
        }

        $this->assertSame(2, $z->alleErledigt([$a1, $a2, $a3], $this->akteur()));
        $this->assertSame(1, $z->uebersprungen);
        $this->assertNull($this->eintrag($a3)->gesperrt_at);

        $this->ueberhang()->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT);
        $this->assertSame(1, $z->alleErledigt([$a1, $a2, $a3], $this->akteur()));
        $this->assertSame(0, $z->uebersprungen);
    }

    // ---- Fenster und Komponente ----

    public function test_fenster_zeigt_vormerkung_und_bei_zahlt_nicht_die_auscheck_zeit(): void
    {
        [, $a1, , $a3] = $this->dreiBeiZwei();
        $z = $this->zeiten();

        $this->assertNull($z->fenster($a1, true)['ueberhang']);
        $f = $z->fenster($a3, true)['ueberhang'];
        $this->assertSame([3, 2, 'Service', null, ''], [$f['rang'], $f['bedarf'], $f['taetigkeit'], $f['entscheidung'], $f['bis']]);

        $this->ueberhang()->entscheiden($a3, $this->akteur(), RecZeitUeberhang::KUNDE_ZAHLT_NICHT);
        $f = $z->fenster($a3, true)['ueberhang'];
        $this->assertSame(['Kunde zahlt nicht (4 Stunden)', 'Dispo Test', '18:00'], [$f['text'], $f['von'], $f['bis']], 'Kommen 14:00 + 4 Stunden');

        $zeilen = array_values(array_filter($z->fenster($a3, true)['verlauf'], fn ($v) => $v['feld'] === 'Über Bedarf'));
        $this->assertCount(2, $zeilen, 'Verlauf im Fenster zeigt Vormerkung und Entscheidung');
    }

    public function test_komponente_haelt_die_entscheidung_fest_und_verlangt_den_namen(): void
    {
        [$event, , , $a3] = $this->dreiBeiZwei();
        $c = $this->dispoComponent((int) $event->id);
        $this->assertSame([(int) $a3->id], array_keys($c->zeitUeberhaenge));
        $c->openZeit((int) $a3->id);

        $c->ueberhangKundeZahlt();
        $this->assertTrue($this->vormerkung($a3)->offen());
        $this->assertSame('Für „Kunde zahlt“ bitte den Namen des Freigebenden eintragen.', $c->zeitMeldung);

        $c->ueberhangFreigeber = 'Herr Muster';
        $c->ueberhangKundeZahlt();
        $this->assertSame(['kunde_zahlt', 'Herr Muster', 'Sebastian Test'], [$this->vormerkung($a3)->entscheidung, $this->vormerkung($a3)->freigeber_name, $this->vormerkung($a3)->entschieden_von]);
        $this->assertNull($c->zeitMeldung);
        $this->assertSame('', $c->ueberhangFreigeber);
        $this->assertSame('kunde_zahlt', $c->zeitFenster['ueberhang']['entscheidung']);

        $c->ueberhangKundeZahltNicht();
        $this->assertSame('kunde_zahlt_nicht', $this->vormerkung($a3)->entscheidung);
        $this->assertSame('kunde_zahlt_nicht', $c->zeitUeberhaenge[(int) $a3->id]->entscheidung);
    }

    public function test_komponente_erledigt_verweigert_bis_entschieden_ist(): void
    {
        [$event, $a1, $a2, $a3] = $this->dreiBeiZwei();
        foreach ([$a1, $a2, $a3] as $x) {
            $this->zeiten()->jetztGehen($x, $this->akteur());
        }
        $c = $this->dispoComponent((int) $event->id);
        $c->openZeit((int) $a3->id);

        $c->zeitErledigt();
        $this->assertNull($this->eintrag($a3)->gesperrt_at);
        $this->assertSame('Über dem Bedarf eingecheckt – bitte erst festhalten, ob der Kunde zahlt.', $c->zeitMeldung);

        $c->closeZeit();
        $c->zeitAlleErledigt();
        $this->assertSame('2 Einträge als erledigt markiert. 1 Eintrag über dem Bedarf: bitte erst festhalten, ob der Kunde zahlt.', $c->zeitHinweis);
        $this->assertNull($this->eintrag($a3)->gesperrt_at);

        $c->openZeit((int) $a3->id);
        $c->ueberhangKundeZahltNicht();
        $c->zeitErledigt();
        $this->assertNotNull($this->eintrag($a3)->gesperrt_at);
    }

    public function test_komponente_bei_schalter_aus_zeigt_und_tut_nichts(): void
    {
        [$event, , , $a3] = $this->dreiBeiZwei();
        $this->ueberhangSchalter(false);
        $c = $this->dispoComponent((int) $event->id);
        $c->openZeit((int) $a3->id);

        $this->assertSame([], $c->zeitUeberhaenge);
        $this->assertNull($c->zeitFenster['ueberhang']);
        $c->ueberhangKundeZahltNicht();
        $this->assertTrue($this->vormerkung($a3)->offen());
    }

    public function test_einstellungsfenster_kann_den_schalter_nicht_schreiben(): void
    {
        $this->assertContains(
            DispoUeberhang::SETTING_AKTIV,
            \Platform\Recruiting\Livewire\Applicant\ApplicantSettingsModal::gesperrteSchluessel([]),
        );
    }

    public function test_ansichten_zeigen_kasten_und_zeichen(): void
    {
        $basis = dirname(__DIR__, 2) . '/resources/views/livewire/dispo/events/';
        $fenster = file_get_contents($basis . '_zeit-fenster.blade.php');
        foreach (['ueberhangKundeZahlt"', 'ueberhangKundeZahltNicht"', 'wire:model="ueberhangFreigeber"', "\$zf['ueberhang']"] as $teil) {
            $this->assertStringContainsString($teil, $fenster);
        }
        $this->assertStringContainsString('über Bedarf: offen', file_get_contents($basis . '_stempel-zelle.blade.php'));
        $this->assertSame(2, substr_count(file_get_contents($basis . 'show.blade.php'), "'ueberhang' => \$zeitUeberhang[(int) \$assignment->id] ?? null"));
    }

    // ---- Bestellte Menge statt „Anzahl der Disponierten“ (Olaf 15.12.2026) ----

    /** Das Testprojekt RG20768: in ZAS Anzahl 1, Über-Dispo 1 — geliefert wird disponiert 2, bestellt 1. */
    public function test_gezaehlt_wird_gegen_die_bestellte_menge_nicht_gegen_die_disponierten(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1, ['anzahl' => 2, 'taetigkeit' => 'Supervisor']);
        $erste = $this->person($event, 911);
        $zweite = $this->person($event, 912);
        $this->zeiten()->jetztKommen($erste, $this->akteur());
        $this->zeiten()->jetztKommen($zweite, $this->akteur());

        $this->assertNull($this->vormerkung($erste));
        $u = $this->vormerkung($zweite);
        $this->assertNotNull($u, 'die Zweite ist ueber der Bestellung');
        $this->assertSame([2, 1], [$u->rang, $u->bedarf]);
    }

    public function test_ohne_gelieferte_bestellmenge_wird_nicht_nachgefragt(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1, ['anzahl' => 1, 'soll_anzahl' => null]);
        foreach ([911, 912, 913] as $id) {
            $this->zeiten()->jetztKommen($this->person($event, $id), $this->akteur());
        }

        $this->assertSame(0, RecZeitUeberhang::query()->count(), 'kein Rueckfall auf die Anzahl der Disponierten');
    }

    public function test_fehlt_die_bestellmenge_an_einem_posten_des_tages_wird_nicht_nachgefragt(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1, ['taetigkeit' => 'Service']);
        $this->bedarf($event, 1, ['taetigkeit' => 'Koch', 'soll_anzahl' => null]);
        foreach ([911, 912, 913] as $id) {
            $this->zeiten()->jetztKommen($this->person($event, $id), $this->akteur());
        }

        $this->assertSame(0, RecZeitUeberhang::query()->count(), 'Summe waere zu klein — lieber keine Frage');
    }

    /** Ein storniertes oder verschwundenes Posten ohne Bestellmenge stoert die Summe der uebrigen nicht. */
    public function test_posten_ohne_bestellmenge_die_nicht_zaehlen_stoeren_nicht(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1);
        $this->bedarf($event, 5, ['soll_anzahl' => null, 'status_id' => RecDispoBedarf::STATUS_STORNO]);
        $this->bedarf($event, 5, ['soll_anzahl' => null, 'missing_since' => '2026-09-30 10:00:00']);
        $this->bedarf($event, 5, ['soll_anzahl' => null, 'datum' => '2026-10-02']);
        $this->zeiten()->jetztKommen($this->person($event, 911), $this->akteur());
        $zweite = $this->person($event, 912);
        $this->zeiten()->jetztKommen($zweite, $this->akteur());

        $this->assertNotNull($this->vormerkung($zweite));
    }

    public function test_bestellmenge_null_stueck_fragt_nicht_nach(): void
    {
        $event = $this->event();
        $this->bedarf($event, 0);
        $this->zeiten()->jetztKommen($this->person($event, 911), $this->akteur());

        $this->assertSame(0, RecZeitUeberhang::query()->count());
    }

    /** Review 16.12.2026: ein Posten mit bestellter Menge 0 neben einem mit 1 — die 0 zaehlt als 0, nicht als „fehlt“. */
    public function test_posten_mit_bestellter_menge_null_neben_anderen_schaltet_nicht_ab(): void
    {
        $event = $this->event();
        $this->bedarf($event, 1, ['taetigkeit' => 'Service']);
        $this->bedarf($event, 0, ['taetigkeit' => 'Zusatz']);
        $this->zeiten()->jetztKommen($this->person($event, 911), $this->akteur());
        $zweite = $this->person($event, 912);
        $this->zeiten()->jetztKommen($zweite, $this->akteur());

        $u = $this->vormerkung($zweite);
        $this->assertNotNull($u);
        $this->assertSame([2, 1], [$u->rang, $u->bedarf]);
    }
}

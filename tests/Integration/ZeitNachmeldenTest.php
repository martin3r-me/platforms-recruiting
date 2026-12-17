<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecZeitNachmeldung;
use Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver;
use Platform\Recruiting\Services\Zeit\DispoZeiten;
use Platform\Recruiting\Services\Zeit\PortalStempeln;
use Platform\Recruiting\Services\Zeit\ZeitNachmelden;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Zeit\Stempeluhr;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Ende nachmelden aus dem Portal (Markus 16.12.2026). Anlass: erster Check-in-Test RG20660 — Auschecken
 * vergessen, am naechsten Morgen stand nur „Zeitfenster vorbei“. Jetzt meldet der Mitarbeiter sein Ende;
 * die Zeit selbst bleibt offen, bis der Projektleiter freigibt (ZeitNachmeldenFreigabeTest).
 * Zeiten sind Berliner Ortszeit, Schicht 14:00–22:00, Fenster der Test-Regeln bis 23:00.
 */
class ZeitNachmeldenTest extends ZeitTestCase
{
    private object $schalter;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!Capsule::schema()->hasTable('rec_employees')) {
            Capsule::schema()->create('rec_employees', function ($t) {
                $t->increments('id');
                $t->unsignedBigInteger('team_id')->nullable();
                $t->string('uuid', 64)->nullable();
                $t->string('portal_token', 64)->nullable();
                $t->string('first_name')->nullable();
                $t->string('last_name')->nullable();
                $t->boolean('is_active')->default(true);
                $t->boolean('is_test')->default(false);
                $t->timestamp('portal_locked_at')->nullable();
                $t->softDeletes();
                $t->timestamps();
            });
        }
        if (!Capsule::schema()->hasTable('rec_applicant_settings')) {
            (require dirname(__DIR__, 2) . '/database/migrations/2026_02_09_000008_create_rec_applicant_settings_table.php')->up();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Capsule::table('rec_employees')->delete();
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
        $this->eigenerSchalter(true);
        $this->jetzt('13:30');
    }

    private function eigenerSchalter(bool $an): void
    {
        Capsule::table('rec_applicant_settings')->delete();
        Capsule::table('rec_applicant_settings')->insert([
            'team_id' => self::TEAM,
            'settings' => json_encode([ZeitNachmelden::SETTING_AKTIV => $an]),
        ]);
    }

    private function jetzt(string $uhr, string $tag = '2026-10-01'): Carbon
    {
        $t = Carbon::parse("{$tag} {$uhr}", 'Europe/Berlin');
        Carbon::setTestNow($t);

        return $t;
    }

    private function nachmelden(): ZeitNachmelden
    {
        return new ZeitNachmelden($this->schalter);
    }

    private function dienst(): PortalStempeln
    {
        return new PortalStempeln(new Stempeluhr($this->regeln()), $this->schalter, new DispoIdentityResolver(), $this->regeln(), $this->nachmelden());
    }

    private function zeiten(): DispoZeiten
    {
        return new DispoZeiten(new Stempeluhr($this->regeln()), $this->schalter, $this->regeln());
    }

    private function ma(int $id = 901, array $attr = []): RecEmployee
    {
        return RecEmployee::create(array_merge(['id' => $id, 'team_id' => self::TEAM, 'first_name' => 'Erika', 'last_name' => 'Muster', 'is_active' => true], $attr));
    }

    private function einsatz(int $person = 901, array $attr = [], array $event = []): RecDispoAssignment
    {
        return $this->assignment($this->event(array_merge(['name' => 'Gala Nacht'], $event)), array_merge([
            'rec_employee_id' => $person,
            'datum' => '2026-10-01',
            'von' => '14:00',
            'bis' => '22:00',
            'confirmed_at' => '2026-09-30 10:00:00',
            'reminder_sent_at' => '2026-09-29 10:00:00',
        ], $attr));
    }

    /** Eingecheckt um 13:30, Auschecken vergessen; es ist der naechste Morgen 09:40. @return array{0:RecEmployee,1:RecDispoAssignment} */
    private function vergessen(array $attr = [], array $event = []): array
    {
        $ma = $this->ma();
        $a = $this->einsatz(901, $attr, $event);
        $this->assertSame('ok', $this->dienst()->kommen($ma, $a->id, Carbon::now()));
        $this->jetzt('09:40', '2026-10-02');

        return [$ma, $a];
    }

    private function eintrag(RecDispoAssignment $a, int $person = 901): ?ZeitEintrag
    {
        return ZeitEintrag::finde('rec_employee', $person, 'rec_dispo_assignment', (int) $a->id);
    }

    public function test_vor_fensterschluss_kein_nachmelden(): void
    {
        $ma = $this->ma();
        $a = $this->einsatz();
        $this->dienst()->kommen($ma, $a->id, Carbon::now());

        $this->jetzt('22:30');
        $z = $this->dienst()->zeilen($ma, Carbon::now())[0];
        $this->assertTrue($z['kann_gehen']);
        $this->assertFalse($z['kann_nachmelden']);
        $this->assertNull($z['nachgemeldet']);
        $this->assertSame('nicht_erlaubt', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now()));
        $this->assertSame(0, RecZeitNachmeldung::query()->count());
    }

    public function test_nach_fensterschluss_meldet_und_zeit_bleibt_offen(): void
    {
        [$ma, $a] = $this->vergessen();

        $z = $this->dienst()->zeilen($ma, Carbon::now())[0];
        $this->assertTrue($z['fenster_vorbei']);
        $this->assertTrue($z['kann_nachmelden']);
        $this->assertNull($z['nachgemeldet']);

        $this->assertSame('ok', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now()));

        $e = $this->eintrag($a);
        $this->assertNull($e->gehen_at, 'die Zeit selbst bleibt offen');
        $n = RecZeitNachmeldung::query()->sole();
        $this->assertSame((int) $e->id, (int) $n->zeit_eintrag_id);
        $this->assertSame((int) $a->id, (int) $n->rec_dispo_assignment_id);
        $this->assertSame((int) $a->rec_dispo_event_id, (int) $n->rec_dispo_event_id);
        $this->assertSame(901, (int) $n->rec_employee_id);
        $this->assertSame(self::TEAM, (int) $n->team_id);
        $this->assertSame('2026-10-01 22:15', $n->gemeldet_gehen_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
        $this->assertSame('2026-10-02 09:40', $n->gemeldet_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
        $this->assertTrue($n->offen());

        $z = $this->dienst()->zeilen($ma, Carbon::now())[0];
        $this->assertSame('22:15', $z['nachgemeldet']);
        $this->assertTrue($z['kann_nachmelden'], 'aendern bleibt moeglich');

        $v = ZeitVerlauf::query()->where('rec_zeit_eintrag_id', $e->id)->where('art', ZeitNachmelden::ART)->sole();
        $this->assertSame(ZeitNachmelden::FELD, $v->feld);
        $this->assertNull($v->alt);
        $this->assertSame('01.10.2026 22:15', $v->neu);
        $this->assertSame('rec_employee', $v->akteur_typ);
        $this->assertSame('Erika Muster', $v->akteur_name);
    }

    public function test_zweite_meldung_ersetzt_die_erste(): void
    {
        [$ma, $a] = $this->vergessen();
        $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now());
        // Die erste wurde schon in der Sammelmeldung genannt: die neue Angabe muss neu gemeldet werden.
        RecZeitNachmeldung::query()->update(['gemeldet_tagesmeldung_at' => '2026-10-02 06:00:00', 'erneut_gemeldet_at' => '2026-10-02 06:00:00']);

        $this->jetzt('10:00', '2026-10-02');
        $this->assertSame('ok', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:45', Carbon::now()));

        $n = RecZeitNachmeldung::query()->sole();
        $this->assertSame('22:45', $n->gemeldet_gehen_at->setTimezone('Europe/Berlin')->format('H:i'));
        $this->assertNull($n->gemeldet_tagesmeldung_at);
        $this->assertNull($n->erneut_gemeldet_at);
        $v = ZeitVerlauf::query()->where('art', ZeitNachmelden::ART)->orderBy('id')->get();
        $this->assertCount(2, $v);
        $this->assertSame(['01.10.2026 22:15', '01.10.2026 22:45'], [$v[1]->alt, $v[1]->neu]);
    }

    public function test_grenzen_werden_abgewiesen(): void
    {
        [$ma, $a] = $this->vergessen();
        $d = $this->dienst();

        $this->assertSame('vor_kommen', $d->nachmelden($ma, $a->id, '2026-10-01', '13:30', Carbon::now()));
        $this->assertSame('zukunft', $d->nachmelden($ma, $a->id, '2026-10-02', '09:41', Carbon::now()));
        $this->assertSame('zu_lang', $d->nachmelden($ma, $a->id, '2026-10-02', '05:31', Carbon::now()));
        $this->assertSame('ungueltig', $d->nachmelden($ma, $a->id, '01.10.2026', '22:15', Carbon::now()));
        $this->assertSame('ungueltig', $d->nachmelden($ma, $a->id, '2026-10-01', '', Carbon::now()));
        $this->assertSame(0, RecZeitNachmeldung::query()->count());
        $this->assertSame(0, ZeitVerlauf::query()->where('art', ZeitNachmelden::ART)->count());

        $this->assertSame('ok', $d->nachmelden($ma, $a->id, '2026-10-02', '05:30', Carbon::now()), 'genau 16 Stunden nach dem Kommen');
    }

    public function test_erledigt_bleibt_verweigert(): void
    {
        [$ma, $a] = $this->vergessen();
        $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now());

        $this->assertSame('nicht_ausgecheckt', $this->zeiten()->erledigt($a, $this->akteur()));
        $this->assertNull($this->eintrag($a)->gesperrt_at);
    }

    /** Der Projektleiter hat inzwischen selbst ein Gehen eingetragen: es gibt nichts mehr nachzumelden. */
    public function test_schon_ausgecheckt_wird_abgewiesen(): void
    {
        [$ma, $a] = $this->vergessen();
        $this->assertSame('ok', $this->zeiten()->korrigieren($a, $this->akteur(), ['gehen_at' => '2026-10-01 22:00:00'], 'Teamleiter bestätigt'));

        $this->assertSame([], $this->dienst()->zeilen($ma, Carbon::now()));
        $this->assertSame('nicht_erlaubt', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now()));
        $this->assertSame(0, RecZeitNachmeldung::query()->count());
    }

    /** Direkt am Dienst: auch wer an PortalStempeln vorbei ruft, kann eine ausgecheckte oder erledigte Zeit nicht nachmelden. */
    public function test_dienst_weist_ausgecheckte_und_gesperrte_zeit_ab(): void
    {
        [$ma, $a] = $this->vergessen();
        $e = $this->eintrag($a);
        $gemeldet = \Carbon\CarbonImmutable::parse('2026-10-01 22:15', 'Europe/Berlin');
        $jetzt = \Carbon\CarbonImmutable::now();
        $akteur = $this->akteur('rec_employee', 901, 'Erika Muster');

        Capsule::table('rec_zeit_eintraege')->where('id', $e->id)->update(['gesperrt_at' => '2026-10-02 06:00:00']);
        $this->assertSame('gesperrt', $this->nachmelden()->melden($e->fresh(), $a, $akteur, $gemeldet, $jetzt));

        Capsule::table('rec_zeit_eintraege')->where('id', $e->id)->update(['gesperrt_at' => null, 'gehen_at' => '2026-10-01 20:00:00']);
        $this->assertSame('schon_ausgecheckt', $this->nachmelden()->melden($e->fresh(), $a, $akteur, $gemeldet, $jetzt));

        $this->assertSame(0, RecZeitNachmeldung::query()->count());
    }

    /**
     * Stempel haengt an der alten Anstellung, die Einbuchung inzwischen an der neuen (RG → MA): der Projektleiter
     * sieht diesen Stempel auf der Veranstaltungsseite nicht und koennte nichts freigeben — also kein Nachmelden.
     */
    public function test_stempel_der_alten_anstellung_kein_nachmelden(): void
    {
        [$ma, $a] = $this->vergessen();
        $a->forceFill(['rec_employee_id' => 902])->save();

        $z = $this->dienst()->zeilen($ma, Carbon::now())[0];
        $this->assertTrue($z['fenster_vorbei']);
        $this->assertFalse($z['kann_nachmelden']);
        $this->assertSame('nicht_erlaubt', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now()));
    }

    public function test_geloeschte_einbuchung_kein_nachmelden(): void
    {
        [$ma, $a] = $this->vergessen();
        $id = (int) $a->id;
        Capsule::table('rec_dispo_assignments')->where('id', $id)->delete();

        $z = $this->dienst()->zeilen($ma, Carbon::now())[0];
        $this->assertTrue($z['fenster_vorbei']);
        $this->assertFalse($z['kann_nachmelden']);
        $this->assertSame('nicht_erlaubt', $this->dienst()->nachmelden($ma, $id, '2026-10-01', '22:15', Carbon::now()));
        $this->assertSame(0, RecZeitNachmeldung::query()->count());
    }

    public function test_fremde_einbuchung_wird_verweigert(): void
    {
        [, $a] = $this->vergessen();
        $fremd = $this->ma(955, ['first_name' => 'Fremd']);

        $this->assertSame('nicht_erlaubt', $this->dienst()->nachmelden($fremd, $a->id, '2026-10-01', '22:15', Carbon::now()));
        $this->assertSame(0, RecZeitNachmeldung::query()->count());
    }

    public function test_schalter_aus_alles_wie_bisher(): void
    {
        [$ma, $a] = $this->vergessen();

        $this->eigenerSchalter(false);
        $this->assertFalse($this->nachmelden()->aktiv());
        $z = $this->dienst()->zeilen($ma, Carbon::now())[0];
        $this->assertTrue($z['fenster_vorbei']);
        $this->assertFalse($z['kann_nachmelden']);
        $this->assertNull($z['nachgemeldet']);
        $this->assertSame('nicht_erlaubt', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now()));

        $this->eigenerSchalter(true);
        $this->schalter->an = false;
        $this->assertFalse($this->nachmelden()->aktiv());
        $this->assertSame('aus', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now()));
        $this->assertSame(0, RecZeitNachmeldung::query()->count());
    }

    /** Ohne den fuenften Konstruktor-Parameter (alte Aufrufer) gibt es die zwei Schluessel trotzdem, nur eben aus. */
    public function test_ohne_tabelle_ist_der_dienst_aus(): void
    {
        [$ma, $a] = $this->vergessen();
        Capsule::schema()->rename('rec_zeit_nachmeldungen', 'rec_zeit_nachmeldungen_weg');
        try {
            $this->assertFalse($this->nachmelden()->aktiv());
            $z = $this->dienst()->zeilen($ma, Carbon::now())[0];
            $this->assertFalse($z['kann_nachmelden']);
            $this->assertSame('nicht_erlaubt', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now()));
        } finally {
            Capsule::schema()->rename('rec_zeit_nachmeldungen_weg', 'rec_zeit_nachmeldungen');
        }
    }

    public function test_zeit_nur_teamleiter_kein_nachmelden(): void
    {
        [$ma, $a] = $this->vergessen();
        Capsule::table('rec_dispo_events')->where('id', $a->rec_dispo_event_id)->update(['zeit_nur_teamleiter' => true]);

        $z = $this->dienst()->zeilen($ma, Carbon::now())[0];
        $this->assertFalse($z['kann_nachmelden']);
        $this->assertSame('nicht_erlaubt', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now()));
    }

    public function test_gesperrtes_portal_kein_nachmelden(): void
    {
        [$ma, $a] = $this->vergessen();
        Capsule::table('rec_employees')->where('id', 901)->update(['portal_locked_at' => '2026-10-02 06:00:00']);

        $this->assertSame('nicht_erlaubt', $this->dienst()->nachmelden($ma->fresh(), $a->id, '2026-10-01', '22:15', Carbon::now()));
    }

    /** Schicht ueber Mitternacht: das Ende liegt am Folgetag. */
    public function test_nachtschicht_ende_am_folgetag(): void
    {
        $ma = $this->ma();
        $a = $this->einsatz(901, ['von' => '18:00', 'bis' => '02:00']);
        $this->jetzt('17:30');
        $this->assertSame('ok', $this->dienst()->kommen($ma, $a->id, Carbon::now()));

        $this->jetzt('09:40', '2026-10-02');
        $this->assertTrue($this->dienst()->zeilen($ma, Carbon::now())[0]['kann_nachmelden']);
        $this->assertSame('ok', $this->dienst()->nachmelden($ma, $a->id, '2026-10-02', '01:30', Carbon::now()));
        $this->assertSame('01:30', $this->dienst()->zeilen($ma, Carbon::now())[0]['nachgemeldet']);
        $this->assertSame('2026-10-02 01:30', RecZeitNachmeldung::query()->sole()->gemeldet_gehen_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'));
    }
    /** Fund des Pruef-Laufs 17.12.: die Schicht wurde verlegt, das Fenster ist wieder offen, er checkt regulaer aus — die alte Angabe ist damit erledigt. */
    public function test_regulaeres_auschecken_loest_die_nachmeldung_ab(): void
    {
        [$ma, $a] = $this->vergessen();
        $this->assertSame('ok', $this->dienst()->nachmelden($ma, $a->id, '2026-10-01', '22:15', Carbon::now()));
        $a->forceFill(['datum' => '2026-10-02', 'von' => '08:00', 'bis' => '12:00'])->save();

        $this->assertSame('ok', $this->dienst()->gehen($ma, $a->id, Carbon::now()));

        $n = RecZeitNachmeldung::query()->sole();
        $this->assertSame(RecZeitNachmeldung::ERSETZT, $n->entscheidung);
        $this->assertSame('Erika Muster', $n->entschieden_von);
    }
}

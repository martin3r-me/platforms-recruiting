<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln;
use Platform\Recruiting\Zeit\Stempeluhr;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Stempeluhr mit den ECHTEN Rheingedeck-Regeln (Markus 17./18.11.2026): Check-in ab 30 Minuten vor
 * Schichtbeginn bis Schichtende, Check-out bis 4 Stunden danach, gespeichert wird die naechste
 * Viertelstunde. Schicht im Test: 01.10.2026 14:00–22:00 Ortszeit (UTC+2).
 */
class StempeluhrRundungTest extends ZeitTestCase
{
    private string $alteZone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alteZone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->alteZone);
        parent::tearDown();
    }

    private function uhr(): Stempeluhr
    {
        return new Stempeluhr(new RheingedeckZeitRegeln());
    }

    private function jetzt(string $ortszeit): void
    {
        Carbon::setTestNow(Carbon::parse($ortszeit, 'Europe/Berlin'));
    }

    private function eintrag(): ZeitEintrag
    {
        return ZeitEintrag::query()->firstOrFail();
    }

    public function test_kommen_wird_auf_die_viertelstunde_gerundet_die_echte_zeit_steht_am_verlauf(): void
    {
        $this->jetzt('2026-10-01 13:53:10');
        $this->assertSame('ok', $this->uhr()->kommen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST));

        // 14:00 Ortszeit = 12:00 UTC.
        $this->assertSame('2026-10-01 12:00:00', $this->eintrag()->kommen_at->format('Y-m-d H:i:s'));
        $v = ZeitVerlauf::query()->firstOrFail();
        $this->assertSame('2026-10-01 12:00:00', $v->neu);
        $this->assertSame('2026-10-01 11:53:10', $v->created_at->format('Y-m-d H:i:s'));
    }

    public function test_fenster_wird_an_der_echten_uhrzeit_geprueft_nicht_an_der_gerundeten(): void
    {
        // 13:29 wuerde auf 13:30 runden — das Fenster oeffnet aber erst um 13:30.
        $this->jetzt('2026-10-01 13:29:00');
        $this->assertSame('zu_frueh', $this->uhr()->kommen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST));
        $this->assertSame(0, ZeitEintrag::count());

        $this->jetzt('2026-10-01 13:31:00');
        $this->assertSame('ok', $this->uhr()->kommen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST));
        // Vor Schichtbeginn eingecheckt: gespeichert wird der Schichtbeginn (14:00 Ortszeit = 12:00 UTC).
        $this->assertSame('2026-10-01 12:00:00', $this->eintrag()->kommen_at->format('Y-m-d H:i:s'));
    }

    /** Markus 19./20.12.2026: vor Schichtbeginn eingecheckt zaehlt ab Schichtbeginn; die echte Zeit bleibt am Verlauf. */
    public function test_selbst_vor_schichtbeginn_bekommt_den_schichtbeginn(): void
    {
        $this->jetzt('2026-10-01 13:40:10');
        $this->assertSame('ok', $this->uhr()->kommen($this->bezug(), $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST));

        $this->assertSame('2026-10-01 12:00:00', $this->eintrag()->kommen_at->format('Y-m-d H:i:s'));
        $v = ZeitVerlauf::query()->firstOrFail();
        $this->assertSame('2026-10-01 12:00:00', $v->neu);
        $this->assertSame('2026-10-01 11:40:10', $v->created_at->format('Y-m-d H:i:s'), 'die echte Uhrzeit bleibt nachvollziehbar');
        $this->assertSame('selbst', $v->art);
    }

    public function test_selbst_nach_schichtbeginn_bekommt_die_gerundete_uhrzeit(): void
    {
        $this->jetzt('2026-10-01 15:31:00');
        $this->assertSame('ok', $this->uhr()->kommen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST));
        $this->assertSame('2026-10-01 13:30:00', $this->eintrag()->kommen_at->format('Y-m-d H:i:s'));
    }

    /** Auch der Knopf „Jetzt einchecken“ des Teamleiters zieht die Zeit nicht vor — das geht nur von Hand. */
    public function test_stellvertretend_vor_schichtbeginn_bekommt_ebenfalls_den_schichtbeginn(): void
    {
        $this->jetzt('2026-10-01 13:10:00');
        $this->assertSame('ok', $this->uhr()->kommen($this->bezug(), $this->akteur('user', 5, 'Tina Teamleiterin'), Stempeluhr::ART_STELLVERTRETEND));
        $this->assertSame('2026-10-01 12:00:00', $this->eintrag()->kommen_at->format('Y-m-d H:i:s'));
    }

    /** Nach vorne ziehen geht nur von Hand: mit Grund, und im Verlauf stehen alt, neu, wer und warum. */
    public function test_von_hand_laesst_sich_die_zeit_vor_den_schichtbeginn_ziehen_und_steht_im_verlauf(): void
    {
        $uhr = $this->uhr();
        $this->jetzt('2026-10-01 13:40:00');
        $uhr->kommen($this->bezug(), $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST);

        $this->jetzt('2026-10-01 14:30:00');
        $this->assertSame('ungueltig', $uhr->korrigieren($this->bezug(), $this->akteur('user', 5, 'Tina Teamleiterin (Eventzugang)'), ['kommen_at' => '2026-10-01 11:30:00'], ''), 'ohne Grund geht es nicht');
        $this->assertSame('ok', $uhr->korrigieren($this->bezug(), $this->akteur('user', 5, 'Tina Teamleiterin (Eventzugang)'), ['kommen_at' => '2026-10-01 11:30:00'], 'Aufbau ab 13:30'));

        $this->assertSame('2026-10-01 11:30:00', $this->eintrag()->kommen_at->format('Y-m-d H:i:s'));
        $v = ZeitVerlauf::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('kommen_at', $v->feld);
        $this->assertSame('2026-10-01 12:00:00', $v->alt);
        $this->assertSame('2026-10-01 11:30:00', $v->neu);
        $this->assertSame('korrektur', $v->art);
        $this->assertSame('Tina Teamleiterin (Eventzugang)', $v->akteur_name);
        $this->assertSame('Aufbau ab 13:30', $v->grund);
    }

    /**
     * Pruef-Lauf 20.12.: vor Schichtbeginn ein- und gleich wieder ausgecheckt. Das Kommen steht auf dem
     * Schichtbeginn, der Tipp zum Gehen liegt davor — das wird nicht abgelehnt, es zaehlen null Minuten.
     */
    public function test_auschecken_vor_schichtbeginn_nach_fruehem_einchecken_ergibt_null_minuten(): void
    {
        $uhr = $this->uhr();
        $this->jetzt('2026-10-01 13:40:00');
        $uhr->kommen($this->bezug(), $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST);

        $this->jetzt('2026-10-01 13:50:00');
        $this->assertSame('ok', $uhr->gehen($this->bezug(), $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST));
        $e = $this->eintrag();
        $this->assertSame('2026-10-01 12:00:00', $e->kommen_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-01 12:00:00', $e->gehen_at->format('Y-m-d H:i:s'));
    }

    /** Gegenprobe 20.12.: auch bei krummem Beginn (14:10) und einem Tipp, der dahinter runden wuerde (14:08 -> 14:15). */
    public function test_auschecken_vor_krummem_schichtbeginn_ergibt_null_minuten(): void
    {
        $uhr = $this->uhr();
        $b = $this->bezug(901, 1, '2026-10-01 14:10');
        $this->jetzt('2026-10-01 13:50:00');
        $uhr->kommen($b, $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST);
        $this->jetzt('2026-10-01 14:08:00');
        $this->assertSame('ok', $uhr->gehen($b, $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST));
        $e = $this->eintrag();
        $this->assertSame('2026-10-01 12:10:00', $e->kommen_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-01 12:10:00', $e->gehen_at->format('Y-m-d H:i:s'));
    }

    /** Gegenprobe 20.12.: gilt auch, wenn der Teamleiter per Knopf eingecheckt hat. */
    public function test_auschecken_vor_schichtbeginn_nach_einchecken_durch_den_teamleiter(): void
    {
        $uhr = $this->uhr();
        $this->jetzt('2026-10-01 13:40:00');
        $uhr->kommen($this->bezug(), $this->akteur('user', 5, 'Tina Teamleiterin'), Stempeluhr::ART_STELLVERTRETEND);
        $this->jetzt('2026-10-01 13:50:00');
        $this->assertSame('ok', $uhr->gehen($this->bezug(), $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST));
        $this->assertSame('2026-10-01 12:00:00', $this->eintrag()->gehen_at->format('Y-m-d H:i:s'));
    }

    /** Ein von Hand in die Zukunft gesetztes Kommen bleibt geschuetzt: Gehen davor ist ungueltig. */
    public function test_gehen_vor_einem_von_hand_gesetzten_kommen_bleibt_ungueltig(): void
    {
        $uhr = $this->uhr();
        $this->jetzt('2026-10-01 13:40:00');
        $uhr->kommen($this->bezug(), $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST);
        $this->assertSame('ok', $uhr->korrigieren($this->bezug(), $this->akteur('user', 5, 'Tina Teamleiterin'), ['kommen_at' => '2026-10-01 13:00:00'], 'kommt später'));

        $this->jetzt('2026-10-01 13:50:00');
        $this->assertSame('ungueltig', $uhr->gehen($this->bezug(), $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST));
        $this->assertNull($this->eintrag()->gehen_at);
    }

    public function test_ohne_schichtbeginn_wird_stellvertretend_nur_gerundet(): void
    {
        $this->jetzt('2026-10-01 13:40:00');
        $b = new \Platform\Recruiting\Zeit\ZeitBezug('rec_employee', 901, 'rec_dispo_assignment', 1, '2026-10-01', null, null, self::TEAM);
        $this->assertSame('ok', $this->uhr()->kommen($b, $this->akteur('user', 5, 'Tina Teamleiterin'), Stempeluhr::ART_STELLVERTRETEND));
        $this->assertSame('2026-10-01 11:45:00', $this->eintrag()->kommen_at->format('Y-m-d H:i:s'));
    }

    public function test_selbst_einchecken_endet_mit_dem_schichtende_stellvertretend_nicht(): void
    {
        $this->jetzt('2026-10-01 22:01:00');
        $this->assertSame('zu_spaet', $this->uhr()->kommen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST));
        $this->assertSame('ok', $this->uhr()->kommen($this->bezug(), $this->akteur('user', 5, 'Tina Teamleiterin'), Stempeluhr::ART_STELLVERTRETEND));
        $this->assertSame('2026-10-01 20:00:00', $this->eintrag()->kommen_at->format('Y-m-d H:i:s'));
    }

    public function test_selbst_auschecken_bis_vier_stunden_nach_schichtende(): void
    {
        $uhr = $this->uhr();
        $this->jetzt('2026-10-01 14:00:00');
        $uhr->kommen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST);

        $this->jetzt('2026-10-02 02:00:01');
        $this->assertSame('zu_spaet', $uhr->gehen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST));
        $this->assertNull($this->eintrag()->gehen_at);

        $this->jetzt('2026-10-02 01:58:00');
        $this->assertSame('ok', $uhr->gehen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST));
        // 02:00 Ortszeit = 00:00 UTC.
        $this->assertSame('2026-10-02 00:00:00', $this->eintrag()->gehen_at->format('Y-m-d H:i:s'));
    }

    public function test_gehen_in_derselben_viertelstunde_wie_kommen_ist_gueltig(): void
    {
        $uhr = $this->uhr();
        // Kommen 14:07 -> 14:00; Gehen 20 Sekunden spaeter rundet auf dieselbe Viertelstunde: gueltig, 0 Minuten.
        $this->jetzt('2026-10-01 14:07:00');
        $uhr->kommen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST);
        $this->assertSame('2026-10-01 12:00:00', $this->eintrag()->kommen_at->format('Y-m-d H:i:s'));

        $this->jetzt('2026-10-01 14:07:20');
        $this->assertSame('ok', $uhr->gehen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST));
        $this->assertSame('2026-10-01 12:00:00', $this->eintrag()->gehen_at->format('Y-m-d H:i:s'));
    }

    public function test_gehen_kurz_nach_einem_ungerundeten_kommen_wird_nicht_abgelehnt(): void
    {
        // Bestand von vor der Rundung: Kommen 14:05 Ortszeit. Gehen um 14:06:30 rundet auf 14:00 — VOR das Kommen.
        ZeitEintrag::create([
            'team_id' => self::TEAM, 'person_typ' => 'rec_employee', 'person_id' => 901,
            'bezug_typ' => 'rec_dispo_assignment', 'bezug_id' => 1, 'tag' => '2026-10-01',
            'kommen_at' => '2026-10-01 12:05:00',
        ]);
        $this->jetzt('2026-10-01 14:06:30');
        $this->assertSame('ok', $this->uhr()->gehen($this->bezug(), $this->akteur(), Stempeluhr::ART_SELBST));
        $this->assertSame('2026-10-01 12:05:00', $this->eintrag()->gehen_at->format('Y-m-d H:i:s'), 'nie vor dem Kommen');

        // Ein echtes Gehen VOR dem Kommen bleibt ungueltig.
        ZeitEintrag::query()->update(['gehen_at' => null]);
        $this->jetzt('2026-10-01 14:04:00');
        $this->assertSame('ungueltig', $this->uhr()->gehen($this->bezug(), $this->akteur(), Stempeluhr::ART_STELLVERTRETEND));
    }

    public function test_korrektur_wird_ebenfalls_gerundet(): void
    {
        $uhr = $this->uhr();
        $status = $uhr->korrigieren(
            $this->bezug(),
            $this->akteur('user', 5, 'Tina Teamleiterin'),
            ['kommen_at' => '2026-10-01 12:10:00', 'gehen_at' => '2026-10-01 20:22:00'],
            'Teamleiter bestaetigt',
        );
        $this->assertSame('ok', $status);
        $e = $this->eintrag();
        $this->assertSame('2026-10-01 12:15:00', $e->kommen_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-01 20:15:00', $e->gehen_at->format('Y-m-d H:i:s'));

        // Derselbe Wert noch einmal (gerundet identisch) ist keine Aenderung.
        $this->assertSame('unveraendert', $uhr->korrigieren($this->bezug(), $this->akteur('user', 5, 'T'), ['kommen_at' => '2026-10-01 12:14:00'], 'nochmal'));
    }
}

<?php

namespace Platform\Recruiting\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Platform\Recruiting\Services\Zeit\FrueheCheckinsAngleichen;
use Platform\Recruiting\Zeit\Stempeluhr;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitVerlauf;

/**
 * Markus 20.12.2026 („Ja bitte auf den Schichtbeginn ziehen“): Check-ins eines Tages, die vor dem geplanten
 * Schichtbeginn gespeichert sind, auf den Schichtbeginn setzen — mit Verlauf, ohne von Hand gesetzte,
 * gesperrte oder schon an ZAS uebergebene Zeiten anzufassen.
 * Schicht im Test: 01.10.2026 14:00–22:00 Ortszeit (= 12:00–20:00 UTC). Die Test-Regeln runden nicht.
 */
class ZeitFrueheCheckinsTest extends ZeitTestCase
{
    private string $alteZone;
    private ?\Platform\Recruiting\Models\RecDispoEvent $va = null;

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
        return new Stempeluhr($this->regeln());
    }

    private function dienst(): FrueheCheckinsAngleichen
    {
        return new FrueheCheckinsAngleichen($this->uhr(), new \Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln());
    }

    /** Legt die Einbuchung $bezug fuer $person an (Schicht bis 22:00), falls es sie noch nicht gibt. */
    private function einbuchung(int $person, int $bezug, string $datum = '2026-10-01', string $von = '14:00'): void
    {
        if (\Platform\Recruiting\Models\RecDispoAssignment::query()->whereKey($bezug)->exists()) {
            return;
        }
        $this->va ??= $this->event();
        Capsule::table('rec_dispo_assignments')->insert([
            'id' => $bezug, 'uuid' => 'fz-' . $bezug, 'ds_ref' => 'DS-F' . $bezug, 'rec_dispo_event_id' => $this->va->id, 'pnr_raw' => 'RG' . $person,
            'rec_employee_id' => $person, 'datum' => $datum, 'von' => $von, 'bis' => '22:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Stempelt Person $person an Einbuchung $bezug um $ortszeit (selbst). */
    private function stemple(int $person, int $bezug, string $ortszeit, string $art = Stempeluhr::ART_SELBST): ZeitEintrag
    {
        $this->einbuchung($person, $bezug);
        Carbon::setTestNow(Carbon::parse($ortszeit, 'Europe/Berlin'));
        $this->assertSame('ok', $this->uhr()->kommen($this->bezug($person, $bezug), $this->akteur('rec_employee', $person, 'Max Muster'), $art));

        return ZeitEintrag::query()->where('person_id', $person)->where('bezug_id', $bezug)->firstOrFail();
    }

    private function kommen(int $eintragId): string
    {
        return ZeitEintrag::query()->findOrFail($eintragId)->kommen_at->format('Y-m-d H:i:s');
    }

    public function test_probelauf_nennt_die_fruehen_checkins_und_schreibt_nichts(): void
    {
        $frueh = $this->stemple(901, 1, '2026-10-01 13:45');
        $puenktlich = $this->stemple(902, 2, '2026-10-01 14:00');
        $spaet = $this->stemple(903, 3, '2026-10-01 14:30');

        $b = $this->dienst()->laufe('2026-10-01', null, false);

        $this->assertCount(1, $b['geaendert']);
        $this->assertSame(['eintrag' => (int) $frueh->id, 'einbuchung' => 1, 'akte' => 901, 'alt' => '13:45', 'neu' => '14:00'], $b['geaendert'][0]);
        $this->assertSame([], $b['uebersprungen']);
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($frueh->id), 'Probelauf schreibt nichts');
        $this->assertSame(3, ZeitVerlauf::count());
        $this->assertSame('2026-10-01 12:00:00', $this->kommen($puenktlich->id));
        $this->assertSame('2026-10-01 12:30:00', $this->kommen($spaet->id));
    }

    public function test_scharf_setzt_auf_den_schichtbeginn_und_schreibt_den_verlauf(): void
    {
        $frueh = $this->stemple(901, 1, '2026-10-01 13:45');
        $auchFrueh = $this->stemple(904, 4, '2026-10-01 13:30', Stempeluhr::ART_STELLVERTRETEND);
        $spaet = $this->stemple(903, 3, '2026-10-01 14:30');
        Carbon::setTestNow(Carbon::parse('2026-10-03 09:00', 'Europe/Berlin'));

        $b = $this->dienst()->laufe('2026-10-01', null, true);

        // Pruef-Lauf 20.12.: „Jetzt einchecken“ des Teamleiters war bisher der Weg, jemanden bewusst frueher
        // einzuchecken (kein Zeitfenster) — das bleibt stehen und wird genannt, ein Mensch sieht es an.
        $this->assertCount(1, $b['geaendert']);
        $this->assertSame('2026-10-01 12:00:00', $this->kommen($frueh->id));
        $this->assertSame('2026-10-01 11:30:00', $this->kommen($auchFrueh->id), 'vom Teamleiter per Knopf eingecheckt: bleibt');
        $this->assertSame([['eintrag' => (int) $auchFrueh->id, 'einbuchung' => 4, 'akte' => 904, 'grund' => 'teamleiter']], $b['uebersprungen']);
        $this->assertSame('2026-10-01 12:30:00', $this->kommen($spaet->id));

        $v = ZeitVerlauf::query()->where('rec_zeit_eintrag_id', $frueh->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame('kommen_at', $v->feld);
        $this->assertSame('2026-10-01 11:45:00', $v->alt);
        $this->assertSame('2026-10-01 12:00:00', $v->neu);
        $this->assertSame('korrektur', $v->art);
        $this->assertSame('system', $v->akteur_typ);
        $this->assertSame(FrueheCheckinsAngleichen::GRUND, $v->grund);
        $this->assertSame(1, ZeitVerlauf::query()->where('rec_zeit_eintrag_id', $spaet->id)->count(), 'spaeter Check-in: keine neue Zeile');

        // Zweiter Lauf: nichts mehr zu tun, nichts doppelt.
        $anzahl = ZeitVerlauf::count();
        $nochmal = $this->dienst()->laufe('2026-10-01', null, true);
        $this->assertSame([], $nochmal['geaendert']);
        $this->assertSame($anzahl, ZeitVerlauf::count());
    }

    public function test_von_hand_vorgezogene_zeit_bleibt_stehen(): void
    {
        $e = $this->stemple(901, 1, '2026-10-01 14:00');
        $this->assertSame('ok', $this->uhr()->korrigieren($this->bezug(901, 1), $this->akteur('user', 5, 'Tina Teamleiterin'), ['kommen_at' => '2026-10-01 11:30:00'], 'Aufbau ab 13:30'));

        $b = $this->dienst()->laufe('2026-10-01', null, true);

        $this->assertSame([], $b['geaendert']);
        $this->assertSame([['eintrag' => (int) $e->id, 'einbuchung' => 1, 'akte' => 901, 'grund' => 'von_hand']], $b['uebersprungen']);
        $this->assertSame('2026-10-01 11:30:00', $this->kommen($e->id));
    }

    public function test_gesperrte_zeit_bleibt_stehen_und_wird_genannt(): void
    {
        $e = $this->stemple(901, 1, '2026-10-01 13:45');
        Carbon::setTestNow(Carbon::parse('2026-10-01 22:00', 'Europe/Berlin'));
        $this->uhr()->gehen($this->bezug(901, 1), $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST);
        $this->uhr()->sperren($e, $this->akteur(), 'erledigt');

        // Schon der Probelauf nennt sie als „bleibt“, nicht als „würde geändert“.
        $probe = $this->dienst()->laufe('2026-10-01', null, false);
        $this->assertSame([], $probe['geaendert']);
        $this->assertSame('gesperrt', $probe['uebersprungen'][0]['grund']);

        $b = $this->dienst()->laufe('2026-10-01', null, true);

        $this->assertSame([], $b['geaendert']);
        $this->assertSame('gesperrt', $b['uebersprungen'][0]['grund']);
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($e->id));
    }

    public function test_schon_an_zas_uebergebene_zeit_bleibt_stehen(): void
    {
        $e = $this->stemple(901, 1, '2026-10-01 13:45');
        ZeitEintrag::query()->whereKey($e->id)->update(['zas_exported_at' => '2026-10-02 08:00:00']);

        $b = $this->dienst()->laufe('2026-10-01', null, true);

        $this->assertSame([], $b['geaendert']);
        $this->assertSame('an_zas', $b['uebersprungen'][0]['grund']);
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($e->id));
    }

    public function test_ausgecheckt_vor_schichtbeginn_bleibt_stehen(): void
    {
        $e = $this->stemple(901, 1, '2026-10-01 13:35');
        Carbon::setTestNow(Carbon::parse('2026-10-01 13:50', 'Europe/Berlin'));
        $this->uhr()->gehen($this->bezug(901, 1), $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST);

        $probe = $this->dienst()->laufe('2026-10-01', null, false);
        $this->assertSame([], $probe['geaendert']);
        $this->assertSame('ende_vor_beginn', $probe['uebersprungen'][0]['grund']);

        $b = $this->dienst()->laufe('2026-10-01', null, true);

        $this->assertSame([], $b['geaendert']);
        $this->assertSame('ende_vor_beginn', $b['uebersprungen'][0]['grund']);
        $this->assertSame('2026-10-01 11:35:00', $this->kommen($e->id));
    }

    public function test_schichtbeginn_ausserhalb_der_viertelstunde_wird_nicht_gerundet_sondern_genannt(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-01 13:45', 'Europe/Berlin'));
        $this->einbuchung(901, 1, '2026-10-01', '14:10');
        $b = $this->bezug(901, 1, '2026-10-01 14:10');
        $this->uhr()->kommen($b, $this->akteur('rec_employee', 901, 'Max Muster'), Stempeluhr::ART_SELBST);
        $e = ZeitEintrag::query()->firstOrFail();

        $bericht = $this->dienst()->laufe('2026-10-01', null, true);

        $this->assertSame([], $bericht['geaendert']);
        $this->assertSame('beginn_krumm', $bericht['uebersprungen'][0]['grund']);
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($e->id));
    }

    public function test_nur_der_genannte_tag_und_das_genannte_team(): void
    {
        $heute = $this->stemple(901, 1, '2026-10-01 13:45');
        Carbon::setTestNow(Carbon::parse('2026-10-02 13:45', 'Europe/Berlin'));
        $this->einbuchung(902, 2, '2026-10-02');
        $this->uhr()->kommen($this->bezug(902, 2, '2026-10-02 14:00', '2026-10-02 22:00'), $this->akteur('rec_employee', 902, 'Max Muster'), Stempeluhr::ART_SELBST);
        $morgen = ZeitEintrag::query()->where('person_id', 902)->firstOrFail();

        $this->assertSame([], $this->dienst()->laufe('2026-10-01', self::TEAM + 1, true)['geaendert'], 'anderes Team: nichts');
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($heute->id));

        $b = $this->dienst()->laufe('2026-10-01', self::TEAM, true);
        $this->assertCount(1, $b['geaendert']);
        $this->assertSame('2026-10-01 12:00:00', $this->kommen($heute->id));
        $this->assertSame('2026-10-02 11:45:00', $this->kommen($morgen->id), 'anderer Tag bleibt');
    }

    /** Pruef-Lauf 20.12.: massgeblich ist der Schichtbeginn von HEUTE an der Einbuchung, nicht der vom Stempel. */
    public function test_nach_dem_checkin_verschobene_schicht_bleibt_stehen_und_wird_genannt(): void
    {
        $e = $this->stemple(901, 1, '2026-10-01 13:45');
        Capsule::table('rec_dispo_assignments')->where('id', 1)->update(['von' => '13:00']);

        foreach ([false, true] as $schreiben) {
            $b = $this->dienst()->laufe('2026-10-01', null, $schreiben);
            $this->assertSame([], $b['geaendert']);
            $this->assertSame('schicht_verschoben', $b['uebersprungen'][0]['grund']);
        }
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($e->id));
    }

    public function test_ohne_einbuchung_bleibt_die_zeit_stehen(): void
    {
        $e = $this->stemple(901, 1, '2026-10-01 13:45');
        Capsule::table('rec_dispo_assignments')->where('id', 1)->delete();

        $b = $this->dienst()->laufe('2026-10-01', null, true);
        $this->assertSame([], $b['geaendert']);
        $this->assertSame('einbuchung_fehlt', $b['uebersprungen'][0]['grund']);
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($e->id));
    }

    /** Gegenprobe 20.12.: die Zeile gehoert inzwischen jemand anderem (Personenwechsel in ZAS). */
    public function test_einbuchung_gehoert_inzwischen_jemand_anderem(): void
    {
        $e = $this->stemple(901, 1, '2026-10-01 13:45');
        Capsule::table('rec_dispo_assignments')->where('id', 1)->update(['rec_employee_id' => 955]);

        $b = $this->dienst()->laufe('2026-10-01', null, true);
        $this->assertSame([], $b['geaendert']);
        $this->assertSame('einbuchung_fehlt', $b['uebersprungen'][0]['grund']);
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($e->id));
    }

    /** @return array{0: int, 1: string} */
    private function befehl(array $options): array
    {
        $command = new \Platform\Recruiting\Console\Commands\ZeitFrueheCheckins();
        $command->setLaravel(new ZeitFrueheCheckinsFakeLaravel());
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        $code = $command->run(new \Symfony\Component\Console\Input\ArrayInput($options, $command->getDefinition()), $output);

        return [$code, $output->fetch()];
    }

    public function test_befehl_probelauf_dann_scharf_nennt_nur_kennungen(): void
    {
        $frueh = $this->stemple(901, 1, '2026-10-01 13:45');
        $hand = $this->stemple(902, 2, '2026-10-01 14:00');
        $this->uhr()->korrigieren($this->bezug(902, 2), $this->akteur('user', 5, 'Tina Teamleiterin'), ['kommen_at' => '2026-10-01 11:30:00'], 'Aufbau');

        $this->stemple(903, 3, '2026-10-01 13:10', Stempeluhr::ART_STELLVERTRETEND);

        [$code, $aus] = $this->befehl(['--tag' => '2026-10-01']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Einbuchung 1 (Akte 901): 13:45 -> 14:00', $aus);
        $this->assertStringContainsString('Einbuchung 2 (Akte 902): von Hand gesetzt, bleibt', $aus);
        $this->assertStringContainsString('Einbuchung 3 (Akte 903): von Teamleiter oder Disposition eingecheckt, bleibt (bitte ansehen)', $aus);
        $this->assertStringContainsString('1 Check-in(s) vor Schichtbeginn wuerden auf den Schichtbeginn gesetzt, 2 nicht angefasst.', $aus);
        $this->assertStringContainsString('Probelauf — nichts geschrieben.', $aus);
        $this->assertStringNotContainsString('Muster', $aus);
        $this->assertStringNotContainsString('Tina', $aus);
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($frueh->id));

        [$code, $aus] = $this->befehl(['--tag' => '2026-10-01', '--ausfuehren' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('1 Check-in(s) vor Schichtbeginn auf den Schichtbeginn gesetzt, 2 nicht angefasst.', $aus);
        $this->assertStringContainsString('Ausgefuehrt.', $aus);
        $this->assertSame('2026-10-01 12:00:00', $this->kommen($frueh->id));
        $this->assertSame('2026-10-01 11:30:00', $this->kommen($hand->id));
    }

    public function test_befehl_ohne_oder_mit_falschem_tag_schreibt_nichts(): void
    {
        $frueh = $this->stemple(901, 1, '2026-10-01 13:45');
        foreach ([['--ausfuehren' => true], ['--tag' => '01.10.2026', '--ausfuehren' => true], ['--tag' => '2026-10-01', '--team' => 'x', '--ausfuehren' => true]] as $o) {
            [$code, $aus] = $this->befehl($o);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('Es wird nichts geschrieben.', $aus);
        }
        $this->assertSame('2026-10-01 11:45:00', $this->kommen($frueh->id));
    }

    public function test_befehl_ist_angemeldet(): void
    {
        $this->assertStringContainsString('Commands\\ZeitFrueheCheckins::class', (string) file_get_contents(dirname(__DIR__, 2) . '/src/RecruitingServiceProvider.php'));
    }

    public function test_ungueltiger_tag_wird_abgelehnt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->dienst()->laufe('18.12.2026', null, false);
    }
}

final class ZeitFrueheCheckinsFakeLaravel extends \Illuminate\Container\Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}

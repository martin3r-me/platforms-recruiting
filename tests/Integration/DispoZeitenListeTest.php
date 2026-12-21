<?php

namespace Platform\Recruiting\Tests\Integration;

use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Services\Zeit\DispoZeitenListe;
use Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln;
use Platform\Recruiting\Zeit\ZeitEintrag;

/**
 * Zeiten-Ansicht der Veranstaltung (Markus 19.12.2026: „eine extra Spalte einbauen, Pause mit anzeigen, dass wir
 * auf Startzeit, auf Pause, auf Endzeit filtern können … ist ungleich gefiltert auf einen Wert“).
 * Einsatz 01.10.2026 14:00–22:00 Berliner Zeit (= 12:00–20:00 UTC), echte Rheingedeck-Regeln fuer die Pause.
 */
class DispoZeitenListeTest extends ZeitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Waehrend der Schicht: ohne feste Uhrzeit gaelte heute jeder Eingecheckte als „nicht ausgecheckt“.
        \Carbon\Carbon::setTestNow('2026-10-01 13:00:00');
    }

    private function liste(): DispoZeitenListe
    {
        return new DispoZeitenListe(new RheingedeckZeitRegeln());
    }

    private function einbuchung(array $attrs = []): RecDispoAssignment
    {
        $this->va ??= $this->event();

        return $this->assignment($this->va, array_merge(['rec_employee_id' => 901, 'datum' => '2026-10-01', 'von' => '14:00', 'bis' => '22:00'], $attrs));
    }

    private ?\Platform\Recruiting\Models\RecDispoEvent $va = null;

    private function eintrag(RecDispoAssignment $a, array $felder = []): ZeitEintrag
    {
        return ZeitEintrag::create(array_merge([
            'team_id' => self::TEAM, 'person_typ' => 'rec_employee', 'person_id' => (int) $a->rec_employee_id,
            'bezug_typ' => 'rec_dispo_assignment', 'bezug_id' => $a->id, 'tag' => '2026-10-01',
            'soll_von_at' => '2026-10-01 12:00:00', 'soll_bis_at' => '2026-10-01 20:00:00',
        ], $felder));
    }

    public function test_ohne_stempel_ist_alles_leer_und_nichts_weicht_ab(): void
    {
        $z = $this->liste()->zeile($this->einbuchung(), null);

        $this->assertSame('14:00–22:00', $z['soll']);
        $this->assertSame('', $z['start']);
        $this->assertSame('', $z['ende']);
        $this->assertNull($z['pause']);
        $this->assertNull($z['stunden']);
        $this->assertSame('offen', $z['zustand']);
        $this->assertFalse($z['gesperrt']);
        $this->assertSame([], $z['abweichung']);
    }

    public function test_eingecheckt_puenktlich_und_zu_spaet(): void
    {
        $a = $this->einbuchung();
        $puenktlich = $this->liste()->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']));
        $this->assertSame('14:00', $puenktlich['start']);
        $this->assertSame('', $puenktlich['ende']);
        $this->assertNull($puenktlich['pause'], 'Pause erst nach dem Auschecken');
        $this->assertSame('eingecheckt', $puenktlich['zustand']);
        $this->assertSame([], $puenktlich['abweichung']);

        $b = $this->einbuchung(['rec_employee_id' => 902]);
        $spaet = $this->liste()->zeile($b, $this->eintrag($b, ['kommen_at' => '2026-10-01 12:30:00']));
        $this->assertSame('14:30', $spaet['start']);
        $this->assertSame(['start'], $spaet['abweichung']);

        $c = $this->einbuchung(['rec_employee_id' => 903]);
        $frueher = $this->liste()->zeile($c, $this->eintrag($c, ['kommen_at' => '2026-10-01 11:30:00']));
        $this->assertSame(['start'], $frueher['abweichung'], 'von Hand vorgezogen weicht auch ab');
    }

    public function test_ausgecheckt_nach_plan_mit_regelpause_und_stunden(): void
    {
        $a = $this->einbuchung();
        $z = $this->liste()->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00']));

        $this->assertSame('22:00', $z['ende']);
        $this->assertSame(30, $z['pause'], '8 Stunden anwesend: 30 Minuten');
        $this->assertFalse($z['pause_von_hand']);
        $this->assertSame('7:30', $z['stunden']);
        $this->assertSame('ausgecheckt', $z['zustand']);
        $this->assertSame([], $z['abweichung']);
    }

    public function test_ende_und_pause_weichen_ab(): void
    {
        $a = $this->einbuchung();
        $z = $this->liste()->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:30:00', 'pause_minuten' => 0]));
        $this->assertSame('22:30', $z['ende']);
        $this->assertSame(0, $z['pause']);
        $this->assertTrue($z['pause_von_hand']);
        $this->assertSame('8:30', $z['stunden']);
        $this->assertSame(['ende', 'pause'], $z['abweichung']);

        // Von Hand auf genau den Regelwert gesetzt: keine Abweichung.
        $b = $this->einbuchung(['rec_employee_id' => 902]);
        $gleich = $this->liste()->zeile($b, $this->eintrag($b, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00', 'pause_minuten' => 30]));
        $this->assertFalse($gleich['pause_von_hand']);
        $this->assertSame([], $gleich['abweichung']);
    }

    public function test_erledigt_ist_gesperrt(): void
    {
        $a = $this->einbuchung();
        $z = $this->liste()->zeile($a, $this->eintrag($a, [
            'kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00', 'gesperrt_at' => '2026-10-02 08:00:00', 'gesperrt_grund' => 'erledigt',
        ]));
        $this->assertTrue($z['gesperrt']);
        $this->assertSame('erledigt', $z['zustand']);
    }

    public function test_nachtschicht_ende_am_folgetag_ist_keine_abweichung(): void
    {
        $a = $this->einbuchung(['von' => '17:00', 'bis' => '01:00']);
        // 17:00 Ortszeit = 15:00 UTC, 01:00 am Folgetag = 23:00 UTC.
        $z = $this->liste()->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 15:00:00', 'gehen_at' => '2026-10-01 23:00:00']));
        $this->assertSame('17:00–01:00', $z['soll']);
        $this->assertSame('17:00', $z['start']);
        $this->assertSame('01:00', $z['ende']);
        $this->assertSame([], $z['abweichung']);

        // Gleiche Uhrzeit, falscher Tag (24 Stunden zu spaet): das IST eine Abweichung.
        $b = $this->einbuchung(['rec_employee_id' => 902, 'von' => '17:00', 'bis' => '01:00']);
        $tagDaneben = $this->liste()->zeile($b, $this->eintrag($b, ['kommen_at' => '2026-10-01 15:00:00', 'gehen_at' => '2026-10-02 23:00:00']));
        $this->assertSame(['ende'], $tagDaneben['abweichung']);
    }

    public function test_ohne_geplantes_ende_wird_das_ende_nicht_verglichen(): void
    {
        $a = $this->einbuchung(['bis' => null]);
        $z = $this->liste()->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 19:00:00']));
        $this->assertSame('14:00', $z['soll']);
        $this->assertSame([], $z['abweichung']);
    }

    private function zeilen(): array
    {
        $l = $this->liste();
        $a = $this->einbuchung(['rec_employee_id' => 901]);
        $b = $this->einbuchung(['rec_employee_id' => 902]);
        $c = $this->einbuchung(['rec_employee_id' => 903]);
        $d = $this->einbuchung(['rec_employee_id' => 904]);

        return [
            'plan' => $l->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00'])),
            'spaet' => $l->zeile($b, $this->eintrag($b, ['kommen_at' => '2026-10-01 12:30:00', 'gehen_at' => '2026-10-01 20:00:00'])),
            'da' => $l->zeile($c, $this->eintrag($c, ['kommen_at' => '2026-10-01 12:00:00'])),
            'fehlt' => $l->zeile($d, null),
        ];
    }

    private function treffer(array $zeilen, array $filter): array
    {
        return array_keys(array_filter($zeilen, fn ($z) => $this->liste()->passt($z, $filter)));
    }

    public function test_filter_ist_und_ist_nicht(): void
    {
        $z = $this->zeilen();

        $this->assertSame(['plan', 'spaet', 'da', 'fehlt'], $this->treffer($z, []), 'ohne Filter alles');
        $this->assertSame(['plan', 'da'], $this->treffer($z, ['start' => ['14:00']]));
        $this->assertSame(['spaet', 'fehlt'], $this->treffer($z, ['start' => ['14:00'], 'start_nicht' => true]), 'ist nicht 14:00 — auch wer gar nicht da ist');
        $this->assertSame(['plan', 'spaet'], $this->treffer($z, ['ende' => ['22:00']]));
        $this->assertSame(['da', 'fehlt'], $this->treffer($z, ['ende' => ['22:00'], 'ende_nicht' => true]));
        $this->assertSame(['fehlt'], $this->treffer($z, ['start' => ['']]), 'leer = kein Start');
        // Pause: plan 8 Std -> 30, spaet 7,5 Std -> 30, da/fehlt ohne Pause.
        $this->assertSame(['plan', 'spaet'], $this->treffer($z, ['pause' => ['30']]));
        $this->assertSame(['da', 'fehlt'], $this->treffer($z, ['pause' => ['30'], 'pause_nicht' => true]));
        // Mehrere Filter gelten zusammen.
        $this->assertSame(['spaet'], $this->treffer($z, ['start' => ['14:00'], 'start_nicht' => true, 'ende' => ['22:00']]));
        // „ist nicht“ ohne angehakten Wert filtert nicht.
        $this->assertSame(['plan', 'spaet', 'da', 'fehlt'], $this->treffer($z, ['start' => [], 'start_nicht' => true]));
    }

    public function test_schnellfilter_weicht_vom_plan_ab(): void
    {
        $this->assertSame(['spaet'], $this->treffer($this->zeilen(), ['abweichung' => true]));
    }

    public function test_optionen_mit_anzahl_sortiert_leer_zuletzt(): void
    {
        $z = $this->zeilen();
        $l = $this->liste();

        $this->assertSame([
            ['value' => '14:00', 'label' => '14:00', 'count' => 2],
            ['value' => '14:30', 'label' => '14:30', 'count' => 1],
            ['value' => '', 'label' => 'kein Start', 'count' => 1],
        ], $l->optionen($z, 'start'));
        $this->assertSame([
            ['value' => '22:00', 'label' => '22:00', 'count' => 2],
            ['value' => '', 'label' => 'kein Ende', 'count' => 2],
        ], $l->optionen($z, 'ende'));
        $this->assertSame([
            ['value' => '30', 'label' => '30 Min', 'count' => 2],
            ['value' => '', 'label' => 'noch offen', 'count' => 2],
        ], $l->optionen($z, 'pause'));
    }

    public function test_pause_null_minuten_ist_ein_eigener_wert(): void
    {
        $a = $this->einbuchung();
        $z = ['kurz' => $this->liste()->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 16:00:00']))];
        $this->assertSame(0, $z['kurz']['pause']);
        $this->assertSame([['value' => '0', 'label' => 'keine Pause', 'count' => 1]], $this->liste()->optionen($z, 'pause'));
        $this->assertSame(['kurz'], $this->treffer($z, ['pause' => ['0']]));
        $this->assertSame([], $this->treffer($z, ['pause' => ['']]));
    }

    /** Prüf-Lauf 20.12.: ohne geplanten Beginn zeigt „Geplant“ nichts — dann wird auch nichts als Abweichung markiert. */
    public function test_ohne_geplanten_beginn_keine_abweichung(): void
    {
        $a = $this->einbuchung(['von' => null, 'bis' => '22:00']);
        $z = $this->liste()->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 12:10:00', 'gehen_at' => '2026-10-01 19:00:00']));
        $this->assertSame('', $z['soll']);
        $this->assertSame([], $z['abweichung']);
    }

    /** Alte Stempel aus der Zeit vor der Rundung tragen Sekunden: 14:00:37 ist „14:00“ und keine Abweichung. */
    public function test_sekunden_machen_keine_abweichung(): void
    {
        $a = $this->einbuchung();
        $z = $this->liste()->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:37', 'gehen_at' => '2026-10-01 20:00:59']));
        $this->assertSame('14:00', $z['start']);
        $this->assertSame([], $z['abweichung']);

        $b = $this->einbuchung(['rec_employee_id' => 902]);
        $minute = $this->liste()->zeile($b, $this->eintrag($b, ['kommen_at' => '2026-10-01 12:01:00', 'gehen_at' => '2026-10-01 19:59:00']));
        $this->assertSame(['start', 'ende'], $minute['abweichung']);
    }

    /**
     * Sebastian 20.12.2026: „wenn jemand 4h nach seiner schicht nicht ausgecheckt ist soll er nicht den status ist da
     * haben sondern nicht ausgecheckt“. Schicht bis 22:00 → ab 02:00 des Folgetags (Berlin) = 00:00 UTC.
     */
    public function test_vier_stunden_nach_schichtende_ohne_auschecken_heisst_nicht_ausgecheckt(): void
    {
        $a = $this->einbuchung();
        $e = $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00']);
        $um = fn (string $utc) => $this->liste()->zeile($a, $e, new \DateTimeImmutable($utc . ' UTC'))['zustand'];

        $this->assertSame('eingecheckt', $um('2026-10-01 20:30:00'), 'kurz nach Schichtende');
        $this->assertSame('eingecheckt', $um('2026-10-02 00:00:00'), 'genau 4 Stunden: Auschecken geht noch');
        $this->assertSame('vergessen', $um('2026-10-02 00:00:01'));
        $this->assertSame('vergessen', $um('2026-10-05 09:00:00'));

        // Ausgecheckt, gar nicht da oder erledigt: nie.
        $b = $this->einbuchung(['rec_employee_id' => 902]);
        $fertig = $this->eintrag($b, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 20:00:00']);
        $spaet = new \DateTimeImmutable('2026-10-05 09:00:00 UTC');
        $this->assertSame('ausgecheckt', $this->liste()->zeile($b, $fertig, $spaet)['zustand']);
        $this->assertSame('offen', $this->liste()->zeile($b, null, $spaet)['zustand']);
        $this->assertFalse($this->liste()->nichtAusgecheckt($b, null, $spaet));
        $this->assertFalse($this->liste()->nichtAusgecheckt($b, $fertig, $spaet));
        $this->assertTrue($this->liste()->nichtAusgecheckt($a, $e, $spaet));
    }

    public function test_nicht_ausgecheckt_nachtschicht_zaehlt_ab_dem_echten_ende(): void
    {
        // 17:00–01:00: Ende 23:00 UTC, also „nicht ausgecheckt“ ab 03:00 UTC.
        $a = $this->einbuchung(['von' => '17:00', 'bis' => '01:00']);
        $e = $this->eintrag($a, ['kommen_at' => '2026-10-01 15:00:00']);
        $this->assertFalse($this->liste()->nichtAusgecheckt($a, $e, new \DateTimeImmutable('2026-10-02 02:59:00 UTC')));
        $this->assertTrue($this->liste()->nichtAusgecheckt($a, $e, new \DateTimeImmutable('2026-10-02 03:01:00 UTC')));
    }

    /** Markus 21.12.2026: „was passiert, wenn der Mitarbeiter über 10h gearbeitet hat“ — sichtbar machen. Gezaehlt wird Arbeitszeit ohne Pause. */
    public function test_ueber_zehn_stunden_arbeitszeit_wird_markiert(): void
    {
        // 14:00–00:45 = 10:45 anwesend, 45 Min Pause (ueber 9 Std.) = 10:00 Arbeitszeit: genau 10 ist erlaubt.
        $a = $this->einbuchung();
        $genau = $this->liste()->zeile($a, $this->eintrag($a, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 22:45:00']));
        $this->assertSame(600, $genau['minuten']);
        $this->assertSame('10:00', $genau['stunden']);
        $this->assertFalse($genau['ueber_zehn']);

        $b = $this->einbuchung(['rec_employee_id' => 902]);
        $drueber = $this->liste()->zeile($b, $this->eintrag($b, ['kommen_at' => '2026-10-01 12:00:00', 'gehen_at' => '2026-10-01 23:00:00']));
        $this->assertSame(615, $drueber['minuten']);
        $this->assertTrue($drueber['ueber_zehn']);

        $c = $this->einbuchung(['rec_employee_id' => 903]);
        $offen = $this->liste()->zeile($c, $this->eintrag($c, ['kommen_at' => '2026-10-01 12:00:00']));
        $this->assertNull($offen['minuten']);
        $this->assertFalse($offen['ueber_zehn']);

        $z = ['genau' => $genau, 'drueber' => $drueber, 'offen' => $offen];
        $this->assertSame(['drueber'], $this->treffer($z, ['ueber_zehn' => true]));
        $this->assertSame(['genau', 'drueber', 'offen'], $this->treffer($z, ['ueber_zehn' => false]));
    }
}

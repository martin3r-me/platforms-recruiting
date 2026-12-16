<?php

namespace Platform\Recruiting\Tests\Unit\Dispo;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Zas\Dispo\ZasDispoBlockSplitter;
use Platform\Recruiting\Services\Zas\Dispo\ZasDispoImportPlanner;

class ZasDispoImportPlannerTest extends TestCase
{
    private ZasDispoImportPlanner $planner;

    protected function setUp(): void
    {
        $this->planner = new ZasDispoImportPlanner();
    }

    /** @return array{0: list<array<string,string>>, 1: list<array<string,string>>} */
    private function rowsFromFixture(): array
    {
        $splitter = new ZasDispoBlockSplitter();
        $result = $splitter->split(
            "{Dispo}\r\n"
            . "19.05.2026;BHG<br/>Halle 33;RG14;RG19077;1;RG13450;830363;10:30;21:15;2;0;Servicekräfte;;27,49;\r\n"
            . "12.04.2026;FC;RG77;RG19063;1;;830999;13:00;17:30;1;0;Supervisor;;30,00;\r\n"
            . "{Dispo2}\r\n"
            . "12.04.2026;Rhein-Energie-Stadion<br/>Aachener Straße 999;RG19063;Supervisor 13:00-17:30;1;116340;1.FC Köln vs. Bremen;CGN;400;RG26;13:00;17:30;Köln;1. FC Köln GmbH & Co. KGaA ;;2;Supervisor;_;51;\r\n"
            . "13.04.2026;Rhein-Energie-Stadion<br/>Aachener Straße 999;RG19063;Abbau 09:00-12:00;2;116999;;CGN;400;RG27;09:00;12:00;Köln;;Schwarze Hose, weißes Hemd;2;Abbau;_;51;\r\n"
        );

        return [$result['known']['Dispo'], $result['known']['Dispo2']];
    }

    public function test_builds_event_from_dispo2_grouped_by_einsatz_id(): void
    {
        [$dispo, $dispo2] = $this->rowsFromFixture();
        $plan = $this->planner->plan($dispo, $dispo2, [], '2026-04-01');

        $event = $plan['events']['RG19063'];
        $this->assertSame('1.FC Köln vs. Bremen', $event['name']); // erster nicht-leerer Wert
        $this->assertSame("Rhein-Energie-Stadion\nAachener Straße 999", $event['venue_text']);
        $this->assertSame('Köln', $event['ort']);
        $this->assertSame('1. FC Köln GmbH & Co. KGaA', $event['einsatzfirma']);
        $this->assertSame('2026-04-12', $event['starts_on']);
        $this->assertSame('2026-04-13', $event['ends_on']);
        $this->assertSame('CGN', $event['source_meta']['filiale']);
        $this->assertSame('CGN', $event['filiale']);
        $this->assertSame(400, $event['filial_nr']); // Feld 9, als int (kanonischer Schluessel)
        $this->assertSame('Schwarze Hose, weißes Hemd', $event['dresscode']); // erster nicht-leerer Wert (Zeile 12.04. war leer)
    }

    public function test_filiale_and_dresscode_are_null_when_source_field_empty(): void
    {
        $dispo2 = [[
            'datum' => '12.04.2026', 'text' => '', 'einsatz_id' => 'RG1',
            'taetigkeit_von_bis' => '', 'anzahl' => '', 'dispoposten_id' => '1',
            'projektbezeichnung' => '', 'filiale' => '', 'filial_nr' => '',
            'taetigk_id' => '', 'von' => '', 'bis' => '', 'ort' => '', 'einsatzfirma' => '',
            'mitarbeiter_info' => '', 'status_id' => '', 'taetigkeit' => '', 'interne_bem' => '', 'id_firma' => '',
        ]];
        $plan = $this->planner->plan([], $dispo2, [], '2026-04-01');

        $this->assertNull($plan['events']['RG1']['filiale']);
        $this->assertNull($plan['events']['RG1']['filial_nr']);
        $this->assertNull($plan['events']['RG1']['dresscode']);
    }

    public function test_builds_assignments_with_source_meta(): void
    {
        [$dispo, $dispo2] = $this->rowsFromFixture();
        $plan = $this->planner->plan($dispo, $dispo2, [], '2026-04-01');

        $a = $plan['assignments']['830363'];
        $this->assertSame('RG19077', $a['einsatz_ref']);
        $this->assertSame('RG14', $a['pnr_raw']);
        $this->assertSame('2026-05-19', $a['datum']);
        $this->assertSame('10:30', $a['von']);
        $this->assertSame('21:15', $a['bis']);
        $this->assertSame(2, $a['status_id']);
        $this->assertSame('Servicekräfte', $a['taetigkeit']);
        $this->assertSame(27.49, $a['source_meta']['verrechnungssatz']);
        $this->assertSame('RG13450', $a['source_meta']['tlp_nr']);
    }

    public function test_lohn_je_einsatz_aus_der_spalte_nach_dem_verrechnungssatz(): void
    {
        $zeile = ['datum' => '19.05.2026', 'einsatzfirma_kurz' => '', 'pnr' => 'RG1', 'einsatz_id' => 'RG9', 'ze' => '', 'tlp_nr' => '', 'ds_id' => '900001',
            'von' => '10:00', 'bis' => '18:00', 'status_id' => '2', 'essengeld' => '', 'taetigkeit' => 'TL', 'tlp_nr2' => '', 'verrechnungssatz' => '27,49'];
        $mit = $this->planner->plan([$zeile + ['lohn' => '24,56']], [], [], '2026-04-01');
        $this->assertSame(24.56, $mit['assignments']['900001']['source_meta']['lohn']);

        $ohne = $this->planner->plan([$zeile + ['lohn' => '']], [], [], '2026-04-01');
        $this->assertArrayNotHasKey('lohn', $ohne['assignments']['900001']['source_meta'], 'leer: nicht gesetzt, bis Olaf liefert');
    }

    public function test_placeholder_event_for_assignment_without_dispo2(): void
    {
        [$dispo, $dispo2] = $this->rowsFromFixture();
        $plan = $this->planner->plan($dispo, $dispo2, [], '2026-04-01');

        // RG19077 kommt nur im {Dispo}-Block vor
        $this->assertArrayHasKey('RG19077', $plan['events']);
        $this->assertNull($plan['events']['RG19077']['name']);
        $this->assertSame(1, $plan['stats']['placeholder_events']);
        $this->assertTrue($plan['events']['RG19077']['is_placeholder']);
        $this->assertFalse($plan['events']['RG19063']['is_placeholder']);
    }

    public function test_missing_detection_only_for_delivered_gap(): void
    {
        [$dispo, $dispo2] = $this->rowsFromFixture();
        // 111 existiert bei uns (zukuenftig), fehlt in der Lieferung -> missing.
        // 830363 ist in der Lieferung enthalten -> nicht missing.
        $plan = $this->planner->plan($dispo, $dispo2, ['111', '830363'], '2026-04-01');
        $this->assertSame(['111'], $plan['missing_ds_refs']);
    }

    public function test_rows_without_key_are_skipped_and_counted(): void
    {
        $noDsId = [['datum' => '19.05.2026', 'einsatzfirma_kurz' => '', 'pnr' => 'RG1', 'einsatz_id' => 'RG9', 'ze' => '', 'tlp_nr' => '', 'ds_id' => '', 'von' => '', 'bis' => '', 'status_id' => '1', 'essengeld' => '', 'taetigkeit' => '', 'tlp_nr2' => '', 'verrechnungssatz' => '']];
        $noEinsatz = [['datum' => '19.05.2026', 'text' => 'x', 'einsatz_id' => '', 'taetigkeit_von_bis' => '', 'anzahl' => '', 'dispoposten_id' => '1', 'projektbezeichnung' => 'X', 'filiale' => '', 'filial_nr' => '', 'taetigk_id' => '', 'von' => '', 'bis' => '', 'ort' => '', 'einsatzfirma' => '', 'mitarbeiter_info' => '', 'status_id' => '', 'taetigkeit' => '', 'interne_bem' => '', 'id_firma' => '']];

        $plan = $this->planner->plan($noDsId, $noEinsatz, [], '2026-04-01');

        $this->assertSame([], $plan['assignments']);
        $this->assertSame([], $plan['events']);
        $this->assertSame(1, $plan['stats']['skipped_rows_without_ds_id']);
        $this->assertSame(1, $plan['stats']['skipped_rows_without_einsatz_id']);
    }

    public function test_second_delivery_overwrites_with_current_values(): void
    {
        // Gleiche Einsatz-ID, neuer Name -> Plan enthaelt den aktuellen Wert
        $dispo2 = [[
            'datum' => '12.04.2026', 'text' => 'Neuer Text', 'einsatz_id' => 'RG19063',
            'taetigkeit_von_bis' => '', 'anzahl' => '', 'dispoposten_id' => '1',
            'projektbezeichnung' => 'Neuer Name', 'filiale' => '', 'filial_nr' => '',
            'taetigk_id' => '', 'von' => '', 'bis' => '', 'ort' => '', 'einsatzfirma' => '',
            'mitarbeiter_info' => '', 'status_id' => '', 'taetigkeit' => '', 'interne_bem' => '', 'id_firma' => '',
        ]];
        $plan = $this->planner->plan([], $dispo2, [], '2026-04-01');
        $this->assertSame('Neuer Name', $plan['events']['RG19063']['name']);
    }

    // ----- Bedarfsliste (Spec 2026-10-29) -----

    /** @return list<array<string,string>> */
    private static function dispo2Zeile(array $o = []): array
    {
        return $o + [
            'datum' => '14.09.2026', 'text' => 'Halle 18', 'einsatz_id' => 'RG19729',
            'taetigkeit_von_bis' => 'Broich Cateringhilfe 08:30-16:45', 'anzahl' => '2', 'dispoposten_id' => '120988',
            'projektbezeichnung' => 'Broich', 'filiale' => 'DUS', 'filial_nr' => '100',
            'taetigk_id' => 'RG27', 'von' => '08:30', 'bis' => '16:45', 'ort' => '', 'einsatzfirma' => 'BHG',
            'mitarbeiter_info' => '', 'status_id' => '1', 'taetigkeit' => 'Broich Cateringhilfe', 'interne_bem' => '', 'id_firma' => '1',
        ];
    }

    public function test_bedarf_fasst_zeitvarianten_desselben_postens_zusammen(): void
    {
        $plan = $this->planner->plan([], [
            self::dispo2Zeile(['von' => '08:45', 'bis' => '16:45']),
            self::dispo2Zeile(['von' => '08:30', 'bis' => '16:45']),
            self::dispo2Zeile(['von' => '08:30', 'bis' => '16:45']), // Dublette
        ], [], '2026-09-01');

        $this->assertCount(1, $plan['bedarfe']);
        $b = $plan['bedarfe']['120988'];
        $this->assertSame('120988', $b['dispoposten_id'], 'als Text im Eintrag — der Schluessel wird von PHP zu int');
        $this->assertSame('RG19729', $b['einsatz_ref']);
        $this->assertSame('2026-09-14', $b['datum']);
        $this->assertSame('08:30', $b['von'], 'frueheste Variante');
        $this->assertSame('16:45', $b['bis']);
        $this->assertSame([['von' => '08:30', 'bis' => '16:45'], ['von' => '08:45', 'bis' => '16:45']], $b['zeiten']);
        $this->assertSame('Broich Cateringhilfe', $b['taetigkeit']);
        $this->assertSame('RG27', $b['taetigkeit_id']);
        $this->assertSame(2, $b['anzahl'], 'Anzahl ist je Posten, nicht je Zeile');
        $this->assertSame(1, $b['status_id']);
    }

    public function test_bedarf_zeilen_ohne_nummer_einsatz_oder_datum_werden_uebersprungen(): void
    {
        $plan = $this->planner->plan([], [
            self::dispo2Zeile(['dispoposten_id' => '']),
            self::dispo2Zeile(['dispoposten_id' => '1', 'einsatz_id' => '']),
            self::dispo2Zeile(['dispoposten_id' => '2', 'datum' => 'kaputt']),
            self::dispo2Zeile(['dispoposten_id' => '3']),
        ], [], '2026-09-01');

        $this->assertSame(['3'], array_map('strval', array_keys($plan['bedarfe'])));
        $this->assertSame('3', $plan['bedarfe']['3']['dispoposten_id']);
        $this->assertSame(3, $plan['stats']['skipped_bedarf_rows']);
        // Die Kopfdaten der VA kommen trotzdem aus allen Zeilen mit Einsatz-ID.
        $this->assertArrayHasKey('RG19729', $plan['events']);
    }

    public function test_bedarf_ohne_zeiten_und_mit_leerer_anzahl(): void
    {
        $plan = $this->planner->plan([], [
            self::dispo2Zeile(['dispoposten_id' => '9', 'von' => '', 'bis' => '', 'anzahl' => '', 'taetigk_id' => '', 'status_id' => '']),
        ], [], '2026-09-01');

        $b = $plan['bedarfe']['9'];
        $this->assertSame('', $b['von']);
        $this->assertSame('', $b['bis']);
        $this->assertSame([], $b['zeiten']);
        $this->assertSame(0, $b['anzahl']);
        $this->assertNull($b['taetigkeit_id']);
        $this->assertSame(0, $b['status_id']);
    }

    /**
     * Fund 11.12.2026 (Prod-Rohdaten, Posten 126128): unter derselben Nummer
     * kommt eine Einzelzeile fuer einen frueheren Tag mit „Anzahl 1" VOR den
     * Zeilen des eigentlichen Tages. Frueher gewann die erste Zeile.
     */
    public function test_bedarf_nimmt_den_tag_mit_der_groessten_anzahl_nicht_die_erste_zeile(): void
    {
        $o = ['dispoposten_id' => '126128', 'einsatz_id' => 'RG20401', 'taetigkeit' => 'Servicekräfte'];
        $plan = $this->planner->plan([], [
            self::dispo2Zeile($o + ['datum' => '10.11.2026', 'anzahl' => '1', 'von' => '10:00', 'bis' => '18:00']),
            self::dispo2Zeile($o + ['datum' => '19.11.2026', 'anzahl' => '28', 'von' => '16:30', 'bis' => '01:00']),
            self::dispo2Zeile($o + ['datum' => '19.11.2026', 'anzahl' => '28', 'von' => '15:00', 'bis' => '01:00']),
            self::dispo2Zeile($o + ['datum' => '09.12.2026', 'anzahl' => '1', 'von' => '09:00', 'bis' => '12:00']),
        ], [], '2026-11-01');

        $this->assertCount(1, $plan['bedarfe']);
        $b = $plan['bedarfe']['126128'];
        $this->assertSame('2026-11-19', $b['datum']);
        $this->assertSame(28, $b['anzahl']);
        $this->assertSame(
            [['von' => '15:00', 'bis' => '01:00'], ['von' => '16:30', 'bis' => '01:00']],
            $b['zeiten'],
            'Zeiten nur vom Haupttag — die Uhrzeiten der Einzelzeilen gehoeren nicht dazu',
        );
        $this->assertSame('15:00', $b['von']);
        $this->assertSame(1, $plan['stats']['bedarfe_mit_mehreren_tagen']);
    }

    /** Taetigkeit und Status kommen ebenfalls vom Haupttag, nicht von der Einzelzeile davor. */
    public function test_bedarf_taetigkeit_und_status_vom_haupttag(): void
    {
        $o = ['dispoposten_id' => '125240', 'einsatz_id' => 'RG20252'];
        $plan = $this->planner->plan([], [
            self::dispo2Zeile($o + ['datum' => '08.11.2026', 'anzahl' => '1', 'taetigkeit' => 'Teamleitung', 'taetigk_id' => 'RG1', 'status_id' => '3']),
            self::dispo2Zeile($o + ['datum' => '13.11.2026', 'anzahl' => '18', 'taetigkeit' => 'Servicekräfte', 'taetigk_id' => 'RG5', 'status_id' => '1']),
        ], [], '2026-11-01');

        $b = $plan['bedarfe']['125240'];
        $this->assertSame('2026-11-13', $b['datum']);
        $this->assertSame(18, $b['anzahl']);
        $this->assertSame('Servicekräfte', $b['taetigkeit']);
        $this->assertSame('RG5', $b['taetigkeit_id']);
        $this->assertSame(1, $b['status_id']);
    }

    /** Gleiche Anzahl an zwei Tagen: der Tag mit mehr Zeilen, sonst der zuerst gelieferte. */
    public function test_bedarf_bei_gleicher_anzahl_gewinnt_der_tag_mit_mehr_zeilen_sonst_der_erste(): void
    {
        $o = ['dispoposten_id' => '7', 'anzahl' => '1'];
        $mehrZeilen = $this->planner->plan([], [
            self::dispo2Zeile($o + ['datum' => '04.11.2026', 'von' => '08:00']),
            self::dispo2Zeile($o + ['datum' => '04.12.2026', 'von' => '08:00']),
            self::dispo2Zeile($o + ['datum' => '04.12.2026', 'von' => '09:00']),
        ], [], '2026-11-01');
        $this->assertSame('2026-12-04', $mehrZeilen['bedarfe']['7']['datum']);

        $gleichstand = $this->planner->plan([], [
            self::dispo2Zeile($o + ['datum' => '04.12.2026']),
            self::dispo2Zeile($o + ['datum' => '04.11.2026']),
        ], [], '2026-11-01');
        $this->assertSame('2026-12-04', $gleichstand['bedarfe']['7']['datum'], 'wie bisher: die zuerst gelieferte Zeile');
    }

    /** Weicht die Anzahl innerhalb des Haupttags ab (z. B. erste Zeile leer), gilt die groesste. */
    public function test_bedarf_anzahl_ist_die_groesste_des_haupttags(): void
    {
        $plan = $this->planner->plan([], [
            self::dispo2Zeile(['anzahl' => '', 'von' => '08:30']),
            self::dispo2Zeile(['anzahl' => '6', 'von' => '08:45']),
        ], [], '2026-09-01');

        $this->assertSame(6, $plan['bedarfe']['120988']['anzahl']);
    }

    /** Der Normalfall (99 %): ein Tag je Nummer — nichts aendert sich, nichts wird gezaehlt. */
    public function test_bedarf_mit_nur_einem_tag_zaehlt_nicht_als_mehrtaegig(): void
    {
        $plan = $this->planner->plan([], [
            self::dispo2Zeile(['von' => '08:45']),
            self::dispo2Zeile(['von' => '08:30']),
            self::dispo2Zeile(['dispoposten_id' => '55', 'datum' => '15.09.2026', 'anzahl' => '4']),
        ], [], '2026-09-01');

        $this->assertSame(0, $plan['stats']['bedarfe_mit_mehreren_tagen']);
        $this->assertSame(['120988', '55'], array_map('strval', array_keys($plan['bedarfe'])), 'Reihenfolge wie geliefert');
        $this->assertSame(4, $plan['bedarfe']['55']['anzahl']);
    }

    // ---- Bestellte Menge („Soll-Dispo-Zahl“, Olaf 15.12.2026) ----

    public function test_bedarf_bestellte_menge_kommt_aus_der_zusatzzelle_und_laesst_die_anzahl_in_ruhe(): void
    {
        // Echte Werte vom 15.12.2026: RG20768 disponiert 2 / bestellt 1; RG20470 disponiert 11 / bestellt 13.
        $plan = $this->planner->plan([], [
            self::dispo2Zeile(['dispoposten_id' => '128460', 'anzahl' => '2', 'soll_anzahl' => '1']),
            self::dispo2Zeile(['dispoposten_id' => '124511', 'anzahl' => '11', 'soll_anzahl' => '13', 'von' => '12:30']),
            self::dispo2Zeile(['dispoposten_id' => '124511', 'anzahl' => '11', 'soll_anzahl' => '13', 'von' => '12:45']),
        ], [], '2026-09-01');

        $this->assertSame([2, 1], [$plan['bedarfe']['128460']['anzahl'], $plan['bedarfe']['128460']['soll_anzahl']]);
        $this->assertSame([11, 13], [$plan['bedarfe']['124511']['anzahl'], $plan['bedarfe']['124511']['soll_anzahl']]);
    }

    public function test_bedarf_ohne_bestellte_menge_ist_null_nicht_null_stueck(): void
    {
        $plan = $this->planner->plan([], [
            self::dispo2Zeile(['dispoposten_id' => '1']),                          // alte Lieferung: Zelle fehlt
            self::dispo2Zeile(['dispoposten_id' => '2', 'soll_anzahl' => '']),     // leer
            self::dispo2Zeile(['dispoposten_id' => '3', 'soll_anzahl' => 'x']),    // keine Zahl
            self::dispo2Zeile(['dispoposten_id' => '4', 'soll_anzahl' => '-1']),   // negativ
            self::dispo2Zeile(['dispoposten_id' => '5', 'soll_anzahl' => '0']),    // echte Null
        ], [], '2026-09-01');

        $this->assertNull($plan['bedarfe']['1']['soll_anzahl']);
        $this->assertNull($plan['bedarfe']['2']['soll_anzahl']);
        $this->assertNull($plan['bedarfe']['3']['soll_anzahl']);
        $this->assertNull($plan['bedarfe']['4']['soll_anzahl']);
        $this->assertSame(0, $plan['bedarfe']['5']['soll_anzahl']);
    }

    public function test_bedarf_bestellte_menge_nur_vom_haupttag(): void
    {
        $plan = $this->planner->plan([], [
            self::dispo2Zeile(['datum' => '10.11.2026', 'anzahl' => '1', 'soll_anzahl' => '40']),
            self::dispo2Zeile(['datum' => '19.11.2026', 'anzahl' => '28', 'soll_anzahl' => '']),
            self::dispo2Zeile(['datum' => '19.11.2026', 'anzahl' => '28', 'soll_anzahl' => '25', 'von' => '09:00']),
        ], [], '2026-09-01');

        $b = $plan['bedarfe']['120988'];
        $this->assertSame(['2026-11-19', 28, 25], [$b['datum'], $b['anzahl'], $b['soll_anzahl']]);
    }

    /** Ein `;` im Freitext verschiebt die Zellen: an der Stelle der bestellten Menge stuende die Firmen-ID. */
    public function test_bedarf_verschobene_zeile_liefert_keine_bestellte_menge(): void
    {
        $splitter = new \Platform\Recruiting\Services\Zas\Dispo\ZasDispoBlockSplitter();
        $kopf = '15.12.2026;Halle;RG20768;Service 18:00-22:00;11;%s;Test;DUS;100;RG26;18:00;22:00;;BHG;;1;Service;%s;1;13;';
        $zeilen = $splitter->split("{Dispo2}\n"
            . sprintf($kopf, '1', '_') . "\n"
            . sprintf($kopf, '2', 'Bitte; puenktlich') . "\n"
            . sprintf($kopf, '3', 'a;b;c') . "\n")['known']['Dispo2'];

        $plan = $this->planner->plan([], $zeilen, [], '2026-09-01');

        $this->assertSame(13, $plan['bedarfe']['1']['soll_anzahl']);
        $this->assertNull($plan['bedarfe']['2']['soll_anzahl'], 'sonst stuende hier die 1 der Firmen-ID');
        $this->assertNull($plan['bedarfe']['3']['soll_anzahl']);
        $this->assertSame(11, $plan['bedarfe']['2']['anzahl']);
    }
}

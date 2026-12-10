<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Services\Zas\Dispo\EinsatzKalender;

/**
 * „In meinen Kalender legen“ (Sebastian 10.12.2026): die Kalender-Datei eines Einsatzes, ein Termin je Tag.
 * Zeiten sind deutsche Ortszeit und stehen als Weltzeit in der Datei.
 */
final class EinsatzKalenderTest extends TestCase
{
    private const EINSATZ = ['name' => 'Messe Köln', 'adresse' => 'Messeplatz 1, 50679 Köln', 'zusatz_ort' => 'Eingang Nord; Tor 3', 'vorlauf_minuten' => 30];

    /** @return list<array<string,string>> je Termin: Feldname => Wert (entfaltet) */
    private function termine(string $ics): array
    {
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        $this->assertSame(0, preg_match('/(?<!\r)\n/', $ics), 'nur CRLF');
        foreach (explode("\r\n", $ics) as $zeile) {
            $this->assertLessThanOrEqual(75, strlen($zeile), 'Zeile zu lang: ' . $zeile);
            $this->assertTrue(mb_check_encoding($zeile, 'UTF-8'), 'Umbruch mitten im Zeichen');
        }
        $entfaltet = str_replace("\r\n ", '', $ics);
        preg_match_all('/^BEGIN:VEVENT\r\n(.*?)^END:VEVENT\r$/sm', $entfaltet, $m);
        $aus = [];
        foreach ($m[1] as $block) {
            $felder = [];
            foreach (array_filter(explode("\r\n", $block)) as $zeile) {
                [$name, $wert] = explode(':', $zeile, 2);
                $felder[$name] = $wert;
            }
            $aus[] = $felder;
        }

        return $aus;
    }

    public function test_ein_termin_je_tag_ab_schichtbeginn_in_weltzeit_mit_vorlauf_satz_der_karte(): void
    {
        $ics = EinsatzKalender::ics(self::EINSATZ, [
            ['assignment_id' => 11, 'datum' => '2026-08-29', 'von' => '10:00', 'bis' => '18:00', 'taetigkeit' => 'Service'],   // Sommerzeit: −2 h
            ['assignment_id' => 12, 'datum' => '2026-12-15', 'von' => '10:00', 'bis' => '18:00', 'taetigkeit' => null],        // Winterzeit: −1 h
        ], new \DateTimeImmutable('2026-12-10 13:00:00', new \DateTimeZone('Europe/Berlin')));

        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $ics);
        $t = $this->termine($ics);
        $this->assertCount(2, $t);

        $this->assertSame('einsatz-11@mitarbeiter.rheingedeck.de', $t[0]['UID']);
        $this->assertSame('20260829T080000Z', $t[0]['DTSTART'], '10:00 Ortszeit = Schichtbeginn, keine errechnete Ankunftszeit');
        $this->assertSame('20260829T160000Z', $t[0]['DTEND']);
        $this->assertSame('Einsatz: Messe Köln', $t[0]['SUMMARY']);
        $this->assertSame('Messeplatz 1\, 50679 Köln\, Eingang Nord\; Tor 3', $t[0]['LOCATION']);
        $this->assertSame(
            'Schicht: 10:00–18:00 Uhr\nBitte sei 30 Minuten vor Dienstbeginn vor Ort!\nTätigkeit: Service\nStand: 10.12.2026 13:00 Uhr. Dieser Termin ändert sich nicht von selbst — Änderungen und alle Infos stehen im Mitarbeiter-Portal.',
            $t[0]['DESCRIPTION']
        );
        $this->assertSame('20261210T120000Z', $t[0]['DTSTAMP']);

        $this->assertSame('20261215T090000Z', $t[1]['DTSTART']);
        $this->assertSame('20261215T170000Z', $t[1]['DTEND']);
        $this->assertStringNotContainsString('Tätigkeit', $t[1]['DESCRIPTION']);
    }

    public function test_schicht_ueber_mitternacht_endet_am_folgetag(): void
    {
        $t = $this->termine(EinsatzKalender::ics(self::EINSATZ, [
            ['assignment_id' => 1, 'datum' => '2026-12-15', 'von' => '18:00', 'bis' => '02:00', 'taetigkeit' => 'Bar'],
            ['assignment_id' => 2, 'datum' => '2026-12-16', 'von' => '00:15', 'bis' => '06:00', 'taetigkeit' => 'Bar'],
        ], new \DateTimeImmutable('2026-12-10 13:00:00')));

        $this->assertSame(['20261215T170000Z', '20261216T010000Z'], [$t[0]['DTSTART'], $t[0]['DTEND']]);
        $this->assertSame(['20261215T231500Z', '20261216T050000Z'], [$t[1]['DTSTART'], $t[1]['DTEND']]);
        $this->assertStringNotContainsString('Da sein', $t[1]['DESCRIPTION'], 'keine errechnete Ankunftszeit');
        // bis == von: volle 24 Stunden, wie die Einsatz-Seite rechnet.
        $voll = $this->termine(EinsatzKalender::ics(self::EINSATZ, [
            ['assignment_id' => 3, 'datum' => '2026-12-15', 'von' => '08:00', 'bis' => '08:00', 'taetigkeit' => ''],
        ], new \DateTimeImmutable('2026-12-10 13:00:00')));
        $this->assertSame(['20261215T070000Z', '20261216T070000Z'], [$voll[0]['DTSTART'], $voll[0]['DTEND']]);
    }

    public function test_ohne_uhrzeit_ganztags_ohne_ende_offen_und_ohne_vorlauf_kein_da_sein(): void
    {
        $einsatz = ['name' => null, 'adresse' => ' ', 'zusatz_ort' => null, 'vorlauf_minuten' => 0];
        $ics = EinsatzKalender::ics($einsatz, [
            ['assignment_id' => 1, 'datum' => '2026-12-15', 'von' => null, 'bis' => null, 'taetigkeit' => ''],
            ['assignment_id' => 2, 'datum' => '2026-12-16', 'von' => '09:00', 'bis' => 'spät', 'taetigkeit' => ''],
            ['assignment_id' => 3, 'datum' => 'kaputt', 'von' => '09:00', 'bis' => '10:00', 'taetigkeit' => ''],
        ], new \DateTimeImmutable('2026-12-10 13:00:00'));
        $t = $this->termine($ics);

        $this->assertCount(2, $t, 'kaputtes Datum fällt weg');
        $this->assertSame(['20261215', '20261216'], [$t[0]['DTSTART;VALUE=DATE'], $t[0]['DTEND;VALUE=DATE']]);
        $this->assertSame('Einsatz: Einsatz', $t[0]['SUMMARY']);
        $this->assertArrayNotHasKey('LOCATION', $t[0]);
        $this->assertSame('20261216T080000Z', $t[1]['DTSTART']);
        $this->assertArrayNotHasKey('DTEND', $t[1]);
        $this->assertStringStartsWith('Schicht: 09:00 Uhr\nStand:', $t[1]['DESCRIPTION']);
    }

    public function test_fremder_text_kann_keine_eigenen_kalenderzeilen_einschleusen(): void
    {
        $einsatz = ['name' => "Gala\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nSUMMARY:falsch", 'adresse' => "A\\B\tC", 'zusatz_ort' => str_repeat('ö', 120), 'vorlauf_minuten' => 0];
        $ics = EinsatzKalender::ics($einsatz, [
            ['assignment_id' => 1, 'datum' => '2026-12-15', 'von' => '09:00', 'bis' => '10:00', 'taetigkeit' => "Service\nATTENDEE:mailto:x@example.org\u{2028}ORGANIZER:y\xC3\x28"],
        ], new \DateTimeImmutable('2026-12-10 13:00:00'));
        $t = $this->termine($ics);

        $this->assertCount(1, $t);
        $this->assertSame(1, preg_match_all('/^BEGIN:VEVENT\r$/m', $ics), 'als eigene Zeile nur einmal');
        $this->assertSame(1, preg_match_all('/^SUMMARY:/m', $ics));
        $this->assertSame('Einsatz: Gala\nEND:VEVENT\nBEGIN:VEVENT\nSUMMARY:falsch', $t[0]['SUMMARY']);
        $this->assertSame('A\\\\BC\, ' . str_repeat('ö', 120), $t[0]['LOCATION']);
        $this->assertArrayNotHasKey('ATTENDEE', $t[0]);
        $this->assertArrayNotHasKey('ORGANIZER', $t[0]);
        $this->assertStringContainsString('Tätigkeit: Service\nATTENDEE:mailto:x@example.org\nORGANIZER:y', $t[0]['DESCRIPTION'], 'kaputtes Zeichen leert das Feld nicht');
        $this->assertStringContainsString('Stand: ', $t[0]['DESCRIPTION']);
        $this->assertStringNotContainsString("\u{2028}", $ics);
        $this->assertStringNotContainsString('http', $ics, 'kein Portal-Link im Termin');
    }

    public function test_erneutes_ablegen_ersetzt_den_alten_termin(): void
    {
        $tag = [['assignment_id' => 7, 'datum' => '2026-12-15', 'von' => '09:00', 'bis' => '10:00', 'taetigkeit' => '']];
        $frueh = $this->termine(EinsatzKalender::ics(self::EINSATZ, $tag, new \DateTimeImmutable('2026-12-10 13:00:00')))[0];
        $spaet = $this->termine(EinsatzKalender::ics(self::EINSATZ, $tag, new \DateTimeImmutable('2026-12-11 08:00:00')))[0];

        $this->assertSame($frueh['UID'], $spaet['UID'], 'gleiche Kennung');
        $this->assertGreaterThan((int) $frueh['SEQUENCE'], (int) $spaet['SEQUENCE'], 'die neuere Fassung gewinnt');
    }
}

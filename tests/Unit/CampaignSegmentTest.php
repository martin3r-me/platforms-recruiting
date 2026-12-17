<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Support\CampaignSegment;

/**
 * Spec §5.2 als Tabellen-Test. Die Regel ist positions-agnostisch: sie kennt
 * nur die relative Lage zum Buchungsschritt, keine MGL-Phasen-IDs.
 */
final class CampaignSegmentTest extends TestCase
{
    /** Zwei Bewerbungen, eine Nummer: nur eine Nachricht (Vorfall 30.08.2026). */
    public function testGleicheNummerBekommtNurEineNachricht(): void
    {
        $row = fn (string $t, ?string $tel, bool $sel = true) => ['name' => 'N', 'template' => $t, 'phone' => $tel, 'selectable' => $sel, 'checked' => $sel, 'badges' => []];
        $rows = CampaignSegment::eineNachrichtJeNummer([
            1 => $row('A', '+49 176 1'), 2 => $row('B', '+491761'), 3 => $row('A', '+491762'),
            4 => $row('A', null, false), 5 => $row('B', '+491762', false),
        ]);

        $this->assertSame([2, 3], array_keys(array_filter($rows, fn ($r) => $r['selectable'])), 'Terminauswahl geht vor; gesperrte Zeilen verdraengen niemanden');
        $this->assertFalse($rows[1]['checked']);
        $this->assertSame(['gleiche Nummer wie andere Bewerbung'], $rows[1]['badges']);
    }

    /** MGL: P1 fields, P2 booking, P3 fields, P4 contract_sent. */
    private const MGL = [
        ['order' => 1, 'completion_type' => 'fields', 'completion_config' => null, 'is_active' => true],
        ['order' => 2, 'completion_type' => 'booking', 'completion_config' => ['waitlist_enabled' => true], 'is_active' => true],
        ['order' => 3, 'completion_type' => 'fields', 'completion_config' => ['confirm_booking_on_completion' => true], 'is_active' => true],
        ['order' => 4, 'completion_type' => 'contract_sent', 'completion_config' => ['creates_employee_on_completion' => true], 'is_active' => true],
    ];

    /** Legacy (Position 1): zwei fields-Phasen, Buchungslink am Ende von P2. */
    private const LEGACY = [
        ['order' => 1, 'completion_type' => 'fields', 'completion_config' => null, 'is_active' => true],
        ['order' => 2, 'completion_type' => 'fields', 'completion_config' => ['send_booking_notification_on_completion' => true], 'is_active' => true],
    ];

    private function input(array $override = []): array
    {
        return array_merge([
            'phase_order' => 2,
            'booking_order' => 2,
            'has_phone' => true,
            'has_active_booking' => false,
            'on_hr_desk' => false,
            'last_campaign_at' => null,
            'now' => '2026-08-28 12:00:00',
            'cancelled_bookings' => [],
            'waitlist' => null,
        ], $override);
    }

    public function testBuchungsschrittMgl(): void
    {
        $this->assertSame(2, CampaignSegment::bookingOrder(self::MGL));
    }

    public function testBuchungsschrittLegacyIstNachDerSendePhase(): void
    {
        $this->assertSame(3, CampaignSegment::bookingOrder(self::LEGACY));
    }

    public function testBuchungsschrittOhnePhasenIstEins(): void
    {
        $this->assertSame(1, CampaignSegment::bookingOrder([]));
    }

    public function testInaktivePhasenZaehlenNicht(): void
    {
        $phases = self::MGL;
        $phases[1]['is_active'] = false; // booking-Phase aus
        // Kein booking, kein send-Flag → letzte aktive Phase + 1 = 5
        $this->assertSame(5, CampaignSegment::bookingOrder($phases));
    }

    /** @return array<string, array{array, array}> */
    public static function faelle(): array
    {
        return [
            'P1 → A, angehakt, Badge unvollstaendig' => [
                ['phase_order' => 1],
                ['template' => 'A', 'selectable' => true, 'checked' => true, 'badges' => ['Bewerbung unvollständig']],
            ],
            'P2 → B, angehakt, kein Badge' => [
                ['phase_order' => 2],
                ['template' => 'B', 'selectable' => true, 'checked' => true, 'badges' => []],
            ],
            'P3 mit HR-Storno → B, angehakt, Badge' => [
                ['phase_order' => 3, 'cancelled_bookings' => [['cancelled_by' => 'hr', 'cancelled_at' => '2026-08-26 17:35:00']]],
                ['template' => 'B', 'selectable' => true, 'checked' => true, 'badges' => ['Storniert am 26.08.2026 (HR)']],
            ],
            'P3 mit Selbst-Storno → B, angehakt, Badge' => [
                ['phase_order' => 3, 'cancelled_bookings' => [['cancelled_by' => 'applicant', 'cancelled_at' => '2026-08-25 09:00:00']]],
                ['template' => 'B', 'selectable' => true, 'checked' => true, 'badges' => ['Storniert am 25.08.2026 (Bewerber)']],
            ],
            'P4 Selbst-Storno → B, ABGEHAKT' => [
                ['phase_order' => 4, 'cancelled_bookings' => [['cancelled_by' => 'applicant', 'cancelled_at' => '2026-08-26 12:50:00']]],
                ['template' => 'B', 'selectable' => true, 'checked' => false, 'badges' => ['Termin selbst storniert am 26.08.2026']],
            ],
            'P4 HR-Storno → B, ABGEHAKT' => [
                ['phase_order' => 4, 'cancelled_bookings' => [['cancelled_by' => 'hr', 'cancelled_at' => '2026-08-20 08:00:00']]],
                ['template' => 'B', 'selectable' => true, 'checked' => false, 'badges' => ['HR-Storno am 20.08.2026']],
            ],
            'P4 ohne Storno-Info → B, abgehakt, generisches Badge' => [
                ['phase_order' => 4],
                ['template' => 'B', 'selectable' => true, 'checked' => false, 'badges' => ['Termin storniert']],
            ],
            'juengster Storno gewinnt' => [
                ['phase_order' => 4, 'cancelled_bookings' => [
                    ['cancelled_by' => 'hr', 'cancelled_at' => '2026-08-01 08:00:00'],
                    ['cancelled_by' => 'applicant', 'cancelled_at' => '2026-08-19 08:00:00'],
                ]],
                ['template' => 'B', 'selectable' => true, 'checked' => false, 'badges' => ['Termin selbst storniert am 19.08.2026']],
            ],
            'kein Telefon → nicht waehlbar' => [
                ['phase_order' => 2, 'has_phone' => false],
                ['template' => 'B', 'selectable' => false, 'checked' => false, 'badges' => ['kein Telefon']],
            ],
            'inzwischen gebucht → nicht waehlbar' => [
                ['phase_order' => 2, 'has_active_booking' => true],
                ['template' => 'B', 'selectable' => false, 'checked' => false, 'badges' => ['hat inzwischen gebucht']],
            ],
            'HR-Schreibtisch → abgehakt' => [
                ['phase_order' => 2, 'on_hr_desk' => true],
                ['template' => 'B', 'selectable' => true, 'checked' => false, 'badges' => ['HR-Schreibtisch']],
            ],
            'Kampagne vor 3 Tagen → abgehakt' => [
                ['phase_order' => 2, 'last_campaign_at' => '2026-08-25 10:00:00'],
                ['template' => 'B', 'selectable' => true, 'checked' => false, 'badges' => ['angeschrieben am 25.08.2026']],
            ],
            'Kampagne vor 15 Tagen → angehakt, Badge bleibt' => [
                ['phase_order' => 2, 'last_campaign_at' => '2026-08-13 10:00:00'],
                ['template' => 'B', 'selectable' => true, 'checked' => true, 'badges' => ['angeschrieben am 13.08.2026']],
            ],
            'Warteliste → Badge, Default bleibt' => [
                ['phase_order' => 2, 'waitlist' => ['enrolled_at' => '2026-07-10 09:00:00', 'notified_at' => '2026-07-15 09:00:00']],
                ['template' => 'B', 'selectable' => true, 'checked' => true, 'badges' => ['Warteliste seit 10.07.2026, benachrichtigt am 15.07.2026']],
            ],
            'Warteliste ohne Benachrichtigung' => [
                ['phase_order' => 2, 'waitlist' => ['enrolled_at' => '2026-08-27 09:00:00', 'notified_at' => null]],
                ['template' => 'B', 'selectable' => true, 'checked' => true, 'badges' => ['Warteliste seit 27.08.2026']],
            ],
            // Vorfall 15.09.2026: wer um 18:59 „ein Termin ist frei geworden"
            // bekam, bekam um 19:08 die Kampagne „Termine stehen zur Auswahl
            // bereit" — zweimal dieselbe Aufforderung in neun Minuten, 70 Leute
            // betroffen. Frisch benachrichtigte Warteliste ist deshalb NICHT
            // WAEHLBAR, nicht bloss abgehakt: `checked` allein reicht nicht,
            // weil campaignSelectAll() und selectedIds() gegen `selectable`
            // pruefen — „alle auswaehlen" haette sie wieder mitgenommen.
            // Gleiche Mechanik wie has_active_booking: die Person hat die
            // Information schon. Einzelansprache aus der Konversation bleibt.
            'frisch benachrichtigte Warteliste → gesperrt' => [
                ['phase_order' => 2, 'waitlist' => ['enrolled_at' => '2026-08-20 09:00:00', 'notified_at' => '2026-08-28 09:00:00']],
                ['template' => 'B', 'selectable' => false, 'checked' => false, 'badges' => ['Warteliste seit 20.08.2026, benachrichtigt am 28.08.2026']],
            ],
            'Benachrichtigung aelter als das Fenster → wieder waehlbar' => [
                ['phase_order' => 2, 'waitlist' => ['enrolled_at' => '2026-08-20 09:00:00', 'notified_at' => '2026-08-24 09:00:00']],
                ['template' => 'B', 'selectable' => true, 'checked' => true, 'badges' => ['Warteliste seit 20.08.2026, benachrichtigt am 24.08.2026']],
            ],
            'ohne Phase → wie P1' => [
                ['phase_order' => null],
                ['template' => 'A', 'selectable' => true, 'checked' => true, 'badges' => ['Bewerbung unvollständig']],
            ],
            'Legacy P2 (booking_order 3) → A' => [
                ['phase_order' => 2, 'booking_order' => 3],
                ['template' => 'A', 'selectable' => true, 'checked' => true, 'badges' => ['Bewerbung unvollständig']],
            ],
            'Badge-Reihenfolge: Phase, dann Ueberlagerungen' => [
                ['phase_order' => 1, 'on_hr_desk' => true, 'last_campaign_at' => '2026-08-27 10:00:00'],
                ['template' => 'A', 'selectable' => true, 'checked' => false, 'badges' => ['Bewerbung unvollständig', 'HR-Schreibtisch', 'angeschrieben am 27.08.2026']],
            ],
        ];
    }

    #[DataProvider('faelle')]
    public function testKlassifikation(array $override, array $expected): void
    {
        $this->assertSame($expected, CampaignSegment::classify($this->input($override)));
    }

    public function testAuswahlSchnittNurKohorteUndWaehlbar(): void
    {
        $selection = ['1' => true, 2 => true, 3 => false, 4 => true, 99 => true];
        $drillIds = [1, 2, 3, 4];
        $selectable = [1, 2, 3];

        $this->assertSame([1, 2], CampaignSegment::selectedIds($selection, $drillIds, $selectable));
    }

    /** @return array<string, array{0: array<int, array{template:string}>, 1: list<int>, 2: array{A:int,B:int,total:int}}> */
    public static function zaehlungsFaelle(): array
    {
        $rows = [
            1 => ['template' => 'A'],
            2 => ['template' => 'B'],
            3 => ['template' => 'A'],
            4 => ['template' => 'B'],
        ];

        return [
            'gemischt A/B' => [$rows, [1, 2, 3, 4], ['A' => 2, 'B' => 2, 'total' => 4]],
            'nur A' => [$rows, [1, 3], ['A' => 2, 'B' => 0, 'total' => 2]],
            'IDs nicht in rows werden ignoriert' => [$rows, [1, 999, 2], ['A' => 1, 'B' => 1, 'total' => 2]],
            'leere Auswahl' => [$rows, [], ['A' => 0, 'B' => 0, 'total' => 0]],
        ];
    }

    /**
     * @param array<int, array{template:string}> $rows
     * @param list<int> $selectedIds
     * @param array{A:int,B:int,total:int} $expected
     */
    #[DataProvider('zaehlungsFaelle')]
    public function testZaehlungNachTemplate(array $rows, array $selectedIds, array $expected): void
    {
        $this->assertSame($expected, CampaignSegment::countsByTemplate($rows, $selectedIds));
    }

    /**
     * Sammelstelle: HART gesperrt, nicht bloss abgehakt.
     *
     * `checked` allein reicht nicht — campaignSelectAll(), selectedIds() und der
     * Job selbst pruefen gegen `selectable` (gleiche Mechanik wie bei der frisch
     * benachrichtigten Warteliste). Ein Klick auf „alle auswaehlen" haette sie
     * sonst wieder mitgenommen.
     *
     * Warum ueberhaupt: Die Sammel-Stelle ist ein stiller Auffangbehaelter. Wer
     * dort steht, hat keinen Bearbeitungsschritt, auf den sich eine Kampagnen-
     * Nachricht beziehen koennte. Live belegt (22.09.2026): #2906 bekam am
     * 15.09. `statistik_p1`, acht Tage NACH der Bremse an Phase 45 — die bremst
     * nur den Auto-Piloten, der Sammelversand fragt sie nicht.
     */
    public function testSammelstelleIstNichtWaehlbar(): void
    {
        $segment = CampaignSegment::classify($this->input(['sammelstelle' => true]));

        $this->assertFalse($segment['selectable'], 'aus der Sammelstelle geht keine Kampagne raus');
        $this->assertFalse($segment['checked']);
        $this->assertContains(
            'Sammelstelle — erst auf eine Stelle umschlüsseln',
            $segment['badges'],
            'der Hinweis nennt den Ausweg, nicht nur den Zustand'
        );
    }

    /**
     * Stille Phase: sichtbar und waehlbar, aber nicht vorausgewaehlt.
     *
     * Weicher als die Sammelstelle, weil eine Phase aus vielen Gruenden still
     * sein kann (Vertragsversand, Teamleiter-Einzelfall) — da kann ein Mensch
     * einen Grund haben, den wir nicht kennen. Er soll ihn nur bewusst fassen.
     */
    public function testStillePhaseIstSichtbarAberNichtVorausgewaehlt(): void
    {
        $segment = CampaignSegment::classify($this->input(['stille_phase' => true]));

        $this->assertTrue($segment['selectable'], 'sichtbar und waehlbar — nur eben nicht von allein');
        $this->assertFalse($segment['checked']);
        $this->assertContains('Phase ohne automatischen Versand', $segment['badges']);
    }

    /**
     * Fertiggemeldet: ebenfalls weich. #2906 und #2929 galten seit dem 19.08.
     * als abgeschlossen und bekamen trotzdem Kampagnen-Post — fuer den
     * Auto-Piloten sind sie unsichtbar, fuer den Sammelversand waren sie es nie.
     */
    public function testFertiggemeldetIstSichtbarAberNichtVorausgewaehlt(): void
    {
        $segment = CampaignSegment::classify($this->input(['abgeschlossen_am' => '2026-08-19 12:43:32']));

        $this->assertTrue($segment['selectable']);
        $this->assertFalse($segment['checked']);
        $this->assertContains('abgeschlossen am 19.08.2026', $segment['badges']);
    }
    /**
     * Kampagne „Schulung voll" (05.10.2026): Anlass ist ein ausgebuchter
     * Termin, Ziel sind die Bewerber seiner Ausschreibung OHNE Termin. Der
     * Kunde will nur Leute erreichen, die Phase 1 schon hinter sich haben —
     * wer noch vor dem Buchungsschritt steht (Template A), bleibt sichtbar,
     * ist aber NICHT waehlbar: campaignSelectAll(), selectedIds() und der Job
     * pruefen gegen `selectable`, ein blosses `checked = false` haette „alle
     * auswaehlen" wieder mitgenommen.
     */
    public function testNurBuchungsphaseSperrtTemplateAZeilen(): void
    {
        $rows = [
            1 => ['template' => 'A', 'selectable' => true, 'checked' => true, 'badges' => ['Bewerbung unvollständig']],
            2 => ['template' => 'B', 'selectable' => true, 'checked' => true, 'badges' => []],
            3 => ['template' => 'B', 'selectable' => false, 'checked' => false, 'badges' => ['kein Telefon']],
        ];

        $out = CampaignSegment::nurBuchungsphase($rows);

        $this->assertFalse($out[1]['selectable']);
        $this->assertFalse($out[1]['checked']);
        $this->assertSame(['Bewerbung unvollständig'], $out[1]['badges'], 'Badge nicht verdoppeln — die Zeile traegt den Grund schon');
        $this->assertSame($rows[2], $out[2], 'B-Zeilen unveraendert');
        $this->assertSame($rows[3], $out[3], 'Bereits gesperrte Zeilen unveraendert');
        $this->assertSame([1, 2, 3], array_keys($out), 'Reihenfolge und Schluessel bleiben');
    }

    public function testNurBuchungsphaseLeereEingabe(): void
    {
        $this->assertSame([], CampaignSegment::nurBuchungsphase([]));
    }
    public function testEmpfaengtLabelInHrSprache(): void
    {
        $this->assertSame('Angaben ergänzen', CampaignSegment::empfaengtLabel(CampaignSegment::TEMPLATE_FORM));
        $this->assertSame('Termine ansehen', CampaignSegment::empfaengtLabel(CampaignSegment::TEMPLATE_BOOKING));
        $this->assertSame('Termine ansehen', CampaignSegment::empfaengtLabel('x'), 'unbekannt faellt auf die Terminauswahl — das ist die Mehrheit');
    }
}

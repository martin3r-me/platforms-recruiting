<?php

namespace Platform\Recruiting\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Platform\Recruiting\Support\ProofChecklist;

/**
 * Die Aufgabenliste ist das Erste, was der Mitarbeiter im Portal sieht.
 * Steht dort Falsches, laedt er etwas hoch, das er nicht braucht — oder
 * schlimmer: er sieht nicht, dass seine Arbeitserlaubnis ablaeuft.
 */
final class ProofChecklistTest extends TestCase
{
    private const HEUTE = '2026-09-24';

    private function nachweis(string $code, ?string $bis = null): array
    {
        return ['proof_type_code' => $code, 'valid_until' => $bis];
    }

    public function test_pflicht_ohne_nachweis_fehlt(): void
    {
        $liste = ProofChecklist::build(['ausweis'], [], self::HEUTE);

        $this->assertCount(1, $liste);
        $this->assertSame(ProofChecklist::FEHLT, $liste[0]['status']);
        $this->assertTrue($liste[0]['offen']);
        $this->assertSame('Personalausweis oder Reisepass', $liste[0]['label']);
    }

    public function test_gueltiger_nachweis_ist_ok(): void
    {
        $liste = ProofChecklist::build(['ausweis'], [$this->nachweis('ausweis', '2030-01-01')], self::HEUTE);

        $this->assertSame(ProofChecklist::OK, $liste[0]['status']);
        $this->assertFalse($liste[0]['offen']);
    }

    public function test_abgelaufen(): void
    {
        $liste = ProofChecklist::build(['ausweis'], [$this->nachweis('ausweis', '2026-09-23')], self::HEUTE);

        $this->assertSame(ProofChecklist::ABGELAUFEN, $liste[0]['status']);
    }

    public function test_laeuft_ab_richtet_sich_nach_der_vorlaufzeit_der_art(): void
    {
        $in45Tagen = '2026-11-08';

        $titel = ProofChecklist::build(['aufenthaltstitel'], [$this->nachweis('aufenthaltstitel', $in45Tagen)], self::HEUTE);
        $ausweis = ProofChecklist::build(['ausweis'], [$this->nachweis('ausweis', $in45Tagen)], self::HEUTE);

        $this->assertSame(ProofChecklist::LAEUFT_AB, $titel[0]['status'], '60 Tage Vorlauf');
        $this->assertSame(ProofChecklist::OK, $ausweis[0]['status'], '30 Tage Vorlauf — noch kein Thema');
    }

    public function test_arten_ohne_ablauf_sind_ok_sobald_sie_da_sind(): void
    {
        $liste = ProofChecklist::build(['ausweis'], [$this->nachweis('selfie')], self::HEUTE);

        $selfie = current(array_filter($liste, fn ($z) => $z['code'] === 'selfie'));
        $this->assertSame(ProofChecklist::OK, $selfie['status']);
    }

    public function test_zeigt_auch_nachweise_die_nicht_pflicht_sind(): void
    {
        $liste = ProofChecklist::build(['ausweis'], [$this->nachweis('nationalpass', '2031-01-01')], self::HEUTE);

        $codes = array_column($liste, 'code');
        $this->assertContains('nationalpass', $codes, 'es sind seine Unterlagen, er soll sie sehen');
        $this->assertContains('ausweis', $codes);
    }

    public function test_offenes_steht_oben_dringendes_zuerst(): void
    {
        $liste = ProofChecklist::build(
            ['ausweis', 'aufenthaltstitel', 'arbeitsgenehmigung'],
            [
                $this->nachweis('ausweis', '2030-01-01'),          // ok
                $this->nachweis('aufenthaltstitel', '2026-09-01'),  // abgelaufen
                $this->nachweis('arbeitsgenehmigung', '2026-10-15'),// laeuft ab
            ],
            self::HEUTE,
        );

        $this->assertSame(
            [ProofChecklist::ABGELAUFEN, ProofChecklist::LAEUFT_AB, ProofChecklist::OK],
            array_column($liste, 'status'),
        );
    }

    public function test_fehlendes_steht_vor_ablaufendem(): void
    {
        $liste = ProofChecklist::build(
            ['ausweis', 'aufenthaltstitel'],
            [$this->nachweis('aufenthaltstitel', '2026-10-15')],
            self::HEUTE,
        );

        $this->assertSame(ProofChecklist::FEHLT, $liste[0]['status']);
        $this->assertSame('ausweis', $liste[0]['code']);
    }

    public function test_zaehlt_die_offenen_punkte(): void
    {
        $liste = ProofChecklist::build(
            ['ausweis', 'aufenthaltstitel'],
            [$this->nachweis('ausweis', '2030-01-01')],
            self::HEUTE,
        );

        $this->assertSame(1, ProofChecklist::offeneAnzahl($liste));
    }

    public function test_unbekannte_arten_werden_ignoriert(): void
    {
        $liste = ProofChecklist::build(['gibtsnicht'], [$this->nachweis('auchnicht')], self::HEUTE);

        $this->assertSame([], $liste);
    }

    public function test_am_ablauftag_selbst_noch_nicht_abgelaufen(): void
    {
        $liste = ProofChecklist::build(['ausweis'], [$this->nachweis('ausweis', self::HEUTE)], self::HEUTE);

        $this->assertSame(ProofChecklist::LAEUFT_AB, $liste[0]['status'], 'heute noch gueltig, aber dringend');
    }

    /**
     * OHNE DATUM IST NICHT GUELTIG (Sebastian 17.12.2026: „das ist echt ne lücke die nicht offen
     * bleiben darf … alle regeln sollen dann greifen“). Bis dahin galt hier das Gegenteil (Test
     * „…aus_altbestand_gilt_als_ok“, 24.09.2026): der Umzug der Altdaten übernimmt eine leere Spalte,
     * und das zählte als „liegt vor“ — die Akte war grün, der Vorschuss frei, ohne dass jemand
     * wusste, ob das Dokument noch gilt.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('artenMitAblauf')]
    public function test_unterlage_mit_ablauf_aber_ohne_datum_zaehlt_als_fehlt(string $code): void
    {
        foreach ([null, '', '   '] as $leer) {
            $liste = ProofChecklist::build([$code], [$this->nachweis($code, $leer)], self::HEUTE);

            $this->assertSame(ProofChecklist::FEHLT, $liste[0]['status'], $code);
            $this->assertTrue($liste[0]['offen']);
            $this->assertTrue($liste[0]['ohne_datum']);
            $this->assertNull($liste[0]['valid_until']);
            $this->assertSame(1, ProofChecklist::offeneAnzahl($liste));
        }
    }

    public static function artenMitAblauf(): array
    {
        $arten = [];
        foreach (\Platform\Recruiting\Support\ProofTypes::all() as $code) {
            if (\Platform\Recruiting\Support\ProofTypes::hasExpiry($code)) {
                $arten[$code] = [$code];
            }
        }
        // Nagelt die Liste fest: wer eine Art mit Ablauf ergänzt, sieht hier, dass die Regel sie mitnimmt.
        \PHPUnit\Framework\Assert::assertSame(
            ['arbeitsgenehmigung', 'aufenthaltstitel', 'ausweis', 'ersthelfer', 'fiktionsbescheinigung', 'immatrikulation', 'nationalpass', 'schulbescheinigung', 'visum'],
            (function (array $k) { sort($k); return $k; })(array_keys($arten)),
        );

        return $arten;
    }

    /**
     * Prüf-Lauf 17.12.2026: nur VERLANGTE Arten. Ein alter Titel-Scan ohne Datum bei jemandem, von dem
     * niemand einen Titel verlangt (EU oder Status unbekannt), bleibt „liegt vor“ und sperrt nicht.
     */
    public function test_nicht_verlangte_unterlage_ohne_datum_bleibt_ok_und_sperrt_nicht(): void
    {
        $liste = ProofChecklist::build(['ausweis'], [$this->nachweis('ausweis', '2030-01-01'), $this->nachweis('aufenthaltstitel', null), $this->nachweis('visum', null)], self::HEUTE);

        $this->assertSame(0, ProofChecklist::offeneAnzahl($liste));
        foreach ($liste as $zeile) {
            $this->assertFalse($zeile['ohne_datum'], $zeile['code']);
        }
        $this->assertFalse(\Platform\Recruiting\Support\Arbeitserlaubnis::istGesperrt($liste));
    }

    public function test_unterlage_ohne_ablauf_braucht_weiter_kein_datum(): void
    {
        foreach (['selfie', 'krankenkasse', 'erstbescheinigung'] as $code) {
            $liste = ProofChecklist::build([$code], [$this->nachweis($code, null)], self::HEUTE);

            $this->assertSame(ProofChecklist::OK, $liste[0]['status'], $code);
            $this->assertFalse($liste[0]['ohne_datum']);
        }
    }

    public function test_mit_datum_gelten_die_bekannten_regeln_und_ohne_datum_ist_false(): void
    {
        $liste = ProofChecklist::build(['ausweis'], [$this->nachweis('ausweis', '2030-01-01 00:00:00')], self::HEUTE);
        $this->assertSame(ProofChecklist::OK, $liste[0]['status']);
        $this->assertFalse($liste[0]['ohne_datum']);
        $this->assertSame('2030-01-01', $liste[0]['valid_until']);

        $fehlt = ProofChecklist::build(['ausweis'], [], self::HEUTE);
        $this->assertFalse($fehlt[0]['ohne_datum'], 'gar kein Nachweis ist „fehlt“, nicht „Datum fehlt“');
    }

    /** Die K.-o.-Regel liest denselben Status: ein Titel ohne Datum erlaubt das Arbeiten nicht. */
    public function test_aufenthaltstitel_ohne_datum_sperrt_wie_ein_fehlender(): void
    {
        $ohne = ProofChecklist::build(['aufenthaltstitel', 'arbeitsgenehmigung'], [$this->nachweis('aufenthaltstitel', null)], self::HEUTE);
        $this->assertTrue(\Platform\Recruiting\Support\Arbeitserlaubnis::istGesperrt($ohne));

        $mit = ProofChecklist::build(['aufenthaltstitel', 'arbeitsgenehmigung'], [$this->nachweis('aufenthaltstitel', '2030-01-01')], self::HEUTE);
        $this->assertFalse(\Platform\Recruiting\Support\Arbeitserlaubnis::istGesperrt($mit), 'einer der beiden gültig reicht, wie bisher');
    }
}

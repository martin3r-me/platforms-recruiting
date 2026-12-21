<?php

namespace Platform\Recruiting\Services\Zeit;

use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Zeit\ZeitEintrag;
use Platform\Recruiting\Zeit\ZeitRechner;
use Platform\Recruiting\Zeit\ZeitRegeln;

/**
 * Zeiten-Ansicht der Veranstaltung (Markus 19.12.2026: „eine extra Spalte einbauen, Pause mit anzeigen, dass
 * wir auf Startzeit, auf Pause, auf Endzeit filtern können. Wichtig ist auch, dass wir Anzeigen lassen können
 * ist ungleich gefiltert auf einen Wert.“).
 *
 * Reine Aufbereitung ohne Schreibzugriff: je Einbuchung Start, Ende, Pause und Stunden in Ortszeit, dazu die
 * Abweichungen vom Plan. Geaendert wird weiter nur im Fenster „Zeit“.
 */
final class DispoZeitenListe
{
    public const FELDER = ['start', 'ende', 'pause'];

    /** Hoechstarbeitszeit je Tag in Minuten — nur zum Markieren, gesperrt wird damit nichts. */
    public const ZEHN_STUNDEN = 600;

    private const LEER_TEXT = ['start' => 'kein Start', 'ende' => 'kein Ende', 'pause' => 'noch offen'];

    public function __construct(private ZeitRegeln $regeln)
    {
    }

    /**
     * start/ende: H:i in Ortszeit, '' ohne Stempel. pause: wirksame Minuten, null solange nicht ausgecheckt.
     * pause_von_hand: gesetzt und anders als die Regel. abweichung: was nicht zum Plan passt.
     *
     * @return array{soll:string,start:string,ende:string,pause:?int,pause_von_hand:bool,stunden:?string,zustand:string,gesperrt:bool,abweichung:list<string>}
     */
    public function zeile(RecDispoAssignment $a, ?ZeitEintrag $e, ?\DateTimeInterface $jetzt = null): array
    {
        $von = trim((string) $a->von);
        $bis = trim((string) $a->bis);
        $soll = $von === '' ? '' : $von . ($bis === '' ? '' : '–' . $bis);

        $kommen = $e?->kommen_at;
        $gehen = $e?->gehen_at;
        $anwesend = ZeitRechner::anwesendMinuten($kommen, $gehen);
        $pause = null;
        $vonHand = false;
        $stunden = null;
        $minuten = null;
        if ($anwesend !== null) {
            $gesetzt = $e->pause_minuten === null ? null : (int) $e->pause_minuten;
            $pause = ZeitRechner::pauseMinuten($gesetzt, $anwesend, $this->regeln);
            $vonHand = $gesetzt !== null && $gesetzt !== $this->regeln->pauseMinuten($anwesend);
            $minuten = (int) ZeitRechner::arbeitsMinuten($anwesend, $pause);
            $stunden = ZeitRechner::alsStunden($minuten);
        }

        // Verglichen wird der Zeitpunkt, nicht die Uhrzeit: 01:00 am falschen Tag ist eine Abweichung.
        // Auf die Minute — alte Stempel aus der Zeit vor der Rundung tragen Sekunden, die Spalte zeigt keine.
        // Ohne geplanten Beginn zeigt „Geplant“ nichts; dann gibt es auch nichts, wovon etwas abweicht.
        $abweichung = [];
        $plan = $von === '' ? null : DispoZeitBezug::fuer($a);
        $minute = fn (\DateTimeInterface $t): int => intdiv($t->getTimestamp(), 60);
        if ($kommen !== null && $plan?->sollVon !== null && $minute($kommen) !== $minute($plan->sollVon)) {
            $abweichung[] = 'start';
        }
        // Ohne geplantes Ende setzt der Bezug das Tagesende ein — das ist kein Plan, mit dem man vergleicht.
        if ($gehen !== null && $bis !== '' && $plan?->sollBis !== null && $minute($gehen) !== $minute($plan->sollBis)) {
            $abweichung[] = 'ende';
        }
        if ($vonHand) {
            $abweichung[] = 'pause';
        }

        return [
            'soll' => $soll,
            'start' => ZeitAnzeige::uhrzeit($kommen),
            'ende' => ZeitAnzeige::uhrzeit($gehen),
            'pause' => $pause,
            'pause_von_hand' => $vonHand,
            'stunden' => $stunden,
            // Arbeitszeit ohne Pause in Minuten (fuer die Summe); ueber 10 Stunden = mehr als 600 (Markus 21.12.2026).
            'minuten' => $minuten,
            'ueber_zehn' => $minuten !== null && $minuten > self::ZEHN_STUNDEN,
            'zustand' => $this->nichtAusgecheckt($a, $e, $jetzt) ? 'vergessen' : ($e?->zustand() ?? 'offen'),
            'gesperrt' => $e?->istGesperrt() ?? false,
            'abweichung' => $abweichung,
        ];
    }

    /**
     * Eingecheckt, aber das Fenster zum Auschecken ist vorbei (4 Stunden nach dem geplanten Schichtende): das ist
     * kein „ist da“ mehr, sondern ein vergessenes Auschecken (Sebastian 20.12.2026). Die Grenze kommt aus den
     * Zeitregeln — dieselbe, bis zu der der Mitarbeiter selbst auschecken kann.
     */
    public function nichtAusgecheckt(RecDispoAssignment $a, ?ZeitEintrag $e, ?\DateTimeInterface $jetzt = null): bool
    {
        if ($e === null || $e->zustand() !== 'eingecheckt') {
            return false;
        }
        $bezug = DispoZeitBezug::fuer($a);
        $bis = $bezug === null ? null : $this->regeln->spaetestesStempeln($bezug);

        return $bis !== null && ($jetzt ?? now())->getTimestamp() > $bis->getTimestamp();
    }

    /** Der Filterwert einer Zeile: Uhrzeit bzw. Minuten als Text, '' = leer. */
    public static function wert(array $zeile, string $feld): string
    {
        if ($feld === 'pause') {
            return $zeile['pause'] === null ? '' : (string) (int) $zeile['pause'];
        }

        return (string) ($zeile[$feld] ?? '');
    }

    /**
     * $filter: je Feld die angehakten Werte ('start' => ['17:00']) und optional '<feld>_nicht' => true
     * („ist nicht“); 'abweichung' => true zeigt nur, was vom Plan abweicht. Alles gilt zusammen.
     * Ein Feld ohne angehakte Werte filtert nicht — auch nicht mit „ist nicht“.
     */
    public function passt(array $zeile, array $filter): bool
    {
        foreach (self::FELDER as $feld) {
            $werte = array_map('strval', (array) ($filter[$feld] ?? []));
            if ($werte === []) {
                continue;
            }
            $drin = in_array(self::wert($zeile, $feld), $werte, true);
            if ($drin === (bool) ($filter[$feld . '_nicht'] ?? false)) {
                return false;
            }
        }

        if (($filter['ueber_zehn'] ?? false) && !($zeile['ueber_zehn'] ?? false)) {
            return false;
        }

        return !($filter['abweichung'] ?? false) || $zeile['abweichung'] !== [];
    }

    /**
     * Auswahlwerte eines Felds mit Anzahl, aufsteigend, der leere Wert zuletzt.
     *
     * @param iterable<array> $zeilen
     * @return list<array{value:string,label:string,count:int}>
     */
    public function optionen(iterable $zeilen, string $feld): array
    {
        $zahl = [];
        foreach ($zeilen as $z) {
            $w = self::wert($z, $feld);
            $zahl[$w] = ($zahl[$w] ?? 0) + 1;
        }
        $werte = array_map('strval', array_keys($zahl));
        usort($werte, function (string $a, string $b) use ($feld) {
            if ($a === '' || $b === '') {
                return ($a === '') <=> ($b === '');
            }

            return $feld === 'pause' ? ((int) $a <=> (int) $b) : strcmp($a, $b);
        });

        return array_map(fn (string $w) => ['value' => $w, 'label' => self::beschriftung($feld, $w), 'count' => $zahl[$w]], $werte);
    }

    /** Text eines Filterwerts, auch fuer die Filter-Chips. */
    public static function beschriftung(string $feld, string $wert): string
    {
        if ($wert === '') {
            return self::LEER_TEXT[$feld] ?? '';
        }
        if ($feld === 'pause') {
            return $wert === '0' ? 'keine Pause' : $wert . ' Min';
        }

        return $wert;
    }
}

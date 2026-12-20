<?php

namespace Platform\Recruiting\Services\Zeit;

use Carbon\CarbonImmutable;
use Platform\Recruiting\Zeit\ZeitBezug;
use Platform\Recruiting\Zeit\ZeitRegeln;

/**
 * Rheingedeck-Regeln fuers Stempeln (Spec 2026-11-16 §2.2; Fenster und Rundung nach Markus 17./18.11.2026:
 * Check-in ab 30 Minuten vor Schichtbeginn, Check-out bis 4 Stunden nach dem geplanten Ende,
 * jede Zeit auf die naechste Viertelstunde; seit 20.12.2026 zaehlt ein Check-in vor Schichtbeginn ab Schichtbeginn).
 */
final class RheingedeckZeitRegeln implements ZeitRegeln
{
    public const VOR_MINUTEN = 30;
    public const NACH_MINUTEN = 240;
    public const RUNDUNG_MINUTEN = 15;

    /** Kommen fruehestens 30 Minuten vor Schichtbeginn; ohne Beginn kein Selbst-Stempeln. */
    public function fruehestesKommen(ZeitBezug $b): ?CarbonImmutable
    {
        return $b->sollVon?->subMinutes(self::VOR_MINUTEN);
    }

    /** Selbst einchecken geht bis zum geplanten Schichtende — danach traegt der Teamleiter nach. */
    public function spaetestesKommen(ZeitBezug $b): ?CarbonImmutable
    {
        return $b->sollBis;
    }

    /** Selbst auschecken spaetestens 4 Stunden nach dem geplanten Schichtende. */
    public function spaetestesStempeln(ZeitBezug $b): ?CarbonImmutable
    {
        return $b->sollBis?->addMinutes(self::NACH_MINUTEN);
    }

    /** Naechste Viertelstunde, die Mitte (7:30) rundet auf. Zone bleibt die des Eingangswerts. */
    public function runde(\DateTimeInterface $zeit): CarbonImmutable
    {
        $z = CarbonImmutable::instance($zeit);
        $schritt = self::RUNDUNG_MINUTEN * 60;
        $sekunden = $z->getTimestamp();

        return $z->setTimestamp(intdiv($sekunden + intdiv($schritt, 2), $schritt) * $schritt);
    }

    /**
     * Markus 19./20.12.2026: Wer vor Schichtbeginn eincheckt, bekommt den geplanten Schichtbeginn; danach die
     * gerundete Uhrzeit, nie vor dem Beginn. Frueher zaehlt es nur, wenn Teamleiter oder Disposition die Zeit
     * von Hand aendern (Korrektur mit Grund).
     */
    public function kommenGespeichert(?\DateTimeInterface $sollVon, \DateTimeInterface $zeit): CarbonImmutable
    {
        $gerundet = $this->runde($zeit);
        if ($sollVon === null) {
            return $gerundet;
        }
        $beginn = CarbonImmutable::instance($sollVon);
        // Erst vergleichen, dann runden: ein Tipp kurz vor einem krummen Beginn (17:08 bei 17:10) wuerde sonst
        // HINTER den Beginn gerundet (17:15).
        $vorBeginn = $zeit->getTimestamp() <= $beginn->getTimestamp() || $gerundet->lt($beginn);

        return $vorBeginn ? $beginn->setTimezone($gerundet->getTimezone()) : $gerundet;
    }

    /** Mehr als 6 Stunden anwesend: 30 Minuten, mehr als 9 Stunden: 45, sonst 0. */
    public function pauseMinuten(int $anwesendMinuten): int
    {
        if ($anwesendMinuten > 540) {
            return 45;
        }

        return $anwesendMinuten > 360 ? 30 : 0;
    }
}

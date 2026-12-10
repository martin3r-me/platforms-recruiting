<?php

namespace Platform\Recruiting\Services\Zas\Dispo;

/**
 * „In meinen Kalender legen“ (Entwurf Crew-Portal; Sebastian 10.12.2026): die Tage EINES Einsatzes als
 * Kalender-Datei (.ics), ein Termin je Tag. Pur — kennt keine Datenbank.
 *
 * Festlegungen:
 * - Einzeltermine, KEIN abonnierter Kalender (Entscheidung 22.09.2026: Abo geht auf Android nicht und
 *   aktualisiert mit bis zu einem Tag Verspaetung). Der Termin aendert sich also NICHT von selbst —
 *   das steht im Termin, und die feste Kennung (UID) sorgt dafuer, dass erneutes Ablegen den alten
 *   Termin ersetzt statt einen zweiten anzulegen.
 * - Beginn = Schichtbeginn, Ende = Schichtende; endet die Schicht nach Mitternacht, liegt das Ende am
 *   Folgetag. Ohne Uhrzeit wird es ein Ganztages-Termin. Der Vorlauf steht als Satz im Termin, im
 *   Wortlaut der Einsatz-Karte — KEINE errechnete Ankunftszeit (Kunden-Feedback 2 zur Karte gilt auch
 *   hier; Review 10.12.).
 * - Kein Portal-Link im Termin: Kalender werden in fremde Konten gespiegelt, der Link ist ein Geheimnis.
 * - Zeiten sind deutsche Ortszeit und gehen als Weltzeit (Z) in die Datei — dann stimmt der Termin
 *   in jedem Kalender, auch ueber die Zeitumstellung.
 */
class EinsatzKalender
{
    public const ZONE = 'Europe/Berlin';

    /**
     * @param array{name:?string, adresse:?string, zusatz_ort:?string, vorlauf_minuten:?int} $einsatz
     * @param list<array{assignment_id:int, datum:string, von:?string, bis:?string, taetigkeit:?string}> $tage datum = Y-m-d
     */
    public static function ics(array $einsatz, array $tage, \DateTimeInterface $stand): string
    {
        $zone = new \DateTimeZone(self::ZONE);
        $utc = new \DateTimeZone('UTC');
        $stempel = \DateTimeImmutable::createFromInterface($stand)->setTimezone($utc);
        $name = trim((string) ($einsatz['name'] ?? '')) ?: 'Einsatz';
        $ort = implode(', ', array_filter([trim((string) ($einsatz['adresse'] ?? '')), trim((string) ($einsatz['zusatz_ort'] ?? ''))], fn ($t) => $t !== ''));
        $vorlauf = max(0, (int) ($einsatz['vorlauf_minuten'] ?? 0));

        $zeilen = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Rheingedeck//Mitarbeiter-Portal//DE',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
        ];
        foreach ($tage as $tag) {
            $datum = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $tag['datum'], $zone);
            if ($datum === false) {
                continue;
            }
            $von = self::minuten($tag['von'] ?? null);
            $bis = self::minuten($tag['bis'] ?? null);
            $text = [];

            $zeilen[] = 'BEGIN:VEVENT';
            $zeilen[] = 'UID:einsatz-' . (int) $tag['assignment_id'] . '@mitarbeiter.rheingedeck.de';
            $zeilen[] = 'DTSTAMP:' . $stempel->format('Ymd\THis\Z');
            $zeilen[] = 'SEQUENCE:' . max(0, intdiv($stempel->getTimestamp() - 1750000000, 60));
            if ($von === null) {
                $zeilen[] = 'DTSTART;VALUE=DATE:' . $datum->format('Ymd');
                $zeilen[] = 'DTEND;VALUE=DATE:' . $datum->modify('+1 day')->format('Ymd');
            } else {
                $start = $datum->modify('+' . $von . ' minutes');
                $zeilen[] = 'DTSTART:' . $start->setTimezone($utc)->format('Ymd\THis\Z');
                if ($bis !== null) {
                    $ende = $datum->modify('+' . $bis . ' minutes');
                    if ($bis <= $von) {
                        $ende = $datum->modify('+1 day')->modify('+' . $bis . ' minutes');
                    }
                    $zeilen[] = 'DTEND:' . $ende->setTimezone($utc)->format('Ymd\THis\Z');
                }
                $text[] = 'Schicht: ' . $tag['von'] . ($bis !== null ? '–' . $tag['bis'] : '') . ' Uhr';
                if ($vorlauf > 0) {
                    $text[] = 'Bitte sei ' . $vorlauf . ' Minuten vor Dienstbeginn vor Ort!';
                }
            }
            $taetigkeit = trim((string) ($tag['taetigkeit'] ?? ''));
            if ($taetigkeit !== '') {
                $text[] = 'Tätigkeit: ' . $taetigkeit;
            }
            $text[] = 'Stand: ' . $stempel->setTimezone($zone)->format('d.m.Y H:i') . ' Uhr. Dieser Termin ändert sich nicht von selbst — Änderungen und alle Infos stehen im Mitarbeiter-Portal.';

            $zeilen[] = 'SUMMARY:' . self::text('Einsatz: ' . $name);
            if ($ort !== '') {
                $zeilen[] = 'LOCATION:' . self::text($ort);
            }
            $zeilen[] = 'DESCRIPTION:' . self::text(implode("\n", $text));
            $zeilen[] = 'END:VEVENT';
        }
        $zeilen[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'falten'], $zeilen)) . "\r\n";
    }

    /** "HH:MM" -> Minuten seit Mitternacht; alles andere null. */
    private static function minuten(?string $zeit): ?int
    {
        if ($zeit === null || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $zeit, $m)) {
            return null;
        }

        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    /** Text nach RFC 5545: Backslash, Semikolon, Komma und Zeilenumbruch maskieren; Steuerzeichen raus. */
    private static function text(string $roh): string
    {
        // Kaputte Zeichen ersetzen (sonst leerte der Filter darunter das ganze Feld), Unicode-Zeilentrenner
        // wie einen Umbruch behandeln, uebrige Steuerzeichen entfernen.
        $roh = mb_scrub($roh, 'UTF-8');
        $roh = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}", "\u{0085}"], "\n", $roh);
        $roh = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $roh);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\\,', '\\n'], $roh);
    }

    /** Zeilen ueber 75 Bytes umbrechen (Fortsetzung beginnt mit Leerzeichen), nie mitten im Zeichen. */
    private static function falten(string $zeile): string
    {
        if (strlen($zeile) <= 75) {
            return $zeile;
        }
        $teile = [];
        $grenze = 75;
        while (strlen($zeile) > $grenze) {
            $stueck = mb_strcut($zeile, 0, $grenze, 'UTF-8');
            $teile[] = $stueck;
            $zeile = substr($zeile, strlen($stueck));
            $grenze = 74;
        }
        $teile[] = $zeile;

        return implode("\r\n ", $teile);
    }
}

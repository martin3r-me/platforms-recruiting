<?php

namespace Platform\Recruiting\Services;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;

/**
 * Die Felder "IfSG-Belehrung am / gueltig bis" sollen in beiden Akten eines
 * Menschen gleich stehen (Sebastian 03.12.2026: "sauber ist, wenn eh nur das
 * spaetere Datum da steht"; Clara: in ZAS verknuepft).
 *
 * Was an ZAS geht, entscheidet IfsgBelehrungsStand (spaetester Stand aus
 * Feldern UND Vertraegen). Deshalb kann ein hier uebernommenes Datum keine
 * neuere Belehrung mehr verdecken — das war der Grund, warum am 03.12.
 * zunaechst gar nichts kopiert wurde.
 *
 * Regel, je Zielakte (die beiden Felder immer als EIN Paar):
 *  - gleich                              -> nichts
 *  - Ziel traegt noch den Stand, den die Quelle VOR der Aenderung hatte
 *    (beide liefen gleich)               -> uebernehmen: auch eine Korrektur
 *                                           nach unten und auch das Leeren
 *                                           (sonst bliebe ein Tippfehler in
 *                                           der anderen Akte stehen und ginge
 *                                           weiter an ZAS)
 *  - Ziel leer oder endet frueher        -> uebernehmen (spaeteres gewinnt),
 *    aber nur ein VOLLSTAENDIGES Paar (am + gueltig bis): ein halbes wuerde
 *    in der Zielakte aus deren altem Vertrag ergaenzt, und die Akten
 *    schickten wieder Verschiedenes (Review 03.12.). Und nicht, wenn der
 *    eigene IfSG-Vertrag der Zielakte spaeter endet — dann gilt der ohnehin.
 *  - Ziel endet gleich, ist aber halb    -> mit dem vollstaendigen Paar ersetzen
 *  - Ziel endet spaeter                  -> bleibt stehen
 *
 * Kein Export-Marker an der Zielakte: die geaenderte Akte geht ueber den
 * Beobachter zu ZAS und schickt den Stand der Person, ZAS verknuepft selbst.
 * Geschrieben wird in alle Akten des Menschen, auch ausgeschiedene (wie
 * PersonenSpiegel); der Bestands-Befehl nimmt als Ziel nur aktive.
 *
 * ZAS-Lieferungen schreiben am Beobachter vorbei (Query-Builder) und loesen
 * hier nichts aus. Die Felder koennen danach kurz wieder abweichen; was an
 * ZAS geht, bleibt richtig (IfsgBelehrungsStand), der Hinweis in der Akte
 * zeigt es, der Bestands-Befehl gleicht es wieder an.
 */
final class IfsgBelehrungsSpiegel
{
    public const AM = 'infection_protection_instructed_at';
    public const BIS = 'infection_protection_valid_until';
    public const FELDER = [self::AM, self::BIS];

    public const GLEICH = 'gleich';
    public const GESCHRIEBEN = 'geschrieben';
    public const BELASSEN = 'belassen';

    public function __construct(private readonly IfsgBelehrungsStand $stand = new IfsgBelehrungsStand()) {}

    /**
     * Nach dem Speichern einer Akte, in der sich eines der beiden Felder
     * geaendert hat.
     *
     * @param  array<string,mixed> $vorher Werte der beiden Felder VOR dem Speichern
     * @return array{geschrieben: list<int>, belassen: list<int>}
     */
    public function nachAenderung(RecEmployee $quelle, array $vorher): array
    {
        $ergebnis = ['geschrieben' => [], 'belassen' => []];

        $zeile = DB::table('rec_employees')->where('id', $quelle->id)->first(self::FELDER);
        if ($zeile === null) {
            return $ergebnis;
        }
        $neu = self::paar($zeile->{self::AM}, $zeile->{self::BIS});
        $alt = self::paar($vorher[self::AM] ?? null, $vorher[self::BIS] ?? null);
        if ($neu === $alt) {
            return $ergebnis;
        }

        $ziele = $this->stand->geschwisterZeilen($quelle);
        if ($ziele->isEmpty()) {
            return $ergebnis;
        }
        $vertraege = IfsgBelehrungsStand::vertraegeAm($ziele->pluck('rec_applicant_id')->filter()->map(fn ($id) => (int) $id)->all());

        DB::transaction(function () use ($quelle, $ziele, $vertraege, $neu, $alt, &$ergebnis) {
            foreach ($ziele as $ziel) {
                $vertragAm = $ziel->rec_applicant_id !== null ? ($vertraege[(int) $ziel->rec_applicant_id] ?? null) : null;
                $was = $this->uebernehme($neu, $alt, $ziel, $vertragAm, true, AktenVerlauf::SPIEGEL, 'aus Akte #' . $quelle->id);
                if ($was === self::GESCHRIEBEN) {
                    $ergebnis['geschrieben'][] = (int) $ziel->id;
                } elseif ($was === self::BELASSEN) {
                    $ergebnis['belassen'][] = (int) $ziel->id;
                }
            }
        });

        return $ergebnis;
    }

    /**
     * Eine Zielakte nach der Regel oben behandeln.
     *
     * @param  array{0:?string, 1:?string}      $neu  Paar der Quelle (am, bis)
     * @param  array{0:?string, 1:?string}|null $alt  Paar der Quelle vor der Aenderung (null = kein Vorher bekannt)
     * @param  object $ziel Zeile mit id und den beiden Feldern
     * @param  mixed  $zielVertragAm juengste Unterschrift des IfSG-Vertrags der Zielakte
     * @param  bool   $mitZeitstempel updated_at mitschreiben; der Bestands-Befehl laesst es aus, weil
     *         PersonGroupPlanner bei uneinigen Telefonnummern die zuletzt geaenderte Akte nimmt
     */
    public function uebernehme(array $neu, ?array $alt, object $ziel, mixed $zielVertragAm, bool $schreiben, string $verlaufQuelle, string $verlaufHinweis, bool $mitZeitstempel = true): string
    {
        $dort = self::paar($ziel->{self::AM}, $ziel->{self::BIS});
        if ($dort === $neu) {
            return self::GLEICH;
        }

        $liefGleich = $alt !== null && $alt !== [null, null] && $dort === $alt;
        if (!$liefGleich) {
            if ($neu[0] === null || $neu[1] === null) {
                return self::BELASSEN;   // halbes oder leeres Paar wandert nur, wenn beide gleich liefen
            }
            $endeNeu = $neu[1];
            $endeDort = IfsgBelehrungsStand::ende($dort[0], $dort[1]);
            $dortVollstaendig = $dort[0] !== null && $dort[1] !== null;
            if ($endeDort !== null && ($endeDort > $endeNeu || ($endeDort === $endeNeu && $dortVollstaendig))) {
                return self::BELASSEN;   // dort steht Spaeteres, oder gleich Spaetes und vollstaendig
            }
            $vertrag = IfsgBelehrungsStand::ausVertrag($zielVertragAm, (int) $ziel->id);
            if ($vertrag['bis'] !== null && $vertrag['bis'] > $endeNeu) {
                return self::BELASSEN;   // der eigene Vertrag der Zielakte gilt laenger
            }
        }

        if ($schreiben) {
            $update = [self::AM => $neu[0], self::BIS => $neu[1]];
            if ($mitZeitstempel) {
                $update['updated_at'] = now();
            }
            DB::table('rec_employees')->where('id', $ziel->id)->update($update);
            $verlauf = [];
            foreach ([self::AM => 0, self::BIS => 1] as $feld => $i) {
                if ($dort[$i] !== $neu[$i]) {
                    $verlauf[$feld] = ['old' => $ziel->{$feld}, 'new' => $neu[$i]];
                }
            }
            AktenVerlauf::schreibe((int) $ziel->id, $verlauf, $verlaufQuelle, $verlaufHinweis);
        }

        return self::GESCHRIEBEN;
    }

    /** @return array{0:?string, 1:?string} (am, bis) als Y-m-d */
    public static function paar(mixed $am, mixed $bis): array
    {
        return [IfsgBelehrungsStand::tag($am), IfsgBelehrungsStand::tag($bis)];
    }
}

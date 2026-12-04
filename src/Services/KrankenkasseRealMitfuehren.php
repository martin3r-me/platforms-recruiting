<?php

namespace Platform\Recruiting\Services;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Support\KrankenkasseReal;

/**
 * Haelt "Krankenkasse real" gefuellt, ohne dass jemand zwei Felder pflegen
 * muss (04.12.2026).
 *
 * Portal, Bewerbung und HR tragen die Kasse des Menschen seit jeher ins Feld
 * "Krankenkasse" ein. Aendert sich das auf eine Kasse, die NICHT die
 * Knappschaft ist, ist das auch seine persoenliche Kasse:
 *
 *  - "Krankenkasse real" dieser Akte leer             -> uebernehmen
 *  - "Krankenkasse real" trug den alten Wert von
 *    "Krankenkasse" (beide liefen gleich)             -> mitziehen
 *  - "Krankenkasse real" traegt etwas anderes         -> bleibt (HR hat es
 *                                                        bewusst gesetzt)
 *
 * Wechselt "Krankenkasse" AUF die Knappschaft (die Akte wird zum Minijob) und
 * "real" ist noch leer, wird die bisherige Kasse dorthin gerettet.
 *
 * Wird im selben Speichern auch "Krankenkasse real" geaendert, gilt das.
 * In die anderen Akten des Menschen geht der Wert ueber den PersonenSpiegel
 * (Erstbefuellung nur in leere Felder, wie ueberall), ohne Export-Marker dort.
 */
final class KrankenkasseRealMitfuehren
{
    /** Im updated-Ereignis der Akte aufrufen. @return bool ob geschrieben wurde */
    public function nachAenderung(RecEmployee $employee): bool
    {
        $geaendert = $employee->getChanges();
        if (!array_key_exists(KrankenkasseReal::MELDESTELLE, $geaendert) || array_key_exists(KrankenkasseReal::FELD, $geaendert)) {
            return false;
        }
        $neu = trim((string) $employee->getAttribute(KrankenkasseReal::MELDESTELLE));
        $realAlt = $employee->getRawOriginal(KrankenkasseReal::FELD);
        $meldestelleAlt = $employee->getRawOriginal(KrankenkasseReal::MELDESTELLE);
        if (KrankenkasseReal::istKnappschaft($neu)) {
            // Die Akte wird zum Minijob: stand bisher die Kasse des Menschen
            // in "Krankenkasse" und "real" ist leer, bleibt sie dort erhalten
            // — sonst waere sie nach dem Wechsel nirgends mehr.
            $alt = trim((string) $meldestelleAlt);
            if (KrankenkasseReal::norm($realAlt) !== null || $alt === '' || KrankenkasseReal::istKnappschaft($alt)) {
                return false;
            }
            $neu = $alt;
        }
        if ($neu === '') {
            return false;
        }
        $leer = KrankenkasseReal::norm($realAlt) === null;
        $liefGleich = !$leer && KrankenkasseReal::norm($realAlt) === KrankenkasseReal::norm($meldestelleAlt);
        if (!$leer && !$liefGleich) {
            return false;
        }
        if (KrankenkasseReal::norm($realAlt) === KrankenkasseReal::norm($neu)) {
            return false;
        }

        DB::table('rec_employees')->where('id', $employee->id)->update([KrankenkasseReal::FELD => $neu]);
        AktenVerlauf::schreibe((int) $employee->id, [KrankenkasseReal::FELD => ['old' => $realAlt, 'new' => $neu]], AktenVerlauf::REGEL, 'aus „Krankenkasse“');

        app(PersonenSpiegel::class)->spiegele(
            $employee,
            [KrankenkasseReal::FELD => $neu],
            // Kein Marker an der anderen Akte: diese hier geht zu ZAS, und ZAS
            // verknuepft "Krankenkasse real" selbst. Ein Marker schickte die
            // ganze andere Zeile mit (AnstellungsRegelnTest, Fall Konde).
            markerSetzen: false,
            lohnVerfolgen: false,
            nurInLeere: $leer ? [KrankenkasseReal::FELD] : [],
        );

        return true;
    }
}

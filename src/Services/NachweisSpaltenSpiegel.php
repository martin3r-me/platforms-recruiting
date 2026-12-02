<?php

namespace Platform\Recruiting\Services;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Support\PersonenFelder;
use Platform\Recruiting\Support\ProofTypes;

/**
 * HR traegt ein „gueltig bis“ oder eine Datei direkt in EINER Akte ein — die
 * andere Akte desselben Menschen (RG/MA) blieb bis 02.12.2026 stehen. Ging sie
 * spaeter zu ZAS, ueberschrieb ZAS (Akten ueber die Steuer-ID verknuepft) den
 * neuen Wert mit dem alten (Fall Mariam Konde, Clara 02.12.2026: Arbeits-
 * erlaubnis sprang vom 21.12. zurueck auf den 21.11.).
 *
 * Am 30.10.2026 war das Spiegeln hier bewusst ausgelassen worden, weil die
 * Akten schon abwichen und ein Spiegel dort Neueres still ueberschrieben
 * haette. Deshalb die Regel hier:
 *
 *   Geschrieben wird in die andere Akte NUR, wenn sie leer ist oder noch den
 *   Wert traegt, den diese Akte VOR der Aenderung hatte (beide liefen gleich).
 *   Weicht sie ab, bleibt sie stehen und wird gemeldet — HR sieht den Hinweis,
 *   der Abgleich (recruiting:nachweisdaten-abgleich) loest ihn auf.
 *
 * Kein Export-Marker an der anderen Akte (wie ProofWriter): die geaenderte
 * Akte geht ueber den Beobachter zu ZAS, und ZAS verknuepft selbst. Ein Marker
 * schickte die ganze andere Zeile mit — samt allem, was dort sonst noch alt ist.
 * Leeren wird nicht gespiegelt (keine Aussage, wie NachweisAusAltspalten).
 */
final class NachweisSpaltenSpiegel
{
    /** @return list<string> Datums- und Dateispalten der Nachweise */
    public static function spalten(): array
    {
        return array_values(array_unique(array_merge(ProofTypes::legacyExpiryColumnsAll(), ProofTypes::legacyFileColumnsAll())));
    }

    /**
     * @param  array<string,mixed> $vorher Spalte => Wert dieser Akte VOR dem Speichern
     * @return array{geschrieben: list<int>, abweichend: array<int, list<string>>}
     */
    public function nachAenderung(RecEmployee $quelle, array $vorher): array
    {
        $ergebnis = ['geschrieben' => [], 'abweichend' => []];
        $spalten = array_values(array_intersect(array_keys($vorher), self::spalten()));
        if ($spalten === []) {
            return $ergebnis;
        }

        $neu = (array) DB::table('rec_employees')->where('id', $quelle->id)->first($spalten);
        $aenderung = [];
        foreach ($spalten as $spalte) {
            $n = self::norm($neu[$spalte] ?? null);
            if ($n === null || $n === self::norm($vorher[$spalte] ?? null)) {
                continue;   // geleert oder unveraendert
            }
            $aenderung[$spalte] = $neu[$spalte];
        }
        if ($aenderung === []) {
            return $ergebnis;
        }

        $geschwister = app(PersonenSpiegel::class)->geschwister($quelle);
        if ($geschwister === []) {
            return $ergebnis;
        }

        DB::transaction(function () use ($quelle, $geschwister, $aenderung, $vorher, &$ergebnis) {
            $zeilen = DB::table('rec_employees')->whereIn('id', $geschwister)->orderBy('id')->lockForUpdate()
                ->get(array_merge(['id'], array_keys($aenderung)));
            foreach ($zeilen as $zeile) {
                $update = [];
                $verlauf = [];
                foreach ($aenderung as $spalte => $wert) {
                    $dort = self::norm($zeile->{$spalte});
                    if ($dort === self::norm($wert)) {
                        continue;
                    }
                    if ($dort !== null && $dort !== self::norm($vorher[$spalte] ?? null)) {
                        $ergebnis['abweichend'][(int) $zeile->id][] = $spalte;
                        continue;
                    }
                    $update[$spalte] = $wert;
                    $verlauf[$spalte] = ['old' => $zeile->{$spalte}, 'new' => $wert];
                }
                if ($update === []) {
                    continue;
                }
                DB::table('rec_employees')->where('id', $zeile->id)->update($update + ['updated_at' => now()]);
                AktenVerlauf::schreibe((int) $zeile->id, $verlauf, AktenVerlauf::SPIEGEL, 'aus Akte #' . $quelle->id);
                $ergebnis['geschrieben'][] = (int) $zeile->id;
            }
        });

        return $ergebnis;
    }

    /** Satz fuer HR, leer wenn nichts zu sagen ist. */
    public static function hinweis(array $ergebnis): string
    {
        $teile = [];
        if ($ergebnis['geschrieben'] !== []) {
            $teile[] = 'Auch in der anderen Akte der Person übernommen.';
        }
        if ($ergebnis['abweichend'] !== []) {
            $teile[] = 'Achtung: In der anderen Akte der Person (#' . implode(', #', array_keys($ergebnis['abweichend']))
                . ') steht dort ein anderer Wert — er wurde nicht überschrieben. Bitte dort prüfen.';
        }

        return implode(' ', $teile);
    }

    private static function norm(mixed $wert): ?string
    {
        // Datum ohne Uhrzeit; Datei-Kennungen als Text.
        return PersonenFelder::normalisiere('birth_date', $wert);
    }
}

<?php

namespace Platform\Recruiting\Support;

/**
 * „Was fehlt dir noch, was laeuft ab?" — die Aufgabenliste einer Person.
 *
 * Wird ABGELEITET, nicht gespeichert: Katalog plus Pflicht-Regel plus
 * vorhandene Nachweise ergeben den Stand. Eine Tabelle koennte von der
 * Wirklichkeit abweichen, eine Ableitung nicht.
 *
 * Die Liste enthaelt auch Nachweise, die nicht Pflicht sind, aber vorliegen —
 * es sind die Unterlagen des Menschen, er soll sie sehen.
 *
 * OHNE DATUM IST NICHT GUELTIG (Sebastian 17.12.2026: „das ist echt ne lücke die
 * nicht offen bleiben darf … alle regeln sollen dann greifen“): eine Unterlage
 * MIT Ablauf (Ausweis, Aufenthaltstitel, …), die VERLANGT ist, aber OHNE „gültig bis“, zählt als
 * „fehlt“ — mit allen Folgen (Aufgabenliste, Akten-Ampel, Vorschuss,
 * Arbeitserlaubnis). Solche Nachweise entstehen nur beim Umzug der Altdaten
 * (leere Spalte, siehe ProofWriter); das Portal verlangt das Datum zwingend,
 * „unbefristet“ gibt es bewusst nicht (Kundenfeedback 24.09.2026). Vorher
 * galt null als „läuft nie ab“ — die Akte war grün, obwohl niemand wusste,
 * ob das Dokument noch gilt. Die Zeile trägt `ohne_datum`, damit Portal und
 * Akte sagen können, WAS fehlt.
 *
 * Reine Logik (kein Framework/DB) → pure-unit-testbar.
 */
final class ProofChecklist
{
    public const FEHLT      = 'fehlt';
    public const ABGELAUFEN = 'abgelaufen';
    public const LAEUFT_AB  = 'laeuft_ab';
    public const OK         = 'ok';

    /** Offenes zuerst, und davon das Dringendste oben. */
    private const REIHENFOLGE = [self::ABGELAUFEN => 0, self::FEHLT => 1, self::LAEUFT_AB => 2, self::OK => 3];

    /**
     * @param  list<string> $pflicht      Codes aus ProofTypes::requiredFor()
     * @param  list<array{proof_type_code:string, valid_until:?string}> $vorhanden
     *         Nur die jeweils aktuelle Fassung je Art.
     * @param  string $heute              Y-m-d
     * @return list<array{code:string, label:string, status:string, valid_until:?string, offen:bool, ohne_datum:bool}>
     */
    public static function build(array $pflicht, array $vorhanden, string $heute): array
    {
        $jeArt = [];
        foreach ($vorhanden as $nachweis) {
            $code = (string) ($nachweis['proof_type_code'] ?? '');
            if ($code !== '' && ProofTypes::exists($code)) {
                $jeArt[$code] = $nachweis['valid_until'] ?? null;
            }
        }

        $codes = array_values(array_unique(array_merge(
            array_values(array_filter($pflicht, fn ($c) => ProofTypes::exists($c))),
            array_keys($jeArt),
        )));

        $zeilen = [];
        foreach ($codes as $code) {
            $hatNachweis = array_key_exists($code, $jeArt);
            $gueltigBis = $hatNachweis ? $jeArt[$code] : null;

            $gueltigBis = is_string($gueltigBis) && trim($gueltigBis) !== '' ? substr(trim($gueltigBis), 0, 10) : null;
            // Nur bei VERLANGTEN Arten (Prüf-Lauf 17.12.2026): ein alter Visum- oder Titel-Scan ohne Datum,
            // den niemand verlangt, darf die Akte nicht rot machen oder gar „darf nicht arbeiten“ auslösen —
            // wer die Unterlage gar nicht hätte, wäre ja auch grün.
            $ohneDatum = $hatNachweis && $gueltigBis === null && ProofTypes::hasExpiry($code) && in_array($code, $pflicht, true);

            $status = match (true) {
                !$hatNachweis                                   => self::FEHLT,
                $ohneDatum                                      => self::FEHLT,
                $gueltigBis === null                            => self::OK,
                $gueltigBis < $heute                            => self::ABGELAUFEN,
                self::laeuftBaldAb($code, $gueltigBis, $heute)  => self::LAEUFT_AB,
                default                                         => self::OK,
            };

            $zeilen[] = [
                'code'        => $code,
                'label'       => ProofTypes::label($code),
                'status'      => $status,
                'valid_until' => $gueltigBis,
                'offen'       => $status !== self::OK,
                'ohne_datum'  => $ohneDatum,
            ];
        }

        usort($zeilen, static fn ($a, $b) => [self::REIHENFOLGE[$a['status']], $a['label']]
                                         <=> [self::REIHENFOLGE[$b['status']], $b['label']]);

        return $zeilen;
    }

    /** @param list<array{status:string}> $zeilen */
    public static function offeneAnzahl(array $zeilen): int
    {
        return count(array_filter($zeilen, static fn ($z) => $z['status'] !== self::OK));
    }

    /**
     * EINE Faelligkeits-Regel (gueltig bis <= heute + Vorlauf des Typs) — auch
     * die HR-Liste "Erinnert" fragt hier (HrMitarbeiterListen, Fix-Runde 1 M4).
     */
    public static function laeuftBaldAb(string $code, string $gueltigBis, string $heute): bool
    {
        $vorlauf = ProofTypes::leadDays($code);
        if ($vorlauf === null) {
            return false;
        }
        $grenze = date('Y-m-d', strtotime($heute . " +{$vorlauf} days"));

        return $gueltigBis <= $grenze;
    }
}

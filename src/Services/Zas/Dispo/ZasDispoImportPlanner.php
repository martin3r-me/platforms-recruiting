<?php

namespace Platform\Recruiting\Services\Zas\Dispo;

/**
 * Baut aus den geparsten Bloecken den Import-Plan (Upsert-Zielzustand) —
 * pure, damit die komplette Logik ohne DB testbar ist. Der Importer fuehrt
 * den Plan nur noch aus.
 *
 * Regeln (Spec): Events aus {Dispo2} gruppiert ueber einsatz_id (erster
 * nicht-leerer Wert pro Feld gewinnt innerhalb eines Laufs; jeder Lauf
 * ueberschreibt mit aktuellem Stand). Assignments aus {Dispo} keyed by
 * ds_id. Assignments ohne {Dispo2}-Event bekommen Platzhalter-Events.
 * missing = existierende zukuenftige ds_refs, die in der Lieferung fehlen.
 */
class ZasDispoImportPlanner
{
    /**
     * @param list<array<string, string>> $dispoRows
     * @param list<array<string, string>> $dispo2Rows
     * @param list<string> $existingFutureDsRefs
     * @return array{events: array<string, array<string, mixed>>, assignments: array<string, array<string, mixed>>, bedarfe: array<string, array<string, mixed>>, missing_ds_refs: list<string>, stats: array<string, int>}
     */
    public function plan(array $dispoRows, array $dispo2Rows, array $existingFutureDsRefs, string $today): array
    {
        $stats = [
            'dispo_rows'  => count($dispoRows),
            'dispo2_rows' => count($dispo2Rows),
            'skipped_rows_without_ds_id'      => 0,
            'skipped_rows_without_einsatz_id' => 0,
            'placeholder_events' => 0,
        ];

        // --- Events aus {Dispo2} ---
        $events = [];
        foreach ($dispo2Rows as $row) {
            $ref = trim($row['einsatz_id'] ?? '');
            if ($ref === '') {
                $stats['skipped_rows_without_einsatz_id']++;
                continue;
            }

            $current = $events[$ref] ?? [
                'einsatz_ref' => $ref,
                'name' => null, 'venue_text' => null, 'ort' => null,
                'einsatzfirma' => null, 'filiale' => null, 'filial_nr' => null, 'dresscode' => null,
                'starts_on' => null, 'ends_on' => null,
                'source_meta' => [],
                'is_placeholder' => false,
            ];

            $current['name']         ??= ZasDispoFieldParser::text($row['projektbezeichnung'] ?? null);
            $current['venue_text']   ??= ZasDispoFieldParser::text($row['text'] ?? null);
            $current['ort']          ??= ZasDispoFieldParser::text($row['ort'] ?? null);
            $current['einsatzfirma'] ??= ZasDispoFieldParser::text($row['einsatzfirma'] ?? null);
            $current['filiale']      ??= ZasDispoFieldParser::text($row['filiale'] ?? null);
            $current['filial_nr']    ??= ZasDispoFieldParser::int($row['filial_nr'] ?? null);
            $current['dresscode']    ??= ZasDispoFieldParser::text($row['mitarbeiter_info'] ?? null);

            $date = ZasDispoFieldParser::date($row['datum'] ?? null);
            if ($date !== null) {
                $current['starts_on'] = ($current['starts_on'] === null || $date < $current['starts_on']) ? $date : $current['starts_on'];
                $current['ends_on']   = ($current['ends_on'] === null || $date > $current['ends_on']) ? $date : $current['ends_on'];
            }

            foreach (['filiale', 'filial_nr', 'id_firma', 'mitarbeiter_info', 'interne_bem'] as $metaKey) {
                $value = ZasDispoFieldParser::text($row[$metaKey] ?? null);
                if ($value !== null && !array_key_exists($metaKey, $current['source_meta'])) {
                    $current['source_meta'][$metaKey] = $value;
                }
            }

            $events[$ref] = $current;
        }

        // --- Assignments aus {Dispo} ---
        $assignments = [];
        foreach ($dispoRows as $row) {
            $dsRef = trim($row['ds_id'] ?? '');
            if ($dsRef === '') {
                $stats['skipped_rows_without_ds_id']++;
                continue;
            }

            $einsatzRef = trim($row['einsatz_id'] ?? '');
            if ($einsatzRef !== '' && !array_key_exists($einsatzRef, $events)) {
                $events[$einsatzRef] = [
                    'einsatz_ref' => $einsatzRef,
                    'name' => null, 'venue_text' => null, 'ort' => null,
                    'einsatzfirma' => null, 'filiale' => null, 'filial_nr' => null, 'dresscode' => null,
                    'starts_on' => null, 'ends_on' => null,
                    'source_meta' => [],
                    'is_placeholder' => true,
                ];
                $stats['placeholder_events']++;
            }

            $assignments[$dsRef] = [
                'ds_ref'      => $dsRef,
                'einsatz_ref' => $einsatzRef,
                'pnr_raw'     => trim($row['pnr'] ?? ''),
                'datum'       => ZasDispoFieldParser::date($row['datum'] ?? null),
                'von'         => ZasDispoFieldParser::time($row['von'] ?? null),
                'bis'         => ZasDispoFieldParser::time($row['bis'] ?? null),
                'status_id'   => ZasDispoFieldParser::int($row['status_id'] ?? null) ?? 0,
                'taetigkeit'  => ZasDispoFieldParser::text($row['taetigkeit'] ?? null),
                'source_meta' => array_filter([
                    'einsatzfirma_kurz' => ZasDispoFieldParser::text($row['einsatzfirma_kurz'] ?? null),
                    'ze'                => ZasDispoFieldParser::text($row['ze'] ?? null),
                    'tlp_nr'            => ZasDispoFieldParser::text($row['tlp_nr'] ?? null),
                    'tlp_nr2'           => ZasDispoFieldParser::text($row['tlp_nr2'] ?? null),
                    'essengeld'         => ZasDispoFieldParser::decimal($row['essengeld'] ?? null),
                    'verrechnungssatz'  => ZasDispoFieldParser::decimal($row['verrechnungssatz'] ?? null),
                    'lohn'              => ZasDispoFieldParser::decimal($row['lohn'] ?? null),
                ], fn ($v) => $v !== null),
            ];
        }

        // --- Bedarfe aus {Dispo2} (Spec 2026-10-29): ein Eintrag je Dispoposten,
        // mehrere Zeilen derselben Nummer = Zeitvarianten.
        // Fund 11.12.2026 (Prod-Rohdaten): ZAS liefert unter derselben Nummer
        // vereinzelt Zeilen fuer einen ANDEREN Tag mit „Anzahl 1" (z. B. 126128:
        // 10.11. Anzahl 1, 19.11. Anzahl 28, 09.12. Anzahl 1). Frueher gewann die
        // erste Zeile — Tag und Anzahl des Bedarfs waren dann falsch. Jetzt gilt der
        // Haupttag: der Tag mit der groessten Anzahl (bei Gleichstand der mit mehr
        // Zeilen, dann der zuerst gelieferte). Zeiten, Taetigkeit und Status kommen
        // nur von Zeilen dieses Tages.
        $zeilenJePosten = [];
        $stats['skipped_bedarf_rows'] = 0;
        $stats['bedarfe_mit_mehreren_tagen'] = 0;
        foreach ($dispo2Rows as $row) {
            $posten = trim($row['dispoposten_id'] ?? '');
            $ref = trim($row['einsatz_id'] ?? '');
            $datum = ZasDispoFieldParser::date($row['datum'] ?? null);
            if ($posten === '' || $ref === '' || $datum === null) {
                $stats['skipped_bedarf_rows']++;
                continue;
            }
            $zeilenJePosten[$posten][] = [
                'posten' => $posten,
                'ref'    => $ref,
                'datum'  => $datum,
                'von'    => ZasDispoFieldParser::time($row['von'] ?? null) ?? '',
                'bis'    => ZasDispoFieldParser::time($row['bis'] ?? null) ?? '',
                'anzahl' => max(0, ZasDispoFieldParser::int($row['anzahl'] ?? null) ?? 0),
                // Bestellte Menge (Olaf 15.12.2026); null = nicht geliefert oder keine Zahl.
                'soll'   => self::soll($row),
                'row'    => $row,
            ];
        }

        $bedarfe = [];
        foreach ($zeilenJePosten as $zeilen) {
            // Je Tag: groesste Anzahl, Zeilenzahl, Reihenfolge des ersten Auftretens.
            $tage = [];
            foreach ($zeilen as $i => $z) {
                $t = $tage[$z['datum']] ?? ['anzahl' => 0, 'soll' => null, 'zeilen' => 0, 'erst' => $i];
                $t['anzahl'] = max($t['anzahl'], $z['anzahl']);
                if ($z['soll'] !== null) {
                    $t['soll'] = max($t['soll'] ?? 0, $z['soll']);
                }
                $t['zeilen']++;
                $tage[$z['datum']] = $t;
            }
            if (count($tage) > 1) {
                $stats['bedarfe_mit_mehreren_tagen']++;
            }
            $haupttag = null;
            foreach ($tage as $datum => $t) {
                if ($haupttag === null
                    || [$t['anzahl'], $t['zeilen'], -$t['erst']] > [$tage[$haupttag]['anzahl'], $tage[$haupttag]['zeilen'], -$tage[$haupttag]['erst']]) {
                    $haupttag = $datum;
                }
            }

            $b = null;
            foreach ($zeilen as $z) {
                if ($z['datum'] !== $haupttag) {
                    continue;
                }
                // Numerische Schluessel macht PHP zu int (siehe ds_ref-Hotfix 22.10.);
                // der Importer nimmt deshalb NUR dieses Feld, nie den Schluessel.
                $b ??= [
                    'dispoposten_id' => $z['posten'],
                    'einsatz_ref'   => $z['ref'],
                    'datum'         => $z['datum'],
                    'von'           => $z['von'],
                    'bis'           => $z['bis'],
                    'zeiten'        => [],
                    'taetigkeit'    => ZasDispoFieldParser::text($z['row']['taetigkeit'] ?? null) ?? '',
                    'taetigkeit_id' => ZasDispoFieldParser::text($z['row']['taetigk_id'] ?? null),
                    'anzahl'        => $tage[$haupttag]['anzahl'],
                    // Wie `anzahl` steht die Zahl in jeder Zeitvariante des Postens; nur vom Haupttag.
                    'soll_anzahl'   => $tage[$haupttag]['soll'],
                    'status_id'     => ZasDispoFieldParser::int($z['row']['status_id'] ?? null) ?? 0,
                ];
                if ($z['von'] !== '' || $z['bis'] !== '') {
                    $b['zeiten'][$z['von'] . '|' . $z['bis']] = ['von' => $z['von'], 'bis' => $z['bis']];
                }
            }
            $zeiten = array_values($b['zeiten']);
            usort($zeiten, fn ($x, $y) => [$x['von'], $x['bis']] <=> [$y['von'], $y['bis']]);
            $b['zeiten'] = $zeiten;
            if ($zeiten !== []) {
                $b['von'] = $zeiten[0]['von'];
                $b['bis'] = $zeiten[0]['bis'];
            }
            $bedarfe[$b['dispoposten_id']] = $b;
        }

        $stats['events'] = count($events);
        $stats['assignments'] = count($assignments);
        $stats['bedarfe'] = count($bedarfe);

        // --- Missing: existierende zukuenftige ds_refs, die die Lieferung nicht enthaelt ---
        $missing = array_values(array_diff($existingFutureDsRefs, array_keys($assignments)));

        return [
            'events' => $events,
            'assignments' => $assignments,
            'bedarfe' => $bedarfe,
            'missing_ds_refs' => $missing,
            'stats' => $stats,
        ];
    }

    /**
     * Bestellte Menge aus der Zusatzzelle: nur eine nicht negative ganze Zahl zaehlt, sonst null.
     *
     * Die Zelle steht ganz hinten, dahinter kommt nur noch das leere Zeilenende. Steht dahinter noch etwas,
     * hat ein `;` in einem Freitext (z. B. interne Bemerkung) die Zellen verschoben — an der Stelle stuende
     * dann die Firmen-ID und der Bedarf waere viel zu klein. Dann lieber keine Zahl (Review 16.12.2026).
     *
     * @param array<string, string> $row
     */
    private static function soll(array $row): ?int
    {
        foreach ($row as $key => $wert) {
            if (preg_match('/^col_(\d+)$/', (string) $key, $m) && ((int) $m[1] > 20 || trim((string) $wert) !== '')) {
                return null;
            }
        }
        $n = ZasDispoFieldParser::int($row['soll_anzahl'] ?? null);

        return $n !== null && $n >= 0 ? min($n, 65535) : null;
    }
}

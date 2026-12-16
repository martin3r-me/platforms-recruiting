<?php

namespace Platform\Recruiting\Services\Zas\Dispo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoBedarf;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Models\RecZasDispoInboundFile;
use Platform\Recruiting\Support\CsvEncodingNormalizer;

/**
 * Fuehrt den Import-Plan einer Webexport-Datei aus (duenner DB-Rand —
 * alle Logik steckt in den puren Klassen Splitter/FieldParser/Matcher/
 * Planner). Transaktion pro Datei; Fehler setzen parse_status=failed und
 * lassen die Rohdatei unangetastet (Reprocess jederzeit moeglich).
 *
 * dry_run: kompletter Plan inkl. Matching-Zahlen, aber KEINE Writes.
 */
class ZasDispoWebexportImporter
{
    public function __construct(
        private ZasDispoBlockSplitter $splitter,
        private ZasDispoImportPlanner $planner,
        private DispoEmployeeDirectory $directory,
        private DispoReconfirmMarker $reconfirmMarker,
        // Qualifikationen aus {Dispo4}/{Dispo5} (Mail Olaf 06.10.2026).
        private \Platform\Recruiting\Services\Zas\ZasDispoTaetigkeitSync $taetigkeiten = new \Platform\Recruiting\Services\Zas\ZasDispoTaetigkeitSync(),
        // Name in der ZAS-Zeile getauscht, DS-ID gleich (Markus 13.10.2026).
        private DispoPersonenwechsel $personenwechsel = new DispoPersonenwechsel(),
    ) {}

    /**
     * ET-18: die Einbuchungen dieser Lieferung, die GERADE als verschwunden
     * gelten und trotzdem einen Erinnerungs-Stempel tragen — also genau die,
     * die mit dieser Lieferung wieder auftauchen.
     *
     * Als eigene Abfrage, weil sie zweimal gebraucht wird: im Trockenlauf
     * zum Zaehlen, im scharfen Lauf zum Raeumen. Die beiden duerfen nicht
     * auseinanderlaufen, sonst meldet die Vorschau etwas anderes als der
     * Lauf tut.
     *
     * @param  list<string>  $dsRefs
     */
    private function toteStempel(array $dsRefs): \Illuminate\Database\Query\Builder
    {
        return DB::table('rec_dispo_assignments')
            // whereIn mit leerem Feld liefert nichts — der leere Fall
            // braucht deshalb keine eigene Wache.
            // Hotfix 22.10.2026: als TEXT binden. Numerische ZAS-Nummern
            // kommen als Array-Schluessel (int) herein; MySQL vergliche die
            // Textspalte dann als Zahl und bricht im UPDATE an
            // Personenwechsel-Zeilen wie '929465~alt1' ab.
            ->whereIn('ds_ref', array_map('strval', $dsRefs))
            ->whereNotNull('missing_since')
            ->whereNotNull('aufgaben_erinnert_at');
    }

    /** @return array<string, mixed> Summary */
    public function import(RecZasDispoInboundFile $file, bool $dryRun = false): array
    {
        $summary = [
            'blocks_found' => false,
            'events_created' => 0, 'events_updated' => 0,
            'assignments_created' => 0, 'assignments_updated' => 0,
            'matched' => 0, 'unmatched' => 0, 'ambiguous' => 0,
            'missing_marked' => 0, 'rematched_open' => 0,
            // Bedarfsliste (Spec 2026-10-29): ein Datensatz je Dispoposten.
            'bedarfe_created' => 0, 'bedarfe_updated' => 0, 'bedarfe_missing_marked' => 0,
            'reconfirm_marked' => 0,
            // ET-18: wieder aufgetauchte Einbuchungen, deren
            // Erinnerungs-Stempel geraeumt wurde.
            'erinnerung_entstempelt' => 0,
            'personenwechsel' => 0, 'personenwechsel_liste' => [], 'personenwechsel_veraltet' => 0,
            'skipped' => [], 'errors' => [],
            'unmatched_pnrs' => [], 'ambiguous_pnrs' => [],
            'qualifikationen' => [
                'katalog' => 0, 'zeilen' => 0, 'platzhalter' => 0,
                'ohne_katalog' => 0, 'ohne_pnr' => 0,
                'pnr_gesamt' => 0, 'matched' => 0, 'unmatched' => 0,
                'employees_updated' => 0, 'employees_unchanged' => 0,
                'lookup_values_created' => 0, 'fehler' => [],
            ],
        ];

        try {
            $raw  = (string) Storage::disk($file->disk)->get($file->stored_path);
            $utf8 = CsvEncodingNormalizer::toUtf8($raw);

            $split = $this->splitter->split($utf8);
            $summary['skipped'] = $split['skipped'];

            $dispoRows  = $split['known']['Dispo'] ?? [];
            $dispo2Rows = $split['known']['Dispo2'] ?? [];
            $dispo4Rows = $split['known']['Dispo4'] ?? [];
            $dispo5Rows = $split['known']['Dispo5'] ?? [];

            if ($dispoRows === [] && $dispo2Rows === [] && $dispo5Rows === []) {
                // Kein bekannter Block — Datei gilt als verarbeitet (0-Zaehler).
                if (!$dryRun) {
                    $file->update([
                        'parse_status' => 'processed',
                        'processed_at' => now(),
                        'notes'        => self::notizen($summary),
                    ]);
                }
                return $summary;
            }

            $summary['blocks_found'] = true;

            // Eine Lieferung ohne {Dispo}-Block darf den Zukunfts-Bestand nicht
            // als verschwunden markieren — missing-Erkennung nur, wenn ueberhaupt
            // Einbuchungen mitgeliefert wurden.
            $existingFuture = $dispoRows === []
                ? []
                : RecDispoAssignment::query()
                    ->where('datum', '>=', now()->toDateString())
                    ->whereNull('missing_since')
                    // Test-Veranstaltungen liefert ZAS nie — ihre Einbuchungen gelten deshalb nicht als verschwunden.
                    ->whereNotIn('rec_dispo_event_id', RecDispoEvent::testIds())
                    ->pluck('ds_ref')
                    ->all();

            $plan = $this->planner->plan($dispoRows, $dispo2Rows, $existingFuture, now()->toDateString());
            $summary['stats'] = $plan['stats'];

            // Eigener Firmen-Praefix: ohne ihn wuerde 'MA353' wieder auf einen
            // RG-Mitarbeiter mit der Nummer 353 gezogen.
            $matcher = new ZasDispoMatcher(
                $this->directory->map(),
                (string) config('recruiting.zas.company_prefix', ''),
                $this->directory->activeIds()
            );

            // Eine aeltere Datei (Reprocess, Nachzuegler) darf keine Person
            // zuruecktauschen: sonst wuerde die Besetzung aus der neueren
            // Lieferung abgelegt und ihre Bestaetigung geleert.
            $veraltet = RecZasDispoInboundFile::query()
                ->where('id', '>', $file->id)
                ->where('is_test', false)
                ->where('parse_status', 'processed')
                ->exists();

            if ($dryRun) {
                // Der Marker plant fuer ALLE ds_refs der Lieferung; gezaehlt wird
                // aber nur, was im Live-Lauf auch geschrieben wuerde — also nur
                // Zeilen, die dieselben Skip-Pruefungen (Datum parsebar,
                // Einsatz-ID aufloesbar) bestehen. Sonst meldet die Vorschau mehr
                // Rebestaetigungen als der Lauf tatsaechlich ausloest.
                $reconfirmPlan = $this->reconfirmMarker->plan(self::incomingTimes($plan['assignments']), now()->toDateString());
                $wechsel = $this->personenwechsel->plan(self::incomingPnrs($plan['assignments']), $matcher);

                foreach ($plan['assignments'] as $dsRef => $attrs) {
                    if ($attrs['datum'] === null) {
                        $summary['errors'][] = "Assignment {$dsRef}: Datum unparsebar, uebersprungen";
                        continue;
                    }

                    if ($attrs['einsatz_ref'] === '' || !array_key_exists($attrs['einsatz_ref'], $plan['events'])) {
                        $summary['errors'][] = "Assignment {$dsRef}: keine Einsatz-ID — uebersprungen";
                        continue;
                    }

                    if (isset($wechsel[$dsRef]) && $veraltet) {
                        $summary['personenwechsel_veraltet']++;
                    } elseif (isset($wechsel[$dsRef])) {
                        self::tallyWechsel($summary, (string) $dsRef, $wechsel[$dsRef]);
                    } elseif (isset($reconfirmPlan['overrides'][$dsRef])) {
                        $summary['reconfirm_marked']++;
                    }

                    // Veraltet: gezaehlt wird die Nummer, die stehen bleibt.
                    $pnr = isset($wechsel[$dsRef]) && $veraltet ? $wechsel[$dsRef]['alt_pnr'] : $attrs['pnr_raw'];
                    self::tallyMatch($summary, $matcher->match($pnr), $pnr);
                }
                $summary['missing_marked'] = count($plan['missing_ds_refs']);
                $summary['erinnerung_entstempelt'] = $this->toteStempel(array_keys($plan['assignments']))->count();

                if ($plan['bedarfe'] !== []) {
                    $bekannt = RecDispoBedarf::query()
                        ->whereIn('dispoposten_id', self::postenNummern($plan['bedarfe']))
                        ->pluck('dispoposten_id')->map(fn ($v) => (string) $v)->flip()->all();
                    foreach ($plan['bedarfe'] as $b) {
                        isset($bekannt[$b['dispoposten_id']]) ? $summary['bedarfe_updated']++ : $summary['bedarfe_created']++;
                    }
                }
                // Nur mit mindestens einem brauchbaren Posten: sonst wuerde eine Lieferung,
                // deren Bedarfszeilen alle uebersprungen werden, den ganzen Bestand leeren (Review M-1).
                $summary['bedarfe_missing_marked'] = $plan['bedarfe'] === [] ? 0 : $this->verschwundeneBedarfe($plan['bedarfe'])->count();

                // Rematch-Parity: dieselbe Nachzuegler-Zaehlung wie im Live-Lauf,
                // aber rein lesend und ohne die in dieser Lieferung bereits
                // gezaehlten Assignments doppelt zu betrachten.
                RecDispoAssignment::query()
                    ->whereNull('rec_employee_id')
                    ->whereNotIn('ds_ref', array_keys($plan['assignments']))
                    ->orderBy('id')
                    ->chunkById(500, function ($open) use ($matcher, &$summary) {
                        foreach ($open as $assignment) {
                            $m = $matcher->match($assignment->pnr_raw);
                            if ($m['employee_id'] !== null) {
                                $summary['rematched_open']++;
                            }
                        }
                    });

                $this->syncQualifikationen($dispo4Rows, $dispo5Rows, $matcher, $dryRun, $summary);

                return $summary;
            }

            DB::transaction(function () use ($plan, $matcher, $veraltet, &$summary) {
                $eventIds = [];
                foreach ($plan['events'] as $ref => $attrs) {
                    $isPlaceholder = $attrs['is_placeholder'] ?? false;
                    unset($attrs['is_placeholder']);

                    if ($isPlaceholder) {
                        // Platzhalter (nur {Dispo}, kein {Dispo2}) duerfen NIE
                        // bereits importierte Stammdaten (name/venue/ort/...)
                        // mit Null ueberschreiben — nur anlegen, nie updaten.
                        $event = RecDispoEvent::firstOrCreate(['einsatz_ref' => $ref], $attrs);
                        if ($event->wasRecentlyCreated) {
                            $summary['events_created']++;
                        }
                    } else {
                        $event = RecDispoEvent::updateOrCreate(['einsatz_ref' => $ref], $attrs);
                        $event->wasRecentlyCreated ? $summary['events_created']++ : $summary['events_updated']++;
                    }

                    $eventIds[$ref] = $event->id;
                }

                // Runde 4 (#2): bestaetigte Einbuchungen, deren Zeiten sich aendern, werden
                // zurueckgesetzt und markiert — der naechste Versand nimmt sie wieder mit.
                // Gezaehlt wird beim tatsaechlichen Anwenden (unten), nicht der
                // geplante Umfang: Zeilen, die an Datum/Einsatz-ID scheitern,
                // werden nie geschrieben und sind damit auch nicht markiert.
                $reconfirm = $this->reconfirmMarker->plan(self::incomingTimes($plan['assignments']), now()->toDateString());
                $personenPlan = $this->personenwechsel->planMitAnstellung(self::incomingPnrs($plan['assignments']), $matcher);
                $wechsel = $personenPlan['wechsel'];
                // Dieselbe Person, andere Anstellung (RG -> MA): kein Wechsel, aber die Zeiterfassung zieht mit.
                $anstellung = $personenPlan['anstellung'];

                // ET-18 — DER TOTE STEMPEL. Verschwindet eine Einbuchung aus
                // der Lieferung und taucht spaeter wieder auf, setzt die
                // Schleife unten `missing_since` zurueck. `aufgaben_erinnert_at`
                // blieb dabei stehen — und die Wiederholungsbremse des
                // Einsatz-Triggers unterdrueckte damit eine voellig
                // berechtigte Erinnerung, dauerhaft und ohne Spur.
                //
                // NUR BEI WIEDERAUFTAUCHEN, nicht bei jeder Lieferung: die
                // Bedingung `missing_since IS NOT NULL` ist tragend. Ohne sie
                // wuerde JEDER stuendliche Import jeden Stempel abraeumen, und
                // der Mensch bekaeme seine Erinnerung im Stundentakt — aus
                // einer Bremse wuerde eine Spam-Maschine.
                //
                // Query Builder und nicht Eloquent: `aufgaben_erinnert_at`
                // steht bewusst nicht in $fillable (observer-frei, siehe
                // RecDispoAssignment).
                $summary['erinnerung_entstempelt'] = $this->toteStempel(array_keys($plan['assignments']))
                    ->update(['aufgaben_erinnert_at' => null]);

                foreach ($plan['assignments'] as $dsRef => $attrs) {
                    $einsatzRef = $attrs['einsatz_ref'];
                    unset($attrs['einsatz_ref']);

                    if ($attrs['datum'] === null) {
                        $summary['errors'][] = "Assignment {$dsRef}: Datum unparsebar, uebersprungen";
                        continue;
                    }

                    if ($einsatzRef === '' || !isset($eventIds[$einsatzRef])) {
                        $summary['errors'][] = "Assignment {$dsRef}: keine Einsatz-ID — uebersprungen";
                        continue;
                    }

                    $m = $matcher->match($attrs['pnr_raw']);

                    if (isset($wechsel[$dsRef]) && $veraltet) {
                        // Aeltere Datei: Person bleibt, wie die neuere Lieferung sie gesetzt hat.
                        $attrs['pnr_raw'] = $wechsel[$dsRef]['alt_pnr'];
                        $m = ['employee_id' => $wechsel[$dsRef]['alt_employee_id'], 'reason' => 'kept'];
                        $override = $reconfirm['overrides'][$dsRef] ?? [];
                        if ($override !== []) {
                            $summary['reconfirm_marked']++;
                        }
                        $summary['personenwechsel_veraltet']++;
                    } elseif (isset($wechsel[$dsRef])) {
                        // Andere Person in derselben Zeile: alte Besetzung ablegen,
                        // Zeile frisch fuer die neue. Die Rebestaetigung der alten
                        // Zeiten ist damit gegenstandslos.
                        if ($wechsel[$dsRef]['archivieren']) {
                            $this->personenwechsel->archivieren((string) $dsRef, $wechsel[$dsRef]['neu_pnr']);
                        }
                        $override = DispoPersonenwechsel::RESET;
                        self::tallyWechsel($summary, (string) $dsRef, $wechsel[$dsRef]);
                    } else {
                        $override = $reconfirm['overrides'][$dsRef] ?? [];
                        if ($override !== []) {
                            $summary['reconfirm_marked']++;
                        }
                    }

                    // Gezaehlt wird die Nummer, die geschrieben wird — auf dem
                    // Veraltet-Pfad die stehende, nicht die verworfene.
                    self::tallyMatch($summary, $m['reason'] === 'kept' ? $matcher->match($attrs['pnr_raw']) : $m, $attrs['pnr_raw']);

                    RecDispoAssignment::updateOrCreate(
                        ['ds_ref' => $dsRef],
                        array_merge($attrs, [
                            'rec_dispo_event_id' => $eventIds[$einsatzRef],
                            'rec_employee_id'    => $m['employee_id'],
                            'last_seen_at'       => now(),
                            'missing_since'      => null,
                        ], $override)
                    )->wasRecentlyCreated ? $summary['assignments_created']++ : $summary['assignments_updated']++;

                    // Zeiterfassung: Die Zeile laeuft fuer DIESELBE Person an einer anderen Anstellung
                    // weiter (kein Personenwechsel, keine Ablage) — ihr Zeitdatensatz zieht auf die neue
                    // Anstellung um. Nur, wenn genau diese Anstellung eben geschrieben wurde.
                    if (isset($anstellung[$dsRef]) && !isset($wechsel[$dsRef]) && $m['employee_id'] !== null
                        && (int) $m['employee_id'] === $anstellung[$dsRef]['nach']) {
                        $this->personenwechsel->zeitPersonUmschreiben(
                            $anstellung[$dsRef]['assignment_id'],
                            $anstellung[$dsRef]['von'],
                            $anstellung[$dsRef]['nach'],
                        );
                    }
                }

                if ($plan['missing_ds_refs'] !== []) {
                    $summary['missing_marked'] = RecDispoAssignment::query()
                        ->whereIn('ds_ref', array_map('strval', $plan['missing_ds_refs']))
                        ->whereNull('missing_since')
                        ->update(['missing_since' => now()]);
                }

                // Bedarfsliste: Upsert je Posten; verschwundene zukuenftige Posten
                // markieren — aber nur, wenn die Lieferung mindestens einen brauchbaren
                // Posten hatte (sonst wuerde eine Teillieferung alles leeren, Review M-1).
                // Bestellte Menge (Olaf 15.12.2026): nur schreiben, wenn die Spalte schon da ist — ein Deploy
                // vor migrate darf den Import nicht anhalten. Fehlt die Zahl in der Lieferung, wird sie geleert:
                // der Ueberhang fragt dann nicht nach, statt gegen einen alten Wert zu zaehlen.
                $mitSoll = $plan['bedarfe'] !== []
                    && (new RecDispoBedarf())->getConnection()->getSchemaBuilder()->hasColumn('rec_dispo_bedarfe', 'soll_anzahl');
                foreach ($plan['bedarfe'] as $b) {
                    if (!isset($eventIds[$b['einsatz_ref']])) {
                        continue; // kann nicht passieren: jede Dispo2-Zeile mit Einsatz-ID erzeugt ihr Event
                    }
                    RecDispoBedarf::updateOrCreate(
                        ['dispoposten_id' => $b['dispoposten_id']],
                        ($mitSoll ? ['soll_anzahl' => $b['soll_anzahl'] ?? null] : []) + [
                            'rec_dispo_event_id' => $eventIds[$b['einsatz_ref']],
                            'datum'              => $b['datum'],
                            'von'                => $b['von'],
                            'bis'                => $b['bis'],
                            'zeiten'             => $b['zeiten'],
                            'taetigkeit'         => mb_substr($b['taetigkeit'], 0, 190),
                            'taetigkeit_id'      => $b['taetigkeit_id'] !== null ? mb_substr($b['taetigkeit_id'], 0, 32) : null,
                            'anzahl'             => $b['anzahl'],
                            'status_id'          => $b['status_id'],
                            'last_seen_at'       => now(),
                            'missing_since'      => null,
                        ]
                    )->wasRecentlyCreated ? $summary['bedarfe_created']++ : $summary['bedarfe_updated']++;
                }
                if ($plan['bedarfe'] !== []) {
                    $summary['bedarfe_missing_marked'] = $this->verschwundeneBedarfe($plan['bedarfe'])->update(['missing_since' => now()]);
                }

                // Nachzuegler-Matching: ALLE offenen Zuordnungen erneut versuchen
                // (deckt Assignments ab, die nicht Teil dieser Lieferung waren).
                RecDispoAssignment::query()
                    ->whereNull('rec_employee_id')
                    ->orderBy('id')
                    ->chunkById(500, function ($open) use ($matcher, &$summary) {
                        foreach ($open as $assignment) {
                            $m = $matcher->match($assignment->pnr_raw);
                            if ($m['employee_id'] !== null) {
                                $assignment->update(['rec_employee_id' => $m['employee_id']]);
                                $summary['rematched_open']++;
                            }
                        }
                    });
            });

            $this->syncQualifikationen($dispo4Rows, $dispo5Rows, $matcher, $dryRun, $summary);

            if (!$dryRun) {
                try {
                    $summary['jobangebote_verknuepft'] = app(\Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobZasAbgleich::class)->run();
                } catch (\Throwable $e) {
                    $summary['jobangebote_fehler'] = $e->getMessage();
                    Log::warning('ZAS dispo import: Jobangebote-Abgleich fehlgeschlagen', ['error' => $e->getMessage()]);
                }
            }

            if ($summary['personenwechsel'] > 0) {
                Log::info('ZAS dispo import: Personenwechsel in bestehenden Zeilen', ['file_id' => $file->id, 'count' => $summary['personenwechsel'], 'zeilen' => $summary['personenwechsel_liste']]);
            }

            if ($summary['reconfirm_marked'] > 0) {
                Log::info('ZAS dispo import: Rebestaetigung markiert', ['file_id' => $file->id, 'count' => $summary['reconfirm_marked']]);
            }

            // Die Daten sind an dieser Stelle bereits committet (Transaktion
            // ist durch). Scheitert nur noch dieses Update, bleibt processed_at
            // null -> naechster recruiting:dispo-reprocess-Lauf holt es idempotent
            // nach (Upsert-Semantik). Nur loggen, HTTP-Antwort bleibt unberuehrt.
            try {
                $file->update([
                    'detected_format' => 'blocks',
                    'parse_status'    => 'processed',
                    'processed_at'    => now(),
                    'notes'           => self::notizen($summary),
                ]);
            } catch (\Throwable $e) {
                Log::error('ZAS dispo import: Status-Update nach erfolgreichem Import fehlgeschlagen', [
                    'file_id' => $file->id, 'error' => $e->getMessage(),
                ]);
            }
        } catch (\Throwable $e) {
            $summary['errors'][] = $e->getMessage();
            Log::error('ZAS dispo import fehlgeschlagen', ['file_id' => $file->id, 'error' => $e->getMessage()]);
            if (!$dryRun) {
                // Die Zaehler oben liefen bereits mit, aber ein Fehler in der
                // DB::transaction() rollt alle Writes zurueck — die In-Memory-
                // Zaehler wuerden sonst erfolgreiche Schreibvorgaenge vorspiegeln.
                foreach (['events_created', 'events_updated', 'assignments_created', 'assignments_updated', 'missing_marked', 'rematched_open', 'reconfirm_marked', 'personenwechsel', 'bedarfe_created', 'bedarfe_updated', 'bedarfe_missing_marked'] as $k) {
                    $summary[$k] = 0;
                }
                $summary['personenwechsel_liste'] = [];
                $summary['rolled_back'] = true;

                try {
                    $file->update([
                        'parse_status' => 'failed',
                        'processed_at' => now(),
                        'notes'        => self::notizen($summary),
                    ]);
                } catch (\Throwable $e2) {
                    Log::error('ZAS dispo import: Status-Update nach fehlgeschlagenem Import fehlgeschlagen', [
                        'file_id' => $file->id, 'error' => $e2->getMessage(),
                    ]);
                }
            }
        }

        return $summary;
    }

    /**
     * Zukuenftige Bedarfsposten, die in dieser Lieferung fehlen. Die Nummern
     * gehen als TEXT in die Abfrage (ds_ref-Hotfix 22.10.: MySQL vergleicht
     * sonst die Textspalte als Zahl).
     *
     * @param array<string, array<string, mixed>> $bedarfe aus dem Plan
     */
    /** Fehlerliste je Zeile ist unbegrenzt — mehr als so viele passen nicht in die notes-Spalte. */
    public const MAX_FEHLER_IN_NOTES = 100;

    /**
     * Zusammenfassung fuer die notes-Spalte (text, 64 KB). Review 04.11.: bei
     * einem Formatwechsel in ZAS haengt jede der ~4.200 Zeilen einen Fehler an,
     * der Abschluss scheiterte an „Data too long“ und die Datei blieb ohne
     * processed_at — im Hintergrund-Betrieb haette das alle folgenden blockiert.
     *
     * @param array<string,mixed> $summary
     */
    public static function notizen(array $summary): string
    {
        $fehler = array_values((array) ($summary['errors'] ?? []));
        if (count($fehler) > self::MAX_FEHLER_IN_NOTES) {
            $summary['errors'] = array_slice($fehler, 0, self::MAX_FEHLER_IN_NOTES);
            $summary['errors_gesamt'] = count($fehler);
        }

        return (string) json_encode($summary, JSON_UNESCAPED_UNICODE);
    }

    private function verschwundeneBedarfe(array $bedarfe): \Illuminate\Database\Eloquent\Builder
    {
        return RecDispoBedarf::query()
            ->where('datum', '>=', now()->toDateString())
            ->whereNull('missing_since')
            ->whereNotIn('dispoposten_id', self::postenNummern($bedarfe));
    }

    /**
     * @param array<string, array<string, mixed>> $bedarfe
     * @return list<string>
     */
    private static function postenNummern(array $bedarfe): array
    {
        return array_values(array_map(fn ($b) => (string) $b['dispoposten_id'], $bedarfe));
    }

    /**
     * Qualifikationen aus {Dispo4}/{Dispo5}. Bewusst AUSSERHALB der
     * Haupttransaktion und in eigenem try/catch: das sind Sekundaerdaten, ein
     * Fehler hier darf keine Einbuchung zurueckrollen.
     *
     * Eine Lieferung ohne {Dispo5} fasst bestehende Zuordnungen NICHT an —
     * sonst verlieren bei einer Teillieferung 1.409 Mitarbeiter ihre
     * Qualifikationen.
     *
     * @param list<array<string,string>> $dispo4
     * @param list<array<string,string>> $dispo5
     * @param array<string,mixed>        $summary
     */
    private function syncQualifikationen(array $dispo4, array $dispo5, ZasDispoMatcher $matcher, bool $dryRun, array &$summary): void
    {
        if ($dispo5 === []) {
            return;
        }

        try {
            $extract = DispoQualifikationExtractor::extract($dispo4, $dispo5);
            $q = &$summary['qualifikationen'];
            $q = array_merge($q, $extract['stats']);
            $q['pnr_gesamt'] = count($extract['byPnr']);

            $byEmployeeId = [];
            foreach ($extract['byPnr'] as $pnr => $labels) {
                $employeeId = $matcher->match((string) $pnr)['employee_id'];
                if ($employeeId === null) {
                    $q['unmatched']++;
                    continue;
                }
                $q['matched']++;
                // Zwei Personalnummern koennen auf denselben Mitarbeiter
                // zeigen (gekuerzte Form). Dann gewinnt die Vereinigung.
                foreach ($labels as $label) {
                    $byEmployeeId[$employeeId][mb_strtolower($label)] ??= $label;
                }
            }
            foreach ($byEmployeeId as $id => $liste) {
                $byEmployeeId[$id] = array_values($liste);
            }

            if ($dryRun) {
                return;
            }

            $r = $this->taetigkeiten->syncMany($byEmployeeId, $extract['namen']);
            $q['employees_updated']     = $r['updated'];
            $q['employees_unchanged']   = $r['unchanged'];
            $q['lookup_values_created'] = $r['created_values'];
        } catch (\Throwable $e) {
            $summary['qualifikationen']['fehler'][] = $e->getMessage();
            Log::error('ZAS dispo import: Qualifikations-Sync fehlgeschlagen', ['error' => $e->getMessage()]);
        }
    }

    /** @param array{employee_id: ?int, reason: string} $match */
    private static function tallyMatch(array &$summary, array $match, ?string $pnrRaw): void
    {
        if ($match['employee_id'] !== null) {
            $summary['matched']++;
            return;
        }

        if ($match['reason'] === 'ambiguous') {
            $summary['ambiguous']++;
            self::recordPnr($summary['ambiguous_pnrs'], $pnrRaw);
            return;
        }

        $summary['unmatched']++;
        self::recordPnr($summary['unmatched_pnrs'], $pnrRaw);
    }

    /** @param array{alt_pnr:string, neu_pnr:string, archivieren:bool} $w */
    private static function tallyWechsel(array &$summary, string $dsRef, array $w): void
    {
        $summary['personenwechsel']++;
        if (count($summary['personenwechsel_liste']) < 50) {
            $summary['personenwechsel_liste'][] = "{$dsRef}: {$w['alt_pnr']} -> {$w['neu_pnr']}";
        }
    }

    /**
     * Personalnummer je ds_ref aus dem Plan — Eingabe fuer den Personenwechsel.
     * @return array<string, string>
     */
    private static function incomingPnrs(array $planAssignments): array
    {
        $out = [];
        foreach ($planAssignments as $dsRef => $attrs) {
            $out[(string) $dsRef] = (string) ($attrs['pnr_raw'] ?? '');
        }

        return $out;
    }

    /** @param list<string> $list */
    private static function recordPnr(array &$list, ?string $pnrRaw): void
    {
        $pnr = trim((string) $pnrRaw);
        if ($pnr === '') {
            return;
        }

        if (count($list) < 50 && !in_array($pnr, $list, true)) {
            $list[] = $pnr;
        }
    }

    /**
     * Zeiten je ds_ref aus dem Plan (nur Zeilen mit parsebarem Datum) — Eingabe
     * fuer den Rebestaetigungs-Marker.
     * @return array<string, array{datum:?string, von:?string, bis:?string}>
     */
    private static function incomingTimes(array $planAssignments): array
    {
        $out = [];
        foreach ($planAssignments as $dsRef => $attrs) {
            if ($attrs['datum'] !== null) {
                $out[(string) $dsRef] = ['datum' => (string) $attrs['datum'], 'von' => $attrs['von'] ?? null, 'bis' => $attrs['bis'] ?? null];
            }
        }
        return $out;
    }
}

<?php

namespace Platform\Recruiting\Services\Zas;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Services\PersonenSpiegel;
use Platform\Recruiting\Support\EuMemberStates;
use Platform\Recruiting\Support\PersonenFelder;
use Platform\Recruiting\Support\ZasPersonnelNumber;

/**
 * Verarbeitet ZAS-Inbound-Datenzeilen: legt MA an, die bei uns noch nicht
 * existieren, und beruehrt bei bestehenden (UUID- oder personnel_number-Match)
 * nur eine sehr kurze Liste von Feldern. Pro Zeile gekapselt — eine fehlerhafte
 * Zeile stoppt nicht den Rest.
 *
 * Warum kein Voll-Update bei Treffern: ZAS wuerde damit HR-gepflegte Felder
 * ueberschreiben. Angefasst wird nur, was ZAS gehoert:
 *
 *  - Status + Umstellungsdatum (Kundenwunsch 2026-08-18, "seit wann MA")
 *  - die Personalnummer, und zwar NUR in ein leeres Feld — sie wird bei ZAS
 *    vergeben und war bei 108 von 112 eigenen MA nie eingetragen, weil das
 *    Abtippen als Handarbeit gedacht war (Befund Massenimport 2026-08-25).
 *
 *  - die Steuerklasse, ebenfalls NUR in ein leeres Feld (Sebastian 20.10.2026):
 *    bei jedem Treffer, nie ueberschreibend; 1-6 oder 'P' (pauschal). Abweichende Lieferung bei
 *    gesetztem Wert: nichts geschrieben, Log + Zaehler steuerklasse_abweichend.
 *    Der Nachtrag setzt keinen Export-Marker (weder an der Zeile noch an
 *    MA-Schwestern) und kein Lohn-Tracking.
 *
 * Ausnahme ZAS-BESTAND (RecEmployee::isZasOwned, Entscheidung 23.09.2026):
 * der wird in ZAS gepflegt, deshalb uebernimmt der Import dort jeden
 * gelieferten, abweichenden Wert — ausser den geschuetzten Feldern
 * (OVERWRITE_PROTECTED). Nichts davon markiert den Mitarbeiter fuer den
 * Rueck-Export an ZAS (keine Rueckkopplung). Schaltbar ueber recruiting.zas.inbound_overwrite_zas_owned;
 * beim Portal-Golive fuer alle wird das abgeschaltet, dann liegt die Pflege bei uns.
 *
 * Vor einer Neuanlage laeuft zusaetzlich eine Dublettenpruefung, die nur
 * MELDET (siehe ZasInboundDuplicateFinder) — der Importer fuehrt nie zusammen.
 */
class ZasInboundEmployeeImporter
{
    public function __construct(
        private ZasInboundRowMapper $mapper,
        private ZasInboundDuplicateFinder $duplicates,
        // Default, damit die bestehenden Aufrufstellen (Controller, Command,
        // Tests) unveraendert bleiben — die Kaskade selbst liegt jetzt im
        // gemeinsamen Dienst, weil der Datei-Eingang sie ebenfalls braucht.
        private ZasEmployeeMatcher $matcher = new ZasEmployeeMatcher(),
    ) {}

    public function import(array $rows, $inbound, bool $dryRun): array
    {
        $teamId = config('recruiting.zas.inbound_team_id');
        // Eigener Firmen-Praefix: ZAS liefert die Personalnummer bis zur
        // Umstellung noch blank, bei uns steht sie praefixt. Ohne diese
        // Normalisierung wuerde jede Zeile der Uebergangszeit eine Dublette
        // anlegen, weil '353' nicht auf 'RG353' trifft.
        $prefix = (string) config('recruiting.zas.company_prefix', '');
        $created = [];
        $updated = [];
        $skipped = [];
        $failed = [];
        $warnings = [];
        $suspected = [];
        $deactivated = [];
        $reactivated = [];
        $created_inactive = 0;
        $steuerklasse_abweichend = [];

        foreach ($rows as $index => $row) {
            try {
                // Guard 1: Struktur — verschobene Zeilen erzeugen Muell-Daten
                // in falschen Feldern; lieber abweisen und ZAS melden.
                $structureIssue = $this->detectRowStructureIssue($row);
                if ($structureIssue !== null) {
                    $pn = trim((string) ($row['ZasPersonalNr'] ?? ''));
                    $failed[] = $this->failure($pn !== '' ? $pn : null, "Zeile " . ($index + 1) . ": {$structureIssue}", $inbound, $dryRun);
                    continue;
                }

                $mapped = $this->mapper->map($row);
                $mapped['personnel_number'] = ZasPersonnelNumber::normalize($mapped['personnel_number'], $prefix);
                // Die Firma steckt im Praefix der Nummer. Fehlt er, gilt die
                // eigene — ZAS liefert blanke Nummern nur fuer unsere Firma.
                $company = ZasPersonnelNumber::prefixOf($mapped['personnel_number'])
                    ?? ($prefix !== '' ? $prefix : null);
                if ($company !== null) {
                    $mapped['employee']['company'] = $company;
                }
                // PersNr in jeder Warnung: macht den Sammel-Bericht nach dem
                // Massenimport pro Person zuordenbar ("Zeile 12" allein sagt
                // HR nichts, wenn 9 Paeckchen a 100 Zeilen durchlaufen).
                $pnLabel = $mapped['personnel_number'] !== null ? ' (PersNr ' . $mapped['personnel_number'] . ')' : '';
                foreach ($mapped['warnings'] as $w) {
                    $warnings[] = "Zeile " . ($index + 1) . "{$pnLabel}: {$w}";
                }

                // Guard 2: ohne ZAS-Personalnummer kein Dubletten-Schluessel —
                // ein Re-Send wuerde die Zeile doppelt anlegen. Abweisen.
                if (!$mapped['personnel_number']) {
                    $failed[] = $this->failure(null, "Zeile " . ($index + 1) . ": ZasPersonalNr fehlt — nicht importiert (kein Dubletten-Schluessel)", $inbound, $dryRun);
                    continue;
                }

                // Matching-Kaskade
                $match    = $this->findExisting($mapped['uuid'], $mapped['personnel_number'], $teamId, $prefix);
                $existing = $match['employee'];
                if ($existing !== null) {
                    // Der einzige Weg, der im Kollisionsfall den falschen
                    // Menschen greifen koennte — deshalb sichtbar machen,
                    // statt ihn als unauffaelliges "exists" durchlaufen zu
                    // lassen. Sollte selten sein und mit der Zeit verschwinden.
                    if ($match['via'] === 'shortened') {
                        $warnings[] = "Zeile " . ($index + 1) . "{$pnLabel}: ueber die Kurzform der"
                            . " Personalnummer erkannt (Bestand: {$existing->personnel_number})"
                            . " — bitte pruefen, ob es dieselbe Person ist";
                    }

                    $changes = $this->statusSyncChanges($existing, $mapped['hr']);
                    // Von HR deaktiviert (inaktiv, gespeicherter Status nicht
                    // INAKTIV): ein INAKTIV aus ZAS darf den Status nicht
                    // umschreiben — sonst saehe die Deaktivierung danach wie
                    // eine von ZAS aus, und ein spaeteres GO/MA wuerde sie
                    // aufheben (Spec 2026-10-14 §2.2). Das mitgelieferte
                    // Leeren von MA-seit gehoert zu derselben Statusmeldung.
                    if (($mapped['hr']['export_status'] ?? null) === ZasStatus::INAKTIV
                        && !$existing->is_active
                        && $existing->hrData?->export_status !== ZasStatus::INAKTIV) {
                        unset($changes['export_status'], $changes['status_ma_since']);
                    }
                    $pnrFill = $this->personnelNumberFill($existing, $mapped['personnel_number']);
                    // Firma ebenfalls nur nachtragen, nie ueberschreiben.
                    $companyFill = ($company !== null && trim((string) $existing->company) === '')
                        ? $company
                        : null;
                    // Steuerklasse (Sebastian 20.10.2026): nur Nachtrag in ein
                    // LEERES Feld, nie ueberschreiben — gilt fuer jeden Treffer,
                    // unabhaengig von isZasOwned und dem Overwrite-Schalter.
                    // Abweichung bei gesetztem Wert: eigene Angabe (Portal/HR)
                    // gewinnt, der Fall wird nur gemeldet.
                    // Neben 1-6 auch 'P' (pauschal versteuert, 20.10.2026), als
                    // 'P' gespeichert; 'S', '/' und alles andere nicht.
                    $taxFill = null;
                    $geliefert = strtoupper(trim((string) ($mapped['employee']['tax_class'] ?? '')));
                    if (in_array($geliefert, ['1', '2', '3', '4', '5', '6', 'P'], true)) {
                        $unser = trim((string) $existing->tax_class);
                        if ($unser === '') {
                            $taxFill = $geliefert;
                        } elseif (strtoupper($unser) !== $geliefert) {
                            $steuerklasse_abweichend[] = (int) $existing->id;
                            if (!$dryRun) {
                                // Keine Namen im Log, nur IDs und Klassen.
                                Log::info('recruiting.zas_inbound.steuerklasse_abweichend', [
                                    'employee_id' => (int) $existing->id,
                                    'unser'       => $unser,
                                    'zas'         => $geliefert,
                                ]);
                            }
                        }
                    }

                    // ZAS-Bestand: gelieferte, abweichende Werte uebernehmen.
                    $overwrite = ['employee' => [], 'hr' => []];
                    if ((bool) config('recruiting.zas.inbound_overwrite_zas_owned', true) && $existing->isZasOwned()) {
                        $overwrite = $this->overwriteChanges($existing, $mapped);
                        $changes   = array_merge($changes, $overwrite['hr']);
                    }

                    // "Krankenkasse real" (04.12.2026): Nachtrag in ein LEERES
                    // Feld bei JEDEM Treffer — auch bei Akten aus der
                    // Bewerbung, die ZAS sonst nicht ueberschreibt. Ohne das
                    // bekaeme ein Minijobber mit Einzelakte die in ZAS
                    // gepflegte Kasse nie. Ueberschrieben wird nichts.
                    $kkReal = trim((string) ($mapped['employee']['health_insurance_real'] ?? ''));
                    if ($kkReal !== ''
                        && !array_key_exists('health_insurance_real', $overwrite['employee'])
                        && trim((string) $existing->health_insurance_real) === '') {
                        $overwrite['employee']['health_insurance_real'] = $kkReal;
                    }

                    // Aktiv-Wechsel durch den ZAS-Status (Spec 2026-10-14 §2.2).
                    // Reaktiviert wird NUR, wenn die Inaktivitaet von ZAS kam
                    // (gespeicherter Status INAKTIV) — eine Deaktivierung von
                    // Hand durch HR darf ZAS nicht ueberstimmen.
                    $neuerStatus = $mapped['hr']['export_status'] ?? null;
                    $alterStatus = $existing->hrData?->export_status;
                    $aktivWechsel = null;
                    if ($neuerStatus === ZasStatus::INAKTIV && $existing->is_active) {
                        $aktivWechsel = false;
                    } elseif (in_array($neuerStatus, [ZasStatus::GO, ZasStatus::MA], true)
                        && !$existing->is_active
                        && $alterStatus === ZasStatus::INAKTIV) {
                        $aktivWechsel = true;
                    }

                    if ($changes === [] && $overwrite['employee'] === [] && $pnrFill === null && $companyFill === null && $taxFill === null && $aktivWechsel === null) {
                        $skipped[] = [
                            'personnel_number' => $mapped['personnel_number'],
                            'employee_id'      => $existing->id,
                            'reason'           => 'exists',
                            'matched_via'      => $match['via'],
                        ];
                        continue;
                    }

                    $changedFields = array_merge(array_keys($changes), array_keys($overwrite['employee']));
                    if ($pnrFill !== null) {
                        $changedFields[] = 'personnel_number';
                    }
                    if ($companyFill !== null) {
                        $changedFields[] = 'company';
                    }
                    if ($taxFill !== null) {
                        $changedFields[] = 'tax_class';
                    }
                    if ($aktivWechsel !== null) {
                        $changedFields[] = 'is_active';
                    }

                    if ($dryRun) {
                        if ($aktivWechsel !== null) {
                            $eintrag = [
                                $aktivWechsel ? 'would_reactivate' : 'would_deactivate' => true,
                                'employee_id'      => $existing->id,
                                'personnel_number' => $mapped['personnel_number'],
                            ];
                            if ($aktivWechsel) {
                                $reactivated[] = $eintrag;
                            } else {
                                $deactivated[] = $eintrag;
                            }
                        }
                        $updated[] = [
                            'would_update'     => true,
                            'employee_id'      => $existing->id,
                            'personnel_number' => $mapped['personnel_number'],
                            'changed'          => $changedFields,
                            'matched_via'      => $match['via'],
                        ];
                        continue;
                    }
                    $this->syncMatchedFields($existing, $changes, $pnrFill, $companyFill, $overwrite['employee'], $mapped['unmatched'] ?? [], $aktivWechsel, $taxFill);
                    if ($aktivWechsel !== null) {
                        $eintrag = ['employee_id' => $existing->id, 'personnel_number' => $mapped['personnel_number']];
                        if ($aktivWechsel) {
                            $reactivated[] = $eintrag;
                        } else {
                            $deactivated[] = $eintrag;
                        }
                    }
                    $updated[] = [
                        'employee_id'      => $existing->id,
                        'personnel_number' => $mapped['personnel_number'],
                        'changed'          => $changedFields,
                        'matched_via'      => $match['via'],
                    ];
                    continue;
                }

                if (!$teamId) {
                    $failed[] = $this->failure($mapped['personnel_number'], 'RECRUITING_ZAS_INBOUND_TEAM_ID nicht konfiguriert', $inbound, $dryRun);
                    continue;
                }

                // Kein Schluessel gefunden — bevor wir daraus "neue Person"
                // ableiten, gegen die belastbaren Merkmale nachsehen. Ergebnis
                // ist eine MELDUNG, kein Zusammenfuehren: zwei Menschen koennen
                // sich Telefon oder Konto legitim teilen.
                //
                // Ausnahme INAKTIV (Spec 2026-10-14 §2.3): wird inaktiv angelegt
                // und OHNE Pruefung — bei tausenden Altfaellen nur Laerm.
                $inaktiv = ($mapped['hr']['export_status'] ?? null) === ZasStatus::INAKTIV;
                $suspicions = $inaktiv ? [] : $this->duplicates->suspicions($mapped['employee'], $teamId);
                if ($suspicions !== []) {
                    $suspected[] = [
                        'personnel_number' => $mapped['personnel_number'],
                        'name'             => trim(($mapped['employee']['last_name'] ?? '') . ', ' . ($mapped['employee']['first_name'] ?? '')),
                        'matches'          => $suspicions,
                    ];
                }

                if ($dryRun) {
                    $created[] = [
                        'would_create'     => true,
                        'personnel_number' => $mapped['personnel_number'],
                        'name'             => trim(($mapped['employee']['last_name'] ?? '') . ', ' . ($mapped['employee']['first_name'] ?? '')),
                        'inactive'         => $inaktiv,
                    ];
                    if ($inaktiv) {
                        $created_inactive++;
                    }
                    continue;
                }

                $employee = $this->createEmployee($mapped, $teamId, $inbound->id, aktiv: !$inaktiv);

                // Personen-Paarung (Chaieb-Befund): existiert zum frisch
                // angelegten Datensatz ein doppelt-exakter Geschwister (voller
                // Name + Geburtsdatum, max. eine Bewerbung in der Gruppe),
                // stempelt der Linker person_key und vererbt den Bewerber-Link.
                // Mehrdeutiges stempelt NIE — das zaehlt der Bericht, damit es
                // im Audit-Kommando auftaucht statt still zu versanden.
                $paarung = (new \Platform\Recruiting\Services\Zas\PersonPairLinker())->pairIfExact($employee);
                $created[] = [
                    'employee_id' => $employee->id,
                    'personnel_number' => $employee->personnel_number,
                    'person_pairing' => $paarung['status'],
                    'inactive' => $inaktiv,
                ];
                if ($inaktiv) {
                    $created_inactive++;
                }
                if ($paarung['status'] === 'paired') {
                    Log::info('[zas-inbound] Personen-Paar automatisch gestempelt', [
                        'employee_id' => (int) $employee->id,
                        'sibling_ids' => $paarung['sibling_ids'],
                        'person_key' => $paarung['person_key'],
                    ]);

                    // Datenhoheit liegt bei uns (Spec 2026-10-09 §5.2): die
                    // neue ZAS-Akte uebernimmt die Personenfelder der
                    // bestehenden. Laeuft bewusst NACH createEmployee, das
                    // zas_changed_at auf null zuruecksetzt — sonst ginge der
                    // Marker der Uebernahme verloren. Ein Fehler hier kostet
                    // nur den Abgleich (Pruefkommando findet ihn), nie die Zeile.
                    try {
                        app(PersonenSpiegel::class)->uebernimmBeiPaarung((int) $paarung['sibling_ids'][0], (int) $employee->id);
                    } catch (\Throwable $e) {
                        Log::warning('[zas-inbound] Datenuebernahme bei Paarung fehlgeschlagen', ['employee_id' => (int) $employee->id, 'error' => $e->getMessage()]);
                    }

                    // Je-Gesellschaft-Regel (Markus 12.10.2026, E7/E8): ist
                    // die vorhandene Anstellung Hauptarbeitgeber bzw. hat
                    // Klasse != 6, bekommt die neue ZAS-Akte Neben bzw. 6 —
                    // die Uebernahme oben kopiert diese Felder nicht mehr.
                    try {
                        app(\Platform\Recruiting\Services\AnstellungsRegeln::class)->beiNeuerAnstellung((int) $employee->id);
                    } catch (\Throwable $e) {
                        Log::warning('[zas-inbound] Je-Gesellschaft-Regel bei Paarung fehlgeschlagen', ['employee_id' => (int) $employee->id, 'error' => $e->getMessage()]);
                    }
                }
            } catch (\Throwable $e) {
                $failed[] = $this->failure($row['ZasPersonalNr'] ?? null, $e->getMessage(), $inbound, $dryRun);
            }
        }

        // Ein Verdacht aendert den Status NICHT: die Zeile ist ordnungsgemaess
        // verarbeitet worden, sie braucht nur menschlichen Blick.
        $status = $failed !== [] ? ($created !== [] || $updated !== [] || $skipped !== [] || $deactivated !== [] || $reactivated !== [] ? 'partial' : 'failed') : 'processed';

        return compact('status', 'created', 'updated', 'skipped', 'failed', 'warnings', 'suspected', 'deactivated', 'reactivated', 'created_inactive', 'steuerklasse_abweichend');
    }

    /**
     * Felder, die bei einem Treffer ueberhaupt angefasst werden duerfen.
     * Bewusst kurz: alles andere gehoert HR, nicht ZAS.
     */
    // zas_grundlohn/zas_zuschlag (19.10.2026): Lohn laut ZAS gehoert ZAS und
    // wird deshalb bei JEDEM Treffer uebernommen — mit und ohne Bewerbung,
    // unabhaengig von isZasOwned und dem Overwrite-Schalter. Kein Echo: das
    // Schreiben laeuft ueber syncMatchedFields mit Marker-Wiederherstellung.
    // zas_max_stunden_monat (30.11.2026): wie der Lohn bei JEDEM Treffer — Grenze für den Vorschuss.
    protected const STATUS_SYNC_FIELDS = ['export_status', 'status_ma_since', 'zas_grundlohn', 'zas_zuschlag', 'zas_max_stunden_monat'];

    /**
     * Ermittelt die tatsaechlichen Aenderungen an den Statusfeldern.
     *
     * Ein Feld, das der Mapper NICHT gesetzt hat, fehlt hier als Key und wird
     * nicht angefasst — so bleibt "nicht geliefert" (bzw. Lieferfehler)
     * unterscheidbar von "aktiv geleert" (Key mit null).
     *
     * @param  array<string,mixed> $hr Mapper-Ausgabe fuer rec_employee_hr_data
     * @return array<string,mixed> nur die abweichenden Felder
     */
    protected function statusSyncChanges(RecEmployee $existing, array $hr): array
    {
        $hrRow = $existing->hrData;
        $norm = static fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : ($v === null ? null : (string) $v);

        $changes = [];
        foreach (self::STATUS_SYNC_FIELDS as $field) {
            if (!array_key_exists($field, $hr)) {
                continue;
            }
            if ($norm($hrRow?->getAttribute($field)) !== $norm($hr[$field])) {
                $changes[$field] = $hr[$field];
            }
        }

        return $changes;
    }

    /**
     * Baut den failed-Eintrag UND schreibt ihn ins Log.
     *
     * Warum ins Log: bis 2026-08-25 existierte eine abgewiesene Zeile nur im
     * JSON der notes-Spalte und in der HTTP-Antwort an ZAS. Beides verschwindet,
     * wenn der Abschluss-Schreibvorgang der Lieferung scheitert — und in die
     * notes-Spalte schaut ohnehin niemand von sich aus. Das Log ist die Spur,
     * die uebrig bleibt.
     *
     * Bewusst nur FEHLER, keine Warnungen: eine 600er-Lieferung erzeugt
     * hunderte Lookup-Warnungen, die im Bericht stehen und dort hingehoeren.
     *
     * @return array{personnel_number: ?string, reason: string}
     */
    protected function failure(?string $personnelNumber, string $reason, $inbound, bool $dryRun): array
    {
        Log::warning('ZAS-Inbound: Zeile nicht importiert', [
            'inbound_file_id'  => $inbound->id ?? null,
            'personnel_number' => $personnelNumber,
            'reason'           => $reason,
            'dry_run'          => $dryRun,
        ]);

        return ['personnel_number' => $personnelNumber, 'reason' => $reason];
    }

    /**
     * Entscheidet, ob die gelieferte ZAS-Personalnummer nachgetragen wird.
     *
     * NUR in ein leeres Feld. Der Wert wird bei ZAS vergeben und sollte laut
     * Ursprungsdesign von HR abgetippt werden — was faktisch fast nie passiert
     * ist (Befund 2026-08-25: 108 von 112 eigenen MA ohne Nummer). Ohne Nummer
     * fehlt der Dubletten-Schluessel UND der MA taucht nicht in der
     * Dispo-Matching-Map auf (DispoEmployeeDirectory filtert auf
     * whereNotNull('personnel_number')).
     *
     * Ein bereits gefuellter Wert wird sonst NIE angefasst: er kann von HR
     * bewusst gesetzt worden sein, und ein stiller Wechsel der Personalnummer
     * waere in Lohn und Dispo gleichzeitig folgenschwer. Einzige Ausnahme ist
     * die Langform derselben Nummer (siehe unten).
     *
     * @return string|null nachzutragende Nummer, oder null wenn nichts zu tun
     */
    protected function personnelNumberFill(RecEmployee $existing, ?string $delivered): ?string
    {
        if ($delivered === null || trim($delivered) === '') {
            return null;
        }
        $current = trim((string) $existing->personnel_number);
        if ($current === '') {
            return $delivered;
        }

        // Ausnahme vom Nie-Ueberschreiben: liefert ZAS die volle Form genau der
        // Nummer, die wir gekuerzt gespeichert haben, ist das dieselbe Kennung
        // in der massgeblichen Schreibweise. Wir uebernehmen sie, weil wir die
        // Nummer im Rueck-Export zurueckschicken — mit der gekuerzten Form
        // wuerden wir ZAS einen Wert nennen, der dort im Zweifel zu einem
        // anderen Menschen gehoert.
        if (ZasPersonnelNumber::shortenedForm($delivered) === $current) {
            return $delivered;
        }

        return null;
    }

    /**
     * Schreibt die Statusfelder und stellt den Export-Marker exakt so wieder
     * her, wie er vorher war.
     *
     * Grund: der HrData-save triggert den RecEmployeeExportObserver, der wegen
     * export_status in RELEVANT_HR_FIELDS zas_changed_at setzt. Wir wuerden ZAS
     * damit den Wert zurueckschicken, den ZAS uns gerade geliefert hat — bei
     * einer Bestandslieferung mit hunderten Zeilen also den Update-Export
     * fluten. Absichtlich RESTAURIEREN statt hart auf null: ein vorher
     * gesetzter Marker stammt aus einer echten Aenderung und wuerde sonst
     * verschluckt, der Export ginge verloren.
     *
     * Die Personalnummer wird in DERSELBEN direkten Anweisung geschrieben wie
     * die Marker-Wiederherstellung — bewusst ohne Eloquent: so ist ausgeschlossen,
     * dass irgendein Observer-Pfad (Export-Marker, Lohn-Tracking) anspringt.
     *
     * @param array<string,mixed> $changes  Statusfelder fuer rec_employee_hr_data
     * @param string|null         $pnrFill     nachzutragende Personalnummer, oder null
     * @param string|null         $companyFill nachzutragende Firma, oder null
     * @param list<string>        $unmatched   Rohwerte ohne Lookup-Treffer: gehen
     *                                         nur in leere Geschwisterfelder
     * @param bool|null           $aktiv       neuer is_active-Wert aus dem ZAS-Status, oder null
     * @param string|null         $taxFill     nachzutragende Steuerklasse (nur in leeres Feld), oder null
     */
    protected function syncMatchedFields(RecEmployee $existing, array $changes, ?string $pnrFill, ?string $companyFill = null, array $employeeFields = [], array $unmatched = [], ?bool $aktiv = null, ?string $taxFill = null): void
    {
        DB::transaction(function () use ($existing, $changes, $pnrFill, $companyFill, $employeeFields, $aktiv, $taxFill): void {
            $marker = DB::table('rec_employees')->where('id', $existing->id)->value('zas_changed_at');

            if ($changes !== []) {
                \Platform\Recruiting\Services\AktenVerlauf::als(
                    \Platform\Recruiting\Services\AktenVerlauf::ZAS,
                    fn () => $existing->ensureHrData()->fill($changes)->save(),
                );
            }

            // Ueberschriebene Stammdaten (ZAS-Bestand) in DERSELBEN direkten
            // Anweisung wie die Marker-Wiederherstellung — kein Echo nach ZAS,
            // keine Lohn-Aenderungsverfolgung fuer Werte, die von ZAS kommen.
            $employeeUpdate = $employeeFields + ['zas_changed_at' => $marker];
            if ($employeeFields !== []) {
                $employeeUpdate['updated_at'] = now();
            }
            if ($pnrFill !== null) {
                $employeeUpdate['personnel_number'] = $pnrFill;
            }
            if ($companyFill !== null) {
                $employeeUpdate['company'] = $companyFill;
            }
            // Steuerklasse-Nachtrag ebenfalls in derselben direkten Anweisung:
            // weder Export-Marker (kein Echo, keine MA-Schwestern-Markierung
            // ueber den Observer-Block lohn_ma_steuerklasse) noch Lohn-Tracking.
            if ($taxFill !== null) {
                $employeeUpdate['tax_class'] = $taxFill;
                $employeeUpdate['updated_at'] = now();
            }
            // Aktiv-Wechsel ebenfalls direkt: kein Echo nach ZAS. Dadurch
            // feuert aber auch der Kontaktlisten-Observer nicht — siehe unten.
            if ($aktiv !== null) {
                $employeeUpdate['is_active'] = $aktiv;
                $employeeUpdate['updated_at'] = now();
            }

            // Verlauf (02.12.2026): der Direkt-Update laeuft am Beobachter
            // vorbei — was ZAS an dieser Akte ueberschreibt, bleibt nachlesbar.
            $vorher = (array) DB::table('rec_employees')->where('id', $existing->id)->first(array_keys($employeeUpdate));
            DB::table('rec_employees')
                ->where('id', $existing->id)
                ->update($employeeUpdate);
            $verlauf = [];
            foreach ($employeeUpdate as $feld => $neu) {
                $verlauf[$feld] = ['old' => $vorher[$feld] ?? null, 'new' => $neu];
            }
            \Platform\Recruiting\Services\AktenVerlauf::schreibe((int) $existing->id, $verlauf, \Platform\Recruiting\Services\AktenVerlauf::ZAS);

            // RG-Anstellung von ZAS (de)aktiviert oder Firma nachgetragen
            // (Final-Review F3): Der Direkt-Update oben umgeht den Observer,
            // die MA-Schwestern der Person verlieren/gewinnen aber ihre
            // RG-Schwester — ihr Zuschlag muss neu zu ZAS. Nur die Schwestern
            // (Query Builder); der eigene Marker dieser Zeile ist oben
            // wiederhergestellt, der Inbound ist kein Echo.
            $warRg = !\Platform\Recruiting\Services\LohnMaErmittlung::istMa($existing->company);
            $istRg = !\Platform\Recruiting\Services\LohnMaErmittlung::istMa($companyFill ?? $existing->company);
            if (($aktiv !== null || $companyFill !== null) && ($warRg || $istRg)) {
                $schwestern = \Platform\Recruiting\Services\LohnMaErmittlung::maSchwesternIds(
                    (int) $existing->id,
                    $existing->rec_person_id !== null ? (int) $existing->rec_person_id : null,
                    $existing->person_key,
                );
                if ($schwestern !== []) {
                    // Test-MA nie markieren (landen sonst im ZAS-Export).
                    DB::table('rec_employees')->whereIn('id', $schwestern)->where('is_test', false)->update(['zas_changed_at' => now()]);
                }
            }
        });

        // Spiegel (Spec 2026-10-09 §5.2): ZAS hat den Wert fuer DIESE Akte
        // geliefert; die Geschwister-Akte derselben Person bekommt ihn auch,
        // mit Marker (ZAS kennt sie unter der anderen Gesellschaft), ohne
        // Lohn-Eintrag (Werte aus ZAS loesen keinen aus). Werte aus der
        // gespeicherten Zeile, nicht aus der Eingabe. Ein Fehler hier kostet
        // nur den Abgleich, nie die Import-Zeile.
        // Geschwister mit offenem Marker bleiben aussen vor: ihre Aenderung ist
        // auf dem Weg zu ZAS, der gelieferte Wert ist dafuer veraltet (Review C1).
        // Rohwerte ohne Lookup-Treffer nur in leere Felder — wie bei der
        // getroffenen Akte selbst (Review I3).
        if ($employeeFields !== []) {
            try {
                $frisch = RecEmployee::find($existing->id);
                if ($frisch !== null) {
                    app(PersonenSpiegel::class)->spiegele(
                        $frisch,
                        array_intersect_key($frisch->getAttributes(), $employeeFields),
                        markerSetzen: true,
                        lohnVerfolgen: false,
                        // NUR_NACHTRAG gilt auch fuer die Schwester: ein Nachtrag in
                        // unser leeres Feld darf ihre gefuellte Angabe nicht ueberschreiben.
                        nurInLeere: array_values(array_unique([...$unmatched, ...self::NUR_NACHTRAG])),
                        offeneMarkerAuslassen: true,
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('[zas-inbound] Spiegel fehlgeschlagen', ['employee_id' => (int) $existing->id, 'error' => $e->getMessage()]);
            }
        }

        if ($aktiv === null) {
            return;
        }

        // WhatsApp-Kontaktliste nachziehen (Deaktivierte raus, Reaktivierte
        // rein). Ausserhalb der Transaktion und abgefangen wie im Observer:
        // ein CRM-Fehler darf den Import nie kippen.
        try {
            $fresh = $existing->fresh();
            if ($fresh !== null) {
                app(\Platform\Recruiting\Services\EmployeeContactListSyncService::class)->syncEmployee($fresh);
            }
        } catch (\Throwable $e) {
            Log::warning('[zas-inbound] Kontaktlisten-Sync nach Aktiv-Wechsel fehlgeschlagen', [
                'employee_id' => (int) $existing->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Felder, die der Import beim ZAS-Bestand NIE ueberschreibt:
     *  - phone: wird fuer ALLE Mitarbeiter bei uns gepflegt — Dispo und
     *    WhatsApp haengen daran (Entscheidung 23.09.2026)
     *  - identity_card_number: zweiter Login-Faktor im MA-Portal — eine
     *    Aenderung sperrt den Mitarbeiter aus
     *  - country_code: der Mapper setzt bei leerem `Land` 'de' (ZAS liefert
     *    es nie) — ueberschreiben setzte jeden auf Deutschland zurueck
     *  - tax_class: pflegt der Mitarbeiter selbst im Portal; der Overwrite-Pfad
     *    ersetzt sie nie (Sebastian/Olaf 19.10.2026). Seit 20.10.2026 nur
     *    Nachtrag in ein leeres Feld ($taxFill in import(), bei JEDEM Treffer);
     *    eine abweichende Lieferung wird nur gemeldet. Neu aus ZAS angelegte
     *    Mitarbeiter bekommen den gelieferten Wert
     *  - personnel_number, company: nur Nachtrag in leere Felder (siehe oben)
     */
    public const OVERWRITE_PROTECTED = ['phone', 'identity_card_number', 'country_code', 'personnel_number', 'company', 'tax_class'];

    /**
     * Felder, die ZAS bei einer bestehenden Akte nur NACHTRAEGT (leeres Feld),
     * aber nie ueberschreibt.
     *
     * Geschlecht (04.12.2026): ZAS fuehrt fuer RG- und MA-Akte derselben Person
     * teils verschiedene Werte. Seit die Akten gespiegelt werden, kippte das
     * Geschlecht mit jeder Runde aus Abholen und Liefern in BEIDEN Akten hin
     * und her (belegt im Verlauf: Akte 244/1466, 10:08 weiblich->maennlich
     * durch die RG-Zeile, 13:31 maennlich->weiblich durch die MA-Zeile; 82
     * Akten am selben Tag) und ging jedes Mal so zurueck an ZAS. Die Angabe
     * des Menschen (Bewerbung, Portal, HR) gilt; ZAS traegt nur nach, wo wir
     * nichts haben.
     */
    public const NUR_NACHTRAG = ['gender'];

    /** rec_employee_hr_data-Felder, die ZAS beim Bestand ueberschreiben darf. */
    protected const OVERWRITE_HR_FIELDS = ['contract_sent_date', 'contract_signed_at', 'contract_end_date', 'employment_classification'];

    /**
     * Ermittelt fuer einen ZAS-Bestandsmitarbeiter, welche gelieferten Werte
     * von unserem Stand abweichen.
     *
     * Regeln:
     *  - nur was die Zeile LIEFERT — der Mapper laesst leere Zellen weg, eine
     *    leere Zelle loescht also nie etwas
     *  - Auswahlwerte ohne Lookup-Treffer (Rohtext) nur in leere Felder
     *  - Vergleich und Schreibwert laufen durch das Model (Mutatoren, Casts),
     *    damit z.B. die Leerraum-Bereinigung der Steuer-ID auch hier greift
     *
     * @return array{employee: array<string,mixed>, hr: array<string,mixed>}
     */
    protected function overwriteChanges(RecEmployee $existing, array $mapped): array
    {
        $unmatched = $mapped['unmatched'] ?? [];
        $incoming  = $mapped['employee'];

        // EU-Status: kommt `Nation` in der Zeile nicht mit, "Nein" gegen die
        // gespeicherte Staatsangehoerigkeit pruefen.
        if (!array_key_exists('is_eu_citizen', $incoming)
            && ($mapped['permit_required'] ?? null) === false
            && EuMemberStates::contains($incoming['nationality'] ?? $existing->nationality)) {
            $incoming['is_eu_citizen'] = true;
        }

        // Offener Export-Marker: unsere Aenderung (Portal, HR, Spiegel) ist
        // noch nicht bei ZAS angekommen, die Lieferung traegt fuer die
        // Personenfelder den alten Stand. Dann bleiben sie stehen; alles
        // andere (Status, Kleidung, Fristen) laeuft weiter (Review C1).
        // Seit 12.10.2026 inkl. der Gesellschaftsfelder (Steuerklasse,
        // Haupt-/Nebenarbeitgeber, Krankenkasse), die nicht mehr gespiegelt
        // werden — der Schutz bleibt derselbe (PersonenFelder::MARKER_GESCHUETZT).
        $offenerMarker = $existing->getRawOriginal('zas_changed_at') !== null;

        $employee = [];
        $scratch  = new RecEmployee();
        foreach ($incoming as $field => $value) {
            if (in_array($field, self::OVERWRITE_PROTECTED, true)) {
                continue;
            }
            if ($offenerMarker && in_array($field, PersonenFelder::MARKER_GESCHUETZT, true)) {
                continue;
            }
            $current = $existing->getAttribute($field);
            if (in_array($field, $unmatched, true) && self::norm($current) !== null) {
                continue;
            }
            if (in_array($field, self::NUR_NACHTRAG, true) && self::norm($current) !== null) {
                continue;
            }
            $scratch->setAttribute($field, $value);
            $stored = $scratch->getAttributes()[$field];
            $target = self::norm($scratch->getAttribute($field));
            if (self::norm($current) === $target) {
                continue;
            }
            $employee[$field] = $stored;
        }

        $hr    = [];
        $hrRow = $existing->hrData;
        foreach (self::OVERWRITE_HR_FIELDS as $field) {
            if (!array_key_exists($field, $mapped['hr'])) {
                continue;
            }
            $current = $hrRow?->getAttribute($field);
            if (in_array($field, $unmatched, true) && self::norm($current) !== null) {
                continue;
            }
            if (self::norm($current) !== self::norm($mapped['hr'][$field])) {
                $hr[$field] = $mapped['hr'][$field];
            }
        }

        return ['employee' => $employee, 'hr' => $hr];
    }

    /** Vergleichsform: Datum Y-m-d, bool 1/0, leer = null. */
    private static function norm(mixed $v): ?string
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }

    /**
     * Matching-Kaskade UUID → Personalnummer (drei Formen). Liegt seit
     * 2026-09-08 im ZasEmployeeMatcher, weil der Datei-Eingang dieselbe
     * Zuordnung braucht — die Begruendung der Formen steht dort.
     *
     * Der Rueckgabewert traegt weiter, AUF WELCHEM WEG erkannt wurde: ein
     * Treffer ueber die Kurzform ist der einzige, der im Kollisionsfall den
     * falschen Menschen greifen koennte, und landet deshalb als Warnung im
     * Bericht statt als unauffaelliges "skipped: exists".
     *
     * @return array{employee: ?RecEmployee, via: ?string} via: uuid|exact|shortened|bare
     */
    protected function findExisting(?string $uuid, ?string $personnelNumber, $teamId, string $ownPrefix = ''): array
    {
        return $this->matcher->match($uuid, $personnelNumber, $teamId, $ownPrefix);
    }

    protected function createEmployee(array $mapped, int $teamId, int $inboundId, bool $aktiv = true): RecEmployee
    {
        return DB::transaction(function () use ($mapped, $teamId, $inboundId, $aktiv) {
            $employee = RecEmployee::create(array_merge($mapped['employee'], [
                'team_id'                 => $teamId,
                'rec_applicant_id'        => null,
                'personnel_number'        => $mapped['personnel_number'],
                'rec_zas_inbound_file_id' => $inboundId,
                // ZAS-Status INAKTIV: angelegt, aber sofort inaktiv.
                'is_active'               => $aktiv,
                // Export-Schleifen-Schutz: nicht erneut an ZAS exportieren.
                'zas_initial_exported_at' => now(),
            ]));

            if ($mapped['hr'] !== []) {
                $hr = $employee->ensureHrData();
                $hr->fill($mapped['hr'])->save();
            }

            // Export-Schleifen-Schutz, Teil 2: der HrData-save oben triggert den
            // RecEmployeeExportObserver, der zas_changed_at setzt — was den frisch
            // importierten MA sofort in den ZAS-Update-Export spuelen wuerde.
            // Direktes DB-Update (ohne Observer) macht das wieder rueckgaengig.
            DB::table('rec_employees')
                ->where('id', $employee->id)
                ->update(['zas_changed_at' => null]);

            return $employee;
        });
    }

    /**
     * Erkennt verschobene/kaputte Zeilen (Erkenntnis aus dem 100er-Testlauf:
     * eine Zeile mit Spaltenversatz haette einen Muell-MA ohne Dubletten-
     * Schluessel angelegt).
     *
     *  - col_N-Keys: die Zeile hatte MEHR Werte als der Header (zip() im
     *    Controller haengt Ueberzaehlige als col_N an) — typisch: Semikolon
     *    im Feldwert.
     *  - '|'-Marker: das ZAS-Zeilenende `;|;` erzeugt eine '|'-Spalte, deren
     *    Wert in jeder intakten Zeile '|' ist. Alles andere = Versatz/zu kurz.
     */
    protected function detectRowStructureIssue(array $row): ?string
    {
        foreach (array_keys($row) as $key) {
            if (str_starts_with((string) $key, 'col_')) {
                return 'Zeile hat mehr Spalten als der Header (Spaltenversatz, vermutlich Semikolon im Feldwert) — nicht importiert';
            }
        }
        if (array_key_exists('|', $row) && trim((string) $row['|']) !== '|') {
            return 'Zeilenende-Marker verschoben (Spaltenversatz oder Zeile zu kurz) — nicht importiert';
        }
        return null;
    }
}

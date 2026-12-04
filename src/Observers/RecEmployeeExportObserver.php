<?php

namespace Platform\Recruiting\Observers;

use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecApplicant;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Models\RecContract;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Models\RecEmployeeHrData;
use Platform\Recruiting\Models\RecPosition;
use Platform\Recruiting\Services\LohnMaErmittlung;

/**
 * Setzt rec_employees.zas_changed_at = now() bei Aenderungen, die fuer
 * den ZAS-Mitarbeiter-Update-Export relevant sind. Der Update-Endpoint
 * liefert nur Datensaetze mit gesetztem Marker aus und nullt ihn nach
 * erfolgreicher Auslieferung.
 *
 * Beobachtete Modelle:
 *   - RecEmployee::updated      Stammdaten-Aenderungen (NICHT created
 *                               — frischer MA ist im Initial-Endpoint)
 *   - RecEmployeeHrData::saved  HR-only-Aenderungen
 *   - RecContract::saved        signed_at-Transition bei MA-zugehoerigem
 *                               Vertrag (relevant fuer IFSG-Computed-Felder)
 *   - RecApplicant::saved       Zuschlag-Aenderung → RG-Zeile + MA-Schwestern
 *                               (Spec Lohn MA §8)
 *   - RecEmployeeHrData::saved  (zweiter Zweig) ZAS-Lesewerte zas_zuschlag/
 *                               zas_grundlohn → nur die MA-Schwestern
 *
 * Alle Listener in safelyRun-Wrapper. Direkter DB::update zur Rekursion-
 * Vermeidung.
 *
 * Siehe docs Plan: meine-idee-wir-brauchen-compressed-torvalds.md
 */
class RecEmployeeExportObserver
{
    /**
     * Spalten auf rec_employees deren Aenderung den Update-Marker triggern.
     * Identity-Felder (uuid, portal_token, audit) sind bewusst ausgenommen
     * — die zaehlen nicht als Business-Change fuer ZAS.
     */
    public const RELEVANT_EMPLOYEE_FIELDS = [
        // Kostenstelle (MA-eigenes Feld; Vorrang vor Stelle im Export)
        'cost_center',

        // Stammdaten
        'first_name', 'last_name', 'birth_name', 'birth_date', 'birth_place',
        'birth_country', 'nationality', 'gender', 'marital_status',
        'identity_card_number', 'identity_card_valid_until',
        'religion', 'number_of_children',

        // Kontakt. 'phone' fehlt hier BEWUSST (03.09.): Telefonnummern pflegen
        // wir lokal nach (WhatsApp-Versand), fuehrend ist ZAS — ein Rueck-Export
        // wuerde per PNr-Match dortige Akten ueberschreiben (Vorfall Katona
        // RG999999) und bei Nummern-Korrekturen Massen-Updates ausloesen.
        'email',

        // Adresse
        'street', 'house_number', 'zip', 'city', 'country_code',

        // Stelle / Taetigkeit
        'rec_position_id', 'beschaftigungsort', 'employment_type',

        // Bank
        'iban', 'bic', 'bank_institute', 'account_holder',

        // Steuer / Versicherung
        'tax_class',
        // RG-Zuschlag von HR (Spec Lohn MA §8) — markiert die RG-Zeile; die
        // MA-Schwestern markiert der Block im updated-Listener.
        'zuschlag_manuell',
        'steuer_id', 'sozialversicherungsnummer', 'health_insurance', 'health_insurance_real',

        // Sonstiges
        'drivers_license_class', 'has_car', 'recruited_by_personnel_number',
        // Firma (RG/MA) — wird exportiert, eine HR-Korrektur soll ZAS also
        // erreichen. Der Import selbst schreibt sie observer-frei und loest
        // damit keinen Rueckexport der gerade empfangenen Werte aus.
        'company',
        // personnel_number bewusst NICHT hier — Feld ist HR-only im
        // MA-Backend, geht aktuell nicht in den ZAS-Export → Aenderung
        // soll auch keinen Update-Pull ausloesen. Wenn PersNr spaeter
        // doch exportiert wird, hier wieder aufnehmen.

        // Kleidung
        'shirt_size', 'pants_size', 'shoe_size',

        // Files
        'identity_card_front_file_id', 'identity_card_back_file_id',
        'selfie_file_id', 'health_insurance_card_file_id',
        'immatrikulation_file_id', 'schulbescheinigung_file_id', 'nationalpass_file_id',
        'aufenthaltstitel_front_file_id', 'aufenthaltstitel_back_file_id',
        'visumsblatt_file_id', 'zusatzblatt_file_id',
        'fiktionsbescheinigung_front_file_id', 'fiktionsbescheinigung_back_file_id',

        // Date-Felder
        'residence_permit_valid_until', 'work_permit_valid_until',
        'school_certificate_valid_until',

        // Gesundheit
        'has_infection_protection_certificate',
        'infection_protection_first_issued_at',
        'infection_protection_instructed_at', 'infection_protection_valid_until',

        // Arbeitsschutz
        'is_first_aider', 'first_aider_valid_until', 'is_safety_officer',

        // Lifecycle
        'is_eu_citizen', 'employment_ended_at',
        'is_active',

        // Haupt-/Nebenarbeitgeber — seit 30.09.2026 im Export (Spalten
        // Hauptarbeitgeber/AndererArbeitgeber, mit Olaf abgestimmt). Bis dahin
        // standen sie hier BEWUSST NICHT: ein Marker haette eine volle Zeile
        // nach ZAS geschoben, in der kein einziger neuer Wert steht — Risiko
        // ohne Nutzen. Jetzt ist es umgekehrt, eine Korrektur muss ankommen.
        //
        // Kein Massen-Effekt: markiert wird beim AENDERN, nicht rueckwirkend,
        // und der einzige Massen-Schreibweg
        // (recruiting:backfill-employer-declaration) schreibt ueber
        // DB::table()->update() am Eloquent-Ereignis vorbei.
        'is_main_employer', 'other_employer',
    ];

    /**
     * Spalten auf rec_employee_hr_data deren Aenderung den Update-Marker
     * triggern. system-Felder (uuid/timestamps) ausgenommen.
     */
    public const RELEVANT_HR_FIELDS = [
        'contract_signed_at', 'contract_sent_date', 'contract_end_date',
        'export_status', 'employment_classification',
        'linen_package_items', 'star_rating', 'qualifications',
        // Bewertung (Spec §5): loest den Update-Marker aus, damit HR-Korrekturen
        // ZAS erreichen. evaluation_note fehlt hier ABSICHTLICH — es wird nicht
        // exportiert, ein Marker waere ein Re-Export ohne Inhaltsaenderung.
        'rating_erscheinungsbild', 'rating_fachkompetenz', 'rating_auffassungsgabe',
        'rating_auftreten', 'rating_teamintegration',
    ];

    public static function register(): void
    {
        RecEmployee::updated(static function (RecEmployee $employee): void {
            // Verlauf der Akte (Sebastian 02.12.2026): jede Aenderung an einem
            // gefuehrten Feld bleibt nachlesbar. Steht VOR allen anderen
            // Bloecken, damit ein Fehler dort den Verlauf nicht verhindert.
            self::safelyRun(function () use ($employee): void {
                $aenderungen = [];
                foreach (array_keys($employee->getChanges()) as $feld) {
                    $aenderungen[$feld] = ['old' => $employee->getRawOriginal($feld), 'new' => $employee->getAttributes()[$feld] ?? null];
                }
                \Platform\Recruiting\Services\AktenVerlauf::schreibe((int) $employee->id, $aenderungen);
            }, 'rec_employee.updated.verlauf', $employee->id);

            self::safelyRun(function () use ($employee): void {
                $changes = array_keys($employee->getChanges());
                $relevant = array_intersect($changes, self::RELEVANT_EMPLOYEE_FIELDS);
                if (empty($relevant)) {
                    return;
                }
                self::markEmployeeId($employee->id);
            }, 'rec_employee.updated', $employee->id);

            // RG-Zuschlag von HR geaendert (Spec Lohn MA 2026-10-19 §8): der
            // MA-Zuschlag der Person rechnet daraus — die MA-Zeilen muessen mit.
            self::safelyRun(function () use ($employee): void {
                if (!array_key_exists('zuschlag_manuell', $employee->getChanges())) {
                    return;
                }
                foreach (LohnMaErmittlung::maSchwesternIds((int) $employee->id, $employee->rec_person_id !== null ? (int) $employee->rec_person_id : null, $employee->person_key) as $id) {
                    self::markEmployeeId($id);
                }
            }, 'rec_employee.updated.lohn_ma', $employee->id);

            // Steuerklasse der RG-Zeile geaendert: sie ist Eingang des
            // MA-Zuschlags (+1 EUR nur bei RG 1-5 und MA 6) — die MA-Schwestern
            // muessen mit. Eine Aenderung an einer MA-Zeile markiert nur diese; eine
            // ausgeschiedene RG-Zeile ist keine Schwester mehr.
            self::safelyRun(function () use ($employee): void {
                if (!array_key_exists('tax_class', $employee->getChanges()) || LohnMaErmittlung::istMa($employee->company) || !$employee->is_active) {
                    return;
                }
                foreach (LohnMaErmittlung::maSchwesternIds((int) $employee->id, $employee->rec_person_id !== null ? (int) $employee->rec_person_id : null, $employee->person_key) as $id) {
                    self::markEmployeeId($id);
                }
            }, 'rec_employee.updated.lohn_ma_steuerklasse', $employee->id);

            // RG-Anstellung endet, lebt wieder auf oder wechselt die Firma
            // (Final-Review F3): Nur eine AKTIVE RG-Anstellung ist RG-Schwester —
            // der MA-Zuschlag der Person faellt damit auf "nur MA" oder kommt
            // zurueck. Massgeblich ist, ob die Zeile vorher ODER nachher RG war.
            self::safelyRun(function () use ($employee): void {
                $changes = $employee->getChanges();
                if (!array_key_exists('is_active', $changes) && !array_key_exists('company', $changes)) {
                    return;
                }
                $warRg = !LohnMaErmittlung::istMa($employee->getRawOriginal('company'));
                $istRg = !LohnMaErmittlung::istMa($employee->company);
                if (!$warRg && !$istRg) {
                    return;
                }
                foreach (LohnMaErmittlung::maSchwesternIds((int) $employee->id, $employee->rec_person_id !== null ? (int) $employee->rec_person_id : null, $employee->person_key) as $id) {
                    self::markEmployeeId($id);
                }
            }, 'rec_employee.updated.lohn_ma_rg_status', $employee->id);

            // Payroll-Tracking: lohnrelevante Aenderungen separat tracken
            self::safelyRun(function () use ($employee): void {
                self::trackPayrollChanges($employee);
            }, 'rec_employee.updated.payroll', $employee->id);

            // Personendaten spiegeln (Spec 2026-10-09 §5.1): Geschwister-Akten
            // derselben Person bekommen geaenderte Personenfelder, per
            // Query-Builder (keine Rueckkopplung), Marker + Lohn ausdruecklich.
            self::safelyRun(function () use ($employee): void {
                $geaendert = array_intersect_key($employee->getAttributes(), $employee->getChanges());
                // War das Feld der Quelle vorher leer (Erstbefuellung, z. B.
                // Nachtrag aus der Bewerbung), fuellt der Spiegel nur leere
                // Geschwisterfelder — nur eine echte Aenderung ueberschreibt (Review I2).
                $erstbefuellung = [];
                foreach (array_keys($geaendert) as $feld) {
                    if (\Platform\Recruiting\Support\PersonenFelder::normalisiere($feld, $employee->getRawOriginal($feld)) === null) {
                        $erstbefuellung[] = $feld;
                    }
                }
                app(\Platform\Recruiting\Services\PersonenSpiegel::class)
                    ->spiegele($employee, $geaendert, markerSetzen: true, lohnVerfolgen: true, nurInLeere: $erstbefuellung);
            }, 'rec_employee.updated.spiegel', $employee->id);

            // "Krankenkasse real" mitfuehren (04.12.2026): Portal und Bewerbung
            // schreiben die Kasse des Menschen weiter ins Feld "Krankenkasse".
            // Ist das nicht die Knappschaft, ist es zugleich seine persoenliche
            // Kasse — sie wandert ins neue Feld, wenn das leer ist oder beide
            // bisher gleich liefen, und von dort in die anderen Akten.
            self::safelyRun(function () use ($employee): void {
                app(\Platform\Recruiting\Services\KrankenkasseRealMitfuehren::class)->nachAenderung($employee);
            }, 'rec_employee.updated.kk_real', $employee->id);

            // IfSG-Belehrung (03.12.2026): die beiden Felder sollen in allen
            // Akten des Menschen gleich stehen — eigene Regel (spaeteres
            // gewinnt, Vertrag zaehlt mit), deshalb nicht im PersonenSpiegel.
            // Kein Marker an der anderen Akte: diese hier ist markiert und
            // schickt den Stand der Person.
            self::safelyRun(function () use ($employee): void {
                $felder = \Platform\Recruiting\Services\IfsgBelehrungsSpiegel::FELDER;
                if (array_intersect(array_keys($employee->getChanges()), $felder) === []) {
                    return;
                }
                $vorher = [];
                foreach ($felder as $feld) {
                    $vorher[$feld] = $employee->getRawOriginal($feld);
                }
                app(\Platform\Recruiting\Services\IfsgBelehrungsSpiegel::class)->nachAenderung($employee, $vorher);
            }, 'rec_employee.updated.ifsg_spiegel', $employee->id);

            // Regeln zwischen den Anstellungen (Kundenentscheidung Markus
            // 12.10.2026, E7/E8): Steuerklasse 1-5 hier -> Schwester 6,
            // Hauptarbeitgeber hier -> Schwester Nebenarbeitgeber. EINE
            // Stelle (AnstellungsRegeln) fuer alle Eloquent-Schreibwege
            // (Portal, HR-Akte, Erklaerung beim Vertrag unterschreiben, altes
            // Portal). Query-Builder, Marker + Lohn ausdruecklich.
            self::safelyRun(function () use ($employee): void {
                $employee->anstellungsFolgen = app(\Platform\Recruiting\Services\AnstellungsRegeln::class)
                    ->anwenden($employee, array_keys($employee->getChanges()), markerSetzen: true, lohnVerfolgen: true);
            }, 'rec_employee.updated.anstellungsregeln', $employee->id);
        });

        RecEmployeeHrData::saved(static function (RecEmployeeHrData $hr): void {
            self::safelyRun(function () use ($hr): void {
                // Kein Sonderfall fuer frisch angelegte Zeilen noetig: beim
                // Einfuegen ist getChanges() leer (Review 03.12.).
                if (!$hr->rec_employee_id) {
                    return;
                }
                $aenderungen = [];
                foreach (array_keys($hr->getChanges()) as $feld) {
                    $aenderungen['hr.' . $feld] = ['old' => $hr->getRawOriginal($feld), 'new' => $hr->getAttributes()[$feld] ?? null];
                }
                \Platform\Recruiting\Services\AktenVerlauf::schreibe((int) $hr->rec_employee_id, $aenderungen);
            }, 'rec_employee_hr_data.saved.verlauf', $hr->rec_employee_id);

            self::safelyRun(function () use ($hr): void {
                $changes = array_keys($hr->getChanges());
                $relevant = array_intersect($changes, self::RELEVANT_HR_FIELDS);
                if (empty($relevant)) {
                    return;
                }
                if ($hr->rec_employee_id) {
                    self::markEmployeeId((int) $hr->rec_employee_id);
                }
            }, 'rec_employee_hr_data.saved', $hr->id);
        });

        // ZAS hat fuer diese (RG-)Zeile einen anderen Zuschlag geliefert
        // (Spec Lohn MA §8): der MA-Zuschlag der Person rechnet daraus —
        // die MA-Schwestern neu raus. Die Zeile selbst bleibt ohne Marker,
        // der Inbound ist kein Echo (und der Importer stellt ihn ohnehin wieder her).
        //
        // Bewusst an created/updated statt saved (Pre-Merge-Review M2): saved
        // feuert auch bei einem zweiten save() ohne Aenderung, und dann ist
        // wasRecentlyCreated weiter true bzw. getChanges() noch der Stand des
        // vorigen Speicherns — der Marker kaeme erneut, ohne dass sich bei
        // uns etwas geaendert hat. created feuert genau einmal beim Einfuegen,
        // updated nur, wenn wirklich Spalten geschrieben wurden (getChanges()
        // ist dann frisch).
        RecEmployeeHrData::created(static function (RecEmployeeHrData $hr): void {
            self::safelyRun(function () use ($hr): void {
                // Nach create() ist getChanges() leer — dort zaehlt, ob ein Zuschlag geliefert wurde.
                if ($hr->zas_zuschlag !== null) {
                    self::beiZasLohnDerZeile($hr);
                }
            }, 'rec_employee_hr_data.created.lohn_ma', $hr->id);
        });
        RecEmployeeHrData::updated(static function (RecEmployeeHrData $hr): void {
            self::safelyRun(function () use ($hr): void {
                if (array_intersect(['zas_zuschlag', 'zas_grundlohn'], array_keys($hr->getChanges())) !== []) {
                    self::beiZasLohnDerZeile($hr);
                }
            }, 'rec_employee_hr_data.updated.lohn_ma', $hr->id);
        });

        RecContract::saved(static function (RecContract $contract): void {
            self::safelyRun(function () use ($contract): void {
                if (!$contract->wasChanged('signed_at')) {
                    return;
                }
                if (!$contract->rec_applicant_id) {
                    return;
                }
                $employeeId = DB::table('rec_employees')
                    ->where('rec_applicant_id', $contract->rec_applicant_id)
                    ->value('id');
                if (!$employeeId) {
                    return;
                }
                self::markEmployeeId((int) $employeeId);
            }, 'rec_contract.saved.signed_at', $contract->id);
        });

        // Bewerbungs-Zuschlag geaendert (Lohn-Empfehlung, Schreibtisch, Neu
        // ausstellen …): RG-Zeile und MA-Schwestern neu an ZAS. Bisher
        // markierte das NICHTS fuer den Mitarbeiter-Export (Spec Lohn MA §8).
        RecApplicant::saved(static function (RecApplicant $applicant): void {
            self::safelyRun(function () use ($applicant): void {
                if (!array_key_exists('zuschlag', $applicant->getChanges())) {
                    return;
                }
                self::beiBewerbungsZuschlag((int) $applicant->id);
            }, 'rec_applicant.saved.lohn_ma', $applicant->id);
        });

        // Position-Kostenstelle aendert sich → alle aktiven MAs dieser
        // Stelle muessen ein Update an ZAS bekommen (Kostenstelle ist
        // teil des MA-Exports).
        RecPosition::updated(static function (RecPosition $position): void {
            self::safelyRun(function () use ($position): void {
                if (!$position->wasChanged('cost_center')) {
                    return;
                }
                DB::table('rec_employees')
                    ->where('rec_position_id', $position->id)
                    ->where('is_active', true)
                    ->where('is_test', false) // Test-MA nie markieren
                    ->update(['zas_changed_at' => now()]);
            }, 'rec_position.updated.cost_center', $position->id);
        });
    }

    /**
     * ZAS-Lohn einer hr_data-Zeile hat sich geaendert: MA-Schwestern markieren
     * — aber nur, wenn die Besitzer-Zeile eine AKTIVE Nicht-MA-Anstellung ist
     * (Pre-Merge-Review I1). In die MA-Rechnung fliessen nur die ZAS-Werte der
     * aktiven RG-Schwester (LohnMaErmittlung::rgZuschlag). ZAS-Werte an einer
     * MA-Zeile entscheiden seit dem Hotfix 21.10.2026 nur, OB wir senden
     * (LohnMa::ZAS_BESTAND: ZAS fuehrt einen Lohn → beide Zellen leer); auch
     * dafuer kein Marker — er waere ein Echo der ZAS-Lieferung, und in die
     * Richtung "ZAS fuehrt keinen Lohn mehr" ist ein spaeterer Versand der
     * Regel harmlos. Ausgeschiedene RG-Zeilen aendern keinen exportierten Wert.
     */
    private static function beiZasLohnDerZeile(RecEmployeeHrData $hr): void
    {
        if (!$hr->rec_employee_id) {
            return;
        }
        $z = DB::table('rec_employees')->where('id', (int) $hr->rec_employee_id)
            ->first(['id', 'rec_person_id', 'person_key', 'company', 'is_active']);
        if ($z === null || LohnMaErmittlung::istMa($z->company ?? null) || !(bool) $z->is_active) {
            return;
        }
        foreach (LohnMaErmittlung::maSchwesternIds((int) $z->id, ($z->rec_person_id ?? null) !== null ? (int) $z->rec_person_id : null, $z->person_key ?? null) as $id) {
            self::markEmployeeId($id);
        }
    }

    /** Alle Anstellungen dieser Bewerbung plus deren aktive MA-Schwestern markieren. */
    public static function beiBewerbungsZuschlag(int $applicantId): void
    {
        $zeilen = DB::table('rec_employees')->where('rec_applicant_id', $applicantId)->get(['id', 'rec_person_id', 'person_key']);
        foreach ($zeilen as $z) {
            self::markEmployeeId((int) $z->id);
            foreach (LohnMaErmittlung::maSchwesternIds((int) $z->id, $z->rec_person_id !== null ? (int) $z->rec_person_id : null, $z->person_key) as $id) {
                self::markEmployeeId($id);
            }
        }
    }

    protected static function safelyRun(callable $fn, string $context, mixed $entityId): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            \Log::warning('[ZAS-EmployeeObserver] failed silently', [
                'context'   => $context,
                'entity_id' => $entityId,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /**
     * Direkter DB::update um Eloquent-Save/Observer-Loop zu vermeiden.
     */
    protected static function markEmployeeId(int $employeeId): void
    {
        DB::table('rec_employees')
            ->where('id', $employeeId)
            ->where('is_test', false) // Test-MA nie markieren
            ->update(['zas_changed_at' => now()]);
    }

    /**
     * Payroll-Tracking: lohnrelevante Aenderungen als JSON-Eintraege
     * an payroll_data_changed_fields appenden + Timestamp setzen.
     *
     * Update via DB::table (umgeht Observer-Rekursion). Initial-Setzungen
     * (null/"" -> Wert) zaehlen nicht als Aenderung — sonst wuerde jeder
     * Onboarding-Flow die Liste fluten. Echte Veraenderungen zwischen
     * zwei Werten werden getrackt.
     */
    protected static function trackPayrollChanges(RecEmployee $employee): void
    {
        // Test-MA nie in die Lohnliste — sonst taucht er in PayrollChanges und im Lohn-Export auf.
        if ($employee->is_test) {
            return;
        }

        $aenderungen = [];
        foreach (array_keys($employee->getChanges()) as $feld) {
            $aenderungen[$feld] = ['old' => $employee->getOriginal($feld), 'new' => $employee->getAttribute($feld)];
        }

        self::verfolgeLohn((int) $employee->id, $employee->team_id !== null ? (int) $employee->team_id : null, $aenderungen);
    }

    /**
     * Gemeinsamer Lohn-Helfer: Quelle (Observer) und PersonenSpiegel (Geschwister).
     *
     * @param array<string,array{old:mixed,new:mixed}> $aenderungen
     */
    public static function verfolgeLohn(int $employeeId, ?int $teamId, array $aenderungen): void
    {
        // Test-MA nie in die Lohnliste (auch nicht als Schwester-Akte).
        if (\Illuminate\Support\Facades\DB::table('rec_employees')->where('id', $employeeId)->value('is_test')) {
            return;
        }

        $defaults = RecApplicantSettings::DEFAULT_SETTINGS['employee_payroll_tracked_fields'] ?? [];
        $trackedFields = $teamId === null
            ? $defaults
            : RecApplicantSettings::getOrCreateForTeam($teamId)->getSetting('employee_payroll_tracked_fields', $defaults);

        $candidates = array_intersect(array_keys($aenderungen), $trackedFields);
        if (empty($candidates)) {
            return;
        }

        // Echte Aenderungen filtern (Initial-Setzungen ignorieren)
        $realChanges = [];
        foreach ($candidates as $field) {
            $old = self::normalizePayrollValue($aenderungen[$field]['old'] ?? null);
            $new = self::normalizePayrollValue($aenderungen[$field]['new'] ?? null);

            if ($old === null) {
                // Erstbefuellung — kein Tracking
                continue;
            }
            if ($old === $new) {
                continue;
            }
            $realChanges[$field] = ['old' => $old, 'new' => $new];
        }

        if (empty($realChanges)) {
            return;
        }

        $existing = DB::table('rec_employees')
            ->where('id', $employeeId)
            ->value('payroll_data_changed_fields');
        $entries = $existing ? json_decode($existing, true) : [];
        if (!is_array($entries)) {
            $entries = [];
        }

        $now = now()->toIso8601String();
        foreach ($realChanges as $field => $values) {
            $entries[] = [
                'field' => $field,
                'old'   => $values['old'],
                'new'   => $values['new'],
                'at'    => $now,
            ];
        }

        DB::table('rec_employees')
            ->where('id', $employeeId)
            ->update([
                'payroll_data_changed_at'     => now(),
                'payroll_data_changed_fields' => json_encode($entries),
            ]);
    }

    /**
     * Leere/whitespace-only Werte als null behandeln, damit "" und null
     * nicht als unterschiedlich zaehlen. Skalare bleiben skalar.
     */
    protected static function normalizePayrollValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            return $trimmed === '' ? null : $trimmed;
        }
        return $value;
    }
}

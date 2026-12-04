<?php

namespace Platform\Recruiting\Services\Zas;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Recruiting\Models\RecEmployee;
use Platform\Recruiting\Support\SchoolCertificateFields;

/**
 * Mappt einen RecEmployee auf das assoziative Array
 * [ZAS-CSV-Spalte → String-Wert] fuer den Mitarbeiter-Export.
 *
 * Unterschied zum ZasFieldResolver (Bewerber):
 *  - Daten kommen direkt aus rec_employees + rec_employee_hr_data
 *    (keine extra_field_values mehr)
 *  - HR-only-Felder werden mit ausgeliefert
 *  - Computed-Felder (besch_erforderlich, aufenthalt_genehmigung_*,
 *    infektionsschutz_*) werden zur Laufzeit berechnet
 *  - Lookup-Felder werden via ZasLookupResolver durch Helper-Methoden
 *    auf Labels gemappt (analog zum Bewerber-Pfad, aber Lookups
 *    bezogen via Lookup-NAME statt definition_id — wir haben keine
 *    extra_field_definitions am Employee)
 */
class ZasEmployeeFieldResolver
{
    /** @var array<int, \Platform\Recruiting\Support\LohnMa> */
    private array $lohnMaJeAkte = [];

    private ?\Platform\Recruiting\Services\LohnMaErmittlung $lohnErmittlung = null;

    public function __construct(
        protected ZasSignedUrlGenerator $signedUrlGenerator,
    ) {}

    /**
     * Spalten-Reihenfolge im ZAS-Mitarbeiter-CSV. Initial semantisch
     * geordnet (Stammdaten → Kontakt → Adresse → Stelle → Bank →
     * Steuer/Versicherung → Sonstiges → Kleidung → Files →
     * Legal-Status → HR-only → Computed-Felder). Nach Schema-Review
     * mit Hr. Michel ggf. umgeordnet.
     */
    public const COLUMNS = [
        // Stammdaten
        'Name', 'Vorname', 'Geburtsname', 'Geburtsdatum', 'Geburtsort',
        'Nation', 'Geschlecht', 'Familienstand',
        'AusweisNr', 'AusweisBis',
        'Religion', 'KinderAnzahl',

        // Kontakt
        'Telefon', 'Email',

        // Adresse
        'Strasse', 'Hausnummer', 'PLZ', 'Ort', 'Land',

        // Stelle / Taetigkeit
        'Kostenstelle', 'Ichbin',

        // Bank
        'Bank', 'IBAN', 'BIC', 'Kontoinhaber',

        // Steuer / Versicherung
        'Steuerklasse', 'SteuerID', 'SVNummer', 'Krankenkasse',

        // Sonstiges
        'Fuehrerschein', 'PKW', 'GeworbenVonPersNr',

        // Kleidung
        'HemdGroesse', 'HosenGroesse', 'SchuhGroesse',

        // Files (Signed-URLs) — Spalten-Namen aus dem Bewerber-Endpunkt
        // bewusst beibehalten damit Hr. Michel nur EINE Spalten-Konvention
        // im Importer pflegen muss.
        'UplAuweis', 'UplAusw2', 'UplSelfie',
        'UplVersicher', 'UplImma', 'UplSchule',
        'UplArbErl', 'UplArbErl2',
        'UplVisum', 'UplZusatzblatt',
        'UplFiktion', 'UplFiktion2',
        'UplVertrag', 'UplIfsg',

        // Date-Felder Aufenthalt / Bescheinigungen
        'AufenthaltsErlaubnisBis', 'ArbeitsGenehmigungBis',
        'SchulBeschGueltigBis',

        // Gesundheit
        'InfekErstbescheinigung',

        // Lifecycle
        'EUBuerger',

        // HR-only
        'VertragVersendetAm', 'VertragZurueckAm', 'BefristetBis',
        'Status', 'Anstellungsart',
        'Waeschepaket', 'Sternebewertung', 'Qualifikation',

        // Computed-Felder
        'BeschErforderlich', 'AufenthaltGenehmigungErforderlich',
        'FolgeBescheinigungAm', 'InfekGueltigBis',
        'InfekBeschErforderlich', 'InfekBeschVorhanden',

        // Eintrittsdatum (= Vertragsbeginn vom AV-Vertrag)
        'Eintritt',

        // Schulungsdaten (ans Ende, nie dazwischen)
        'SchulungsStandort', 'SchulungsDatum',
        'Grundlohn', 'Zuschlag',
        'UUID', 'ZasPersonalNr',

        // Arbeitsschutz (ans Ende — ZAS parst ggf. positionsbasiert,
        // Einschub in der Mitte wuerde Folgespalten verschieben)
        'Ersthelfer', 'ErsthelferBis', 'Sicherheitsbeauftragter',

        // Bewertung (ans Ende, nie dazwischen) — fuenf Kriterien à 1-5 Sterne
        // aus rec_employee_hr_data. Der Bewertungstext wird bewusst NICHT
        // exportiert (Spec §5): ZasCsvBuilder::sanitize wuerde Semikolons zu
        // Kommas und Umbrueche zu Leerzeichen machen, der Text kaeme also
        // verstuemmelt an, und ZAS hat keinen Nutzen dafuer.
        'BewertungErscheinungsbild',
        'BewertungFachkompetenz',
        'BewertungAuffassungsgabe',
        'BewertungAuftreten',
        'BewertungTeamintegration',

        // Firma (ans Ende, nie dazwischen) — von ZAS angefragt (Michel
        // 2026-08-26): fuer den Rueckimport braucht ZAS die Firmenzugehoerigkeit
        // zusaetzlich zur Kostenstelle, weil bei unseren Neuanlagen noch keine
        // Personalnummer existiert, aus deren Praefix sie ablesbar waere. Die
        // Kostenstelle taugt dafuer nicht: 100/200/300/400 gibt es fuer RG UND MA.
        'Firma',

        // Tagekonto der kurzfristigen Beschaeftigung (ans Ende, nie dazwischen;
        // mit Olaf abgestimmt 30.09.2026). TageErlaubt ist der EINZIGE Wert
        // dieses Kreislaufs, den wir besitzen — der Startwert aus der
        // §15-Erklaerung des Arbeitsvertrags. Ab da fuehrt ZAS das Konto und
        // liefert TageGearbeitetJahr + ArbeitstageRest zurueck.
        'Hauptarbeitgeber', 'AndererArbeitgeber', 'TageErlaubt',

        // "Krankenkasse real" (ans Ende, nie dazwischen; von Olaf am 04.12.2026
        // so erwartet: "Genauso erwarte ich das Feld von Dir zusaetzlich am
        // Ende"). Name wie in seiner Lieferdatei ("KrankenkasseReal"). Die
        // Spalte Krankenkasse weiter oben bleibt die Meldestelle der Anstellung.
        'KrankenkasseReal',
    ];

    /**
     * File-Slot → Employee-Spalte (file_id). Wird auch vom
     * ZasEmployeeFileController genutzt um den Slot aufzuloesen.
     */
    public const FILE_SLOT_FIELD_MAP = [
        'emp-auweis'             => 'identity_card_front_file_id',
        'emp-ausw2'              => 'identity_card_back_file_id',
        'emp-selfie'             => 'selfie_file_id',
        'emp-versicher'          => 'health_insurance_card_file_id',
        'emp-imma'               => 'immatrikulation_file_id',
        'emp-schule'             => 'schulbescheinigung_file_id',
        'emp-pass'               => 'nationalpass_file_id',
        'emp-arberl'             => 'aufenthaltstitel_front_file_id',
        'emp-arberl2'            => 'aufenthaltstitel_back_file_id',
        'emp-visum'              => 'visumsblatt_file_id',
        'emp-zusatzblatt'        => 'zusatzblatt_file_id',
        'emp-fiktion'            => 'fiktionsbescheinigung_front_file_id',
        'emp-fiktion2'           => 'fiktionsbescheinigung_back_file_id',
        // emp-vertrag + emp-ifsg sind contract-PDFs, nicht file_id-basiert
    ];

    /**
     * Cache lookup-name → ['value' => 'label']. Lazy-loaded.
     */
    protected array $lookupCache = [];

    public function resolve(RecEmployee $employee): array
    {
        $employee->loadMissing(['hrData', 'position', 'applicant.contracts.contractTemplate']);

        $hr = $employee->hrData;

        $row = [];
        foreach (self::COLUMNS as $column) {
            $row[$column] = (string) ($this->resolveColumn($employee, $hr, $column) ?? '');
        }
        return $row;
    }

    protected function resolveColumn(RecEmployee $employee, $hr, string $column): ?string
    {
        return match ($column) {
            'Name'                => $employee->last_name,
            'Vorname'             => $employee->first_name,
            'Geburtsname'         => $employee->birth_name,
            'Geburtsdatum'        => $this->formatDate($employee->birth_date),
            'Geburtsort'          => $employee->birth_place,
            // Staatsangehoerigkeit; Rueckfall Geburtsland fuer Bestand, den der
            // Nation-Backfill noch nicht umgezogen hat (gleiche Logik wie im
            // Bewerber-Export: nationalitaet, dann geburtsland).
            'Nation'              => $this->lookupLabel('geburtsland', $employee->nationality ?: $employee->birth_country),
            'Geschlecht'          => $this->lookupLabel('geschlecht', $employee->gender),
            'Familienstand'       => $this->lookupLabel('familienstand', $employee->marital_status),
            'AusweisNr'           => $employee->identity_card_number,
            'AusweisBis'          => $this->formatDate($employee->identity_card_valid_until),
            'Religion'            => $this->lookupLabel('religion', $employee->religion),
            'KinderAnzahl'        => $employee->number_of_children !== null ? (string) $employee->number_of_children : null,

            'Telefon'             => $employee->phone,
            'Email'               => $employee->email,

            'Strasse'             => $employee->street,
            'Hausnummer'          => $employee->house_number,
            'PLZ'                 => $employee->zip,
            'Ort'                 => $employee->city,
            'Land'                => $employee->country_code,

            // Vorrang: MA-eigenes Feld (ZAS-Import / HR-Pflege) — sonst Stelle.
            'Kostenstelle'        => ($employee->cost_center !== null && $employee->cost_center !== '')
                ? (string) $employee->cost_center
                : ($employee->position?->cost_center !== null ? (string) $employee->position->cost_center : null),
            'Ichbin'              => $this->lookupLabel('beschaeftigung_art', $employee->employment_type),

            'Bank'                => $employee->bank_institute,
            'IBAN'                => $employee->iban,
            'BIC'                 => $employee->bic,
            'Kontoinhaber'        => $employee->account_holder,

            'Steuerklasse'        => $employee->tax_class,
            'SteuerID'            => $employee->steuer_id,
            'SVNummer'            => $employee->sozialversicherungsnummer,
            'Krankenkasse'        => $this->lookupLabel('krankenkasse', $employee->health_insurance),

            'Fuehrerschein'       => $employee->drivers_license_class,
            'PKW'                 => $this->boolLabel($employee->has_car),
            'GeworbenVonPersNr'   => $employee->recruited_by_personnel_number,

            'HemdGroesse'         => $employee->shirt_size,
            'HosenGroesse'        => $employee->pants_size !== null ? (string) $employee->pants_size : null,
            'SchuhGroesse'        => $employee->shoe_size !== null ? (string) $employee->shoe_size : null,

            // Files — Spalten-Namen identisch zum Bewerber-Endpunkt
            'UplAuweis'              => $this->fileUrl($employee, 'emp-auweis', $employee->identity_card_front_file_id),
            'UplAusw2'               => $this->fileUrl($employee, 'emp-ausw2', $employee->identity_card_back_file_id),
            'UplSelfie'              => $this->fileUrl($employee, 'emp-selfie', $employee->selfie_file_id),
            'UplVersicher'           => $this->fileUrl($employee, 'emp-versicher', $employee->health_insurance_card_file_id),
            'UplImma'                => $this->fileUrl($employee, 'emp-imma', $employee->immatrikulation_file_id),
            'UplSchule'              => $this->fileUrl($employee, 'emp-schule', $employee->schulbescheinigung_file_id),
            'UplArbErl'              => $this->fileUrl($employee, 'emp-arberl', $employee->aufenthaltstitel_front_file_id),
            'UplArbErl2'             => $this->fileUrl($employee, 'emp-arberl2', $employee->aufenthaltstitel_back_file_id),
            'UplVisum'               => $this->fileUrl($employee, 'emp-visum', $employee->visumsblatt_file_id),
            'UplZusatzblatt'         => $this->fileUrl($employee, 'emp-zusatzblatt', $employee->zusatzblatt_file_id),
            'UplFiktion'             => $this->fileUrl($employee, 'emp-fiktion', $employee->fiktionsbescheinigung_front_file_id),
            'UplFiktion2'            => $this->fileUrl($employee, 'emp-fiktion2', $employee->fiktionsbescheinigung_back_file_id),
            'UplVertrag'             => $this->contractUrl($employee, 'arbeitsvertrag'),
            'UplIfsg'                => $this->contractUrl($employee, 'ifsg'),

            // Date-Felder Aufenthalt / Bescheinigungen
            'AufenthaltsErlaubnisBis' => $this->formatDate($employee->residence_permit_valid_until),
            'ArbeitsGenehmigungBis'   => $this->formatDate($employee->work_permit_valid_until),
            'SchulBeschGueltigBis'    => $this->formatDate($employee->school_certificate_valid_until),

            'InfekErstbescheinigung'  => $this->formatDate($employee->infection_protection_first_issued_at),

            'EUBuerger'               => $this->boolLabel($employee->is_eu_citizen),

            // HR-only
            'VertragVersendetAm'      => $this->formatDate($hr?->contract_sent_date),
            'VertragZurueckAm'        => $this->formatDate($hr?->contract_signed_at),
            'BefristetBis'            => $this->formatDate($this->avContractEndDate($employee) ?? $hr?->contract_end_date),
            'Status'                  => $hr?->export_status ?? 'GO',
            'Anstellungsart'          => $this->lookupLabel('anstellungsart', $hr?->employment_classification),
            'Waeschepaket'            => $this->multiLookupLabels('waeschepaket', $hr?->linen_package_items),
            'Sternebewertung'         => $hr?->star_rating !== null ? (string) $hr->star_rating : null,
            'BewertungErscheinungsbild' => $hr?->rating_erscheinungsbild !== null ? (string) $hr->rating_erscheinungsbild : null,
            'BewertungFachkompetenz'    => $hr?->rating_fachkompetenz !== null ? (string) $hr->rating_fachkompetenz : null,
            'BewertungAuffassungsgabe'  => $hr?->rating_auffassungsgabe !== null ? (string) $hr->rating_auffassungsgabe : null,
            'BewertungAuftreten'        => $hr?->rating_auftreten !== null ? (string) $hr->rating_auftreten : null,
            'BewertungTeamintegration'  => $hr?->rating_teamintegration !== null ? (string) $hr->rating_teamintegration : null,
            'Qualifikation'           => $this->multiLookupLabels('qualifikation', $hr?->qualifications),

            // Computed-Felder
            // Die Liste der nachweispflichtigen Status stand hier frueher ein
            // zweites Mal. Seit 23.09.2026 gibt es dafuer eine Quelle, sonst
            // haette jeder neue Status (Clara-Liste 28.08.2026) an EINER der
            // beiden Stellen gefehlt — lautlos, in einem Lohn-Kennzeichen.
            'BeschErforderlich'                 => $this->boolLabel(
                $employee->immatrikulation_file_id !== null
                || $employee->schulbescheinigung_file_id !== null
                || SchoolCertificateFields::requiresCertificate($employee->employment_type)
            ),
            'AufenthaltGenehmigungErforderlich' => $this->boolLabel($this->hasAufenthaltOrGenehmigung($employee)),
            // Stand des MENSCHEN, nicht dieser Akte: aus den Feldern und
            // IfSG-Vertraegen aller seiner Akten gewinnt der spaeteste
            // (IfsgBelehrungsStand, 03.12.2026). Vorher "Feld, sonst Vertrag
            // dieser Akte" — die Schwester-Akte schickte dann einen aelteren
            // Stand, und ZAS ueberschrieb damit beide.
            'FolgeBescheinigungAm'              => $this->formatDate($this->ifsgStand($employee)['am']),
            'InfekGueltigBis'                   => $this->formatDate($this->ifsgStand($employee)['bis']),
            'InfekBeschErforderlich'            => 'Ja',
            'InfekBeschVorhanden'               => $this->boolLabel($employee->infection_protection_first_issued_at !== null),

            // Eintrittsdatum (= Vertragsbeginn)
            'Eintritt'                          => $this->formatDate($this->avContractStartDate($employee)),

            // Schulungsdaten
            'SchulungsStandort'                 => $this->getSchulungsStandort($employee),
            'SchulungsDatum'                    => $this->getSchulungsDatum($employee),

            // Lohn
            'Grundlohn'                         => $this->getGrundlohn($employee),
            'Zuschlag'                          => $this->getZuschlag($employee),
            'UUID'                              => (string) $employee->uuid,
            'ZasPersonalNr'                     => $employee->personnel_number,
            'Firma'                             => $employee->company,

            // Tagekonto. Hauptarbeitgeber ist DREIWERTIG: ohne Erklaerung bleibt
            // die Spalte leer — ein 'Nein' hiesse "jemand anderes ist es", und
            // AndererArbeitgeber waere dann leer. Das waere ein Widerspruch in
            // einem Feld, an dem die Sozialversicherung haengt.
            'Hauptarbeitgeber'        => $employee->is_main_employer === null
                ? null
                : $this->boolLabel($employee->is_main_employer),
            'AndererArbeitgeber'      => $employee->other_employer,
            'KrankenkasseReal'        => $this->lookupLabel('krankenkasse', $this->krankenkasseReal($employee)),
            // NUR wenn der Startwert fuer das LAUFENDE Kalenderjahr gilt: das
            // Kontingent ist jahresgebunden, eine 50 aus 2026 waere 2027 falsch.
            // Leer heisst "keine Grundlage" — ZAS wendet dann nichts an.
            'TageErlaubt'             => \Platform\Recruiting\Support\ShortTermDayBudget::isCurrentYear($hr?->short_term_days_allowed_year)
                    && $hr?->short_term_days_allowed !== null
                ? (string) $hr->short_term_days_allowed
                : null,

            // Arbeitsschutz
            'Ersthelfer'              => $this->boolLabel($employee->is_first_aider),
            'ErsthelferBis'           => $this->formatDate($employee->first_aider_valid_until),
            'Sicherheitsbeauftragter' => $this->boolLabel($employee->is_safety_officer),
        };
    }

    // ------------------------------------------------------------------
    // Format-Helpers
    // ------------------------------------------------------------------

    protected function formatDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            if ($value instanceof \DateTimeInterface) {
                return Carbon::instance(Carbon::parse($value))->format('d.m.Y');
            }
            return Carbon::parse((string) $value)->format('d.m.Y');
        } catch (\Throwable) {
            return null;
        }
    }

    protected function boolLabel(?bool $value): string
    {
        return $value === true ? 'Ja' : 'Nein';
    }

    // ------------------------------------------------------------------
    // Lookup-Resolution per Lookup-NAME (statt definition_id)
    // ------------------------------------------------------------------

    protected function lookupLabel(string $lookupName, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $map = $this->loadLookupMap($lookupName);
        return $map[$value] ?? $value;
    }

    protected function multiLookupLabels(string $lookupName, mixed $values): ?string
    {
        if ($values === null || $values === [] || $values === '') {
            return null;
        }
        if (is_string($values)) {
            $decoded = json_decode($values, true);
            $values = is_array($decoded) ? $decoded : [$values];
        }
        if (!is_array($values)) {
            return null;
        }
        $map = $this->loadLookupMap($lookupName);
        $labels = array_map(fn ($v) => $map[$v] ?? (string) $v, $values);
        return $labels === [] ? null : implode(', ', $labels);
    }

    protected function loadLookupMap(string $lookupName): array
    {
        if (!isset($this->lookupCache[$lookupName])) {
            $lookupId = DB::table('core_lookups')->where('name', $lookupName)->value('id');
            if (!$lookupId) {
                $this->lookupCache[$lookupName] = [];
            } else {
                $this->lookupCache[$lookupName] = DB::table('core_lookup_values')
                    ->where('lookup_id', $lookupId)
                    ->pluck('label', 'value')
                    ->all();
            }
        }
        return $this->lookupCache[$lookupName];
    }

    // ------------------------------------------------------------------
    // File-URL-Helpers
    // ------------------------------------------------------------------

    protected function fileUrl(RecEmployee $employee, string $slot, mixed $fileId): ?string
    {
        if (!$fileId) {
            return null;
        }
        return $this->signedUrlGenerator->generate((string) $employee->uuid, $slot);
    }

    /**
     * Vertrags-URL: nur generiert wenn ein signierter Vertrag des
     * entsprechenden Typs existiert. Greift auf den Original-Bewerber
     * zu (Verträge haengen weiterhin am rec_applicant, nicht am MA).
     */
    protected function contractUrl(RecEmployee $employee, string $type): ?string
    {
        if (!$employee->rec_applicant_id) {
            return null;
        }
        $query = DB::table('rec_contracts')
            ->join('rec_contract_templates', 'rec_contracts.rec_contract_template_id', '=', 'rec_contract_templates.id')
            ->where('rec_contracts.rec_applicant_id', $employee->rec_applicant_id)
            ->whereNotNull('rec_contracts.signed_at');
        $query = match ($type) {
            'arbeitsvertrag' => $query->where('rec_contract_templates.code', 'like', 'AV%'),
            'ifsg'           => $query->where('rec_contract_templates.code', '=', 'IFSG'),
            default          => $query,
        };
        if (!$query->exists()) {
            return null;
        }
        $slot = $type === 'ifsg' ? 'emp-ifsg' : 'emp-vertrag';
        return $this->signedUrlGenerator->generate((string) $employee->uuid, $slot);
    }

    // ------------------------------------------------------------------
    // Computed-Felder
    // ------------------------------------------------------------------

    protected function hasAufenthaltOrGenehmigung(RecEmployee $employee): bool
    {
        return $employee->aufenthaltstitel_front_file_id !== null
            || $employee->aufenthaltstitel_back_file_id !== null
            || $employee->residence_permit_valid_until !== null
            || $employee->work_permit_valid_until !== null
            || $employee->visumsblatt_file_id !== null
            || $employee->zusatzblatt_file_id !== null;
    }

    /**
     * signed_at des IFSG-Vertrags vom Bewerber. Null wenn kein
     * Bewerber-Link, kein IFSG-Template oder noch nicht signed.
     */
    protected function ifsgSignedAt(RecEmployee $employee): ?Carbon
    {
        if (!$employee->rec_applicant_id) {
            return null;
        }
        $row = DB::table('rec_contracts')
            ->join('rec_contract_templates', 'rec_contracts.rec_contract_template_id', '=', 'rec_contract_templates.id')
            ->where('rec_contracts.rec_applicant_id', $employee->rec_applicant_id)
            ->where('rec_contract_templates.code', '=', 'IFSG')
            ->whereNotNull('rec_contracts.signed_at')
            ->orderByDesc('rec_contracts.signed_at')
            ->select('rec_contracts.signed_at')
            ->first();
        if (!$row || !$row->signed_at) {
            return null;
        }
        try {
            return Carbon::parse($row->signed_at);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Die Kasse des Menschen. Gepflegtes Feld zuerst. Ist es noch leer
     * (Bestand vor dem 04.12.2026, bis recruiting:krankenkasse-real-auffuellen
     * gelaufen ist), wird sie aus "Krankenkasse" abgeleitet — nur wenn das
     * eindeutig ist (KrankenkasseReal::ableiten). Sonst leer: lieber nichts
     * schicken als die Knappschaft als persoenliche Kasse.
     */
    protected function krankenkasseReal(RecEmployee $employee): ?string
    {
        $wert = trim((string) $employee->health_insurance_real);
        // Sollte doch einmal die Knappschaft im Feld stehen (Altbestand,
        // Direkt-Update): nie als persoenliche Kasse schicken.
        if ($wert !== '' && !\Platform\Recruiting\Support\KrankenkasseReal::istKnappschaft($wert)) {
            return $wert;
        }

        return \Platform\Recruiting\Support\KrankenkasseReal::ableiten(
            array_merge([$employee->health_insurance], $this->krankenkassenDerGeschwister($employee))
        );
    }

    /** @return list<mixed> health_insurance der anderen Akten desselben Menschen */
    protected function krankenkassenDerGeschwister(RecEmployee $employee): array
    {
        if (!$employee->exists) {
            return [];
        }
        $ids = array_values(array_filter(
            (new \Platform\Recruiting\Services\IfsgBelehrungsStand())->akten($employee),
            fn (int $id) => $id !== (int) $employee->id,
        ));
        if ($ids === []) {
            return [];
        }

        return DB::table('rec_employees')->whereIn('id', $ids)
            ->where('is_test', (bool) $employee->getAttribute('is_test'))
            ->pluck('health_insurance')->all();
    }

    /** @var array<int, array{am:?string, bis:?string, quelle:?string, akte:?int}> */
    private array $ifsgStandJeAkte = [];

    /**
     * IfSG-Belehrung, wie sie fuer den Menschen gilt (spaetester Stand aus
     * allen Akten und Vertraegen). Je Akte einmal gerechnet — zwei Spalten
     * lesen denselben Stand.
     *
     * @return array{am:?string, bis:?string, quelle:?string, akte:?int}
     */
    protected function ifsgStand(RecEmployee $employee): array
    {
        $id = $employee->exists ? (int) $employee->id : null;
        if ($id !== null && isset($this->ifsgStandJeAkte[$id])) {
            return $this->ifsgStandJeAkte[$id];
        }

        $kandidaten = [[
            'am'     => $employee->infection_protection_instructed_at,
            'bis'    => $employee->infection_protection_valid_until,
            'quelle' => \Platform\Recruiting\Services\IfsgBelehrungsStand::FELD,
            'akte'   => $id,
        ]];
        $unterschrieben = $this->ifsgSignedAt($employee);
        if ($unterschrieben !== null) {
            $kandidaten[] = \Platform\Recruiting\Services\IfsgBelehrungsStand::ausVertrag($unterschrieben, $id);
        }
        $stand = \Platform\Recruiting\Services\IfsgBelehrungsStand::waehle(
            array_merge($kandidaten, $this->ifsgGeschwister($employee))
        );

        if ($id !== null) {
            $this->ifsgStandJeAkte[$id] = $stand;
        }

        return $stand;
    }

    /**
     * Felder und Vertraege der anderen Akten desselben Menschen.
     *
     * @return list<array{am:?string, bis:?string, quelle:string, akte:?int}>
     */
    protected function ifsgGeschwister(RecEmployee $employee): array
    {
        return (new \Platform\Recruiting\Services\IfsgBelehrungsStand())->geschwister($employee);
    }

    /**
     * Schulungs-Standort aus dem letzten Interview-Booking des
     * verknuepften Bewerbers.
     */
    protected function getSchulungsStandort(RecEmployee $employee): ?string
    {
        if (!$employee->rec_applicant_id) {
            return null;
        }
        $row = DB::table('rec_interview_bookings as b')
            ->join('rec_interviews as i', 'b.rec_interview_id', '=', 'i.id')
            ->where('b.rec_applicant_id', $employee->rec_applicant_id)
            ->whereNull('b.deleted_at')
            ->orderByDesc('b.booked_at')
            ->select('i.location')
            ->first();

        $text = trim((string) ($row->location ?? ''));
        return $text === '' ? null : $text;
    }

    /**
     * Schulungs-Datum (starts_at) aus dem letzten Interview-Booking des
     * verknuepften Bewerbers.
     */
    protected function getSchulungsDatum(RecEmployee $employee): ?string
    {
        if (!$employee->rec_applicant_id) {
            return null;
        }
        $row = DB::table('rec_interview_bookings as b')
            ->join('rec_interviews as i', 'b.rec_interview_id', '=', 'i.id')
            ->where('b.rec_applicant_id', $employee->rec_applicant_id)
            ->whereNull('b.deleted_at')
            ->orderByDesc('b.booked_at')
            ->select('i.starts_at')
            ->first();

        return $this->formatDate($row->starts_at ?? null);
    }

    /** MA-Lohn je Zeile einmal rechnen (Grundlohn und Zuschlag fragen beide). */
    protected function lohnMa(RecEmployee $employee): \Platform\Recruiting\Support\LohnMa
    {
        return $this->lohnMaJeAkte[(int) $employee->id] ??= ($this->lohnErmittlung ??= new \Platform\Recruiting\Services\LohnMaErmittlung())->ermitteln($employee);
    }

    /**
     * Grundlohn: RG = minimum_wage_hourly aus den Team-Settings.
     *
     * MA-Anstellungen liefern die Entgeltgruppe 1 am heutigen Tag (datiert,
     * Support\EntgeltgruppeEins) — der Mindestlohn ist nur fuer RG richtig
     * (Markus 14.10.2026, E14/E15). Zuschlag und Angleich: siehe
     * getZuschlag() und LohnMaErmittlung (Spec Lohn MA 2026-10-19).
     * Kennen wir den Zuschlag nicht (unbekannt, steuerklasse_fehlt), bleibt
     * auch der Grundlohn leer — ZAS behaelt sein Paar (Pre-Merge-Review I2).
     */
    protected function getGrundlohn(RecEmployee $employee): ?string
    {
        if ($this->isMaAnstellung($employee)) {
            return $this->lohnMa($employee)->grundlohnText();
        }

        $settings = \Platform\Recruiting\Models\RecApplicantSettings::getOrCreateForTeam($employee->team_id);
        $wage = $settings->getSetting('minimum_wage_hourly');

        return $wage !== null ? number_format((float) $wage, 2, ',', '.') : null;
    }

    /**
     * Zuschlag aus dem AV-Template-Code des verknuepften Bewerbers.
     * AV-060 → "0,60", AV-110 → "1,10", usw.
     *
     * MA-Anstellungen: Angleich an den RG-Lohn der Person (+1 EUR bei
     * Steuerklasse 6), siehe LohnMaErmittlung. RG ohne Bewerbung: Kette
     * ZAS-Wert → zuschlag_manuell.
     */
    protected function getZuschlag(RecEmployee $employee): ?string
    {
        if ($this->isMaAnstellung($employee)) {
            return $this->lohnMa($employee)->zuschlagText();
        }

        if (!$employee->rec_applicant_id) {
            // Bestand ohne Bewerbung: ZAS-Wert (derselbe, den ZAS hat) oder von
            // HR eingetragen (Spec Lohn MA §3/§7); leer nur, wenn beides fehlt.
            $this->lohnErmittlung ??= new \Platform\Recruiting\Services\LohnMaErmittlung();
            $rg = $this->lohnErmittlung->rgZeile((int) $employee->id);
            $w = $rg === null ? null : $this->lohnErmittlung->rgZuschlag($rg)['wert'];

            return $w === null ? null : number_format($w, 2, ',', '.');
        }

        // Neu: Zuschlag aus dem Datenfeld des verknüpften Bewerbers.
        $zuschlag = DB::table('rec_applicants')
            ->where('id', $employee->rec_applicant_id)
            ->value('zuschlag');
        if ($zuschlag !== null) {
            return number_format((float) $zuschlag, 2, ',', '.');
        }

        // Fallback (Bestand): aus dem AV-Template-Code parsen.
        // Bekannte Abweichung (Final-Review F5, bewusst NICHT angeglichen): diese
        // Regex trimmt den Code nicht, ZuschlagWert::ausAvCode (MA-Angleich)
        // schon. Ein Code mit Leerraum ergibt hier leer, im MA-Angleich einen
        // Wert. Der RG-Pfad mit Bewerbung bleibt unveraendert (Global Constraint).
        $templateCode = DB::table('rec_applicants')
            ->join('rec_contract_templates', 'rec_applicants.contract_template_id', '=', 'rec_contract_templates.id')
            ->where('rec_applicants.id', $employee->rec_applicant_id)
            ->value('rec_contract_templates.code');

        if (!$templateCode || !preg_match('/^AV-(\d{3})$/', $templateCode, $m)) {
            return null;
        }
        $cents = (int) $m[1];
        return number_format($cents / 100, 2, ',', '.');
    }

    /**
     * Anstellung bei der MA-Gesellschaft? Massgeblich ist rec_employees.company
     * ('RG'/'MA', Schluessel von recruiting.zas.company_labels) — dieselbe
     * Normalisierung wie VertragsPruefung::firmaVon(). Ohne Firma: nicht MA
     * (Bestand ist RG, Verhalten wie bisher).
     */
    protected function isMaAnstellung(RecEmployee $employee): bool
    {
        return \Platform\Recruiting\Services\LohnMaErmittlung::istMa($employee->company);
    }

    /**
     * Vertragsbeginn (Eintrittsdatum) und Vertragsende (BefristetBis) —
     * werden in der Schulungsnachbereitung als vertragsbeginn/vertragsende
     * extra_field auf den AV-Vertrag geschrieben. Wir nehmen den juengsten
     * nicht-cancelled AV-Vertrag des Bewerbers als Quelle der Wahrheit
     * (nicht den hrData-Snapshot — der koennte veraltet sein wenn HR den
     * Vertrag nachtraeglich editiert).
     */
    protected function avContractStartDate(RecEmployee $employee): ?Carbon
    {
        return $this->avContractExtraDate($employee, 'vertragsbeginn');
    }

    protected function avContractEndDate(RecEmployee $employee): ?Carbon
    {
        return $this->avContractExtraDate($employee, 'vertragsende');
    }

    protected function avContractExtraDate(RecEmployee $employee, string $field): ?Carbon
    {
        if (!$employee->rec_applicant_id) {
            return null;
        }
        $contract = \Platform\Recruiting\Models\RecContract::query()
            ->where('rec_applicant_id', $employee->rec_applicant_id)
            ->whereNotIn('status', ['cancelled'])
            ->whereHas('contractTemplate', fn ($q) => $q->where('code', 'like', 'AV%'))
            ->orderByDesc('id')
            ->first();
        if (!$contract) {
            return null;
        }
        $value = $contract->getExtraField($field);
        if (!$value) {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}

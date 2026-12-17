<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Platform\Crm\Models\CrmContactLink;
use Platform\Recruiting\Support\PortalFieldRelevance;
use Platform\Recruiting\Support\TaxAndSvNumber;
use Platform\Recruiting\Traits\ResolvesPublicAddressStyle;
use Symfony\Component\Uid\UuidV7;

/**
 * Mitarbeiter-Entitaet — wird beim Phase-4-Abschluss eines Bewerbers
 * angelegt (Trigger: completion_config['creates_employee_on_completion']).
 *
 * Felder werden bei Anlage 1:1 aus extra_field_values + crm_contact +
 * rec_applicant_legal_statuses gemappt durch CreateEmployeeFromApplicantService.
 * Optionale/leere Felder werden im MA-Portal /mitarbeiter/{token} nachgepflegt.
 *
 * Strikt opt-in via Phase-Config-Flag — Production-Stationen ohne den Flag
 * bleiben unberuehrt.
 */
class RecEmployee extends Model
{
    use ResolvesPublicAddressStyle;

    protected $table = 'rec_employees';

    /**
     * Was AnstellungsRegeln beim letzten Speichern DIESER Instanz an der
     * Schwester-Anstellung geaendert hat (Kundenentscheidung Markus
     * 12.10.2026, E7/E8). Gesetzt vom Beobachter (RecEmployeeExportObserver)
     * nach dem tatsaechlichen Schreiben — damit HR-Akte und Portal den
     * Hinweis aus dem ECHTEN Ergebnis zeigen, nicht aus einer Vorhersage.
     * Kein Attribut, wird nie gespeichert; Leser setzen es vor dem
     * Speichern auf [] (ohne Aenderung feuert kein Ereignis).
     *
     * @var list<array{id:int, company:?string, aenderungen:array<string,array{old:mixed,new:mixed}>}>
     */
    public array $anstellungsFolgen = [];

    protected $fillable = [
        'uuid',
        'team_id',
        'rec_applicant_id',
        'rec_position_id',
        'rec_zas_inbound_file_id',

        'first_name',
        'last_name',
        'birth_name',
        'birth_date',
        'birth_place',
        'birth_country',
        'nationality',
        'identity_card_number',
        'identity_card_valid_until',
        'identity_card_front_file_id',
        'identity_card_back_file_id',
        'selfie_file_id',
        'email',
        'phone',

        'street',
        'house_number',
        'zip',
        'city',
        'country_code',

        'beschaftigungsort',
        'art_der_tatigkeit',
        'umfang_der_tatigkeit',
        'employment_type',

        'iban',
        'bic',
        'bank_institute',
        'steuer_id',
        'sozialversicherungsnummer',

        'gender',
        'marital_status',
        'health_insurance',
        'health_insurance_real',
        'health_insurance_card_file_id',
        'drivers_license_class',
        'has_car',
        'recruited_by_personnel_number',
        'personnel_number',
        'company',
        'cost_center',

        // Iteration 3 — vollstaendiges HR-Field-Set
        'tax_class',
        'zuschlag_manuell',
        'number_of_children',
        'account_holder',
        'religion',
        'school_certificate_valid_until',
        'has_infection_protection_certificate',
        'infection_protection_first_issued_at',
        'infection_protection_instructed_at',
        'infection_protection_valid_until',
        'erstbescheinigung_file_id',
        'shirt_size',
        'pants_size',
        'shoe_size',
        'residence_permit_valid_until',
        'work_permit_valid_until',

        // Arbeitsschutz
        'is_first_aider',
        'is_main_employer', 'other_employer',
        'first_aider_valid_until',
        'first_aider_certificate_file_id',
        'is_safety_officer',

        'is_eu_citizen',
        'nationalpass_file_id',
        'aufenthaltstitel_front_file_id',
        'aufenthaltstitel_back_file_id',
        'visumsblatt_file_id',
        'zusatzblatt_file_id',
        'zusatzblatt_back_file_id',
        'immatrikulation_file_id',
        'schulbescheinigung_file_id',
        'fiktionsbescheinigung_front_file_id',
        'fiktionsbescheinigung_back_file_id',

        'portal_token',
        'portal_verified_at',

        'is_active',
        'is_test',
        'agenda_zugang',
        'employed_since',
        'employment_ended_at',

        // ZAS-Export-Marker
        'zas_initial_exported_at',
        'zas_changed_at',

        // Payroll-Tracking
        'payroll_data_changed_at',
        'payroll_data_changed_fields',

        // Portal-Sperre
        'portal_locked_at',
        'portal_locked_reason',
        'portal_last_seen_at',
        'portal_v2_since',
        // Kurze Tour (11.12.2026) — geschrieben nur ueber den Query-Builder (recruiting:portal-tour, tourGesehen).
        'portal_tour_freigegeben_at',
        'portal_tour_gesehen_at',
        // rec_person_id bewusst NICHT hier (Ruling T3-D, Fixrunde 1 zu Task 3):
        // sonst schreibt jedes $employee->update(['rec_person_id' => ...]) per
        // Eloquent an PersonLinker vorbei — mit vollem Observer-Lauf. Die
        // Personen-Zuordnung wird ausschliesslich von PersonLinker gesetzt,
        // per DB::table(...). "EIN SCHREIBER" ist damit eine Eigenschaft des
        // Modells, nicht nur eine Verabredung.
        // Bis zur Schlussrunde hielt diesen Satz allerdings KEIN Test —
        // rec_person_id eingetragen liess die ganze Suite gruen. Jetzt haelt
        // ihn ein Waechter ueber die GANZE Tabelle:
        // tests/Integration/MassenzuweisungGeschlosseneWeltTest.php. Wer hier
        // eine Spalte ergaenzt oder an der Tabelle eine neue anlegt, muss sie
        // dort einordnen — beschreibbar oder gesperrt mit Grund.

        'created_by_user_id',
    ];

    protected $casts = [
        'birth_date'                => 'date',
        'zuschlag_manuell'          => 'decimal:2',
        'identity_card_valid_until' => 'date',
        'is_eu_citizen'             => 'boolean',
        'is_active'                 => 'boolean',
        'is_test'                   => 'boolean',
        'agenda_zugang'             => 'boolean',
        'has_car'                   => 'boolean',
        'employed_since'            => 'date',
        'employment_ended_at'       => 'datetime',
        'portal_verified_at'        => 'datetime',
        'art_der_tatigkeit'         => 'array',
        'beschaftigungsort'         => 'array',
        // Iteration 3
        'school_certificate_valid_until'        => 'date',
        'has_infection_protection_certificate'  => 'boolean',
        'infection_protection_first_issued_at'  => 'date',
        'infection_protection_instructed_at'    => 'date',
        'infection_protection_valid_until'      => 'date',
        'residence_permit_valid_until'          => 'date',
        'work_permit_valid_until'               => 'date',
        // Arbeitsschutz
        'is_first_aider'                        => 'boolean',
        'is_main_employer'                      => 'boolean',
        'first_aider_valid_until'               => 'date',
        'is_safety_officer'                     => 'boolean',
        'number_of_children'                    => 'integer',
        'pants_size'                            => 'integer',
        'shoe_size'                             => 'integer',
        // ZAS-Export-Marker
        'zas_initial_exported_at'               => 'datetime',
        'zas_changed_at'                        => 'datetime',
        // Payroll-Tracking
        'payroll_data_changed_at'               => 'datetime',
        'payroll_data_changed_fields'           => 'array',
        // Portal-Sperre
        'portal_locked_at'                      => 'datetime',
        'portal_last_seen_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // "Krankenkasse real" ist die Kasse des Menschen — die Knappschaft
        // (Meldestelle eines Minijobs) gehoert dort nie hin, egal ueber
        // welchen Weg sie kommt (Bewerbung, HR-Auswahl, Nachtrag). Leer ist
        // richtig: dann leitet der Export ab oder schickt nichts.
        static::saving(function (self $model) {
            if (\Platform\Recruiting\Support\KrankenkasseReal::istKnappschaft($model->getAttribute('health_insurance_real'))) {
                $model->setAttribute('health_insurance_real', $model->exists ? $model->getRawOriginal('health_insurance_real') : null);
            }
        });

        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                $model->uuid = UuidV7::generate();
            }
            if (empty($model->portal_token)) {
                $model->portal_token = (string) UuidV7::generate();
            }
        });

        // Hauptschalter „Alle Mitarbeiter im neuen Portal“ (17.12.2026): eine neue
        // Anstellung startet sofort im neuen Portal (Anlage aus der Bewerbung und
        // ZAS-Neuanlage). Geschrieben wird im Dienst ueber den Query-Builder; hier
        // wird nur der Wert im Speicher nachgezogen. Als geaendert gilt er danach
        // nicht: Eloquent gleicht nach `created` ohnehin ab (finishSave), das
        // naechste save() schreibt ihn also nicht per Eloquent. Wirft nie.
        static::created(function (self $model) {
            try {
                $seit = app(\Platform\Recruiting\Services\PortalNeuFuerAlle::class)->fuerNeue($model);
                if ($seit !== null) {
                    $model->setAttribute('portal_v2_since', $seit);
                }
            } catch (\Illuminate\Database\DeadlockException $e) {
                throw $e; // die Transaktion des Aufrufers ist verworfen — nie schlucken
            } catch (\Throwable) {
                // die Anlage haengt nie am Portal-Schalter; der Nachzug holt es nach
            }
        });

        // Wer bei uns von Hand wieder aktiviert wird (Schalter „Aktiv“ in der
        // Akte), steht danach nicht mehr auf dem ZAS-Status INAKTIV, sondern
        // auf GO (Kunde 14.10.2026). Sonst zeigte die Akte „aktiv“ + „INAKTIV“
        // zugleich, und der Update-Export (is_active stempelt den Marker)
        // schickte INAKTIV an ZAS. Der ZAS-Import reaktiviert per DB-Update
        // und setzt den Status selbst — er kommt hier nicht vorbei.
        // Liefert ZAS die Person weiter als inaktiv, deaktiviert die naechste
        // Lieferung sie wieder: ZAS bleibt fuehrend.
        static::updated(function (self $model) {
            if (!$model->wasChanged('is_active') || !(bool) $model->is_active) {
                return;
            }
            $model->getConnection()->table('rec_employee_hr_data')
                ->where('rec_employee_id', $model->id)
                ->where('export_status', 'INAKTIV')
                ->update(['export_status' => 'GO', 'updated_at' => now()]);
        });
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(RecApplicant::class, 'rec_applicant_id');
    }

    /**
     * Vertraege DIESER Anstellung — nicht des Bewerbers. Ein Mensch kann zwei
     * Anstellungen haben (RG und MA); die Akte und das Portal lesen hier.
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(RecContract::class, 'rec_employee_id');
    }

    /**
     * Filiale des MA aus der Kostenstelle — Hunderterblock, weil Unternummern
     * mitlaufen (101–103 = DUS & ES, 201–203 = MGL, …). Feld am MA vor Stelle.
     * Gleiche Regel wie die Dispo-Seite (KostenstellenBloecke, „Jobs anbieten“).
     */
    public function dispoFilialNr(): ?int
    {
        $stelle = $this->position?->cost_center;

        return \Platform\Recruiting\Services\Zas\Dispo\Jobs\KostenstellenBloecke::block(
            $this->cost_center !== null ? (string) $this->cost_center : null,
            $stelle !== null ? (string) $stelle : null,
        );
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(RecPosition::class, 'rec_position_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(\Platform\Core\Models\Team::class, 'team_id');
    }

    public function zasInboundFile(): BelongsTo
    {
        return $this->belongsTo(RecZasInboundFile::class, 'rec_zas_inbound_file_id');
    }

    /**
     * ZAS-Bestand: aus einer ZAS-Lieferung entstanden (rec_zas_inbound_file_id
     * wird nur bei der Anlage gesetzt) und keine Bewerbung verknuepft. Diese
     * Mitarbeiter werden in ZAS gepflegt — der Inbound darf ihre Stammdaten
     * ueberschreiben, die HR-Akte weist darauf hin.
     *
     * Mischfaelle (Lieferung + spaeter verknuepfte Bewerbung) zaehlen bewusst
     * NICHT dazu: sie haben unseren Funnel durchlaufen (Entscheidung 23.09.2026).
     */
    public function isZasOwned(): bool
    {
        return $this->rec_zas_inbound_file_id !== null && $this->rec_applicant_id === null;
    }

    /**
     * ZAS-Bestand UND der Import ueberschreibt gerade tatsaechlich
     * (recruiting.zas.inbound_overwrite_zas_owned). Steuert den Hinweis in der
     * HR-Akte — mit Schalter aus waere "wird ueberschrieben" gelogen.
     */
    public function isMaintainedInZas(): bool
    {
        return $this->isZasOwned() && (bool) config('recruiting.zas.inbound_overwrite_zas_owned', true);
    }

    /**
     * Polymorph-Link zu CRM-Contacts — analog RecApplicant. Erlaubt
     * derselbe CRM-Contact mit Bewerber-Row UND Mitarbeiter-Row zu
     * verbinden ohne Schema-Aenderung am CRM-Modul.
     */
    public function crmContactLinks(): MorphMany
    {
        return $this->morphMany(CrmContactLink::class, 'linkable');
    }

    /**
     * HR-only-Daten (separate Entity, 1:1). MA-Portal liest diese
     * Relation NIE — sie ist nur fuer's HR-Backend gedacht. Boolean-
     * Test ueber Authorization-Safety: $employee->toArray() leakt
     * kein HR-Feld weil sie eine Relation sind, kein Direkt-Attribut.
     */
    public function hrData(): HasOne
    {
        return $this->hasOne(RecEmployeeHrData::class, 'rec_employee_id');
    }

    /**
     * Zeitraum-Filter auf das ZAS-Umstellungsdatum GO→MA
     * (rec_employee_hr_data.status_ma_since), beidseitig inklusiv.
     *
     * Leere Grenzen werden ignoriert — so koennen die <input type="date">-Felder
     * der MA-Liste ihre Leerstrings direkt durchreichen. Sobald aber EINE Grenze
     * gesetzt ist, fallen MA ohne Datum heraus: sie stehen nicht auf MA (oder
     * ZAS hat noch nicht geliefert) und gehoeren damit in keinen Zeitraum.
     */
    public function scopeStatusMaSinceBetween(Builder $query, ?string $from, ?string $to): Builder
    {
        $from = ($from === null || $from === '') ? null : $from;
        $to   = ($to === null || $to === '') ? null : $to;

        if ($from === null && $to === null) {
            return $query;
        }

        return $query->whereHas('hrData', function (Builder $hr) use ($from, $to): void {
            $hr->whereNotNull('status_ma_since');
            if ($from !== null) {
                $hr->whereDate('status_ma_since', '>=', $from);
            }
            if ($to !== null) {
                $hr->whereDate('status_ma_since', '<=', $to);
            }
        });
    }

    /**
     * Lazy-Get der hrData-Row mit firstOrCreate-Fallback. Sicherstellung
     * dass die HR-Backend-View nie auf null-hrData stoesst.
     */
    public function ensureHrData(): RecEmployeeHrData
    {
        return $this->hrData()->firstOrCreate(
            ['rec_employee_id' => $this->id],
            ['team_id' => $this->team_id]
        );
    }

    /**
     * Pruefung des Portal-Logins. Erwartet:
     *  - $birthDate als YYYY-MM-DD-String
     *  - $idCardLast4 als 4-stellige Endung der Ausweisnummer
     * Liefert true wenn beide matchen + Employee is_active.
     */
    public function verifyPortalAccess(string $birthDate, string $idCardLast4): bool
    {
        if (!$this->is_active) {
            return false;
        }
        if (!$this->birth_date || !$this->identity_card_number) {
            return false;
        }
        if ($this->birth_date->format('Y-m-d') !== trim($birthDate)) {
            return false;
        }
        $expectedLast4 = substr(preg_replace('/\s+/', '', $this->identity_card_number), -4);
        return strcasecmp($expectedLast4, trim($idCardLast4)) === 0;
    }

    /**
     * Editierbare Feldgruppen fuer das MA-Portal. Strukturierte Pairs
     * [section_label => [field_key => [type, label, lookup?]]].
     *
     * Type-Codes:
     *  - text   → Text-Input
     *  - date   → Date-Picker
     *  - bool   → Ja/Nein-Select
     *  - lookup → Lookup-Dropdown (mit lookup-Name)
     *  - file   → File-Upload
     *
     * BEWUSST AUSGESCHLOSSEN — Login-stabile Felder:
     *  - first_name, last_name (Identitaet → HR-Aenderung in eigener UI)
     *  - birth_date (Login-Faktor 1)
     *  - identity_card_number (Login-Faktor 2 → Aenderung wuerde Aussperren)
     *  - legal-status file_ids (Legal-Status → HR/Schreibtisch). is_eu_citizen steht seit 17.12.2026
     *    im Katalog, aber nur solange es unbeantwortet ist (siehe Gruppe Adresse).
     *  - recruited_by_personnel_number (read-only, einmalig in P3 gesetzt)
     *  - personnel_number (Backoffice-/HR-Feld, ZAS-Personalnummer)
     */
    /**
     * Steuer-ID und SV-Nummer ohne Leerraum speichern (Clara 28.08.2026):
     * mit Leerzeichen kam in Agenda nicht die vollstaendige Nummer an.
     *
     * Als Mutator und nicht an den Aufrufstellen, weil es vier Schreibwege
     * gibt — MA-Portal, HR-Akte, Anlage aus der Bewerbung und ZAS-Import.
     * Alle laufen ueber Eloquent, also greift eine Stelle fuer alle.
     */
    public function setSteuerIdAttribute($value): void
    {
        $this->attributes['steuer_id'] = TaxAndSvNumber::normalize($value);
    }

    public function setSozialversicherungsnummerAttribute($value): void
    {
        $this->attributes['sozialversicherungsnummer'] = TaxAndSvNumber::normalize($value);
    }

    /**
     * Name der Gesellschaft dieser Anstellung fuer die Frage nach dem
     * Hauptarbeitgeber (Markus 12.10.2026, E8: je Anstellung). Label aus
     * recruiting.zas.company_labels ueber VorlagenMerkmale::firma — auch fuer
     * RG, sonst stuende bei zwei Anstellungen zweimal „Rheingedeck" (die
     * MA-Gesellschaft heisst „RheinGedeck Lease | MA …"). Ohne Firma oder
     * ohne Label fuer RG: das gewohnte „Rheingedeck".
     */
    public function hauptarbeitgeberName(): string
    {
        $code = trim((string) ($this->company ?? ''));
        if ($code === '') {
            return 'Rheingedeck';
        }
        // Ohne Config-Bindung (reine Modell-Tests) wie ohne Label.
        $labels = \Illuminate\Container\Container::getInstance()->bound('config')
            ? (array) config('recruiting.zas.company_labels', [])
            : [];
        if ($code === 'RG' && !isset($labels['RG'])) {
            return 'Rheingedeck';
        }

        return \Platform\Recruiting\Support\VorlagenMerkmale::firma($code, $labels);
    }

    public function editableFieldGroups(): array
    {
        $isNonEu = ($this->is_eu_citizen === false);

        $groups = [
            'Kontakt' => [
                'email' => ['type' => 'text', 'label' => 'E-Mail'],
                'phone' => ['type' => 'text', 'label' => 'Telefon'],
            ],
            'Adresse' => [
                'street'       => ['type' => 'text', 'label' => 'Straße'],
                'house_number' => ['type' => 'text', 'label' => 'Hausnummer'],
                'zip'          => ['type' => 'text', 'label' => 'PLZ'],
                'city'         => ['type' => 'text', 'label' => 'Ort'],
                'country_code' => ['type' => 'text', 'label' => 'Land'],
                'birth_country' => ['type' => 'lookup', 'label' => 'Geburtsland', 'lookup' => 'geburtsland'],
                // Staatsangehoerigkeit — eigene Spalte seit 23.09.2026; bis dahin ging
                // das Geburtsland als `Nation` nach ZAS (Clara-Liste, 28.08.).
                'nationality'   => ['type' => 'lookup', 'label' => 'Staatsangehörigkeit', 'lookup' => 'geburtsland'],
            ] + ($this->is_eu_citizen === null ? [
                // EU-Bürger ja/nein — Pflichtangabe, NUR solange die Antwort fehlt (Sebastian 17.12.2026,
                // EuStatusRequiredGuard). An ihr hängen die Folgeaufgaben (Nationalpass, Aufenthaltstitel,
                // Arbeitsgenehmigung bei „nein“). Steht eine Antwort, fällt das Feld aus dem Katalog und ist
                // damit über kein Portal mehr schreibbar — sonst wäre man die Aufgaben mit einem Klick auf
                // „ja“ wieder los. Korrigieren kann HR in der Akte.
                'is_eu_citizen' => ['type' => 'bool', 'label' => 'EU-Bürger (Staatsangehörigkeit eines EU-Landes)?'],
            ] : []),
            'Persoenliches' => [
                // Leer = wie der Nachname, nie "fehlt" (Pilot-Feedback Markus 29.10.2026).
                'birth_name'         => ['type' => 'text', 'label' => 'Geburtsname (nur falls abweichend)', 'leer_ok' => true],
                'birth_place'        => ['type' => 'text', 'label' => 'Geburtsort'],
                'gender'             => ['type' => 'lookup', 'label' => 'Geschlecht', 'lookup' => 'geschlecht'],
                'marital_status'     => ['type' => 'lookup', 'label' => 'Familienstand', 'lookup' => 'familienstand'],
                'employment_type'    => ['type' => 'lookup', 'label' => 'Ich bin', 'lookup' => 'beschaeftigung_art'],
                'religion'           => ['type' => 'lookup', 'label' => 'Religion', 'lookup' => 'religion'],
                'number_of_children' => ['type' => 'text', 'label' => 'Anzahl Kinder'],
            ],
            'Bankdaten' => [
                'iban'           => ['type' => 'text', 'label' => 'IBAN'],
                'bic'            => ['type' => 'text', 'label' => 'BIC'],
                'bank_institute' => ['type' => 'text', 'label' => 'Bank'],
                'account_holder' => ['type' => 'text', 'label' => 'Kontoinhaber'],
            ],
            'Steuer & Versicherung' => [
                'tax_class'                     => ['type' => 'inline_select', 'label' => 'Steuerklasse', 'options' => ['1','2','3','4','5','6']],
                'steuer_id'                     => ['type' => 'text', 'label' => 'Steuer-ID'],
                'sozialversicherungsnummer'     => ['type' => 'text', 'label' => 'Sozialversicherungsnummer'],
                'health_insurance'              => ['type' => 'lookup', 'label' => 'Krankenkasse', 'lookup' => 'krankenkasse'],
                'health_insurance_card_file_id' => ['type' => 'file', 'label' => 'Foto Versichertenkarte'],
            ],
            // Haupt-/Nebenarbeitgeber (Clara-Liste 28.08.2026). Steht direkt
            // hinter Steuer & Versicherung, weil genau dort die Folge sitzt:
            // wer uns als Nebenarbeitgeber hat, wird nach Steuerklasse VI
            // abgerechnet.
            'Arbeitgeber' => [
                // 'live': die Auswahl muss sofort wirken, weil das Feld
                // darunter an ihr haengt. Alle anderen Ja/Nein-Felder bleiben
                // bei der gesammelten Uebertragung.
                'is_main_employer' => [
                    'type'  => 'bool',
                    // Je Anstellung gefragt (Markus 12.10.2026, E8): die
                    // MA-Anstellung nennt ihre eigene Gesellschaft, sonst
                    // stuende dort dieselbe Frage wie bei RG.
                    'label' => 'Ist ' . $this->hauptarbeitgeberName() . ' der Hauptarbeitgeber?',
                    'live'  => true,
                ],
                // Die Beschriftung sagt die Bedingung selbst, damit das Feld
                // unabhaengig vom Kreuz eindeutig ist: es ist AUSSCHLIESSLICH
                // die Antwort auf "wenn nicht wir, wer dann". Bei "ja" leert
                // saveAll() die Spalte (Entscheidung 25.09.2026) — sonst truege
                // sie zwei Bedeutungen und waere nicht auswertbar.
                //
                // required_if: Pflicht nur bei "nein". Unbeantwortet (null)
                // loest nichts aus, der Vergleich in fieldIsRelevant ist strikt.
                'other_employer'   => [
                    'type'        => 'text',
                    'label'       => 'Wer ist es dann?',
                    // Nur sichtbar, solange wir NICHT der Hauptarbeitgeber
                    // sind — wie im Unterschriften-Schritt. Bei "unbeantwortet"
                    // bleibt es sichtbar, sonst saehe man gar nicht, dass nach
                    // einem "nein" noch etwas verlangt wird.
                    'visible_if'  => ['is_main_employer' => false],
                    'required_if' => ['is_main_employer' => false],
                    // Spaltenbreite von rec_employees.other_employer. Der harte
                    // Schutz sitzt im MainEmployerRequiredGuard; das Attribut
                    // hier haelt die Eingabe schon im Browser kurz.
                    'maxlength'   => \Platform\Recruiting\Support\MainEmployerRequiredGuard::MAX_OTHER_EMPLOYER,
                ],
            ],
            'Ausweis' => [
                'identity_card_valid_until'   => ['type' => 'date', 'label' => 'Ausweis gueltig bis'],
                'identity_card_front_file_id' => ['type' => 'file', 'label' => 'Ausweis Vorderseite'],
                'identity_card_back_file_id'  => ['type' => 'file', 'label' => 'Ausweis Rueckseite'],
                'selfie_file_id'              => ['type' => 'file', 'label' => 'Selfie'],
            ],
            'Schul-/Immatrikulationsbescheinigung' => [
                'immatrikulation_file_id'         => ['type' => 'file', 'label' => 'Immatrikulationsbescheinigung'],
                'schulbescheinigung_file_id'      => ['type' => 'file', 'label' => 'Schulbescheinigung'],
                'school_certificate_valid_until'  => ['type' => 'date', 'label' => 'Gültig bis'],
            ],
            // 'upload_if' (nur das neue Portal, PortalShell): solange die
            // Bedingung gilt -- gegen den FORMULARstand, also schon vor dem
            // Speichern --, zeigt das Gruppen-Blatt die Nachweis-Kachel
            // dieses Datei-Felds und fuehrt in dasselbe Nachweis-Blatt wie
            // ueberall. Keine Pflicht: dafuer ist required_if da. Deshalb
            // ist die Ja/Nein-Frage davor 'live'.
            'Gesundheit' => [
                'has_infection_protection_certificate' => [
                    'type'  => 'bool',
                    'label' => 'Infektionsschutzbescheinigung vorhanden?',
                    'live'  => true,
                ],
                'infection_protection_first_issued_at' => ['type' => 'date', 'label' => 'Erstbescheinigung am'],
                // Freiwillig wie im alten Portal (Entscheidung 13.10.2026).
                'erstbescheinigung_file_id'            => [
                    'type'      => 'file',
                    'label'     => 'Erstbescheinigung (Datei)',
                    'upload_if' => ['has_infection_protection_certificate' => true],
                ],
            ],
            'Arbeitsschutz' => [
                'is_first_aider' => [
                    'type'  => 'bool',
                    'label' => 'Ersthelfer (gültiger Erste-Hilfe-Schein)',
                    'live'  => true,
                ],
                // required_if: erst Pflicht, wenn oben "Ja" steht. Bei "Nein"
                // oder unbeantwortet werden die beiden nicht als fehlend
                // gemeldet — sonst haette jeder Nicht-Ersthelfer dauerhaft
                // zwei rote Felder im Portal ("bei nein passiert nichts").
                'first_aider_valid_until' => [
                    'type'        => 'date',
                    'label'       => 'Ersthelfer-Schein gueltig bis',
                    'required_if' => ['is_first_aider' => true],
                ],
                'first_aider_certificate_file_id' => [
                    'type'        => 'file',
                    'label'       => 'Ersthelfer-Schein (Datei)',
                    'required_if' => ['is_first_aider' => true],
                    'upload_if'   => ['is_first_aider' => true],
                ],
            ],
            'Arbeitskleidung' => [
                'shirt_size' => ['type' => 'inline_select', 'label' => 'Hemd / Bluse', 'options' => ['S','M','L','XL']],
                'pants_size' => ['type' => 'text', 'label' => 'Hosengröße (Zahl)'],
                'shoe_size'  => ['type' => 'text', 'label' => 'Schuhgröße (Zahl)'],
            ],
            'Sonstiges' => [
                'drivers_license_class' => ['type' => 'text', 'label' => 'Führerschein-Klasse'],
                'has_car'               => ['type' => 'bool', 'label' => 'PKW vorhanden'],
            ],
        ];

        // Bescheinigung passend zum Beschaeftigungsstatus: Schueler sehen die
        // Schulbescheinigung, Studenten die Immatrikulation, alle anderen
        // (und leerer Typ) keine Sektion. Gilt nur fuers MA-Portal — die
        // HR-Ansicht (Employees/Show) pflegt eine eigene, ungegatete Liste.
        $groups['Schul-/Immatrikulationsbescheinigung'] = array_intersect_key(
            $groups['Schul-/Immatrikulationsbescheinigung'],
            array_flip(\Platform\Recruiting\Support\SchoolCertificateFields::forEmploymentType($this->employment_type)),
        );
        if ($groups['Schul-/Immatrikulationsbescheinigung'] === []) {
            unset($groups['Schul-/Immatrikulationsbescheinigung']);
        }

        // Non-EU-Sektion nur bei is_eu_citizen=false aufgenommen
        if ($isNonEu) {
            $groups['Aufenthalt (Non-EU)'] = [
                'residence_permit_valid_until' => ['type' => 'date', 'label' => 'Aufenthaltserlaubnis bis'],
                'work_permit_valid_until'      => ['type' => 'date', 'label' => 'Arbeitsgenehmigung bis'],
            ];
        }

        return $groups;
    }

    /**
     * Flat-Liste aller editierbaren Felder [field_key => meta-array] —
     * fuer Whitelist-Checks im saveField()-Pfad und fuer's Render.
     */
    public function editableFieldsFlat(): array
    {
        $flat = [];
        foreach ($this->editableFieldGroups() as $group => $fields) {
            foreach ($fields as $key => $meta) {
                $flat[$key] = $meta;
            }
        }
        return $flat;
    }

    /**
     * Liste der Felder die aktuell leer sind — fuer "fehlt noch"-Highlight
     * im Portal-Dashboard. Filtert auf editierbare Felder.
     */
    public function missingFields(): array
    {
        $missing = [];
        foreach ($this->editableFieldsFlat() as $field => $meta) {
            if (!$this->fieldIsRelevant($meta)) {
                continue;
            }
            $value = $this->getAttribute($field);
            if (($value === null || $value === '' || $value === []) && !PortalFieldRelevance::leerErlaubt($meta)) {
                $missing[$field] = $meta['label'];
            }
        }
        return $missing;
    }

    /**
     * Bedingte Pflicht: ein Feld mit 'required_if' => [feld => wert] zaehlt
     * nur dann als ausfuellpflichtig, wenn alle genannten Bedingungen am
     * Datensatz erfuellt sind. Felder ohne 'required_if' sind immer relevant.
     *
     * Strikter Vergleich, bewusst: is_first_aider ist als boolean gecastet
     * und dreiwertig (true/false/null). Ein lockerer Vergleich wuerde
     * "unbeantwortet" (null) mit "Nein" (false) verwechseln.
     *
     * Delegiert an PortalFieldRelevance (Task 2, R28) — geteilte Regel mit
     * dem Vollstaendigkeitsring. Der Rumpf holt nur die gecasteten Attribute,
     * die required_if ueberhaupt nennt; die Auswertung selbst passiert dort.
     */
    public function fieldIsRelevant(array $meta): bool
    {
        $werte = [];
        foreach (array_keys($meta['required_if'] ?? []) as $feld) {
            $werte[$feld] = $this->getAttribute($feld);
        }

        return PortalFieldRelevance::istRelevant($meta, $werte);
    }

    /**
     * Read-only-Felder die im Portal angezeigt (nicht editiert) werden
     * koennen. Returnt nur Felder mit Wert — leere werden ausgeblendet.
     *
     * Felder die HIER stehen sind im Portal sichtbar aber nicht editierbar:
     *  - identity_card_number: Login-Faktor 2 → Aenderung wuerde MA aussperren
     *  - recruited_by_personnel_number: einmalig bei Bewerbung gesetzt
     */
    public function readOnlyDisplayFields(): array
    {
        $candidates = [
            'identity_card_number'           => 'Ausweisnummer',
            'recruited_by_personnel_number'  => 'Geworben von (Personalnummer)',
        ];
        $out = [];
        foreach ($candidates as $field => $label) {
            $value = $this->getAttribute($field);
            if ($value !== null && $value !== '') {
                $out[$field] = ['label' => $label, 'value' => $value];
            }
        }
        return $out;
    }

    /**
     * Schickt das WhatsApp-"Mitarbeiter-Portal aktivieren"-Template an
     * den frisch angelegten Mitarbeiter — analog zu
     * RecApplicant::sendContractPortalNotification aber:
     *
     *  - Nutzt eigene Settings (employee_portal_wa_template_id +
     *    employee_portal_wa_account_id) damit HR eigenes Wording
     *    konfigurieren kann ("Willkommen im Team — ...")
     *  - Uebergibt den portal_token als URL-Button-Parameter, der zur
     *    Mitarbeiter-Portal-Route /mitarbeiter/{token} fuehrt
     *  - Telefonnummer kommt aus crmContactLinks-Mirror, die der
     *    CreateEmployeeFromApplicantService beim MA-Anlegen dupliziert hat
     *
     * Wird automatisch aufgerufen am Ende von
     * CreateEmployeeFromApplicantService::createOrUpdate(). Idempotenz:
     * wird beim Service nur einmal pro Anlage getriggert (Service ist
     * selber idempotent), HR kann via Re-Send-Button im UI nachsenden.
     *
     * @return array{ok: bool, message: ?string}
     */
    public function sendPortalNotification(): array
    {
        try {
            $this->loadMissing(['crmContactLinks.contact.phoneNumbers', 'applicant.contracts.contractTemplate']);

            $teamSettings = \Platform\Recruiting\Models\RecApplicantSettings::getOrCreateForTeam($this->team_id);
            $templateId = $teamSettings->getSetting('employee_portal_wa_template_id');
            $accountId  = $teamSettings->getSetting('employee_portal_wa_account_id');

            if (!$templateId) {
                return ['ok' => false, 'message' => 'Kein employee_portal_wa_template_id-Setting konfiguriert.'];
            }

            if (!class_exists(\Platform\Integrations\Models\IntegrationsWhatsAppTemplate::class)) {
                return ['ok' => false, 'message' => 'WhatsApp-Integrations-Modul nicht verfuegbar.'];
            }

            $template = \Platform\Integrations\Models\IntegrationsWhatsAppTemplate::find($templateId);
            if (!$template || $template->status !== 'APPROVED') {
                return ['ok' => false, 'message' => 'Template nicht gefunden oder nicht genehmigt.'];
            }

            if (!$accountId) {
                $accountId = $template->whatsapp_account_id;
            }

            if (!$accountId || !class_exists(\Platform\Integrations\Models\IntegrationsWhatsAppAccount::class)) {
                return ['ok' => false, 'message' => 'Kein WhatsApp-Account konfiguriert.'];
            }

            $account = \Platform\Integrations\Models\IntegrationsWhatsAppAccount::find($accountId);
            if (!$account || !$account->active) {
                return ['ok' => false, 'message' => 'WhatsApp-Account nicht aktiv.'];
            }

            $channel = \Platform\Crm\Models\CommsChannel::where('type', 'whatsapp')
                ->where('is_active', true)
                ->where('sender_identifier', $account->phone_number)
                ->first();

            if (!$channel) {
                return ['ok' => false, 'message' => 'Kein aktiver WhatsApp-Kanal fuer den Account.'];
            }

            $phoneNumber = null;
            foreach ($this->crmContactLinks as $link) {
                $contact = $link->contact;
                if (!$contact) continue;
                $phoneNumber = $contact->phoneNumbers
                    ->where('is_active', true)
                    ->where('is_primary', true)
                    ->whereNotNull('international')
                    ->first();
                if (!$phoneNumber) {
                    $phoneNumber = $contact->phoneNumbers
                        ->where('is_active', true)
                        ->whereNotNull('international')
                        ->first();
                }
                if ($phoneNumber) break;
            }

            if (!$phoneNumber) {
                return ['ok' => false, 'message' => 'Keine Telefonnummer am CRM-Kontakt.'];
            }

            $employeeName = trim(($this->first_name ?? '') . ' ' . ($this->last_name ?? '')) ?: 'Mitarbeiter/in';
            $portalUrl    = route('recruiting.public.employee-portal', ['token' => $this->portal_token]);

            $variableValues = [
                'employee_name' => $this->first_name ?? $employeeName,
                'candidate_name' => $this->first_name ?? $employeeName,
                'name'           => $this->first_name ?? $employeeName,
                'vorname'        => $this->first_name ?? $employeeName,
                'portal_link'    => $portalUrl,
                'token'          => $this->portal_token,
            ];

            // Body-Param-Mapping — wir benutzen den gleichen Mechanismus
            // wie sendContractPortalNotification (positional + named).
            $autoMapDefaults = ['employee_name', 'portal_link'];
            $components = [];
            $bodyParams = [];
            foreach ($template->components ?? [] as $component) {
                if (($component['type'] ?? '') !== 'BODY') continue;
                preg_match_all('/\{\{(\w+)\}\}/', $component['text'] ?? '', $matches);
                $examplesByName = [];
                foreach ($component['example']['body_text_named_params'] ?? [] as $np) {
                    $examplesByName[$np['param_name']] = $np['example'] ?? '';
                }
                $positionalExamples = $component['example']['body_text'][0] ?? [];
                foreach ($matches[1] as $i => $paramName) {
                    $bodyParams[] = [
                        'name'    => $paramName,
                        'example' => $examplesByName[$paramName] ?? $positionalExamples[$i] ?? '',
                        'index'   => $i,
                    ];
                }
            }

            if (!empty($bodyParams)) {
                $bodyParameters = [];
                foreach ($bodyParams as $param) {
                    $sourceKey = $autoMapDefaults[$param['index']] ?? null;
                    $value = $sourceKey ? ($variableValues[$sourceKey] ?? '') : '';
                    if ($value === '') {
                        $value = $variableValues[strtolower($param['name'])] ?? $param['example'] ?? '';
                    }
                    $entry = ['type' => 'text', 'text' => (string) $value];
                    if (!is_numeric($param['name'])) {
                        $entry['parameter_name'] = $param['name'];
                    }
                    $bodyParameters[] = $entry;
                }
                $components[] = ['type' => 'body', 'parameters' => $bodyParameters];
            }

            $hasUrlButton = collect($template->components ?? [])
                ->where('type', 'BUTTONS')
                ->flatMap(fn ($c) => $c['buttons'] ?? [])
                ->contains('type', 'URL');

            if ($hasUrlButton) {
                $components[] = [
                    'type'       => 'button',
                    'sub_type'   => 'url',
                    'index'      => 0,
                    'parameters' => [['type' => 'text', 'text' => $this->portal_token]],
                ];
            }

            $service = app(\Platform\Crm\Services\Comms\WhatsAppMetaService::class);
            $message = $service->sendTemplate(
                channel:      $channel,
                to:           $phoneNumber->international,
                templateName: $template->name,
                components:   $components,
                languageCode: $template->language,
            );

            if ($thread = $message->thread ?? null) {
                $thread->addContext($this->getMorphClass(), $this->id, 'employee_portal_send');
            }

            // AutoPilot-Log am rec_applicant_id (RecAutoPilotLog FK).
            if ($this->rec_applicant_id) {
                try {
                    RecAutoPilotLog::create([
                        'rec_applicant_id' => $this->rec_applicant_id,
                        'type'             => 'employee_portal_sent',
                        'summary'          => "MA-Portal-Link per WhatsApp an {$phoneNumber->international} gesendet (Employee #{$this->id}).",
                    ]);
                } catch (\Throwable) {}
            }

            return ['ok' => true, 'message' => "An {$phoneNumber->international} gesendet."];
        } catch (\Throwable $e) {
            if ($this->rec_applicant_id) {
                try {
                    RecAutoPilotLog::create([
                        'rec_applicant_id' => $this->rec_applicant_id,
                        'type'             => 'error',
                        'summary'          => 'MA-Portal WA-Fehler: ' . $e->getMessage(),
                    ]);
                } catch (\Throwable) {}
            }
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}

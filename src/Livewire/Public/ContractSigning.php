<?php

namespace Platform\Recruiting\Livewire\Public;

use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Platform\Core\Models\CorePublicFormLink;
use Platform\Recruiting\Models\RecContract;
use Platform\Recruiting\Support\ContractDeclarationPlaceholders;
use Platform\Recruiting\Support\ContractPreSigningType;
use Platform\Recruiting\Support\EmployerDeclaration;
use Platform\Recruiting\Support\ResttagePlaceholder;

class ContractSigning extends Component
{
    #[Locked]
    public int $step = 1;

    public string $state = 'loading';

    #[Locked]
    public ?int $contractId = null;

    #[Locked]
    public string $contractContent = '';

    public string $contractTemplateName = '';

    #[Locked]
    public bool $requiresPreSigningStep = true;

    /**
     * 'par1516' | 'resttage' | null — welcher Vorschalt-Schritt gilt.
     *
     * NUR fuer die Darstellung. sign() leitet den Typ serverseitig neu aus
     * dem geladenen Vertrag ab und benutzt ausschliesslich diese lokale
     * Variable — sonst koennte ein Client den Typ auf null setzen und damit
     * an Validierung und Guard vorbeilaufen.
     */
    #[Locked]
    public ?string $preSigningType = null;

    /**
     * Restliche genehmigungsfreie Tage im laufenden Kalenderjahr (AT-140).
     *
     * Bewusst ?string und nicht ?int: Livewire kann ein geleertes
     * Zahlenfeld ('') nicht in ein typisiertes int-Property hydrieren.
     * Validierung prueft 'integer', gecastet wird bei Benutzung.
     */
    public ?string $resttage = null;

    /** Im angezeigten Text steht noch ein unaufgeloester {{...}}-Platzhalter. */
    #[Locked]
    public bool $contentIncomplete = false;

    public bool $par15HasPrevious = false;
    public array $par15Entries = [];

    public bool $par16WasJobseeking = false;
    public array $par16Entries = [];

    /**
     * Arbeitgeber-Erklaerung (Markus 24.09.2026): 'haupt' | 'neben'.
     *
     * Bewusst NICHT #[Locked] — der Bewerber waehlt sie ja. mount() belegt
     * sie bei Schuelern und Studenten vor; wer einen anderen Hauptarbeitgeber
     * hat (Werkstudent, dualer Student), stellt um.
     */
    public ?string $employerRole = null;

    /**
     * Weiterer Arbeitgeber. Pflicht nur bei 'neben' — wer uns als
     * Hauptarbeitgeber angibt, darf trotzdem nebenher woanders arbeiten.
     * Genau dieser Fall geht in Markus' Zwei-Wege-Auswahl sonst verloren.
     */
    public ?string $employerOther = null;

    /**
     * Gesellschaft des Vertrags fuer die Arbeitgeber-Erklaerung (Markus
     * 12.10.2026, E8: Hauptarbeitgeber je Anstellung). Vorher stand dort fest
     * „RheinGedeck" — bei einem MA-Vertrag einer Person mit zwei Anstellungen
     * falsch. Nur Anzeige, vom Server gesetzt.
     */
    #[Locked]
    public string $arbeitgeberName = 'RheinGedeck';

    public ?string $signatureData = null;

    /** URL zurück ins Bewerber-Portal mit allen Verträgen — nach Signieren angezeigt */
    public ?string $portalUrl = null;

    public bool $duzen = false;

    public function mount(string $token): void
    {
        $link = CorePublicFormLink::where('token', $token)->first();

        if (! $link) {
            $this->state = 'invalid';
            return;
        }

        if (! $link->isValid()) {
            $this->state = 'expired';
            return;
        }

        $contract = $link->linkable;

        if (! $contract instanceof RecContract) {
            $this->state = 'invalid';
            return;
        }

        $this->duzen = $contract->applicant?->usesInformalAddress()
            ?? $contract->employee?->usesInformalAddress()
            ?? false;

        if ($contract->status === 'completed' || $contract->signed_at) {
            $this->state = 'already_signed';
            $this->portalUrl = $this->buildPortalUrl($contract);
            return;
        }

        if ($contract->status !== 'sent') {
            $this->state = 'invalid';
            return;
        }

        $this->contractId = $contract->id;
        $this->contractContent = $contract->personalized_content ?? '';
        $this->contractTemplateName = $contract->contractTemplate?->name ?? 'Vertrag';
        $firma = \Platform\Recruiting\Support\VorlagenMerkmale::firma($contract->contractTemplate?->company);
        $this->arbeitgeberName = $firma !== '' ? $firma : 'RheinGedeck';

        // Arbeitsvertraege (AV-*) fragen §15/§16 ab, die 140-Tage-Erklaerung
        // (AT-140) das Rest-Kontingent. IFSG und alles andere geht direkt
        // zu Ansicht und Unterschrift.
        $code = $contract->contractTemplate?->code;

        $this->preSigningType = ContractPreSigningType::forCode($code);
        $this->requiresPreSigningStep = $this->preSigningType !== null;
        $this->step = $this->requiresPreSigningStep ? 1 : 2;

        // Vollstaendigkeits-Guard nur fuer Zusatzvertraege (AT-*).
        //
        // Deckt insbesondere den Tippfehler-Fall ab: eine Vorlage "AT-0140"
        // steht nicht in RESTTAGE_CODES, bekommt also keinen Vorschalt-Schritt
        // und landet direkt in Schritt 2 — mit sichtbarem {{resttage}}.
        //
        // Bewusst NICHT an !requiresPreSigningStep gehaengt: das wuerde die
        // 203 IFSG-Vertraege mit einbeziehen, ohne dass das engere AT-Muster
        // einen Fall verliert. Kein Blast Radius auf den Bestand.
        //
        // Fuer AT-140 selbst ist der Wert hier true (der Platzhalter steht ja
        // noch) und wird in nextStep() nach der Ersetzung neu bewertet; die
        // Blade nutzt ihn ausschliesslich in Schritt 2.
        if ($code !== null && str_starts_with($code, 'AT-')) {
            $this->contentIncomplete = ResttagePlaceholder::hasUnresolvedPlaceholder($this->contractContent);
        }
        // Erklaerungs-Platzhalter ohne Vorschalt-Schritt (Code ohne „AV-“): die
        // Antworten werden nie abgefragt — gleich als unvollstaendig zeigen,
        // statt den Mitarbeiter bis zur abgelehnten Unterschrift laufen zu lassen.
        if (!$this->requiresPreSigningStep && ContractDeclarationPlaceholders::offen($this->contractContent)) {
            $this->contentIncomplete = true;
        }

        // Startwerte der Arbeitgeber-Auswahl (Markus 24.09.2026). Eine
        // bereits gegebene Antwort gewinnt vor der Vorbelegung aus "Ich bin" —
        // sonst waere die Neuausstellung eines Vertrags ein stiller
        // Datenverlust (siehe EmployerDeclaration::initialRole).
        if ($this->preSigningType === ContractPreSigningType::PAR_15_16) {
            $this->prefillEmployerDeclaration($contract);
        }

        $this->state = 'form';
    }

    /**
     * Startwerte fuer Auswahl und Namensfeld.
     *
     * Defensiv gelesen: ein Fehler beim Auflesen darf die Unterschriftsseite
     * nicht lahmlegen — dann gibt es eben keine Vorbelegung und der Bewerber
     * waehlt selbst.
     */
    private function prefillEmployerDeclaration(RecContract $contract): void
    {
        try {
            $applicant = $contract->applicant;
            $employee = $contract->anstellung();
            if (!$applicant && !$employee) {
                return;
            }

            $this->employerRole = EmployerDeclaration::initialRole(
                $employee?->is_main_employer,
                $applicant ? $this->applicantEmploymentType($applicant) : null,
            );
            // Auch den Namen vorbelegen: ohne ihn wuerde ein Durchklicken
            // einen vorhandenen Eintrag leeren — toEmployeeAttributes liefert
            // other_employer bewusst auch dann, wenn das Feld leer ist.
            $this->employerOther = $employee?->other_employer;
        } catch (\Throwable) {
            // Keine Vorbelegung, aber die Seite laedt.
        }
    }

    /** Feld "Ich bin" des Bewerbers, oder null wenn nicht lesbar. */
    private function applicantEmploymentType(\Platform\Recruiting\Models\RecApplicant $applicant): ?string
    {
        try {
            $values = app(\Platform\Recruiting\Services\CreateEmployeeFromApplicantService::class)
                ->collectExtraFieldValuesByName($applicant);
        } catch (\Throwable) {
            return null;
        }

        return $values['ich_bin'] ?? null;
    }

    public function addPar15Entry(): void
    {
        $this->par15Entries[] = ['beginn' => '', 'ende' => '', 'arbeitgeber' => '', 'tage' => ''];
    }

    public function removePar15Entry(int $index): void
    {
        unset($this->par15Entries[$index]);
        $this->par15Entries = array_values($this->par15Entries);
    }

    public function addPar16Entry(): void
    {
        $this->par16Entries[] = ['beginn' => '', 'ende' => '', 'arbeitsagentur' => ''];
    }

    public function removePar16Entry(int $index): void
    {
        unset($this->par16Entries[$index]);
        $this->par16Entries = array_values($this->par16Entries);
    }

    /**
     * MA-Vertrag (Markus 2026): traegt die Vorlage {{erklaerung_kurzfristig}} /
     * {{erklaerung_beschaeftigungslos}}, sieht der Mitarbeiter in Schritt 2 seine
     * Antworten schon an § 8 / § 16 — dasselbe Dokument, das er unterschreibt.
     * Immer vom DB-Stand aus, damit „Zurueck“ mit geaenderter Antwort neu greift.
     * Ohne Platzhalter (RG) bleibt die Anzeige wie bisher.
     */
    private function erklaerungenInVorschau(): void
    {
        $basis = RecContract::find($this->contractId)?->personalized_content ?? '';
        if (!ContractDeclarationPlaceholders::vorhanden($basis)) {
            return;
        }
        $this->contractContent = RecContract::embedPreSigningData($basis, [
            'par15_has_previous' => $this->par15HasPrevious,
            'par15_entries' => $this->par15HasPrevious ? $this->par15Entries : [],
            'par16_was_jobseeking' => $this->par16WasJobseeking,
            'par16_entries' => $this->par16WasJobseeking ? $this->par16Entries : [],
        ]);
    }

    public function nextStep(): void
    {
        if ($this->step === 1) {
            $this->validatePreSigningData();

            // Der Bewerber soll in Schritt 2 das fertige Dokument sehen,
            // das er unterschreibt — inklusive seiner Zahl. Immer vom
            // DB-Stand aus ersetzen, damit ein "Zurueck" mit korrigierter
            // Eingabe sauber neu greift.
            if ($this->preSigningType === ContractPreSigningType::PAR_15_16) {
                $this->erklaerungenInVorschau();
            }

            if ($this->preSigningType === ContractPreSigningType::RESTTAGE) {
                $contract = RecContract::find($this->contractId);
                $this->contractContent = ResttagePlaceholder::fill(
                    $contract?->personalized_content ?? '',
                    (int) $this->resttage
                );
                $this->contentIncomplete = ResttagePlaceholder::hasUnresolvedPlaceholder($this->contractContent);

                if ($this->contentIncomplete) {
                    Log::warning('[ContractSigning] Unaufgeloester Platzhalter nach Resttage-Ersetzung', [
                        'contract_id' => $this->contractId,
                    ]);
                }
            }
        }

        $this->step++;
    }

    public function previousStep(): void
    {
        if ($this->step > 1) {
            $this->step--;
        }
    }

    public function sign(): void
    {
        // Reihenfolge bewusst: Vertrag VOR der Validierung laden, weil die
        // Validierungsregeln vom serverseitig abgeleiteten Typ abhaengen.
        $contract = RecContract::find($this->contractId);

        if (! $contract || $contract->status !== 'sent') {
            $this->state = 'invalid';
            return;
        }

        // Code UND Typ serverseitig aus dem frisch geladenen Vertrag ableiten.
        // Ab hier ausschliesslich diese lokalen Variablen benutzen — nie
        // $this->preSigningType. Sonst koennte ein Client den Typ auf null
        // setzen: dann griffe der else-Zweig, {{resttage}} liefe unersetzt
        // durch, und der Guard wuerde uebersprungen.
        $code = $contract->contractTemplate?->code;
        $type = ContractPreSigningType::forCode($code);

        $rules = ['signatureData' => 'required'];
        $messages = [
            'signatureData.required' => $this->duzen
                ? 'Bitte unterschreibe den Vertrag.'
                : 'Bitte unterschreiben Sie den Vertrag.',
        ];

        // Auch hier validieren, nicht nur in nextStep(): sign() ist direkt
        // aufrufbar, Schritt 1 also ueberspringbar. Ohne diese Regel landete
        // still eine 0 im unterschriebenen Dokument — und der Platzhalter-
        // Guard merkt das nicht, weil "noch 0 Tage" vollstaendig aussieht.
        if ($type === ContractPreSigningType::RESTTAGE) {
            $rules = array_merge($rules, $this->resttageRules());
            $messages = array_merge($messages, $this->resttageMessages());
        }

        // Auch hier pruefen, nicht nur in nextStep(): sign() ist direkt
        // aufrufbar, Schritt 1 also ueberspringbar.
        if ($type === ContractPreSigningType::PAR_15_16) {
            $rules = array_merge($rules, EmployerDeclaration::rules());
            $messages = array_merge($messages, EmployerDeclaration::messages($this->duzen));

            // Und die §15/§16-Zeilen, nicht nur die Arbeitgeber-Erklaerung.
            // Ohne sie koennte eine manipulierte Eingabe negative oder
            // unsinnige Tageszahlen in pre_signing_data legen — und daraus
            // wird "Tage erlaubt" gerechnet.
            [$par1516Rules, $par1516Messages] = $this->par1516Rules();
            $rules = array_merge($rules, $par1516Rules);
            $messages = array_merge($messages, $par1516Messages);
        }

        $this->validate($rules, $messages);

        if ($type === ContractPreSigningType::PAR_15_16) {
            $preSigningData = [
                'par15_has_previous' => $this->par15HasPrevious,
                'par15_entries' => $this->par15HasPrevious ? $this->par15Entries : [],
                'par16_was_jobseeking' => $this->par16WasJobseeking,
                'par16_entries' => $this->par16WasJobseeking ? $this->par16Entries : [],
                // Arbeitgeber-Erklaerung: wird MITGESPEICHERT, aber NICHT ins
                // Dokument gerendert (Entscheidung 25.09.2026).
                // embedPreSigningData liest diese Schluessel nicht — festgenagelt
                // in ContractDocumentUntouchedTest.
                EmployerDeclaration::KEY_ROLE  => $this->employerRole,
                EmployerDeclaration::KEY_OTHER => $this->employerOther,
            ];
            $personalizedContent = RecContract::embedPreSigningData(
                $contract->personalized_content ?? '',
                $preSigningData
            );
        } elseif ($type === ContractPreSigningType::RESTTAGE) {
            // Die Zahl wandert fest ins Dokument UND strukturiert in
            // pre_signing_data — letzteres traegt den Typ, damit eine
            // spaetere Re-Personalisierung sie wieder einsetzen kann.
            $preSigningData = [
                'type'     => ResttagePlaceholder::TYPE,
                'resttage' => (int) $this->resttage,
            ];
            $personalizedContent = RecContract::embedPreSigningData(
                $contract->personalized_content ?? '',
                $preSigningData
            );
        } else {
            $preSigningData = null;
            $personalizedContent = $contract->personalized_content ?? '';
        }

        // Harter Guard: ein unterschriebenes Dokument ist ein Archivstueck.
        // Bleibt ein Platzhalter stehen, wird NICHT gespeichert — die
        // Signatur wuerde sich sonst dauerhaft auf einen kaputten Text
        // beziehen. Nur fuer Zusatzvertraege (AT-*), damit Bestandsvertraege
        // mit womoeglich vorhandenen geschweiften Klammern nicht blockiert
        // werden.
        //
        // GLEICHES PRAEDIKAT WIE mount() — sonst ist der Tippfehler-Fall nur
        // in der UI geschuetzt: Eine Vorlage "AT-0140" liefert $type === null,
        // damit griffe ein Guard auf RESTTAGE nicht, {{resttage}} liefe durch
        // den else-Zweig unersetzt ins Dokument, und sign() ist direkt
        // aufrufbar. #[Locked] auf contentIncomplete hilft hier nicht, weil
        // sign() das Flag gar nicht liest.
        //
        // WICHTIG: Hier NICHT $this->contentIncomplete setzen. Die Meldung
        // haengt per addError an x-ui-input-signature, und dieses Feld wird
        // in der Blade nur im @else-Zweig von $contentIncomplete gerendert.
        // Setzt man das Flag, verschwindet das Feld, an dem die Meldung
        // haengt — und der Bewerber sieht gar nichts.
        // Dasselbe fuer die Erklaerungs-Platzhalter (MA-Vertrag, Review 27.10.):
        // unabhaengig vom Code — ein Code ohne „AV-“ oder ein zerstueckelter
        // Platzhalter liesse sonst „{{erklaerung_…}}“ im unterschriebenen Dokument.
        if (($code !== null && str_starts_with($code, 'AT-')
            && ResttagePlaceholder::hasUnresolvedPlaceholder($personalizedContent))
            || ContractDeclarationPlaceholders::offen($personalizedContent)) {
            Log::error('[ContractSigning] Signieren abgebrochen — unaufgeloester Platzhalter', [
                'contract_id' => $contract->id,
            ]);
            $this->addError('signatureData', $this->duzen
                ? 'Dieses Dokument ist noch nicht vollständig. Bitte melde dich bei uns.'
                : 'Dieses Dokument ist noch nicht vollständig. Bitte melden Sie sich bei uns.');
            return;
        }

        $contract->update([
            'pre_signing_data' => $preSigningData,
            'personalized_content' => $personalizedContent,
            'signature_data' => $this->signatureData,
            'signed_at' => now(),
            'completed_at' => now(),
            'status' => 'completed',
        ]);

        // Erklaerung auf den Mitarbeiter uebernehmen, falls es ihn schon
        // gibt. Sonst holt CreateEmployeeFromApplicantService sie bei der
        // Anlage nach (SignedEmployerDeclaration) — je nach Reihenfolge von
        // Vertragsunterschrift und Phasenabschluss greift mal der eine, mal
        // der andere Weg.
        if ($type === ContractPreSigningType::PAR_15_16) {
            // Zwei fachlich unabhaengige Erklaerungen, zwei Aufrufe. Vorher
            // hing der Startwert hinter den Waechtern der Arbeitgeber-
            // Erklaerung: fehlte die Rolle, wurde auch das Tagekonto nicht
            // gesetzt, obwohl die §15-Angaben vorlagen — still, ohne Log.
            $this->applyEmployerDeclaration($contract, $preSigningData ?? []);
            $this->applyDayBudget($contract, $preSigningData ?? []);
        }

        $this->portalUrl = $this->buildPortalUrl($contract);
        $this->state = 'already_signed';
    }

    /**
     * Darf die Unterschrift NIE kippen: der Vertrag ist zu diesem Zeitpunkt
     * bereits gespeichert. Scheitert die Uebernahme, bleibt die Erklaerung im
     * Vertrag stehen und das Portal fragt die Angabe ohnehin als Pflichtfeld
     * ab (MainEmployerRequiredGuard).
     */
    private function applyEmployerDeclaration(RecContract $contract, array $preSigningData): void
    {
        try {
            $attributes = EmployerDeclaration::toEmployeeAttributes($preSigningData);
            if ($attributes === []) {
                return;
            }

            $employee = $contract->anstellung();
            if (!$employee) {
                return;
            }

            \Platform\Recruiting\Services\AktenVerlauf::als(\Platform\Recruiting\Services\AktenVerlauf::PORTAL, fn () => $employee->update($attributes), 'Erklärung beim Vertrag');
        } catch (\Throwable $e) {
            Log::warning('[ContractSigning] Arbeitgeber-Erklaerung nicht uebernommen', [
                'contract_id' => $contract->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * "Tage erlaubt" — Startwert des Tagekontos aus der §15-Erklaerung
     * (Markus 24.09.2026). Geht in die HR-Daten, nicht auf den Mitarbeiter:
     * das Portal sieht diese Tabelle nie.
     *
     * NUR WENN NOCH LEER. Es ist ein Anfangsbestand; ist er einmal gesetzt
     * und an ZAS uebergeben, zaehlt ZAS davon herunter. Eine
     * Vertragsneuausstellung darf ihn nicht zuruecksetzen — sonst faengt das
     * Konto von vorn an, obwohl zwischendurch gearbeitet wurde.
     *
     * Existiert der Mitarbeiter hier noch nicht, holt
     * CreateEmployeeFromApplicantService den Wert bei der Anlage nach.
     */
    private function applyDayBudget(RecContract $contract, array $preSigningData): void
    {
        try {
            $employee = $contract->anstellung();
            if (!$employee) {
                // Existiert der Mitarbeiter noch nicht, holt
                // CreateEmployeeFromApplicantService den Wert bei der Anlage nach.
                return;
            }

            // Erst rechnen, dann schreiben: ensureHrData() und
            // getOrCreateForTeam() sind beide firstOrCreate. Sie vor der
            // Pruefung aufzurufen hiesse, aus einer oeffentlichen,
            // unangemeldeten Route Zeilen anzulegen — auch dann, wenn es gar
            // nichts zu rechnen gibt.
            if (!array_key_exists('par15_has_previous', $preSigningData)) {
                return;
            }

            $limit = (int) \Platform\Recruiting\Models\RecApplicantSettings::getOrCreateForTeam($employee->team_id)
                ->getSetting('short_term_day_limit');

            $allowed = \Platform\Recruiting\Support\ShortTermDayBudget::allowedFrom($preSigningData, $limit);
            if ($allowed === null) {
                return;
            }

            $hrData = $employee->ensureHrData();

            // NUR WENN FUER DIESES JAHR NOCH NICHTS STEHT. Innerhalb eines
            // Jahres ist der Startwert ein Anfangsbestand — eine
            // Vertragsneuausstellung darf ihn nicht zuruecksetzen, sonst
            // faengt ZAS' Konto von vorn an, obwohl zwischendurch gearbeitet
            // wurde. Ueber den Jahreswechsel gilt das Gegenteil: das
            // Kontingent ist neu, und wer im neuen Jahr unterschreibt und
            // dabei bereits geleistete Tage erklaert, braucht eine neue Zahl.
            if (\Platform\Recruiting\Support\ShortTermDayBudget::isCurrentYear($hrData->short_term_days_allowed_year)) {
                return;
            }

            $hrData->update([
                'short_term_days_allowed'      => $allowed,
                'short_term_days_allowed_year' => \Platform\Recruiting\Support\ShortTermDayBudget::yearOf(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[ContractSigning] Startwert Tagekonto nicht gesetzt', [
                'contract_id' => $contract->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Rueckweg nach der Unterschrift. Ist die Anstellung auf das neue Portal
     * umgestellt, fuehrt er dorthin (Spec Vertrag aus der Akte §2.6) — sonst
     * wie bisher ins Bewerber-Portal, und ohne Bewerbung gibt es keinen.
     */
    private function buildPortalUrl(RecContract $contract): ?string
    {
        try {
            $anstellung = $contract->anstellung();
            $token = trim((string) $anstellung?->portal_token);
            if ($anstellung !== null && $anstellung->portal_v2_since !== null && $token !== '') {
                return route('recruiting.public.portal-shell', ['token' => $token]);
            }

            $applicant = $contract->applicant;
            if (!$applicant) {
                return null;
            }
            $link = $applicant->getOrCreatePublicFormLink();

            return route('recruiting.public.applicant-portal', ['token' => $link->token]);
        } catch (\Throwable) {
            return null;
        }
    }

    private function validatePreSigningData(): void
    {
        if ($this->preSigningType === ContractPreSigningType::RESTTAGE) {
            $this->validate($this->resttageRules(), $this->resttageMessages());

            return;
        }

        [$rules, $messages] = $this->par1516Rules();

        // Arbeitgeber-Erklaerung: Pflicht, aber ausdruecklich nur beim
        // Arbeitsvertrag. preSigningType kann hier auch null sein (Vertrag
        // ohne Vorschalt-Schritt, erreichbar ueber previousStep()). Ohne
        // diese Bedingung liefe ein IFSG-Vertrag in eine Validierung fuer
        // einen Block, den seine Maske gar nicht rendert.
        if ($this->preSigningType === ContractPreSigningType::PAR_15_16) {
            $rules    = array_merge($rules, EmployerDeclaration::rules());
            $messages = array_merge($messages, EmployerDeclaration::messages($this->duzen));
        }

        if (! empty($rules)) {
            $this->validate($rules, $messages);
        }
    }

    /**
     * Regeln fuer §15/§16 — von nextStep() UND von sign() genutzt.
     *
     * sign() ist direkt aufrufbar, Schritt 1 also ueberspringbar, und
     * par15HasPrevious/par15Entries sind nicht #[Locked]. Solange die Zeilen
     * nur als Text ins Vertrags-PDF wanderten, war das verschmerzbar. Seit
     * 25.09.2026 wird daraus "Tage erlaubt" gerechnet — eine Zahl, ab der ZAS
     * herunterzaehlt. Ungeprueft durchgelassene Zeilen waeren damit eine
     * Geldgroesse aus dem Browser.
     *
     * @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    private function par1516Rules(): array
    {
        $rules = [];
        $messages = [];

        if ($this->par15HasPrevious) {
            $rules = array_merge($rules, [
                'par15Entries' => 'required|array|min:1',
                'par15Entries.*.beginn' => 'required|string',
                'par15Entries.*.ende' => 'required|string',
                'par15Entries.*.arbeitgeber' => 'required|string',
                'par15Entries.*.tage' => 'required|integer|min:1',
            ]);
            $messages = array_merge($messages, [
                'par15Entries.required' => 'Bitte mindestens einen Eintrag hinzufuegen.',
                'par15Entries.min' => 'Bitte mindestens einen Eintrag hinzufuegen.',
                'par15Entries.*.beginn.required' => 'Beginn ist erforderlich.',
                'par15Entries.*.ende.required' => 'Ende ist erforderlich.',
                'par15Entries.*.arbeitgeber.required' => 'Arbeitgeber ist erforderlich.',
                'par15Entries.*.tage.required' => 'Anzahl Tage ist erforderlich.',
            ]);
        }

        if ($this->par16WasJobseeking) {
            $rules = array_merge($rules, [
                'par16Entries' => 'required|array|min:1',
                'par16Entries.*.beginn' => 'required|string',
                'par16Entries.*.ende' => 'required|string',
                'par16Entries.*.arbeitsagentur' => 'required|string',
            ]);
            $messages = array_merge($messages, [
                'par16Entries.required' => 'Bitte mindestens einen Eintrag hinzufuegen.',
                'par16Entries.min' => 'Bitte mindestens einen Eintrag hinzufuegen.',
                'par16Entries.*.beginn.required' => 'Beginn ist erforderlich.',
                'par16Entries.*.ende.required' => 'Ende ist erforderlich.',
                'par16Entries.*.arbeitsagentur.required' => 'Arbeitsagentur ist erforderlich.',
            ]);
        }

        return [$rules, $messages];
    }

    /**
     * Validierungsregel fuer das Rest-Kontingent.
     *
     * Bewusst zentral: die Obergrenze haengt an der Rechtsgrundlage (heute
     * 140 nach dem Ursprungsdokument). Aendert sie sich, ist das hier EINE
     * Stelle — plus max="140" in der Blade, das sich nicht teilen laesst.
     */
    private function resttageRules(): array
    {
        return ['resttage' => 'required|integer|min:0|max:140'];
    }

    private function resttageMessages(): array
    {
        return [
            'resttage.required' => $this->duzen
                ? 'Bitte gib an, wie viele Tage dir noch zur Verfügung stehen.'
                : 'Bitte geben Sie an, wie viele Tage Ihnen noch zur Verfügung stehen.',
            'resttage.integer' => 'Bitte eine ganze Zahl eingeben.',
            'resttage.min' => 'Die Zahl darf nicht negativ sein.',
            'resttage.max' => 'Es können höchstens 140 Tage sein.',
        ];
    }

    public function render()
    {
        return view('recruiting::livewire.public.contract-signing')
            ->layout('platform::layouts.guest');
    }
}

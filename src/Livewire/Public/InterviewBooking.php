<?php

namespace Platform\Recruiting\Livewire\Public;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Platform\Core\Models\CorePublicFormLink;
use Platform\Recruiting\Models\RecApplicant;
use Platform\Recruiting\Models\RecHrDeskCase;
use Platform\Recruiting\Models\RecInterview;
use Platform\Recruiting\Models\RecInterviewBooking;
use Platform\Recruiting\Models\RecInterviewWaitlist;
use Platform\Recruiting\Models\RecPosition;
use Platform\Recruiting\Services\HrDeskRoutingService;
use Platform\Recruiting\Services\WaitlistEnrollmentPlanner;
use Platform\Recruiting\Support\RebookingCancellationLog;
use Platform\Recruiting\Support\TerminWort;

class InterviewBooking extends Component
{
    public string $publicToken = '';
    public string $state = 'loading';
    // Locked: sonst bucht oder storniert ein veraenderter Request fuer andere.
    #[Locked]
    public ?int $applicantId = null;
    public string $applicantName = '';
    #[Locked]
    public ?int $teamId = null;
    public bool $duzen = false;

    /** Einzelgespräche: gewählter Tag je Karte, gewählte Uhrzeit, „war schon weg“-Hinweis. */
    public array $slotTag = [];
    public ?int $slotId = null;
    /** Schlüssel der Karte, deren Uhrzeit gerade weg war. */
    public ?string $slotVergeben = null;

    /** Fertige, registergerechte Termin-Sätze (Wort aus der Gesprächsart,
     *  du/Sie bereits aufgelöst — bewusst im PHP statt Blade-Ternary,
     *  wegen satzinitialem Casing und JS-Attribut-Escaping). */
    public string $terminGebuchtTitel = 'Termin gebucht!';
    public string $terminGebuchtSatz = 'Ihr Termin wurde erfolgreich gebucht.';
    public string $terminAbsagenLabel = 'Termin absagen';
    public string $terminAbsagenConfirm = 'Möchten Sie den Termin wirklich absagen? Sie werden danach von unserem HR-Team kontaktiert.';

    public function mount(string $publicToken): void
    {
        $this->publicToken = $publicToken;

        // Lookup via CorePublicFormLink — gleiches Pattern wie
        // ContractSigning und ApplicantPortal. Linkable wird per morph
        // aufgeloest, instanceof-Check umgeht morph-map-Konfiguration
        // (linkable_type ist als Kurzkey 'rec_applicant' gespeichert,
        // nicht als vollqualifizierter Klassenname).
        $link = CorePublicFormLink::where('token', $publicToken)->first();

        if (!$link) {
            $this->state = 'notFound';
            return;
        }

        if (!$link->isValid()) {
            $this->state = 'notActive';
            return;
        }

        $applicant = $link->linkable;

        if (!$applicant instanceof RecApplicant) {
            $this->state = 'notFound';
            return;
        }

        if (!$applicant->is_active) {
            $this->state = 'notActive';
            return;
        }

        $contact = $applicant->getContact();
        $this->applicantName = $contact->full_name ?? 'Bewerber';
        $this->applicantId = $applicant->id;
        $this->teamId = $applicant->team_id;
        $this->duzen = $applicant->usesInformalAddress();

        $this->refreshTerminWording($this->existingBooking?->interview);

        // Kein eigener "waitlisted"-State: Buchen läuft IMMER über die normale
        // Auswahl. Ob jemand auf der Warteliste steht, leitet die Empty-Box am
        // Render aus waitlistEntry ab — so kann der gespeicherte State nie mit
        // der echten Verfügbarkeit auseinanderlaufen.
        $this->state = $this->existingBooking ? 'booked' : 'selection';
    }

    #[Computed]
    public function existingBooking(): ?RecInterviewBooking
    {
        if (!$this->applicantId) {
            return null;
        }

        return RecInterviewBooking::where('rec_applicant_id', $this->applicantId)
            ->whereNotIn('status', ['cancelled'])
            ->with('interview')
            ->first();
    }

    #[Computed]
    public function waitlistEnabled(): bool
    {
        if (!$this->applicantId) {
            return false;
        }
        $applicant = RecApplicant::with('phase')->find($this->applicantId);
        $config = $applicant?->phase?->completion_config ?? [];
        return ($config['waitlist_enabled'] ?? false) === true;
    }

    #[Computed]
    public function waitlistEntry(): ?RecInterviewWaitlist
    {
        if (!$this->applicantId) {
            return null;
        }
        // Nur Ort-Einträge: Termin-Einträge (rec_interview_id gesetzt)
        // haben eigene UI-Zustände an der Termin-Karte und dürfen die
        // Empty-Box nicht als "steht auf der Warteliste" erscheinen lassen.
        return RecInterviewWaitlist::where('rec_applicant_id', $this->applicantId)
            ->ortBased()
            ->open()
            ->first();
    }

    /**
     * Kann für diesen Bewerber überhaupt ein Ort-Eintrag entstehen?
     * Gleiche Auflösung wie joinWaitlist() (beschaftigungsort-Extra-Field,
     * Fallback Ort der primären Stelle). Ist sie leer, verwirft der
     * Planner-Guard jeden Klick als noop (Geister-Eintrag-Schutz) — dann
     * wird der Ort-Button gar nicht erst angeboten, statt still nichts
     * zu tun.
     */
    #[Computed]
    public function ortResolvable(): bool
    {
        if (!$this->applicantId) {
            return false;
        }

        $applicant = RecApplicant::with(['position', 'postings.position'])->find($this->applicantId);
        if (!$applicant) {
            return false;
        }

        return WaitlistEnrollmentPlanner::resolveWunschorte(
            $applicant->getExtraField('beschaftigungsort'),
            $applicant->primaryPosition()?->beschaftigungsort_lookup_value,
        ) !== [];
    }

    /**
     * Offene Termin-Warteliste-Einträge des Bewerbers, keyed by
     * rec_interview_id — fürs Blade (Glocken-Zustand pro Termin-Karte).
     */
    #[Computed]
    public function interviewWaitlistEntries(): array
    {
        if (!$this->applicantId) {
            return [];
        }

        return RecInterviewWaitlist::where('rec_applicant_id', $this->applicantId)
            ->whereNotNull('rec_interview_id')
            ->open()
            ->get()
            ->keyBy('rec_interview_id')
            ->all();
    }

    #[Computed]
    public function visibleInterviews(): array
    {
        if (!$this->applicantId) {
            return [];
        }

        $applicant = RecApplicant::with('position', 'postings.position', 'phase')->find($this->applicantId);
        if (!$applicant) {
            return [];
        }

        $positionIds = $this->resolvePositionIdsForApplicant($applicant);

        if (empty($positionIds)) {
            return [];
        }

        // Volle Termine bleiben sichtbar (Badge "Ausgebucht" + Termin-
        // Warteliste-Glocke im Blade) — deshalb KEIN Kapazitäts-Filter
        // mehr. Zeit-/Status-/Aktiv-Filter unverändert: vergangene oder
        // abgesagte Termine sieht ein Bewerber weiterhin nie.
        return RecInterview::forTeam($this->teamId)
            ->with(['position', 'interviewType'])
            ->active()
            ->where('starts_at', '>', now())
            ->whereIn('status', ['planned', 'confirmed'])
            ->whereIn('rec_position_id', $positionIds)
            ->withCount(['bookings' => function ($query) {
                $query->seatTaking();
            }])
            ->get()
            ->sortBy('starts_at')
            ->values()
            ->all();
    }

    /**
     * Resolves the list of position IDs whose interviews the applicant is
     * allowed to see.
     *
     * Multi-Standort-Logik:
     *  - Festgelegt (RecApplicant::istFestgelegt()): nur die eigene Stelle
     *  - Sonst: Wunsch-Mapping (`beschaftigungsort` → Stelle via Mapping-Spalte)
     *           plus die eigene Stelle als Fallback
     *
     * Falls Mapping nirgends gepflegt ist, fällt der Filter auf den heutigen
     * Effekt zurück (eigene Stelle = ihre Termine).
     *
     * Die Stelle kommt aus primaryPosition(), nicht mehr aus der verknüpften
     * Anzeige: ein Stellenwechsel fasst den Pivot nicht mehr an, ein Raten aus
     * der fruehesten verknuepften Anzeige zeigte einem festgelegten Bewerber
     * danach weiter die Termine der ALTEN Filiale. Die Festlegungs-Regel steht
     * jetzt nur noch im Modell — sie war hier selbst hergeleitet.
     */
    private function resolvePositionIdsForApplicant(RecApplicant $applicant): array
    {
        $primaryId = $applicant->primaryPosition()?->id;

        if ($applicant->istFestgelegt()) {
            return $primaryId ? [$primaryId] : [];
        }

        $wunschOrte = $applicant->getExtraField('beschaftigungsort') ?? [];
        if (!is_array($wunschOrte)) {
            $wunschOrte = [$wunschOrte];
        }
        $wunschOrte = array_filter($wunschOrte, fn ($v) => $v !== null && $v !== '');

        $wunschPositionIds = collect();
        if (!empty($wunschOrte)) {
            // Cut-Over-Schutz: alte ('% bis %' im Titel) und neue Stellen
            // duerfen sich nicht im Wunsch-Match vermischen. Sonst wuerde
            // ein alter Bewerber (in P1/P2 ohne Booking) eine neue Stelle
            // sehen — Buchung darauf laesst Phase-Modell auseinanderlaufen.
            $primaryTitle = $applicant->primaryPosition()?->title ?? '';
            $primaryIsLegacy = str_contains($primaryTitle, ' bis ');

            $query = RecPosition::forTeam($applicant->team_id)
                ->whereIn('beschaftigungsort_lookup_value', $wunschOrte)
                ->where('is_active', true);

            if ($primaryIsLegacy) {
                $query->where('title', 'like', '% bis %');
            } else {
                $query->where('title', 'not like', '% bis %');
            }

            $wunschPositionIds = $query->pluck('id');
        }

        return $wunschPositionIds
            ->push($primaryId)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Einzelgespraeche (Gespraechsart mit als_zeitslots) fuer die Auswahl „erst
     * Tag, dann Uhrzeit“: eine Karte je Titel und Ort, darin die Tage mit ihren
     * FREIEN Zeiten. Ausgebuchte Zeiten fallen weg — bleibt gar keine, steht die
     * Karte trotzdem da und bietet die Warteliste an.
     *
     * Nicht public: Livewire lieferte die ganzen Modelle sonst an den Browser.
     *
     * @param iterable<RecInterview>|null $termine Vorgabe: alle sichtbaren
     * @return list<array{key:string, titel:string, ort:string, art:string, beschreibung:string, tage:array<string, array<int, RecInterview>>, aktiverTag:?string}>
     */
    protected function slotGruppen(?iterable $termine = null): array
    {
        return collect($termine ?? $this->visibleInterviews())
            ->filter(fn (RecInterview $i) => (bool) $i->interviewType?->als_zeitslots)
            ->groupBy(fn (RecInterview $i) => $this->slotKarte($i))
            ->map(function ($gruppe, $key) {
                $erster = $gruppe->first();
                $tage = $gruppe
                    ->reject(fn (RecInterview $i) => $i->max_participants && $i->bookings_count >= $i->max_participants)
                    // Zwei Gespraechsfuehrer zur selben Zeit: eine Uhrzeit, nicht zwei gleiche Knoepfe.
                    ->unique(fn (RecInterview $i) => $i->starts_at->format('Y-m-d H:i'))
                    ->groupBy(fn (RecInterview $i) => $i->starts_at->format('Y-m-d'))
                    ->map(fn ($t) => $t->values()->all())
                    ->all();
                $gewaehlt = $this->slotTag[$key] ?? null;

                return [
                    'key' => (string) $key,
                    'titel' => (string) ($erster->title ?: $erster->interviewType->name),
                    'ort' => (string) $erster->location,
                    'art' => (string) $erster->interviewType->name,
                    'beschreibung' => (string) $erster->description,
                    'tage' => $tage,
                    'aktiverTag' => isset($tage[$gewaehlt]) ? $gewaehlt : (count($tage) === 1 ? array_key_first($tage) : null),
                ];
            })
            ->values()
            ->all();
    }

    /** @return array<int, list<array>> Stellen-ID → Karten, fuer die Vorlage */
    protected function slotGruppenJeStelle(): array
    {
        return collect($this->visibleInterviews)
            ->groupBy(fn (RecInterview $i) => $i->position?->id ?? 0)
            ->map(fn ($termine) => $this->slotGruppen($termine))
            ->all();
    }

    private function slotKarte(RecInterview $i): string
    {
        return md5($i->rec_position_id . '|' . trim((string) $i->title) . '|' . trim((string) $i->location));
    }

    public function tagWaehlen(string $key, string $tag): void
    {
        $this->slotTag[$key] = $tag;
        $this->slotId = null;
        $this->slotVergeben = null;
    }

    public function slotWaehlen(int $interviewId): void
    {
        $this->slotId = $interviewId;
        $this->slotVergeben = null;
    }

    /**
     * Bucht die gewaehlte Uhrzeit ueber denselben Weg wie jede andere Buchung.
     * Bei einem einzigen Platz je Uhrzeit ist „war gerade noch frei“ der
     * Normalfall und kein Randfall — deshalb ein Hinweis statt der stillen
     * Rueckkehr von bookInterview().
     */
    public function bookSlot(): void
    {
        if ($this->slotId === null) {
            return;
        }

        $termin = RecInterview::forTeam($this->teamId)->find($this->slotId);
        $this->bookInterview($this->slotId);
        $this->slotId = null;

        if ($this->state !== 'selection') {
            return;
        }

        unset($this->visibleInterviews, $this->existingBooking);
        // Schon gebucht (zweiter Tab, HR): die Buchung zeigen, nicht „vergeben“.
        $vorhanden = $this->existingBooking();
        if ($vorhanden) {
            $this->refreshTerminWording($vorhanden->interview);
            $this->state = 'booked';
            return;
        }
        $this->slotVergeben = $termin ? $this->slotKarte($termin) : '';
    }

    public function bookInterview(int $interviewId): void
    {
        $applicant = RecApplicant::find($this->applicantId);
        if (!$applicant) {
            $this->state = 'notFound';
            return;
        }

        // Check no active booking exists
        $hasActive = RecInterviewBooking::where('rec_applicant_id', $this->applicantId)
            ->whereNotIn('status', ['cancelled'])
            ->exists();

        if ($hasActive) {
            return;
        }

        $interview = DB::transaction(function () use ($interviewId) {
            // Zeilensperre auf dem Termin serialisiert ALLE Buchungs-Erzeugungen
            // gegeneinander und gegen den Standby-Re-Claim (Phantom-Insert-sicher —
            // Row-Locks auf Buchungszeilen wuerden neue Inserts nicht stoppen).
            $interview = RecInterview::forTeam($this->teamId)
                ->active()
                ->where('starts_at', '>', now())
                ->whereIn('status', ['planned', 'confirmed'])
                ->lockForUpdate()
                ->find($interviewId);

            if (!$interview) {
                return null;
            }

            // Capacity check — zentrale Zaehlregel (Standby zaehlt nicht)
            if (!$interview->hasFreeSeat()) {
                return false;
            }

            // Status 'booked': Initial-Status fuer eine frische Buchung. Wird beim
            // Phase-3-Hook auf 'registered' hochgestuft. Cancelled-Felder und
            // seat_released_at werden explizit zurueckgesetzt fuer den Fall, dass
            // die Row via updateOrCreate auf einer alten cancelled-/Standby-Buchung
            // landet.
            RecInterviewBooking::updateOrCreate(
                [
                    'rec_interview_id' => $interviewId,
                    'rec_applicant_id' => $this->applicantId,
                ],
                [
                    'status'           => 'booked',
                    'booked_at'        => now(),
                    'team_id'          => $this->teamId,
                    'cancelled_by'     => null,
                    'cancelled_at'     => null,
                    'seat_released_at' => null,
                    // Explizit null: updateOrCreate kann eine alte, von HR
                    // angelegte und dann stornierte Zeile wiederbeleben. Ohne
                    // das Zuruecksetzen behielte sie die HR-User-ID, obwohl DIESE
                    // Buchung der Bewerber selbst gemacht hat — und
                    // RecInterviewBookingWaitlistObserver liest genau dieses Feld,
                    // um HR-Buchung von Selbstbuchung zu unterscheiden.
                    'created_by_user_id' => null,
                ],
            );

            return $interview;
        });

        if ($interview === null) {
            return;
        }
        if ($interview === false) {
            unset($this->visibleInterviews);
            return;
        }

        // Optional: Stellen-Wechsel falls die aktuelle Phase es erlaubt
        $this->maybeSwitchPosition($applicant, $interview);

        // Bucht der Bewerber, ist seine Warteliste-Anfrage erfüllt.
        //
        // Im Normalfall hat RecInterviewBookingWaitlistObserver das schon in der
        // Transaktion oben getan, dieses Update trifft dann 0 Zeilen. Es bleibt
        // trotzdem stehen: der Observer-Body läuft in safelyRun(), ein Fehler
        // dort wird geloggt und geschluckt — dann ist das hier der Rückfall für
        // den Pfad, an dem es am meisten weh täte (Bewerber bucht selbst und
        // bekäme sonst weiter "Termin frei geworden"-Nachrichten).
        RecInterviewWaitlist::where('rec_applicant_id', $this->applicantId)
            ->open()
            ->update(['fulfilled_at' => now()]);

        // Eine Selbstbuchung ist eine Reaktion — wie eine WhatsApp-Antwort. Der
        // Auto-Pilot-Zyklus beginnt neu und der Phasen-Abschluss wird sofort
        // geprueft. Wichtig fuer Bewerber auf review_needed (z. B. nach der
        // Kampagne „Neue Termine“, die bewusst nicht re-armt): der Cron fasst
        // sie nicht an, ohne diesen Hook blieben sie mit gebuchtem Platz in P2
        // liegen und ReleaseStaleSeats gaebe den Platz als Standby frei.
        // Fehler hier duerfen die Buchung nicht kippen — sie IST schon gespeichert.
        try {
            $applicant->refresh()->registerSelfServiceReaction('Terminbuchung');
        } catch (\Throwable $e) {
            Log::warning('[InterviewBooking] Reaktions-Hook nach Buchung fehlgeschlagen (Buchung steht): ' . $e->getMessage(), [
                'applicant_id' => $this->applicantId,
                'interview_id' => $interview->id,
            ]);
        }

        unset($this->existingBooking, $this->visibleInterviews, $this->waitlistEntry, $this->interviewWaitlistEntries);
        $this->refreshTerminWording($interview);
        $this->state = 'booked';
    }

    public function joinWaitlist(): void
    {
        $applicant = RecApplicant::with(['phase', 'position', 'postings.position'])->find($this->applicantId);
        if (!$applicant || !$this->waitlistEnabled) {
            return;
        }

        // Snapshot der bestätigten Wunschorte — gleiche Quelle wie
        // resolvePositionIdsForApplicant() (beschaftigungsort-Extra-Field),
        // Fallback auf den Ort der eigenen Stelle (primaryPosition()).
        $wunschOrte = WaitlistEnrollmentPlanner::resolveWunschorte(
            $applicant->getExtraField('beschaftigungsort'),
            $applicant->primaryPosition()?->beschaftigungsort_lookup_value,
        );

        $entry = $this->waitlistEntry;
        $plan = WaitlistEnrollmentPlanner::plan(
            $entry ? [
                'notified'   => $entry->notified_at !== null,
                'wunschorte' => $entry->wunschorte ?? [],
            ] : null,
            $wunschOrte,
        );

        if ($plan['action'] === 'create') {
            RecInterviewWaitlist::create([
                'rec_applicant_id' => $applicant->id,
                'team_id'          => $applicant->team_id,
                'wunschorte'       => $plan['wunschorte'],
                'enrolled_at'      => now(),
            ]);
        } elseif ($plan['action'] === 'rearm') {
            // Verbrauchten Eintrag wieder scharf schalten: nur notified_at
            // und Snapshot — enrolled_at bleibt das ursprüngliche
            // Eintragedatum ("wartet seit" für HR).
            $entry->update([
                'notified_at' => null,
                'wunschorte'  => $plan['wunschorte'],
            ]);
        }

        // State bleibt 'selection'; die Empty-Box rendert aus dem frischen
        // waitlistEntry den passenden Zustand.
        unset($this->waitlistEntry);
    }

    public function joinInterviewWaitlist(int $interviewId): void
    {
        $applicant = RecApplicant::with(['phase', 'position', 'postings.position'])->find($this->applicantId);
        if (!$applicant || !$this->waitlistEnabled) {
            return;
        }

        // Check no active booking exists — gleicher Guard wie bookInterview():
        // wer eine aktive Buchung hat, wartet nirgendwo mehr (die UI bietet
        // den Button dann eh nicht an; das hier sichert den Wire-Pfad ab).
        $hasActive = RecInterviewBooking::where('rec_applicant_id', $this->applicantId)
            ->whereNotIn('status', ['cancelled'])
            ->exists();

        if ($hasActive) {
            return;
        }

        // Gleiche Server-Validierung wie bookInterview(): Team, aktiv,
        // Zukunft, buchbarer Status. Zusätzlich: nur für VOLLE Termine —
        // ist noch Platz, soll der Bewerber buchen statt warten.
        $interview = RecInterview::forTeam($this->teamId)
            ->active()
            ->where('starts_at', '>', now())
            ->whereIn('status', ['planned', 'confirmed'])
            ->find($interviewId);

        if (!$interview || !$interview->max_participants) {
            return;
        }

        $booked = RecInterviewBooking::where('rec_interview_id', $interviewId)
            ->seatTaking()
            ->count();

        if ($booked < $interview->max_participants) {
            unset($this->visibleInterviews);
            return;
        }

        $entry = $this->interviewWaitlistEntries[$interviewId] ?? null;
        $plan = WaitlistEnrollmentPlanner::planForInterview(
            $entry ? ['notified' => $entry->notified_at !== null] : null
        );

        if ($plan['action'] === 'create') {
            // Wunschorte-Snapshot nur als HR-Info — das Matching läuft
            // über rec_interview_id, deshalb ist auch [] okay.
            // armed=true: Abo entsteht nur an vollen Terminen (Guard oben),
            // der nächste freie Platz soll benachrichtigen.
            RecInterviewWaitlist::create([
                'rec_applicant_id' => $applicant->id,
                'rec_interview_id' => $interviewId,
                'team_id'          => $applicant->team_id,
                'armed'            => true,
                'wunschorte'       => WaitlistEnrollmentPlanner::resolveWunschorte(
                    $applicant->getExtraField('beschaftigungsort'),
                    $applicant->primaryPosition()?->beschaftigungsort_lookup_value,
                ),
                'enrolled_at'      => now(),
            ]);
        }

        unset($this->interviewWaitlistEntries);
    }

    /**
     * Bewerber meldet sich aktiv von der Termin-Warteliste ab
     * (Dauerabo-Ende (c)). Schließt NUR den eigenen offenen Eintrag
     * für genau diesen Termin — Ort-Abo und andere Termin-Abos bleiben.
     */
    public function leaveInterviewWaitlist(int $interviewId): void
    {
        if (!$this->applicantId) {
            return;
        }

        RecInterviewWaitlist::where('rec_applicant_id', $this->applicantId)
            ->forInterview($interviewId)
            ->open()
            ->update(['cancelled_at' => now()]);

        unset($this->interviewWaitlistEntries);
    }

    /**
     * Wechselt den Bewerber zur Buchungs-Stelle, wenn:
     *  - die aktuelle Phase `completion_config.switch_position_on_booking = true` hat
     *  - der Bewerber noch in Phase order <= 2 ist (Schutz vor Datenverlust)
     *  - die Buchungs-Stelle und seine aktuelle Stelle beide gemappt sind
     *  - die Buchungs-Stelle != aktuelle primary
     */
    private function maybeSwitchPosition(RecApplicant $applicant, RecInterview $interview): void
    {
        $applicant->loadMissing('phase', 'postings.position');

        $config = $applicant->phase?->completion_config ?? [];
        $switchEnabled = ($config['switch_position_on_booking'] ?? false) === true;
        if (!$switchEnabled) {
            return;
        }

        $currentOrder = $applicant->phase?->order ?? 99;
        if ($currentOrder > 2) {
            return; // Phase 3+ → Schutz vor Datenverlust
        }

        $bookedPosition = $interview->position;
        if (!$bookedPosition) {
            return;
        }

        $primaryPosition = $applicant->primaryPosition();
        if (!$primaryPosition || $primaryPosition->id === $bookedPosition->id) {
            return; // Schon in der richtigen Stelle
        }

        // Mapping-Schutz: beide Stellen müssen einen Lookup-Wert haben
        if (empty($bookedPosition->beschaftigungsort_lookup_value)
            || empty($primaryPosition->beschaftigungsort_lookup_value)) {
            return;
        }

        $applicant->switchToPosition($bookedPosition, $interview);
    }

    public function cancelAndRebook(): void
    {
        // Cancel ALL non-cancelled bookings for this applicant (not just the first one)
        // cancelled_by='applicant' weil Bewerber aktiv umbucht (kein HR-Eingriff).
        // Model-Updates (kein Query-Builder), damit der Waitlist-Observer den
        // frei werdenden Platz mitbekommt.
        // Mit Interview laden: nach dem Stornieren brauchen wir Titel und Termin
        // noch fuer den Log-Eintrag.
        $aktiveBuchungen = RecInterviewBooking::with('interview')
            ->where('rec_applicant_id', $this->applicantId)
            ->whereNotIn('status', ['cancelled'])
            ->get();

        $aktiveBuchungen->each->update([
            'status'        => 'cancelled',
            'cancelled_by'  => 'applicant',
            'cancelled_at'  => now(),
        ]);

        // Marker fuer genau diesen Pfad. Ohne ihn sieht ein Abbruch in der
        // Datenbank exakt aus wie eine bewusste Absage — beide landen auf
        // cancelled_by='applicant', und nur die bewussten Wege schreiben
        // zusaetzlich einen HR-Fall. Siehe RebookingCancellationLog.
        // Kein Eintrag ohne Zustandsaenderung.
        if ($aktiveBuchungen->isNotEmpty()) {
            try {
                $referenz = $aktiveBuchungen
                    ->map(fn ($b) => $b->interview)
                    ->filter()
                    ->sortBy('starts_at')
                    ->first();

                \Platform\Recruiting\Models\RecAutoPilotLog::create([
                    'rec_applicant_id' => $this->applicantId,
                    'type'             => RebookingCancellationLog::TYPE,
                    'summary'          => RebookingCancellationLog::summary(
                        $aktiveBuchungen->count(),
                        $referenz?->title,
                        $referenz?->starts_at?->format('d.m.Y H:i'),
                    ),
                ]);
            } catch (\Throwable) {
                // Log-Fehler darf das Stornieren nicht blockieren — gleiche
                // Entscheidung wie in cancelSchulung().
            }
        }

        // Force fresh computed values on next access
        unset($this->existingBooking, $this->visibleInterviews);
        $this->refreshTerminWording(null);
        $this->state = 'selection';
    }

    /**
     * Bewerber sagt die Schulung dauerhaft ab (nicht nur umbuchen). Anders
     * als cancelAndRebook landet er danach NICHT im selection-State sondern
     * in einem cancelled-State + wird auf HR-Schreibtisch geroutet.
     */
    public function cancelSchulung(): void
    {
        $applicant = RecApplicant::find($this->applicantId);
        if (!$applicant) {
            $this->state = 'notFound';
            return;
        }

        // 1) Aktive Buchungen einsammeln BEVOR wir sie cancellen — wir brauchen
        //    Termin + Ort fuer die HR-Schreibtisch-Notes. Bei mehreren aktiven
        //    Buchungen nehmen wir die naechste (frueheste starts_at) als
        //    Referenz fuer den Notes-Kontext.
        $activeBookings = RecInterviewBooking::with('interview')
            ->where('rec_applicant_id', $this->applicantId)
            ->whereNotIn('status', ['cancelled'])
            ->get();

        $referenceInterview = $activeBookings
            ->map(fn ($b) => $b->interview)
            ->filter()
            ->sortBy('starts_at')
            ->first();

        // 2) Alle aktiven Buchungen cancellen mit Quellen-Info — als
        //    Model-Updates, damit der Waitlist-Observer den frei werdenden
        //    Platz mitbekommt.
        $activeBookings->each->update([
            'status'        => 'cancelled',
            'cancelled_by'  => 'applicant',
            'cancelled_at'  => now(),
        ]);

        // 3) Notes-Kontext fuer den HR-Schreibtisch-Case zusammenbauen
        $notes = 'Bewerber hat die Schulung uber den Public-Form-Link abgesagt.';
        if ($referenceInterview) {
            $dateLabel = $referenceInterview->starts_at?->format('d.m.Y H:i') ?? '—';
            $location = trim((string) ($referenceInterview->location ?? ''));
            $notes = "Schulung am {$dateLabel}"
                . ($location !== '' ? " in {$location}" : '')
                . ' wurde vom Bewerber uber den Public-Form-Link abgesagt.';
        }

        // Bewerber will keine Schulung mehr → offene Warteliste-Anfrage schließen.
        RecInterviewWaitlist::where('rec_applicant_id', $this->applicantId)
            ->open()
            ->update(['cancelled_at' => now()]);

        // 4) HR-Schreibtisch-Case anlegen + Flag setzen ueber den zentralen
        //    Service. Idempotent: existiert schon ein offener Case fuer den
        //    gleichen Reason (z.B. Bewerber sagt zweimal hintereinander ab),
        //    wird kein Duplicate angelegt.
        app(HrDeskRoutingService::class)->routeIfNotAlreadyOpen(
            $applicant,
            RecHrDeskCase::REASON_APPLICANT_CANCELLED_TRAINING,
            null,
            $notes
        );

        // 3) Zusaetzlicher AutoPilotLog mit semantischem Type fuer die
        //    Bewerber-Timeline (Service-Log ist generisch 'hr_desk_routed').
        try {
            \Platform\Recruiting\Models\RecAutoPilotLog::create([
                'rec_applicant_id' => $applicant->id,
                'type'             => 'cancelled_by_applicant',
                'summary'           => 'Bewerber hat die Schulung aktiv ueber den Public-Form-Link abgesagt.',
            ]);
        } catch (\Throwable) {
            // Log-Fehler darf den Cancel nicht blockieren
        }

        unset($this->existingBooking, $this->visibleInterviews, $this->waitlistEntry, $this->interviewWaitlistEntries);
        $this->state = 'cancelled';
    }

    /**
     * Berechnet die Termin-Sätze aus der Gesprächsart des übergebenen
     * Interviews. null (keine Buchung, z.B. Auswahl-State) → Fallback
     * "Termin". Wird bei jedem State-Wechsel mit dem dann gültigen
     * Interview aufgerufen — nie im Blade abgeleitet.
     */
    private function refreshTerminWording(?RecInterview $interview): void
    {
        $wort = TerminWort::from($interview?->interviewType);

        $this->terminGebuchtTitel = $wort->nominativ() . ' gebucht!';
        $this->terminGebuchtSatz = ucfirst($wort->possessiv($this->duzen)) . ' wurde erfolgreich gebucht.';
        $this->terminAbsagenLabel = $wort->nominativ() . ' absagen';
        $this->terminAbsagenConfirm = $this->duzen
            ? 'Möchtest du ' . $wort->akkusativMitArtikel() . ' wirklich absagen? Du wirst danach von unserem HR-Team kontaktiert.'
            : 'Möchten Sie ' . $wort->akkusativMitArtikel() . ' wirklich absagen? Sie werden danach von unserem HR-Team kontaktiert.';
    }

    public function render()
    {
        return view('recruiting::livewire.public.interview-booking', [
            'slotGruppenJeStelle' => $this->state === 'selection' ? $this->slotGruppenJeStelle() : [],
        ])
            ->layout('platform::layouts.guest');
    }
}

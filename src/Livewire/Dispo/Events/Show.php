<?php

namespace Platform\Recruiting\Livewire\Dispo\Events;

use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Platform\Recruiting\Jobs\DokumentHinweiseVersenden;
use Platform\Recruiting\Jobs\SendDispoConfirmations;
use Platform\Recruiting\Models\RecDocument;
use Platform\Recruiting\Services\DokumentService;
use Platform\Recruiting\Services\DokumentZaehler;
use Platform\Recruiting\Services\EingebuchteFuerDokument;
use Platform\Recruiting\Support\DokumentFortschritt;
use Platform\Recruiting\Support\DokumentKategorie;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Models\RecDispoAssignment;
use Platform\Recruiting\Models\RecDispoAttachment;
use Platform\Recruiting\Models\RecDispoEvent;
use Platform\Recruiting\Services\Zas\Dispo\DispoAttachmentStore;
use Platform\Recruiting\Services\Zas\Dispo\DispoChaseMarks;
use Platform\Recruiting\Services\Zas\Dispo\DispoChatTemplateSender;
use Platform\Recruiting\Services\Zas\Dispo\DispoConfirmationSender;
use Platform\Recruiting\Services\Zas\Dispo\DispoEmployeeGateway;
use Platform\Recruiting\Services\Zas\Dispo\DispoDecline;
use Platform\Recruiting\Services\Zas\Dispo\DispoDeclineReview;
use Platform\Recruiting\Services\Zas\Dispo\DispoNoteCleanup;
use Platform\Recruiting\Services\Zas\Dispo\DispoManualConfirm;
use Platform\Recruiting\Services\Zas\Dispo\DispoEscalationConfig;
use Platform\Recruiting\Services\Zas\Dispo\DispoEskalationsMerker;
use Platform\Recruiting\Services\Zas\Dispo\DispoIdentityGroups;
use Platform\Recruiting\Services\Zas\Dispo\DispoInfoSender;
use Platform\Recruiting\Services\Zas\Dispo\DispoIdentityResolver;
use Platform\Recruiting\Services\Zas\Dispo\DispoRecipientPlanner;
use Platform\Recruiting\Services\Zas\Dispo\DispoContactResolver;
use Platform\Recruiting\Services\Zas\Dispo\DispoTeamLeadResolver;
use Platform\Recruiting\Models\RecDispoFilialeSettings;
use Platform\Recruiting\Services\Zas\Dispo\DispoChannelResolver;
use Platform\Recruiting\Support\Filialen;
use Platform\Recruiting\Services\Zas\Dispo\DispoThreadDirectory;
use Platform\Recruiting\Services\Zas\Dispo\DispoReplyWindow;
use Platform\Recruiting\Services\Zas\Dispo\DispoTemplateLabels;
use Platform\Recruiting\Services\Zas\Dispo\DispoReplySender;

/**
 * Disposition → Veranstaltung → Detail: VA-Kopf + Einbuchungen mit
 * Zuordnungs-Status. Hier kommt in Step 2 (Bestaetigungs-Flow) der
 * Sende-Button hin.
 */
// Deploy-Probe 04.09.: inhaltsleere Aenderung zum Test des korrigierten Forge-Skripts.
class Show extends Component
{
    use WithFileUploads;

    /** Nur mount() setzt die Veranstaltung — vom Browser nicht umstellbar (sonst liefen alle Aktionen gegen eine fremde VA). */
    #[Locked]
    public int $eventId;

    public bool $showSendModal = false;
    public string $vorlaufMinuten = '';
    public string $ansprechpartner = '';
    public bool $includeReminders = false;

    /** Paket-Auswahl im Sende-Fenster: '' = keins. Strings, weil Selects Strings liefern. */
    public string $dressAll = '';
    /**
     * Paket je Taetigkeit — INDIZIERT wie dressTaetigkeitenSnapshot, NICHT
     * nach Taetigkeit-Text gekeyt: Index i => Paket-ID fuer
     * dressTaetigkeitenSnapshot[i].
     *
     * Fix-Runde 1: Livewire zerlegt wire:model-Pfade am literalen Punkt
     * (data_get/data_set). Taetigkeit ist ZAS-Freitext ohne Normalisierung
     * (siehe Migration) — ein Wert wie "2.OG" wuerde als Pfad "dressByTaetigkeit.2.OG"
     * eine verschachtelte Struktur erzeugen und persistDress() brechen. Das
     * Blade-Partial bindet deshalb ueber den numerischen Index aus der
     * @foreach-Schluessel, nicht ueber den Taetigkeit-Text.
     */
    public array $dressByTaetigkeit = [];
    /**
     * Schnappschuss der Taetigkeiten-Reihenfolge vom Oeffnen des Fensters —
     * die Grundlage der Index-Bindung oben.
     *
     * Fix-Runde 2: eventTaetigkeiten() ist #[Computed] und wird bei JEDEM
     * Livewire-Roundtrip frisch aus den aktuellen Einbuchungen berechnet.
     * Kommt zwischen Oeffnen und Senden eine ZAS-Lieferung herein, die eine
     * Einbuchung hinzufuegt/storniert/absagt, verschiebt sich die sortierte
     * Liste — persistDress() wuerde dann gegen eine ANDERE Reihenfolge als
     * die schreiben, mit der die Dispo die Auswahl getroffen hat, und das
     * Paket landete lautlos an der falschen Taetigkeit. #[Locked] +
     * ausschliesslich serverseitig in loadDressForm() gesetzt (Muster:
     * die #[Locked]-Properties in EmployeeAssignments.php). NICHT durch
     * eventTaetigkeiten() ersetzen, auch nicht "zum Aufraeumen" — das
     * bringt den Drift zurueck.
     *
     * @var list<string>
     */
    #[Locked]
    public array $dressTaetigkeitenSnapshot = [];
    public string $eventHinweis = '';
    /** Haken „ZAS-Text gesehen" — Gegenstueck zu dressNeedsAck(). */
    public bool $dressAck = false;
    /**
     * Sichtbare Bestaetigung fuer „Nur Kleidung speichern" — Muster $escSaved.
     *
     * Fix-Runde 3, Befund 1: die Paketauswahl haengt sonst ausschliesslich am
     * Senden-Knopf, und der ist deaktiviert, sobald die VA durchbestaetigt ist
     * (DispoRecipientPlanner wirft bestaetigte und bereits angeschriebene
     * Einbuchungen aus der Empfaengermenge). Genau dann — bei jeder
     * Nachbesserung — waere die Auswahl ohne eigenen Knopf unerreichbar und
     * ginge beim Schliessen des Fensters lautlos verloren.
     */
    public bool $dressSaved = false;

    /**
     * Kunde 03.09. (Nummern-Nachzug): NUR Empfaenger mit Zustellfehler erneut
     * anschreiben — die uebrigen Angeschriebenen ohne Antwort bleiben aussen vor.
     */
    public bool $onlyFailed = false;

    /**
     * Eskalation pro Sendung (Kunde 04.09., Nachzuegler): 'va' = Empfaenger folgen
     * dem VA-Plan; 'own' = eigener Plan (Datum + drei Uhrzeiten), der beim Versand
     * an die Empfaenger-Zeilen gestempelt wird. Der Lauf nimmt Zeilen-Plan vor VA-Plan.
     */
    public string $escPlanMode = 'va';
    public string $escPlanDate = '';
    public string $escPlanT1 = '';
    public string $escPlanT2 = '';
    public string $escPlanT3 = '';
    /** Auswahl bei Mehrtages-VA: leer = alle Tage, sonst Y-m-d. */
    public string $sendDay = '';
    /** @var array{sent:int, skipped:int, message:?string, failed:list<array{employee_id:int, error:string}>}|null */
    public ?array $sendResult = null;
    /**
     * Laufender Hintergrund-Versand dieser Veranstaltung (Vorfall 19.11.2026): solange
     * gesetzt, zeigt das Fenster den Fortschritt statt des Formulars. Nur der Server setzt sie.
     */
    #[Locked]
    public ?string $sendJobUuid = null;
    /** @var array{total:int, sent:int, skipped:int, failed:int, started:bool, wartet_lange:bool}|null */
    #[Locked]
    public ?array $sendProgress = null;
    /** Der eigene Klick traf auf einen laufenden Versand: Eingaben wurden NICHT gespeichert — das muss dastehen. */
    #[Locked]
    public bool $sendLiefSchon = false;
    /** Auswahl bei mehreren Teamleitungen (employee_id als String — Livewire-Typed-Property-Falle). */
    public string $leadChoice = '';
    /** true, wenn das Ansprechpartner-Feld beim Oeffnen automatisch aus der Teamleitung befuellt wurde. */
    /** Herkunft des aktuellen Feldwerts: 'auto' (Teamleitung = Standard), 'manual' oder '' (nichts). */
    public string $contactSource = '';
    /** Anpassen-Dialog fuer den Ansprechpartner (ohne Senden). */
    public bool $showContactModal = false;

    /**
     * Anpassen-Dialog fuer die Kleidung (Umzug von der Senden-Maske auf die
     * VA-Seite, 10/2026): die Kleidung ist eine Eigenschaft der Veranstaltung,
     * nicht eines Versands, und der Senden-Knopf ist bei durchbestaetigten
     * VAs deaktiviert — ohne eigenes Fenster waere die Pflege dann unerreichbar.
     */
    public bool $showDressModal = false;

    /**
     * Herkunft des Kleidung-Fensters (Kunde-Wunsch: Rueckweg aus "aendern"):
     * true, wenn es ueber openDressModalFromSend() aus dem Sende-Fenster
     * geoeffnet wurde — dann fuehren "Abbrechen"/"Speichern und zurueck"
     * dorthin zurueck statt alles zu schliessen. Siehe closeDressModal().
     */
    public bool $dressFromSend = false;

    /** Individueller Hinweis pro Mitarbeiter, keyed by rec_employee_id → Text. */
    public array $notes = [];

    // Hinweis-Modal (komfortables Bearbeiten statt engem Inline-Feld).
    public bool $showNoteModal = false;
    public ?int $noteEmployeeId = null;
    public string $noteEmployeeName = '';
    public string $noteDraft = '';

    /** Dokument an alle Eingebuchten (Spec Dokumente §3.3). */
    public bool $showDokumentModal = false;
    public $dokDatei = null;
    public string $dokTitel = '';
    public string $dokKategorie = 'instruction';
    public string $dokAktion = 'acknowledge';
    /** Haken "WhatsApp-Hinweis senden", vorausgewaehlt an — aus = notify_mode none. */
    public bool $dokWhatsApp = true;
    /** Bestaetigung nach dem Bereitstellen (Property statt Session-Flash: die Komponente rendert ohne Redirect neu). */
    public string $dokumentFlash = '';

    // Aufraeum-Fenster fuer die Hinweise (Kunde 25.09., Fall VA 1352): gruppiert
    // nach Wortlaut, damit eine Sammelaktion keinen individuellen Hinweis frisst.
    // Hier wird NIE etwas versendet.
    public bool $showNotesModal = false;
    /** Schluessel der Fassung, die gerade bearbeitet wird (null = nur Uebersicht). */
    public ?string $noteVariantKey = null;
    public string $noteVariantDraft = '';
    /** Stille Korrektur: Zeitstempel NICHT erneuern (kein "neu" auf der Einsatz-Seite). */
    public bool $noteVariantSilent = false;

    // Fenster „Zeit“ (Zeiterfassung, Spec 2026-11-16 §4). Formularfelder sind Strings im
    // Format Y-m-d\TH:i (Ortszeit) — nie an ein datetime-Modell binden.
    public bool $showZeitModal = false;
    #[Locked]
    public ?int $zeitAssignmentId = null;

    /** Ueber Bedarf eingecheckt: Name des Freigebenden beim Kunden („Kunde zahlt“). */
    public string $ueberhangFreigeber = '';

    /** Wäsche im Fenster „Zeit“ (Markus 18./20.11.2026): neuer Posten — fester Artikel oder „sonstiges“. */
    public string $waescheArtikel = 'hemd';
    public string $waescheAnzahl = '1';
    public string $waescheName = '';
    public string $waescheEuro = '';

    /**
     * Zaehlt jeden Wäsche-Schreibversuch. Steht im wire:key der Posten: auch eine abgelehnte Rückgabe
     * baut die Auswahl neu, sonst zeigte sie weiter den abgelehnten Wert (Livewire tauscht nur geaenderte
     * Attribute) und ein falscher Abzug ginge an ZAS.
     */
    public int $waescheStand = 0;
    /** Person, fuer die das Fenster geoeffnet wurde: wechselt sie an der Zeile, wird nichts geschrieben. */
    #[Locked]
    public ?int $zeitEmployeeId = null;
    /** Schnappschuss des Formulars beim Oeffnen / nach dem letzten Schreiben (Konflikt-Erkennung). @var array{kommen:string,gehen:string,pause:string,bemerkung:string,gesperrt:bool} */
    #[Locked]
    public array $zeitStand = [];
    /** Kurzer Hinweis ausserhalb des Fensters (Einbuchung hat sich geaendert). */
    public ?string $zeitHinweis = null;
    public string $zeitKommen = '';
    public string $zeitGehen = '';
    public string $zeitPause = '';
    public string $zeitBemerkung = '';
    public string $zeitGrund = '';
    public string $zeitOeffnenGrund = '';
    public ?string $zeitMeldung = null;

    /**
     * Name des Teamleiters, der mit dem Eventzugang (Sammelkonto) Zeiten bucht (Markus 18.11.2026, „Punkt 1“):
     * steht im Verlauf statt des Kontonamens. Frei waehlbar — eine Beschriftung, kein Recht.
     */
    public string $zeitTeamleiter = '';
    /** Eventzugang: statt der Vorschlagsliste ein freies Namensfeld zeigen. */
    public bool $zeitTeamleiterFrei = false;

    // Anhang-Modal (Runde 3, #8): eine Datei pro MA fuer diese VA.
    public bool $showAttachmentModal = false;
    public ?int $attachmentEmployeeId = null;
    public string $attachmentEmployeeName = '';
    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    /** @var list<\Livewire\Features\SupportFileUploads\TemporaryUploadedFile> mehrere Dateien je Vorgang (Kunde 07.09.) */
    public $attachmentUploads = [];

    // Eskalation pro VA (Runde 3, #5) — Strings (Livewire-Typed-Property-Falle).
    public string $escDay = DispoEscalationConfig::DAY_VORTAG;
    public string $escTime1 = '';
    public string $escTime2 = '';
    public string $escTime3 = '';
    /** Eskalationsdatum (Modus datum), Y-m-d oder '' — String-Prop (Livewire-Typed-Property-Falle). */
    public string $escDate = '';

    // Runde 4 (#1): Chat-Panel auf VA-Ebene. chatEmployeeId = kanonische MA-id der Person.
    // Beide nur ueber openChat()/closeChat()/setChatFilter() serverseitig gesetzt -> gesperrt
    // gegen direkte Frontend-Schreibzugriffe (wire:model/$wire.set).
    #[Locked]
    public ?int $chatEmployeeId = null;

    /** Manuell gewaehltes Gespraech (Umschalter im Chat-Kopf); null = das zur VA passende. */
    public ?int $chatThreadId = null;
    #[Locked]
    public string $chatFilter = 'seit_versand'; // 'seit_versand' | 'alle'
    public string $chatReply = '';
    // Nur serverseitig gesetzt (Sende-Ergebnis) — gesperrt, damit das Frontend
    // keine fremde Fehlermeldung in die Karte schreiben kann.
    #[Locked]
    public ?string $chatError = null;

    /** Stufe "Nur Veranstaltungen": VA-Seite lesend + Chat — alle Mutationen gesperrt. */
    #[Computed]
    public function eventOnly(): bool
    {
        return \Platform\Recruiting\Services\Zas\Dispo\DispoAccess::currentUserEventOnly();
    }

    /**
     * Server-Riegel fuer mutierende Actions: Blade versteckt die Knoepfe nur —
     * Livewire-Actions blieben sonst per $wire aufrufbar (Muster #[Locked]).
     */
    private function blockedForEventOnly(): bool
    {
        return \Platform\Recruiting\Services\Zas\Dispo\DispoAccess::currentUserEventOnly();
    }

    public function mount(int $eventId): void
    {
        $this->eventId = $eventId;
        $this->loadNotes();
        $this->zeitStartEventzugang();
    }

    /** Vorbelegung von $notes aus dem ersten nicht-leeren individual_note pro MA. */
    private function loadNotes(): void
    {
        foreach ($this->event->assignments as $assignment) {
            $employeeId = $assignment->rec_employee_id;
            if ($employeeId === null) {
                continue;
            }
            $this->notes[$employeeId] ??= '';
            if ($this->notes[$employeeId] === '' && !empty($assignment->individual_note)) {
                $this->notes[$employeeId] = $assignment->individual_note;
            }
        }
    }

    /** Schreibt den Hinweis auf ALLE Einbuchungen dieses MA fuer diese VA. */
    public function saveNote(int $employeeId): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $value = trim((string) ($this->notes[$employeeId] ?? ''));
        $this->notes[$employeeId] = $value;

        // Stand VOR dem Speichern: benachrichtigt wird nur, wenn sich der Text wirklich geaendert hat —
        // „Speichern“ ohne Aenderung soll niemanden anstupsen.
        $vorher = RecDispoAssignment::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->where('rec_employee_id', $employeeId)
            ->pluck('individual_note')->map(fn ($n) => trim((string) $n))->unique()->values()->all();

        RecDispoAssignment::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->where('rec_employee_id', $employeeId)
            ->update([
                'individual_note'            => $value !== '' ? $value : null,
                // Crew-Info (03.09.): Zeitstempel fuer die NEU-Hervorhebung der Einsatz-Seite.
                'individual_note_updated_at' => $value !== '' ? now() : null,
            ]);

        if ($value !== '' && $vorher !== [$value]) {
            $this->einsatzInfoHinweis([$employeeId]);
        }

        unset($this->event); // Computed-Cache invalidieren
    }

    /**
     * Benachrichtigung im Portal „Neue Infos zu deinem Einsatz“, wenn die Dispo direkt an der Veranstaltung
     * einen Hinweis schreibt oder eine Datei anhaengt (Sebastian 10.12.2026) — bisher stand es nur mit „NEU“
     * im Portal und niemand erfuhr davon.
     *
     * NUR an Personen, die diesen Einsatz auf ihrer Einsatz-Seite schon sehen (dieselbe Regel wie
     * EmployeeAssignments::sichtbareEinsaetze): sonst fuehrte der Tipp ins Leere. Je Person und
     * Veranstaltung hoechstens eine Benachrichtigung in 10 Minuten — wer drei Dateien nacheinander
     * anhaengt oder einen Tippfehler nachbessert, loest nicht drei aus. Wirft nie.
     *
     * @param list<int> $employeeIds eingebuchte Datensaetze (rec_employee_id der Einbuchungen)
     */
    private function einsatzInfoHinweis(array $employeeIds): void
    {
        try {
            $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds), fn (int $id) => $id > 0)));
            if ($employeeIds === []) {
                return;
            }
            // Genau die Regel der Einsatz-Seite: auch die noch laufende Nachtschicht von gestern zaehlt,
            // die heute schon beendete Schicht nicht mehr.
            $jetzt = now();
            $sichtbar = \Platform\Recruiting\Livewire\Public\EmployeeAssignments::sichtbareEinsaetze($employeeIds, $jetzt)
                ->filter(fn ($a) => (int) $a->rec_dispo_event_id === (int) $this->eventId)
                ->pluck('rec_employee_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

            $ziel = [];
            foreach ($sichtbar as $id) {
                try {
                    if (!\Illuminate\Support\Facades\Cache::add('dispo-info-push-' . $this->eventId . '-' . $id, 1, 600)) {
                        continue; // in den letzten 10 Minuten schon benachrichtigt
                    }
                } catch (\Throwable) {
                    // Ohne Zwischenspeicher lieber einmal zu viel als gar nicht.
                }
                $ziel[] = $id;
            }
            \Platform\Recruiting\Services\Push\PortalPushHinweis::fuerViele($ziel, \Platform\Recruiting\Jobs\SendPortalPush::ART_EINSATZ_INFO);
        } catch (\Throwable) {
            // Die Benachrichtigung ist Beiwerk — Speichern von Hinweis/Datei darf daran nie scheitern.
        }
    }

    /**
     * Fassungen der Hinweise dieser Veranstaltung (ALLE Tage, auch vergangene —
     * sonst bleiben Altlasten unsichtbar stehen).
     *
     * @return list<array{key:string, text:string, assignment_ids:list<int>, persons:list<string>, count:int, days:list<string>, shared_persons:int, updated_at:?string}>
     */
    #[Computed]
    public function noteVariants(): array
    {
        return DispoNoteCleanup::variants($this->event->assignments, $this->identity['canon']);
    }

    /** Personen mit Hinweis, ueber alle Fassungen hinweg einmal gezaehlt. */
    #[Computed]
    public function noteVariantPersonTotal(): int
    {
        return DispoNoteCleanup::personTotal($this->event->assignments, $this->identity['canon']);
    }

    public function openNotesModal(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->noteVariantKey = null;
        $this->noteVariantDraft = '';
        $this->noteVariantSilent = false;
        $this->showNotesModal = true;
    }

    public function closeNotesModal(): void
    {
        $this->showNotesModal = false;
        $this->noteVariantKey = null;
        $this->noteVariantDraft = '';
    }

    /** Fassung zu einem Schluessel — oder null, wenn sie inzwischen weg ist. */
    private function noteVariant(string $key): ?array
    {
        foreach ($this->noteVariants as $variant) {
            if ($variant['key'] === $key) {
                return $variant;
            }
        }

        return null;
    }

    /** Eine Fassung zum Bearbeiten oeffnen. */
    public function editNoteVariant(string $key): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $variant = $this->noteVariant($key);
        if ($variant === null) {
            return;
        }
        $this->noteVariantKey = $key;
        $this->noteVariantDraft = $variant['text'];
        $this->noteVariantSilent = false;
    }

    public function cancelNoteVariantEdit(): void
    {
        $this->noteVariantKey = null;
        $this->noteVariantDraft = '';
    }

    /** Bearbeitete Fassung schreiben — nur auf die Einbuchungen dieser Fassung. */
    public function saveNoteVariant(): void
    {
        if ($this->blockedForEventOnly() || $this->noteVariantKey === null) {
            return;
        }
        $variant = $this->noteVariant($this->noteVariantKey);
        if ($variant === null) {
            return;
        }

        app(DispoNoteCleanup::class)->apply(
            $this->eventId,
            $variant['assignment_ids'],
            $this->noteVariantDraft,
            !$this->noteVariantSilent,
        );
        // „Still“ heisst: ohne NEU und ohne Benachrichtigung. Sonst wie beim Einzel-Hinweis.
        if (!$this->noteVariantSilent && trim((string) $this->noteVariantDraft) !== '') {
            $this->einsatzInfoHinweis(RecDispoAssignment::query()
                ->where('rec_dispo_event_id', $this->eventId)
                ->whereIn('id', array_map('intval', (array) $variant['assignment_ids']))
                ->pluck('rec_employee_id')->filter()->map(fn ($id) => (int) $id)->all());
        }

        $this->noteVariantKey = null;
        $this->noteVariantDraft = '';
        $this->refreshNotesAfterCleanup();
    }

    /** Fassung entfernen — Hinweis UND Zeitstempel, sonst leuchtet "neu" im Leeren. */
    public function removeNoteVariant(string $key): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $variant = $this->noteVariant($key);
        if ($variant === null) {
            return;
        }

        app(DispoNoteCleanup::class)->apply($this->eventId, $variant['assignment_ids'], null, true);

        $this->noteVariantKey = null;
        $this->noteVariantDraft = '';
        $this->refreshNotesAfterCleanup();
    }

    /** Computed-Cache UND die Vorbelegung des Einzel-Feldes nachziehen. */
    private function refreshNotesAfterCleanup(): void
    {
        unset($this->event, $this->noteVariants, $this->noteVariantPersonTotal);
        $this->notes = [];
        $this->loadNotes();
    }

    /** Oeffnet das Hinweis-Modal fuer einen (gematchten) Mitarbeiter. */
    public function openNote(int $employeeId): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->noteEmployeeId = $employeeId;
        $this->noteDraft = (string) ($this->notes[$employeeId] ?? '');

        $employee = $this->event->assignments->firstWhere('rec_employee_id', $employeeId)?->employee;
        $this->noteEmployeeName = $employee ? trim($employee->first_name . ' ' . $employee->last_name) : '';

        $this->showNoteModal = true;
    }

    /** Uebernimmt den Modal-Entwurf und speichert ihn (nur bei gesetzter MA). */
    public function saveNoteFromModal(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        if ($this->noteEmployeeId === null) {
            return;
        }

        $this->notes[$this->noteEmployeeId] = $this->noteDraft;
        $this->saveNote($this->noteEmployeeId);
        $this->closeNoteModal();
    }

    public function closeNoteModal(): void
    {
        $this->showNoteModal = false;
        $this->noteEmployeeId = null;
        $this->noteEmployeeName = '';
        $this->noteDraft = '';
    }

    /** @return array<int, list<RecDispoAttachment>> je rec_employee_id (seit Crew-Info mehrere Dateien). */
    #[Computed]
    public function attachmentsByEmployee(): array
    {
        return $this->event->attachments
            ->sortBy('id')
            ->groupBy('rec_employee_id')
            ->map(fn ($group) => $group->values()->all())
            ->all();
    }

    public function openAttachment(int $employeeId): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->attachmentEmployeeId = $employeeId;
        $employee = $this->event->assignments->firstWhere('rec_employee_id', $employeeId)?->employee;
        $this->attachmentEmployeeName = $employee ? trim($employee->first_name . ' ' . $employee->last_name) : '';
        $this->attachmentUploads = [];
        $this->resetErrorBag('attachmentUploads');
        $this->showAttachmentModal = true;
    }

    public function saveAttachment(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        if ($this->attachmentEmployeeId === null) {
            return;
        }
        $this->validate(
            [
                'attachmentUploads'   => 'required|array|min:1|max:10',
                'attachmentUploads.*' => 'file|mimes:pdf,jpg,jpeg,png|max:10240',
            ],
            [],
            ['attachmentUploads' => 'Dateien', 'attachmentUploads.*' => 'Datei']
        );

        $store = DispoAttachmentStore::default();
        foreach ($this->attachmentUploads as $file) {
            $store->putUpload($this->eventId, $this->attachmentEmployeeId, $file, auth()->id());
        }
        $this->einsatzInfoHinweis([(int) $this->attachmentEmployeeId]);

        // Modal bleibt offen (Kunde 03.09.: Liste im Modal, mehrere Dateien nacheinander).
        $this->attachmentUploads = [];
        $this->resetErrorBag('attachmentUploads');
        unset($this->event, $this->attachmentsByEmployee);
    }

    public function removeAttachment(int $attachmentId): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        // Scope-Check: nur Anhaenge DIESER VA (id kommt vom Client).
        $attachment = $this->event->attachments->firstWhere('id', $attachmentId);
        if ($attachment !== null) {
            DispoAttachmentStore::default()->remove($attachment);
        }
        unset($this->event, $this->attachmentsByEmployee);
    }

    public function openDokumentModal(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->dokDatei = null;
        $this->dokTitel = '';
        $this->dokKategorie = 'instruction';
        $this->dokAktion = 'acknowledge';
        $this->dokWhatsApp = true;
        $this->dokumentFlash = '';
        $this->resetErrorBag('dokDatei');
        $this->showDokumentModal = true;
    }

    public function closeDokumentModal(): void
    {
        $this->showDokumentModal = false;
    }

    public function updatedDokKategorie(): void
    {
        $this->dokAktion = DokumentKategorie::exists($this->dokKategorie) ? DokumentKategorie::defaultAktion($this->dokKategorie) : 'none';
    }

    public function updatedDokDatei(): void
    {
        if ($this->dokTitel === '' && $this->dokDatei) {
            $this->dokTitel = (string) pathinfo($this->dokDatei->getClientOriginalName(), PATHINFO_FILENAME);
        }
    }

    /** @return list<int> */
    #[Computed]
    public function eingebuchteIds(): array
    {
        return EingebuchteFuerDokument::ids($this->eventId);
    }

    public function dokumentBereitstellen(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        if (!$this->dokDatei) {
            $this->addError('dokDatei', 'Bitte eine PDF auswählen.');

            return;
        }
        try {
            $e = app(DokumentService::class)->bereitstellen(
                (int) auth()->user()->currentTeam->id,
                [
                    'title'       => $this->dokTitel,
                    'category'    => $this->dokKategorie,
                    'action'      => $this->dokAktion,
                    'notify_mode' => $this->dokWhatsApp ? DokumentService::NOTIFY_WHATSAPP : DokumentService::NOTIFY_NONE,
                    'einstieg'    => 'veranstaltung',
                ],
                (string) file_get_contents($this->dokDatei->getRealPath()),
                (string) $this->dokDatei->getClientOriginalName(),
                $this->eingebuchteIds,
                $this->eventId,
                auth()->id(),
            );
        } catch (\InvalidArgumentException $ex) {
            $this->addError('dokDatei', $ex->getMessage());

            return;
        }
        DokumentHinweiseVersenden::starten($e['dokument']);
        $this->showDokumentModal = false;
        $this->dokDatei = null;
        unset($this->eventDokumente);
        $ohneWhatsApp = !$this->dokWhatsApp && DokumentKategorie::brauchtHandlung($this->dokAktion);
        $this->dokumentFlash = match (true) {
            $e['versand_noetig'] => "An {$e['empfaenger']} Eingebuchte bereitgestellt, WhatsApp läuft im Hintergrund — Stand auf der Dokumente-Seite.",
            $ohneWhatsApp        => "An {$e['empfaenger']} Eingebuchte bereitgestellt, ohne WhatsApp — Stand auf der Dokumente-Seite.",
            default              => "An {$e['empfaenger']} Eingebuchte abgelegt.",
        };
    }

    /** @return list<array{id:int, title:string, action_label:string, fortschritt:array}> */
    #[Computed]
    public function eventDokumente(): array
    {
        // Zahlen aus einer gruppierten Abfrage — keine Zustellungszeilen (und
        // kein signature_data) fuer einen Fortschrittstext laden.
        $docs = RecDocument::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->orderByDesc('id')
            ->get(['id', 'title', 'action']);
        $zahlen = DokumentZaehler::fuer($docs->pluck('id')->all());

        return $docs
            ->map(fn (RecDocument $d) => [
                'id'           => (int) $d->id,
                'title'        => (string) $d->title,
                'action_label' => DokumentKategorie::aktionLabel((string) $d->action),
                'fortschritt'  => DokumentFortschritt::ausZaehlern($zahlen[(int) $d->id] ?? DokumentZaehler::leer(), (string) $d->action),
            ])
            ->all();
    }

    public function closeAttachmentModal(): void
    {
        $this->showAttachmentModal = false;
        $this->attachmentEmployeeId = null;
        $this->attachmentEmployeeName = '';
        $this->attachmentUploads = [];
    }

    /** Effektive Eskalation dieser VA (Override oder Default) fuer die Kachel. */
    #[Computed]
    public function escalationEffective(): array
    {
        $e = $this->event;

        return DispoEscalationConfig::effective(
            $e->escalation_day, $e->escalation_time_1, $e->escalation_time_2, $e->escalation_time_3,
            $this->dispoSettings['escalation_defaults'],
            $e->escalation_date?->format('Y-m-d')
        );
    }

    /** Formular aus der VA vorbelegen (leere Zeiten = Standard). */
    private function loadEscalationForm(): void
    {
        $e = $this->event;
        $this->escDay   = in_array($e->escalation_day, [DispoEscalationConfig::DAY_EINSATZTAG, DispoEscalationConfig::DAY_DATUM], true)
            ? (string) $e->escalation_day : DispoEscalationConfig::DAY_VORTAG;
        $this->escTime1 = (string) ($e->escalation_time_1 ?? '');
        $this->escTime2 = (string) ($e->escalation_time_2 ?? '');
        $this->escTime3 = (string) ($e->escalation_time_3 ?? '');
        $this->escDate  = $e->escalation_date?->format('Y-m-d') ?? '';
    }

    /**
     * Fruehester Schichtbeginn ALLER kommenden Tage — fuer die Einsatztag-Pruefung.
     * Bewusst unabhaengig von $sendDay: der Override gilt fuer jeden Einsatztag
     * der VA, also muss die Schichtpruefung das auch (sonst validiert der
     * Anpassen-Dialog gegen einen veralteten Einzeltag aus dem Sende-Modal).
     */
    private function earliestVon(): ?string
    {
        $today = now()->toDateString();
        $von = $this->event->assignments
            ->filter(fn ($a) => $a->datum->format('Y-m-d') >= $today)
            ->pluck('von')
            ->filter(fn ($v) => DispoEscalationConfig::isTime($v))
            ->min();

        return $von !== null ? (string) $von : null;
    }

    /**
     * Validiert und speichert Modus/Zeiten an der VA. Fehler landen unter 'escTime1'.
     * @return bool true = gespeichert
     */
    private function persistEscalation(): bool
    {
        // "Nicht in der Vergangenheit" darf nur ein NEU gewaehltes Datum treffen:
        // ein bereits gespeichertes (inzwischen vergangenes) Datum wuerde sonst
        // jede unbeteiligte Aenderung an derselben Maske blockieren.
        $stored = $this->event->escalation_date?->format('Y-m-d');
        $dateChanged = $this->escDate !== ($stored ?? '');
        $today = now()->toDateString();
        // Die Schichtbeginn-Regel schuetzt das Vorausplanen (Eskalation am
        // Einsatztag muss vor Schichtbeginn durch sein). Laeuft der gewaehlte
        // Eskalationstag aber BEREITS (Datum == heute), ist der fruehste
        // Schichtbeginn zwangslaeufig Vergangenheit — die Regel wuerde dann
        // jedes Nachsteuern UND (weil der Versand mitspeichert) sogar den
        // Versand selbst blockieren (Befund 04.09., Nummern-Nachzug).
        // Bereits gefeuerte Stufen wiederholen sich ohnehin nicht (Stempel).
        $vonForCheck = ($this->escDay === DispoEscalationConfig::DAY_DATUM && $this->escDate === $today)
            ? null
            : $this->earliestVon();
        $errors = DispoEscalationConfig::validate(
            $this->escDay, $this->escTime1, $this->escTime2, $this->escTime3,
            $vonForCheck, $this->dispoSettings['escalation_defaults'],
            $this->escDate, $dateChanged ? $today : null, $this->eventDays[0] ?? null
        );
        if ($errors !== []) {
            $this->addError('escTime1', $errors[0]);
            return false;
        }

        $hasTimes = $this->escTime1 !== '';
        $dayStored = in_array($this->escDay, [DispoEscalationConfig::DAY_EINSATZTAG, DispoEscalationConfig::DAY_DATUM], true) ? $this->escDay : null;
        RecDispoEvent::query()->whereKey($this->eventId)->update([
            'escalation_day'    => $dayStored,
            'escalation_time_1' => $hasTimes ? $this->escTime1 : null,
            'escalation_time_2' => $hasTimes ? $this->escTime2 : null,
            'escalation_time_3' => $hasTimes ? $this->escTime3 : null,
            'escalation_date'   => $dayStored === DispoEscalationConfig::DAY_DATUM ? $this->escDate : null,
        ]);
        unset($this->event, $this->escalationEffective);

        return true;
    }

    /**
     * "Nur Eskalation speichern" im Sende-Modal (Kunde 03.09.): Nachjustieren
     * ohne Neuversand — die frueher eigene Kachel/das eigene Modal sind weg.
     */
    public bool $escSaved = false;

    /**
     * Sheran 13.11.2026: die zuletzt von Hand gewaehlte Eskalation dieser
     * Sitzung steht im Sende-Fenster als ANGEBOT — uebernommen wird sie erst
     * per Klick (Review 13.11.: automatisch vorbelegt waere sie beim Nachsenden
     * an eine eingetauschte Person still auf die ganze VA gegangen und haette
     * dort Offene vorzeitig zur Loeschung gemeldet).
     *
     * @var ?array{day:string, date:string, t1:string, t2:string, t3:string, label:string}
     */
    public ?array $escAngebot = null;

    /** Das Formular traegt gerade die per Klick uebernommene Eskalation (Hinweis in der Ansicht). */
    public bool $escUebernommen = false;

    public function saveEscalation(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->escSaved = $this->persistEscalation();
        if ($this->escSaved) {
            $this->eskalationMerken();
        }
    }

    /** Zurueck auf Team-Standard (Vortag, Default-Zeiten). */
    public function resetEscalation(): void
    {
        $this->eskalationAufStandard();
        $this->resetErrorBag('escTime1');
    }

    /** Wer die vorbelegte Eskalation anfasst, hat sie zu seiner gemacht — der Hinweis „übernommen“ stimmt dann nicht mehr. */
    public function updatedEscDay(): void { $this->escUebernommen = false; }
    public function updatedEscDate(): void { $this->escUebernommen = false; }
    public function updatedEscTime1(): void { $this->escUebernommen = false; }
    public function updatedEscTime2(): void { $this->escUebernommen = false; }
    public function updatedEscTime3(): void { $this->escUebernommen = false; }

    /** Formular auf Standard — auch der Hinweis „übernommen“ faellt damit weg. */
    private function eskalationAufStandard(): void
    {
        $this->escDay = DispoEscalationConfig::DAY_VORTAG;
        $this->escTime1 = $this->escTime2 = $this->escTime3 = '';
        $this->escDate = '';
        $this->escUebernommen = false;
    }

    /**
     * Nach erfolgreichem Speichern: die von Hand gewaehlte Eskalation fuer die
     * naechsten Veranstaltungen dieser Sitzung merken. Standard loescht den
     * Merker. Nebeninformation — ohne Sitzung (Tests) passiert nichts.
     */
    private function eskalationMerken(): void
    {
        $this->escUebernommen = false;
        $this->escAngebot = null;
        try {
            $merker = DispoEskalationsMerker::aus($this->escDay, $this->escDate, $this->escTime1, $this->escTime2, $this->escTime3);
            if ($merker === null) {
                session()->forget($this->eskalationMerkerSchluessel());
            } else {
                session([$this->eskalationMerkerSchluessel() => $merker]);
            }
        } catch (\Throwable) {
            // bewusst geschluckt
        }
    }

    /** Sitzungs-Schluessel je Team — die Standardzeiten sind Team-Einstellung. */
    private function eskalationMerkerSchluessel(): string
    {
        $teamId = 0;
        try {
            $teamId = (int) (auth()->user()?->currentTeam?->id ?? 0);
        } catch (\Throwable) {
            // ohne Auth (Tests) ein gemeinsamer Schluessel
        }

        return DispoEskalationsMerker::SESSION_KEY . '.' . $teamId;
    }

    /** Was liegt in der Sitzung, und passt es zu dieser VA? null = kein Angebot. */
    private function eskalationMerkerLesen(): ?array
    {
        try {
            $e = $this->event;
            $eigenerPlan = $e->escalation_day !== null || $e->escalation_time_1 !== null;

            return DispoEskalationsMerker::anwendbar(
                session($this->eskalationMerkerSchluessel()), $eigenerPlan, now()->toDateString()
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /** Beim Oeffnen des Sende-Fensters: nur das Angebot laden, das Formular bleibt der Stand der VA. */
    private function eskalationAngebotLaden(): void
    {
        $this->escUebernommen = false;
        $merker = $this->eskalationMerkerLesen();
        if ($merker === null) {
            $this->escAngebot = null;

            return;
        }
        try {
            $standard = $this->dispoSettings['escalation_defaults'];
        } catch (\Throwable) {
            $standard = []; // nur die Beschriftung — ohne Einstellungen steht dort „Standard“ ohne Zeiten
        }
        $this->escAngebot = $merker + ['label' => DispoEskalationsMerker::label($merker, $standard)];
    }

    /** Klick „Für diese Veranstaltung übernehmen“. Gespeichert wird wie bei jeder Anpassung erst beim Senden/Speichern. */
    public function eskalationUebernehmen(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->eskalationInsFormular();
        $this->resetErrorBag('escTime1');
    }

    private function eskalationInsFormular(): void
    {
        // Frisch aus der Sitzung, nicht aus $escAngebot: das kaeme vom Client.
        $merker = $this->eskalationMerkerLesen();
        $this->escAngebot = null;
        if ($merker === null) {
            return;
        }
        $this->escDay = $merker['day'];
        $this->escDate = $merker['date'];
        $this->escTime1 = $merker['t1'];
        $this->escTime2 = $merker['t2'];
        $this->escTime3 = $merker['t3'];
        $this->escUebernommen = true;
    }

    #[Computed]
    public function event(): RecDispoEvent
    {
        return RecDispoEvent::query()
            ->with([
                'alarmMessage',
                'attachments',
                'assignments' => fn ($q) => $q->with(['employee', 'reminderMessage', 'escalation1Message', 'escalation2Message'])->orderBy('datum')->orderBy('von'),
            ])
            ->findOrFail($this->eventId);
    }

    /**
     * Zeilenfilter der Desktop-Tabelle (Kunde 03.09.): '' (alle) | 'confirmed' |
     * 'read' | 'failed'. Reine Ansicht — die mobile Kartenliste bleibt bewusst
     * ungefiltert (Kunde: nur Desktop).
     *
     * In der Adresse (?filter=…), damit das Abzeichen der Uebersicht direkt auf
     * die gemeldeten Zeilen springt. (Der Knopf im Absage-Alarm oeffnet nur die
     * VA — Meta erlaubt den Platzhalter allein am Ende der URL.)
     */
    #[Url(as: 'filter', except: '')]
    public string $rowFilter = '';

    /**
     * Spaltenfilter der Tabelle wie in Excel (Kunde 05.10.): leeres Array = keine
     * Einschraenkung, sonst die angehakten Werte. Gefiltert wird ueber die Werte,
     * die in DIESER Veranstaltung vorkommen — ein freier Datumswaehler waere
     * sinnlos, eine VA kennt nur ihre eigenen Einsatztage.
     *
     * @var list<string> Y-m-d (loest den frueheren Einzel-Tagesfilter ab)
     */
    public array $rowDays = [];

    /** @var list<string> Anfangszeiten (Spalte "von"), z. B. '12:00' */
    public array $rowTimes = [];

    /** @var list<string> Taetigkeiten — was der Kunde "Qualifikation" nennt */
    public array $rowTaetigkeiten = [];

    /**
     * Spaltenfilter „Stempel“ (Markus 17.11.2026: „wer ist da, wer fehlt“): offen | eingecheckt | ausgecheckt | erledigt.
     * Wirkt nur bei eingeschalteter Zeiterfassung.
     *
     * @var list<string>
     */
    public array $rowStempel = [];

    public const STEMPEL_FILTER = [
        'offen' => 'fehlt noch',
        'eingecheckt' => 'ist da',
        // Sebastian 20.12.2026: 4 Stunden nach Schichtende noch eingecheckt — kein „ist da“ mehr.
        'vergessen' => 'nicht ausgecheckt',
        'ausgecheckt' => 'ausgecheckt',
        'erledigt' => 'erledigt',
    ];

    /**
     * Zeiten-Ansicht (Markus 19.12.2026: „eine extra Spalte einbauen, Pause mit anzeigen, dass wir auf Startzeit,
     * auf Pause, auf Endzeit filtern können. Wichtig ist auch, dass wir Anzeigen lassen können ist ungleich
     * gefiltert auf einen Wert.“). Schaltet die grosse Tabelle auf eine schlanke Zeiten-Tabelle um; geaendert
     * wird weiter nur im Fenster „Zeit“. Wirkt nur bei eingeschalteter Zeiterfassung.
     */
    public bool $zeitenAnsicht = false;

    /**
     * Stempel-Filter von vor dem Oeffnen der Zeiten-Ansicht. Der Eventzugang startet am Veranstaltungstag mit
     * „fehlt noch“ — in der Zeiten-Ansicht staenden damit nur leere Zeilen (Prüf-Lauf 20.12.2026).
     *
     * @var list<string>
     */
    public array $rowStempelVorZeiten = [];

    /** @var list<string> erfasster Start H:i in Ortszeit, '' = kein Start */
    public array $ztStart = [];
    /** „ist nicht“ statt „ist“ fuer die angehakten Startzeiten */
    public bool $ztStartNicht = false;

    /** @var list<string> erfasstes Ende H:i, '' = kein Ende */
    public array $ztEnde = [];
    public bool $ztEndeNicht = false;

    /** @var list<string> Pause in Minuten als Text, '' = noch offen */
    public array $ztPause = [];
    public bool $ztPauseNicht = false;

    /** Schnellfilter: nur Zeilen, deren Start, Ende oder Pause vom Plan abweicht. */
    public bool $ztAbweichung = false;

    /** Schnellfilter: nur Zeilen mit mehr als 10 Stunden Arbeitszeit (Markus 21.12.2026). */
    public bool $ztUeberZehn = false;

    private const ZEITEN_FILTER = ['ztStart' => 'start', 'ztEnde' => 'ende', 'ztPause' => 'pause'];
    private const ZEITEN_TITEL = ['start' => 'Start', 'ende' => 'Ende', 'pause' => 'Pause'];

    /** Spalten-Sortierung wie Excel (Kunde 04.09.): '' = Lieferreihenfolge (Datum/Zeit). */
    public string $rowSort = '';
    public string $rowSortDir = 'asc';

    /** Namens-/PNr-Suche ueber der Tabelle (Kunde 04.09.). */
    public string $rowSearch = '';

    /**
     * "Nur diesen Tag" — Klick auf eine Tageszeile der Dispo-Karte. Erneuter
     * Klick auf denselben Tag hebt die Einschraenkung wieder auf.
     */
    public function setRowDay(string $day): void
    {
        $known = array_column($this->dispoDays, 'datum');
        $this->rowDays = (in_array($day, $known, true) && $this->rowDays !== [$day]) ? [$day] : [];
    }

    /** Alle Spaltenfilter zuruecksetzen (Chip-Zeile "Alle Filter loeschen"). */
    public function resetRowFilters(): void
    {
        $this->rowDays = [];
        $this->rowTimes = [];
        $this->rowTaetigkeiten = [];
        $this->rowStempel = [];
        $this->rowSearch = '';
        $this->rowFilter = '';
        $this->zeitenFilterLeeren();
    }

    /**
     * Auswahlwerte der Spaltenfilter — nur was in DIESER Veranstaltung vorkommt,
     * mit Anzahl dahinter (Verhalten des Excel-Filters). Verschwundene und zur
     * Loeschung gemeldete zaehlen wie ueberall nicht mit.
     *
     * @return array{days: list<array{value:string,label:string,count:int}>, times: list<array{value:string,label:string,count:int}>, taetigkeiten: list<array{value:string,label:string,count:int}>}
     */
    #[Computed]
    public function rowFilterOptions(): array
    {
        return \Platform\Recruiting\Services\Zas\Dispo\DispoRowFilters::options($this->event->assignments);
    }

    /**
     * Aktive Spaltenfilter als entfernbare Chips — ohne sie sitzt man irgendwann
     * vor einer leeren Tabelle und weiss nicht, warum.
     *
     * @return list<array{prop:string, value:string, label:string}>
     */
    #[Computed]
    public function activeRowFilters(): array
    {
        $out = [];
        foreach ($this->rowDays as $v) {
            $out[] = ['prop' => 'rowDays', 'value' => (string) $v, 'label' => 'Datum: ' . \Illuminate\Support\Carbon::parse($v)->format('d.m.Y')];
        }
        foreach ($this->rowTimes as $v) {
            $out[] = ['prop' => 'rowTimes', 'value' => (string) $v, 'label' => 'Zeit ab: ' . $v];
        }
        foreach ($this->rowTaetigkeiten as $v) {
            $out[] = ['prop' => 'rowTaetigkeiten', 'value' => (string) $v, 'label' => 'Tätigkeit: ' . $v];
        }
        foreach ($this->stempelFilterWerte() as $v) {
            $out[] = ['prop' => 'rowStempel', 'value' => $v, 'label' => 'Stempel: ' . self::STEMPEL_FILTER[$v]];
        }
        if ($this->zeitenAn()) {
            $filter = $this->zeitenFilter();
            foreach (self::ZEITEN_FILTER as $prop => $feld) {
                $titel = self::ZEITEN_TITEL[$feld] . ($filter[$feld . '_nicht'] ? ' ist nicht' : '');
                foreach ($filter[$feld] as $v) {
                    $out[] = ['prop' => $prop, 'value' => $v, 'label' => $titel . ': ' . \Platform\Recruiting\Services\Zeit\DispoZeitenListe::beschriftung($feld, $v)];
                }
            }
            if ($filter['abweichung']) {
                $out[] = ['prop' => 'ztAbweichung', 'value' => '1', 'label' => 'Weicht vom Plan ab'];
            }
            if ($filter['ueber_zehn']) {
                $out[] = ['prop' => 'ztUeberZehn', 'value' => '1', 'label' => 'Über 10 Stunden'];
            }
        }

        return $out;
    }

    /** Einen einzelnen Chip entfernen. */
    public function removeRowFilter(string $prop, string $value): void
    {
        if ($prop === 'ztAbweichung' || $prop === 'ztUeberZehn') {
            $this->{$prop} = false;

            return;
        }
        if (isset(self::ZEITEN_FILTER[$prop])) {
            $this->{$prop} = array_values(array_diff(self::nurText($this->{$prop}), [$value]));
            if ($this->{$prop} === []) {
                // Ohne Wert gibt es nichts, was „nicht“ sein koennte — sonst klebte der Schalter am naechsten Haken.
                $this->{$prop . 'Nicht'} = false;
            }

            return;
        }
        if (!in_array($prop, ['rowDays', 'rowTimes', 'rowTaetigkeiten', 'rowStempel'], true)) {
            return;
        }
        $this->{$prop} = array_values(array_diff($this->{$prop}, [$value]));
    }

    // ---- Zeiten-Ansicht ----

    /** Ansicht an/aus. Beim Verlassen fallen ihre Filter und ihre Sortierung weg — die grosse Tabelle kennt sie nicht. */
    public function zeitenAnsichtUmschalten(): void
    {
        if (!$this->zeitAktiv) {
            $this->zeitenAnsicht = false;

            return;
        }
        $this->zeitenAnsicht = !$this->zeitenAnsicht;
        if ($this->zeitenAnsicht) {
            $this->rowStempelVorZeiten = self::nurText($this->rowStempel);
            $this->rowStempel = [];
        } else {
            // Zurueck kommt der alte Stempel-Filter nur, wenn in der Ansicht kein anderer gewaehlt wurde.
            if ($this->rowStempel === []) {
                $this->rowStempel = self::nurText($this->rowStempelVorZeiten);
            }
            $this->rowStempelVorZeiten = [];
            $this->zeitenFilterLeeren();
            if (in_array($this->rowSort, ['start', 'ende'], true)) {
                $this->rowSort = '';
                $this->rowSortDir = 'asc';
            }
        }
        unset($this->filteredAssignments, $this->zeitenZeilen, $this->zeitenOptionen, $this->zeitenAbweichend, $this->zeitenUeberZehn, $this->zeitenSumme, $this->zeitErledigbar, $this->rowFilterCounts, $this->rowStempelOptions);
    }

    /** Wirkt die Zeiten-Ansicht? Nur eingeschaltet UND bei laufender Zeiterfassung. */
    private function zeitenAn(): bool
    {
        return $this->zeitenAnsicht && $this->zeitAktiv;
    }

    private function zeitenFilterLeeren(): void
    {
        $this->ztStart = [];
        $this->ztStartNicht = false;
        $this->ztEnde = [];
        $this->ztEndeNicht = false;
        $this->ztPause = [];
        $this->ztPauseNicht = false;
        $this->ztAbweichung = false;
        $this->ztUeberZehn = false;
    }

    /** Nur Textwerte — die Felder sind oeffentlich, eine gebastelte Anfrage kann alles hineinlegen. */
    private static function nurText(mixed $werte): array
    {
        return array_values(array_map('strval', array_filter((array) $werte, fn ($v) => is_string($v) || is_int($v))));
    }

    /**
     * Die Filter der Zeiten-Ansicht in der Form von DispoZeitenListe::passt().
     *
     * @return array{start:list<string>,start_nicht:bool,ende:list<string>,ende_nicht:bool,pause:list<string>,pause_nicht:bool,abweichung:bool}
     */
    private function zeitenFilter(): array
    {
        $out = [];
        foreach (self::ZEITEN_FILTER as $prop => $feld) {
            $out[$feld] = self::nurText($this->{$prop});
            // Der Umschalter gilt auch schon ohne Haken (die Vorlage zeigt ihn so); gefiltert wird erst mit Werten.
            $out[$feld . '_nicht'] = (bool) $this->{$prop . 'Nicht'};
        }
        $out['abweichung'] = (bool) $this->ztAbweichung;
        $out['ueber_zehn'] = (bool) $this->ztUeberZehn;

        return $out;
    }

    /** Zahl am Knopf „Über 10 Stunden“ — unter den angezeigten Zeilen (wie zeitenAbweichend). */
    #[Computed]
    public function zeitenUeberZehn(): int
    {
        if (!$this->zeitenAn()) {
            return 0;
        }
        $zeilen = $this->zeitenZeilen;

        return $this->filteredAssignments->filter(fn ($a) => $zeilen[(int) $a->id]['ueber_zehn'] ?? false)->count();
    }

    /** Summe der Stunden (Arbeitszeit ohne Pause) der angezeigten Zeilen, „24:45“. Wer nicht ausgecheckt ist, zaehlt nicht. */
    #[Computed]
    public function zeitenSumme(): string
    {
        $summe = 0;
        if ($this->zeitenAn()) {
            $zeilen = $this->zeitenZeilen;
            foreach ($this->filteredAssignments as $a) {
                $summe += (int) ($zeilen[(int) $a->id]['minuten'] ?? 0);
            }
        }

        return \Platform\Recruiting\Zeit\ZeitRechner::alsStunden($summe);
    }

    /** Dieselben Filter fuer die Vorlage (dort gibt es keinen Zugriff auf private Methoden). */
    public function zeitenFilterFuerAnsicht(): array
    {
        return $this->zeitenFilter();
    }

    /**
     * Start, Ende, Pause und Stunden je Einbuchung (ID => Zeile) — nur wer stempeln kann (siehe stempelbar()).
     * Leer ohne Ansicht oder bei Schalter aus.
     *
     * @return array<int, array>
     */
    #[Computed]
    public function zeitenZeilen(): array
    {
        if (!$this->zeitenAn()) {
            return [];
        }
        $liste = app(\Platform\Recruiting\Services\Zeit\DispoZeitenListe::class);
        $karte = $this->zeitEintraege;
        $out = [];
        foreach ($this->event->assignments as $a) {
            if ($this->stempelbar($a)) {
                $out[(int) $a->id] = $liste->zeile($a, $karte[(int) $a->id] ?? null);
            }
        }

        return $out;
    }

    /** Die Zeilen der Zeiten-Ansicht nach den Spaltenfiltern der grossen Tabelle — OHNE die eigenen Zeiten-Filter. */
    private function zeitenAusschnitt(): array
    {
        $zeilen = $this->zeitenZeilen;
        $out = [];
        foreach ($this->spaltenAusschnitt() as $a) {
            if (isset($zeilen[(int) $a->id])) {
                $out[(int) $a->id] = $zeilen[(int) $a->id];
            }
        }

        return $out;
    }

    /**
     * Auswahlwerte fuer Start, Ende und Pause mit Anzahl. Gezaehlt ohne die eigenen Zeiten-Filter, sonst
     * verschwaende mit dem ersten Haken jeder andere Wert aus der Auswahl.
     *
     * @return array{start:list<array>,ende:list<array>,pause:list<array>}
     */
    #[Computed]
    public function zeitenOptionen(): array
    {
        $out = ['start' => [], 'ende' => [], 'pause' => []];
        if (!$this->zeitenAn()) {
            return $out;
        }
        $liste = app(\Platform\Recruiting\Services\Zeit\DispoZeitenListe::class);
        $zeilen = $this->zeitenAusschnitt();
        foreach (array_keys($out) as $feld) {
            $out[$feld] = $liste->optionen($zeilen, $feld);
        }

        return $out;
    }

    /**
     * Zahl am Knopf „Weicht vom Plan ab“: so viele Zeilen stehen nach dem Klick da — mit allen anderen Filtern,
     * der Status-Auswahl und der Suche. Der Knopf selbst zaehlt nicht mit (eingeschaltet bleibt die Zahl stehen).
     */
    #[Computed]
    public function zeitenAbweichend(): int
    {
        if (!$this->zeitenAn()) {
            return 0;
        }
        $zeilen = $this->zeitenZeilen;

        return $this->filteredAssignments->filter(fn ($a) => ($zeilen[(int) $a->id]['abweichung'] ?? []) !== [])->count();
    }

    /**
     * Kennzahlen JE EINSATZTAG (Kunde 22.09.) — die Karte zeigte bisher nur die
     * Summe ueber alle Tage, was bei Mehrtaegern nichts ueber den einzelnen Tag
     * sagt. Gleiche Zaehlweise wie die Gesamt-Karte: verschwundene und zur
     * Loeschung gemeldete zaehlen nicht mit.
     *
     * @return list<array{datum:string, label:string, total:int, confirmed:int, sent:int, declined:int, open:int}>
     */
    #[Computed]
    public function dispoDays(): array
    {
        return $this->event->assignments
            ->filter(fn ($a) => $a->missing_since === null && $a->deletion_marked_at === null)
            ->groupBy(fn ($a) => $a->datum->format('Y-m-d'))
            ->sortKeys()
            ->map(function ($rows, $datum) {
                $confirmed = $rows->whereNotNull('confirmed_at')->count();
                $declined = $rows->whereNotNull('declined_at')->count();

                return [
                    'datum'     => (string) $datum,
                    'label'     => \Illuminate\Support\Carbon::parse($datum)->format('d.m.'),
                    'total'     => $rows->count(),
                    'confirmed' => $confirmed,
                    'sent'      => $rows->whereNull('confirmed_at')->whereNull('declined_at')->whereNotNull('reminder_sent_at')->count(),
                    'declined'  => $declined,
                    'open'      => max(0, $rows->count() - $confirmed - $declined),
                ];
            })
            ->values()
            ->all();
    }

    public function sortRows(string $column): void
    {
        $spalten = ['datum', 'zeit', 'taetigkeit', 'mitarbeiter', 'chat'];
        if ($this->zeitenAn()) {
            $spalten = array_merge($spalten, ['start', 'ende']);
        }
        if (!in_array($column, $spalten, true)) {
            return;
        }
        if ($this->rowSort === $column) {
            // Dritter Klick hebt die Sortierung wieder auf (zurueck zur Lieferreihenfolge).
            if ($this->rowSortDir === 'asc') {
                $this->rowSortDir = 'desc';
            } else {
                $this->rowSort = '';
                $this->rowSortDir = 'asc';
            }
            return;
        }
        $this->rowSort = $column;
        $this->rowSortDir = 'asc';
    }

    /** @return \Illuminate\Support\Collection<int, RecDispoAssignment> */
    #[Computed]
    public function filteredAssignments()
    {
        $rows = $this->columnScope()->filter(fn ($a) => $this->rowMatchesFilter($a, $this->rowFilter));

        $q = mb_strtolower(trim($this->rowSearch));
        if ($q !== '') {
            $rows = $rows->filter(function ($a) use ($q) {
                // Beide Reihenfolgen: die Tabelle zeigt seit 13.11.2026 „Nachname, Vorname“.
                $vor = (string) ($a->employee->first_name ?? '');
                $nach = (string) ($a->employee->last_name ?? '');
                $name = mb_strtolower(trim($vor . ' ' . $nach) . '|' . trim($nach . ' ' . $vor) . '|' . \Platform\Recruiting\Support\NachnameZuerst::von($vor, $nach));
                return str_contains($name, $q)
                    || str_contains(mb_strtolower((string) $a->pnr_raw), $q)
                    || str_contains(mb_strtolower((string) ($a->employee->personnel_number ?? '')), $q);
            });
        }

        // Einzel-Callback-Form: die Mehrspalten-Form von sortBy() ignoriert
        // Closures in dieser Laravel-Version stillschweigend (Befund 04.09. —
        // nur die Datum-Spalte sortierte). Sekundaerkriterium steckt im Key.
        $desc = $this->rowSortDir === 'desc';
        $rows = match ($this->rowSort) {
            'datum'       => $rows->sortBy(fn ($a) => $a->datum->format('Y-m-d') . '|' . $a->von, SORT_REGULAR, $desc),
            'zeit'        => $rows->sortBy(fn ($a) => (string) $a->von . '|' . $a->datum->format('Y-m-d'), SORT_REGULAR, $desc),
            'taetigkeit'  => $rows->sortBy(fn ($a) => mb_strtolower(trim((string) $a->taetigkeit)) . '|' . $a->datum->format('Y-m-d') . $a->von, SORT_REGULAR, $desc),
            'mitarbeiter' => $rows->sortBy(fn ($a) => mb_strtolower(trim(($a->employee->last_name ?? 'zzz') . ' ' . ($a->employee->first_name ?? ''))), SORT_REGULAR, $desc),
            // Kunde 07.09.: nach ungelesenen Nachrichten sortieren (ungelesen -> mit Chat -> ohne).
            'chat'        => $rows->sortBy(function ($a) {
                $cid = $a->rec_employee_id ? ($this->identity['canon'][(int) $a->rec_employee_id] ?? (int) $a->rec_employee_id) : null;
                $thr = $cid !== null ? ($this->threadsByEmployee[$cid] ?? null) : null;
                return ($thr === null ? 2 : (!empty($thr['is_unread']) ? 0 : 1)) . '|' . $a->datum->format('Y-m-d') . $a->von;
            }, SORT_REGULAR, $desc),
            // Zeiten-Ansicht: nach dem erfassten Zeitpunkt (nicht der Uhrzeit — Nachtschichten); ohne Stempel
            // aufsteigend zuletzt, absteigend zuerst.
            'start', 'ende' => $this->zeitenAn()
                ? $rows->sortBy(function ($a) {
                    $e = $this->zeitEintraege[(int) $a->id] ?? null;
                    $t = $this->rowSort === 'start' ? $e?->kommen_at : $e?->gehen_at;

                    return $t === null ? PHP_INT_MAX : $t->getTimestamp();
                }, SORT_NUMERIC, $desc)
                : $rows,
            default       => $rows,
        };

        return $rows->values();
    }

    /** @return array{'':int, open:int, confirmed:int, declined:int, read:int, failed:int, suspected:int} */
    #[Computed]
    public function rowFilterCounts(): array
    {
        // Zaehlen im aktuellen Spalten-Ausschnitt, sonst passen die Pill-Zahlen
        // nicht zu dem, was die Tabelle zeigt.
        $scope = $this->columnScope();

        $counts = [];
        foreach (['', 'open', 'confirmed', 'declined', 'read', 'failed', 'suspected'] as $key) {
            $counts[$key] = $scope->filter(fn ($a) => $this->rowMatchesFilter($a, $key))->count();
        }

        return $counts;
    }

    /**
     * Die Zeilen nach den SPALTENfiltern (Datum/Zeit/Taetigkeit) — ohne den
     * Status-Filter. Tabelle und Pill-Zaehler teilen sich diesen Ausschnitt,
     * sonst zeigen die Pills Zahlen, die in der Tabelle nicht vorkommen.
     */
    private function columnScope(): \Illuminate\Support\Collection
    {
        $rows = $this->spaltenAusschnitt();
        if (!$this->zeitenAn()) {
            return $rows;
        }
        // Zeiten-Ansicht: nur wer stempeln kann, dazu ihre eigenen Filter (ist / ist nicht / weicht ab).
        $liste = app(\Platform\Recruiting\Services\Zeit\DispoZeitenListe::class);
        $zeilen = $this->zeitenZeilen;
        $filter = $this->zeitenFilter();

        return $rows->filter(fn ($a) => isset($zeilen[(int) $a->id]) && $liste->passt($zeilen[(int) $a->id], $filter));
    }

    /** Datum/Zeit/Taetigkeit und Stempel — die Spaltenfilter der grossen Tabelle, ohne die der Zeiten-Ansicht. */
    private function spaltenAusschnitt(): \Illuminate\Support\Collection
    {
        $rows = \Platform\Recruiting\Services\Zas\Dispo\DispoRowFilters::apply(
            $this->event->assignments,
            $this->rowDays,
            $this->rowTimes,
            $this->rowTaetigkeiten,
        );

        $stempel = $this->stempelFilterWerte();
        if ($stempel === []) {
            return $rows;
        }
        $karte = $this->zeitEintraege;

        return $rows->filter(fn ($a) => $this->stempelbar($a) && in_array($this->stempelZustand($a, $karte), $stempel, true));
    }

    /**
     * Zaehlt die Zeile im Stempel-Filter? Nur wer erwartet wird und stempeln kann: nicht verschwunden, nicht
     * zur Loeschung gemeldet, nicht abgesagt, mit zugeordneter Person. Sonst stuenden Abgesagte und
     * unbesetzte Plaetze fuer immer unter „fehlt noch“.
     */
    private function stempelbar(RecDispoAssignment $a): bool
    {
        return $a->missing_since === null && $a->deletion_marked_at === null
            && $a->declined_at === null && $a->rec_employee_id !== null;
    }

    /** Gueltige, angehakte Werte des Stempel-Filters; leer bei Schalter aus (dann gibt es die Spalte nicht). */
    private function stempelFilterWerte(): array
    {
        if ($this->rowStempel === [] || !$this->zeitAktiv) {
            return [];
        }

        return array_values(array_filter(
            array_keys(self::STEMPEL_FILTER),
            fn ($k) => in_array($k, $this->rowStempel, true),
        ));
    }

    /** @param array<int, \Platform\Recruiting\Zeit\ZeitEintrag> $karte */
    private function stempelZustand(RecDispoAssignment $a, array $karte): string
    {
        if (isset($this->zeitVergessen[(int) $a->id])) {
            return 'vergessen';
        }

        return ($karte[(int) $a->id] ?? null)?->zustand() ?? 'offen';
    }

    /**
     * Einbuchungen, die eingecheckt sind, obwohl das Fenster zum Auschecken vorbei ist (ID => true).
     * Leer bei Schalter aus.
     *
     * @return array<int, true>
     */
    #[Computed]
    public function zeitVergessen(): array
    {
        if (!$this->zeitAktiv) {
            return [];
        }
        $liste = app(\Platform\Recruiting\Services\Zeit\DispoZeitenListe::class);
        $karte = $this->zeitEintraege;
        $out = [];
        foreach ($this->event->assignments as $a) {
            $e = $karte[(int) $a->id] ?? null;
            if ($e !== null && $this->stempelbar($a) && $liste->nichtAusgecheckt($a, $e)) {
                $out[(int) $a->id] = true;
            }
        }

        return $out;
    }

    /**
     * Auswahlwerte des Stempel-Filters mit Anzahl — gezaehlt im Ausschnitt der uebrigen Spaltenfilter,
     * nur stempelbare Zeilen (siehe stempelbar()). Immer alle vier Werte (auch mit 0).
     *
     * @return list<array{value:string,label:string,count:int}>
     */
    #[Computed]
    public function rowStempelOptions(): array
    {
        if (!$this->zeitAktiv) {
            return [];
        }
        $karte = $this->zeitEintraege;
        $zahl = array_fill_keys(array_keys(self::STEMPEL_FILTER), 0);
        $spaeter = 0;
        $rows = \Platform\Recruiting\Services\Zas\Dispo\DispoRowFilters::apply($this->event->assignments, $this->rowDays, $this->rowTimes, $this->rowTaetigkeiten);
        foreach ($rows as $a) {
            if ($this->stempelbar($a)) {
                $zustand = $this->stempelZustand($a, $karte);
                $zahl[$zustand]++;
                if ($zustand === 'offen' && $a->late_marked_at !== null) {
                    $spaeter++;
                }
            }
        }
        $out = [];
        foreach (self::STEMPEL_FILTER as $wert => $label) {
            // Markus 20.11.: „dass ich sehe, dass von 10 die noch fehlen 5 noch kommen“
            if ($wert === 'offen' && $spaeter > 0) {
                $label .= ' · davon ' . $spaeter . ' ' . ($spaeter === 1 ? 'kommt' : 'kommen') . ' später';
            }
            $out[] = ['value' => $wert, 'label' => $label, 'count' => $zahl[$wert]];
        }

        return $out;
    }

    private function rowMatchesFilter(RecDispoAssignment $a, string $filter): bool
    {
        if ($filter === '') {
            return true; // "Alle" zeigt wirklich alles — auch Verschwundene/zur Loeschung Gemeldete.
        }

        // Alle Status-Filter zaehlen nur Zeilen, die noch im Rennen sind (Kunde 04.09.):
        // Verschwundene und zur Loeschung Gemeldete haben eigene Zustaende und sind
        // unter "Alle" weiterhin sichtbar.
        if ($a->missing_since !== null || $a->deletion_marked_at !== null) {
            return false;
        }

        return match ($filter) {
            'open'      => $a->confirmed_at === null && $a->declined_at === null,
            'declined'  => $a->declined_at !== null,
            'confirmed' => $a->confirmed_at !== null,
            // "gelesen" = Chip-Logik der Tabelle: angeschrieben, Nachricht gelesen, noch nicht bestaetigt.
            'read'      => $a->confirmed_at === null && $a->declined_at === null && $a->reminder_sent_at !== null && $a->reminderMessage?->status === 'read',
            // Gleiches Praedikat wie die rote Zeile der Dispo-Karte — nur AKTIVE Fehler.
            'failed'    => $a->hasActiveDeliveryFailure(),
            // Absage-Erkennung (Spec 2026-10-08): Tage mit offener Meldung.
            'suspected' => isset($this->suspectedAssignmentIds[(int) $a->id]),
            default     => true,
        };
    }

    // ---- Absage-Erkennung (Spec 2026-10-08): die KI meldet, der Disponent
    // entscheidet. Abgesagt wird nur ueber das bestehende Absage-Fenster.

    /** kanonische id => offene Meldungen (juengste zuerst) */
    #[Computed]
    public function declineReports(): array
    {
        return app(DispoDeclineReview::class)->openByEvent($this->eventId);
    }

    /** @return array<int,true> assignment_id => offen gemeldet */
    #[Computed]
    public function suspectedAssignmentIds(): array
    {
        $ids = [];
        foreach ($this->declineReports as $reports) {
            foreach ($reports as $report) {
                foreach ($report['assignment_ids'] as $id) {
                    $ids[(int) $id] = true;
                }
            }
        }

        return $ids;
    }

    /**
     * "Absage erfassen" aus der Meldung: oeffnet das bestehende Fenster,
     * vorbelegt mit den gemeldeten Tagen und dem Nachrichtentext. Portalsperre
     * und HR-Uebergabe bleiben Entscheidung des Disponenten.
     */
    public function openDeclineFromReport(): void
    {
        $reports = $this->declineReports[$this->chatEmployeeId] ?? [];
        $this->openDeclineModal();
        if (!$this->showDeclineModal || $reports === []) {
            return;
        }

        $reported = array_merge(...array_column($reports, 'assignment_ids'));
        $days = array_values(array_intersect(array_column($this->declineDayOptions, 'id'), $reported));
        if ($days !== []) {
            $this->declineDays = $days;
        }
        $this->declineNote = mb_substr('Per Nachricht (' . $reports[0]['at'] . '): „' . $reports[0]['excerpt'] . '“', 0, 1000);
    }

    /**
     * "Keine Absage": die angezeigten Meldungen verwerfen, sonst nichts. Die ids
     * kommen vom Client — der Dienst schraenkt auf Person + VA ein.
     *
     * @param list<int> $checkIds
     */
    public function dismissDeclineReport(array $checkIds = []): void
    {
        if ($this->blockedForEventOnly() || $this->chatEmployeeId === null) {
            return;
        }
        app(DispoDeclineReview::class)->dismissForPerson($this->eventId, $this->chatEmployeeId, auth()->id(), $checkIds);
        unset($this->declineReports, $this->suspectedAssignmentIds);
    }

    #[Computed]
    public function dispoSettings(): array
    {
        // dispo_*-Settings haengen am ZAS-Anker-Team, damit Public-Seite/Scheduler
        // dieselben Werte lesen; Fallback currentTeam wenn unkonfiguriert.
        $teamId = (int) (config('recruiting.zas.inbound_team_id') ?: auth()->user()->currentTeam->id);
        $settings = RecApplicantSettings::getOrCreateForTeam($teamId);

        return [
            'template_id'        => $settings->getSetting('dispo_confirmation_template_id') ? (int) $settings->getSetting('dispo_confirmation_template_id') : null,
            'escalation_enabled' => (bool) $settings->getSetting('dispo_escalation_enabled'),
            'escalation_defaults' => [
                1 => (string) ($settings->getSetting('dispo_escalation_time_1') ?: '14:00'),
                2 => (string) ($settings->getSetting('dispo_escalation_time_2') ?: '15:00'),
                3 => (string) ($settings->getSetting('dispo_escalation_time_3') ?: '16:00'),
            ],
        ];
    }

    /**
     * Distinkte kommende Einsatztage dieser VA (Y-m-d, sortiert). Nur bei
     * Mehrtages-VA (> 1) im Sende-Modal relevant — siehe Blade.
     *
     * @return list<string>
     */
    #[Computed]
    public function eventDays(): array
    {
        $today = now()->toDateString();

        return $this->event->assignments
            ->map(fn ($a) => $a->datum->format('Y-m-d'))
            ->filter(fn ($d) => $d >= $today)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Teamleitungen dieser VA (Kunden-Feedback 2): Kandidaten fuer die automatische
     * Ansprechpartner-Vorbelegung. Respektiert die Tages-Auswahl des Sende-Modals.
     *
     * @return list<array{employee_id:int, name:string, phone:?string, label:string}>
     */
    #[Computed]
    public function teamLeads(): array
    {
        $rows = $this->event->assignments->map(fn ($a) => [
            'employee_id' => $a->rec_employee_id,
            'taetigkeit'  => $a->taetigkeit,
            'datum'       => $a->datum->format('Y-m-d'),
        ])->all();
        $ids = array_values(array_unique(array_filter(array_column($rows, 'employee_id'))));
        $contacts = $ids === [] ? [] : app(DispoEmployeeGateway::class)->contacts($ids);

        return (new DispoTeamLeadResolver())->resolve(
            $rows,
            $contacts,
            (array) config('recruiting.zas.dispo_lead_taetigkeiten', ['Teamleitung']),
            $this->sendDay
        );
    }

    /** Uebernimmt eine Teamleitung (Button/Select) ins Ansprechpartner-Feld. */
    public function applyLead(?int $employeeId = null): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $employeeId ??= ($this->leadChoice !== '' ? (int) $this->leadChoice : null);
        foreach ($this->teamLeads as $lead) {
            if ($employeeId !== null && $lead['employee_id'] === $employeeId) {
                $this->ansprechpartner = $lead['label'];
                $this->leadChoice = (string) $employeeId;
                $this->refreshContactSource();
                return;
            }
        }
    }

    /** Effektiver Ansprechpartner der VA (Standard = Teamleitung, manuell ueberschreibbar) — fuer die Kachel. */
    #[Computed]
    public function contactEffective(): array
    {
        return DispoContactResolver::effective($this->event->ansprechpartner, $this->teamLeads);
    }

    /** Feld aus der VA vorbelegen: manuelle Ueberschreibung oder Standard-Teamleitung. */
    private function loadContactForm(): void
    {
        $leads = $this->teamLeads;
        $eff = DispoContactResolver::effective($this->event->ansprechpartner, $leads);
        $this->ansprechpartner = (string) ($eff['label'] ?? '');
        $this->contactSource = (string) ($eff['source'] ?? '');
        $this->leadChoice = $leads !== [] ? (string) $leads[0]['employee_id'] : '';
    }

    /** Herkunft nach jeder Eingabe neu bestimmen (Hinweistext im Formular). */
    private function refreshContactSource(): void
    {
        $eff = DispoContactResolver::effective($this->ansprechpartner, $this->teamLeads);
        $this->contactSource = (string) ($eff['source'] ?? '');
    }

    public function updatedAnsprechpartner(): void
    {
        $this->refreshContactSource();
    }

    /** "Standard verwenden": zurueck auf die Teamleitung (leert die manuelle Ueberschreibung beim Speichern). */
    public function useLeadDefault(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $leads = $this->teamLeads;
        $this->ansprechpartner = $leads !== [] ? $leads[0]['label'] : '';
        $this->leadChoice = $leads !== [] ? (string) $leads[0]['employee_id'] : '';
        $this->refreshContactSource();
    }

    /** Speichert NUR manuelle Ueberschreibungen; Standard/leer -> null (Vertrag DispoContactResolver). */
    private function persistContact(): void
    {
        RecDispoEvent::query()->whereKey($this->eventId)->update([
            'ansprechpartner' => DispoContactResolver::toStore($this->ansprechpartner, $this->teamLeads),
        ]);
        unset($this->event, $this->contactEffective);
    }

    public function openContactModal(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->loadContactForm();
        $this->resetErrorBag('ansprechpartner');
        $this->showContactModal = true;
    }

    public function saveContact(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->validate(['ansprechpartner' => 'nullable|string|max:255']);
        $this->persistContact();
        $this->showContactModal = false;
    }

    /**
     * Oeffnet das eigene Kleidung-Fenster auf der VA-Seite (Umzug 10/2026,
     * Muster openContactModal()). loadDressForm() zieht den Schnappschuss der
     * Taetigkeiten-Reihenfolge frisch — siehe $dressTaetigkeitenSnapshot.
     */
    public function openDressModal(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->loadDressForm();
        $this->dressSaved = false;
        $this->dressFromSend = false;
        $this->resetErrorBag('dressAck');
        $this->showDressModal = true;
    }

    /**
     * "aendern" in der Kleidung-Zusammenfassung des Sende-Fensters: wechselt
     * dorthin, OHNE ein zweites Fenster ueber dem ersten zu oeffnen.
     *
     * BEWUSST OHNE loadDressForm()/openDressModal(): das Sende-Fenster hat den
     * Formularzustand (dressAck, dressAll, dressByTaetigkeit, eventHinweis)
     * schon beim eigenen Oeffnen (openSendModal()) geladen — er steht korrekt
     * im Speicher, inklusive allem, was die Dispo seitdem getippt oder
     * angehakt hat (z. B. "Text in den Hinweis übernehmen"). Ein erneutes
     * loadDressForm() wuerde genau das aus der DB ueberschreiben und damit
     * wegwerfen, bevor "Nur Kleidung speichern" je lief. NICHT nachruesten,
     * auch nicht "zur Konsistenz mit openDressModal()" — das bringt den
     * Datenverlust zurueck (siehe DispoDressSendFormTest::test_open_dress_modal_from_send_keeps_the_already_loaded_form_state).
     */
    public function openDressModalFromSend(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->dressSaved = false;
        $this->dressFromSend = true;
        $this->showSendModal = false;
        $this->showDressModal = true;
    }

    /**
     * Rueckweg aus dem Kleidung-Fenster (Kunde-Wunsch): kam es ueber
     * "aendern" aus dem Sende-Fenster (dressFromSend), fuehrt Schliessen
     * dorthin zurueck statt alles zuzuklappen. BEWUSST OHNE
     * openSendModal() — das wuerde loadDressForm() erneut ausfuehren und
     * ungespeicherte Eingaben im Sende-Fenster verwerfen (siehe Kommentar
     * an openDressModalFromSend()). Nur die Schalter umlegen.
     */
    public function closeDressModal(): void
    {
        if ($this->dressFromSend) {
            $this->showDressModal = false;
            $this->showSendModal = true;
            $this->dressFromSend = false;

            return;
        }

        $this->showDressModal = false;
    }

    /**
     * "Speichern und zurueck" aus dem Kleidung-Fenster, wenn es ueber das
     * Sende-Fenster geoeffnet wurde. Blockt der Ack-Riegel (dressGateBlocks()
     * in saveDress()), bleibt das Fenster offen und die Fehlermeldung steht —
     * kein Rueckweg, solange der Text aus ZAS nicht gesehen wurde.
     */
    public function saveDressAndReturn(): void
    {
        $this->saveDress();

        // GEZIELT auf 'dressAck' pruefen, NICHT pauschal auf isNotEmpty():
        // der Fehler-Beutel ist komponentenweit EIN Bag. Wer vorher "Jetzt
        // senden" geklickt hat und an der Eskalations-Validierung
        // (escPlanDate/escTime1, siehe sendConfirmations()) oder der
        // Vorlaufzeit scheiterte, traegt dessen Fehler noch im Bag, waehrend
        // das Sende-Fenster laengst durch das Kleidung-Fenster ueberdeckt
        // ist. isNotEmpty() wuerde DANN blocken, obwohl saveDress() selbst
        // nichts beanstandet hat — der Rueckweg bliebe ohne sichtbaren Grund
        // zu. Einzig 'dressAck' ist der Schluessel, den der Kleidung-Pfad
        // (dressGateBlocks()) je setzt — siehe dort. NICHT auf isNotEmpty()
        // "vereinfachen", auch nicht aus Symmetrie-Gruenden.
        if ($this->getErrorBag()->has('dressAck')) {
            return;
        }

        $this->closeDressModal();
    }

    /**
     * @return array{groups: array<int,list<int>>, canon: array<int,int>, byCanon: array<int,list<int>>}
     *         Identitaet der disponierten MA dieser VA. groupsFor() schluesselt NUR ueber die
     *         angefragten (Einbuchungs-)ids — byCanon schluesselt zusaetzlich ueber die kanonische
     *         id selbst, damit z. B. das Chat-Panel (chatEmployeeId = kanonische id) die Gruppe
     *         auch dann findet, wenn die Person nur unter einem HOEHEREN Datensatz disponiert ist.
     */
    #[Computed]
    public function identity(): array
    {
        $ids = $this->event->assignments->pluck('rec_employee_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        $groups = app(DispoIdentityResolver::class)->groupsFor($ids);

        $byCanon = [];
        foreach ($groups as $group) {
            $byCanon[DispoIdentityGroups::canonical($group)] = $group;
        }

        return ['groups' => $groups, 'canon' => DispoIdentityGroups::canonicalMap($groups), 'byCanon' => $byCanon];
    }

    /** @return list<int> */
    #[Computed]
    public function channelIds(): array
    {
        return DispoChannelResolver::dispoChannelIds();
    }

    /** kanonische id => Thread-Info (siehe DispoThreadDirectory::threadsFor) */
    #[Computed]
    public function threadsByEmployee(): array
    {
        $ids = array_keys($this->identity['groups']);

        // Kanal DIESER Veranstaltung bevorzugen (Befund Tristan 22.09.): wer fuer
        // mehrere Filialen arbeitet, hat je Kanal ein eigenes Gespraech — im
        // VA-Chat gehoert das der Filiale, ueber die auch die Bestaetigung ging.
        return $ids === [] ? [] : app(DispoThreadDirectory::class)
            ->threadsFor($this->channelIds, $ids, $this->eventChannelId);
    }

    /**
     * kanonische id => [Y-m-d => H:i]: an diesem Tag „Wo bist du?" geschickt
     * (Kunde 09.10.) — faerbt die Sprechblase der Zeile dieses Tages. Alle
     * Gespraeche der Person, auch die anderer Filial-Kanaele.
     */
    #[Computed]
    public function chasedByEmployee(): array
    {
        $template = DispoChaseMarks::templateName();
        $dates = $this->event->assignments->pluck('datum')->filter();
        $ids = array_keys($this->identity['groups']);
        if ($template === null || $dates->isEmpty() || $ids === []) {
            return [];
        }
        $byPerson = array_map(
            fn (array $list) => array_column($list, 'thread_id'),
            app(DispoThreadDirectory::class)->allThreadsFor($this->channelIds, $ids)
        );

        return DispoChaseMarks::forPersons($byPerson, $template, $dates->min()->toDateString(), $dates->max()->toDateString());
    }

    /** Kanal-Id dieser Veranstaltung (Filiale), oder null wenn keiner aufloesbar ist. */
    #[Computed]
    public function eventChannelId(): ?int
    {
        $channel = app(DispoChannelResolver::class)->resolveForEvent($this->event);

        return $channel?->id !== null ? (int) $channel->id : null;
    }

    /**
     * Weitere Gespraeche der geoeffneten Person (andere Filial-Kanaele) — der
     * Umschalter im Chat-Kopf, damit eine Antwort auf einem anderen Kanal nicht
     * unsichtbar bleibt.
     *
     * @return list<array{thread_id:int, label:string, is_unread:bool, active:bool}>
     */
    #[Computed]
    public function chatOtherThreads(): array
    {
        if ($this->chatEmployeeId === null) {
            return [];
        }
        $all = app(DispoThreadDirectory::class)->allThreadsFor($this->channelIds, array_keys($this->identity['groups']));
        $rows = $all[$this->chatEmployeeId] ?? [];
        if (count($rows) < 2) {
            return [];
        }
        $activeId = $this->chatThread?->id;
        $map = $this->channelFilialeMap();

        return array_values(array_map(fn (array $r) => [
            'thread_id' => $r['thread_id'],
            'label'     => isset($map[$r['channel_id']])
                ? (Filialen::code($map[$r['channel_id']]) ?? ('#' . $map[$r['channel_id']]))
                : 'Sonstige',
            'is_unread' => $r['is_unread'],
            'active'    => $activeId !== null && (int) $activeId === $r['thread_id'],
        ], $rows));
    }

    /** Kanal-Id -> Filial-Nr (fuer die Beschriftung des Umschalters). */
    private function channelFilialeMap(): array
    {
        return $this->channelFilialeMapCache ??= RecDispoFilialeSettings::query()
            ->where('team_id', $this->settingsTeamId())
            ->whereIn('comms_channel_id', $this->channelIds)
            ->whereNotNull('comms_channel_id')
            ->pluck('filial_nr', 'comms_channel_id')
            ->map(fn ($nr) => (int) $nr)
            ->all();
    }

    private ?array $channelFilialeMapCache = null;

    /** Umschalten auf ein anderes Gespraech derselben Person. */
    public function switchChatThread(int $threadId): void
    {
        if ($this->chatEmployeeId === null) {
            return;
        }
        $all = app(DispoThreadDirectory::class)->allThreadsFor($this->channelIds, array_keys($this->identity['groups']));
        $allowed = array_column($all[$this->chatEmployeeId] ?? [], 'thread_id');
        if (!in_array($threadId, $allowed, true)) {
            return;
        }

        $this->chatThreadId = $threadId;
        unset($this->chatThread, $this->chat, $this->chatOtherThreads);
    }

    public function openChat(int $employeeId): void
    {
        $canon = $this->identity['canon'][$employeeId] ?? $employeeId;
        $this->chatEmployeeId = $canon;
        $this->chatThreadId = null; // sonst klebt die Auswahl an der naechsten Person
        $this->chatReply = '';
        $this->chatError = null;
        unset($this->threadsByEmployee, $this->chatThread, $this->chat, $this->chatOtherThreads);
        $this->chatThread?->markAsRead();
        $this->dispatch('sidebar-refresh');
    }

    public function closeChat(): void
    {
        $this->chatEmployeeId = null;
        $this->chatThreadId = null;
        $this->chatReply = '';
        $this->chatError = null;
        unset($this->chatThread, $this->chat, $this->chatOtherThreads);
    }

    /**
     * Kunde 03.09.: Chat als ungelesen zuruecklegen. Schliesst das Panel mit —
     * solange es offen ist, wuerde chat() den Thread beim naechsten Render
     * sofort wieder als gelesen markieren.
     */
    public function markChatUnread(): void
    {
        $this->chatThread?->markAsUnread();
        $this->closeChat();
        unset($this->threadsByEmployee);
        $this->dispatch('sidebar-refresh');
    }

    // ---- Absage erfassen (Kunde 04.09.): stoppt Eskalation + weitere Sendungen,
    // optional Portalsperre und Uebergabe an den HR-Desk (Clara). Wirkt auf alle
    // kommenden Einbuchungen der Person (Identitaetsgruppe) in DIESER VA.
    public bool $showDeclineModal = false;
    public string $declineReason = 'abgesagt';
    public string $declineNote = '';
    public $declineLock = false;
    public $declineHr = false;

    /**
     * Tagesauswahl der Absage (Kunde 18.09.): IDs der Einbuchungen, die abgesagt
     * werden. Vorher galt eine Absage immer fuer ALLE kommenden Tage — bei
     * Mehrtages-VAs nahm die Absage des Aufbautags die Person auch fuer die
     * Veranstaltungstage raus.
     *
     * @var list<int>
     */
    public array $declineDays = [];

    /**
     * Kommende, noch nicht abgesagte Einbuchungen der Person in DIESER VA —
     * die Auswahl im Absage-Fenster.
     *
     * @return list<array{id:int, datum:string, zeit:string, taetigkeit:string}>
     */
    #[Computed]
    public function declineDayOptions(): array
    {
        if ($this->chatEmployeeId === null) {
            return [];
        }
        $groupIds = $this->identity['byCanon'][$this->chatEmployeeId] ?? [$this->chatEmployeeId];
        $today = now()->toDateString();

        return $this->event->assignments
            ->filter(fn ($a) => in_array((int) $a->rec_employee_id, $groupIds, true)
                && $a->declined_at === null
                && $a->missing_since === null
                && $a->datum->format('Y-m-d') >= $today)
            ->sortBy(fn ($a) => $a->datum->format('Y-m-d') . '|' . $a->von)
            ->map(fn ($a) => [
                'id'         => (int) $a->id,
                'datum'      => $a->datum->format('d.m.Y'),
                'zeit'       => $a->von ? ($a->von . ($a->bis ? '–' . $a->bis : '')) : '—',
                'taetigkeit' => (string) ($a->taetigkeit ?? ''),
            ])
            ->values()
            ->all();
    }

    public function openDeclineModal(): void
    {
        if ($this->blockedForEventOnly() || $this->chatEmployeeId === null) {
            return;
        }
        $this->declineReason = 'abgesagt';
        $this->declineNote = '';
        $this->declineLock = false;
        $this->declineHr = false;
        unset($this->declineDayOptions);
        // Standard: alle kommenden Tage — der haeufige Fall bleibt ein Klick.
        $this->declineDays = array_column($this->declineDayOptions, 'id');
        $this->showDeclineModal = true;
    }

    public function saveDecline(): void
    {
        if ($this->blockedForEventOnly() || $this->chatEmployeeId === null) {
            return;
        }
        $this->validate([
            'declineReason' => 'required|in:krank,abgesagt',
            'declineNote'   => 'nullable|string|max:1000',
        ], [], ['declineNote' => 'Kommentar']);

        $groupIds = $this->identity['byCanon'][$this->chatEmployeeId] ?? [$this->chatEmployeeId];

        // Nur Tage aus der angebotenen Auswahl — kein Absagen per untergeschobener id.
        $allowed = array_column($this->declineDayOptions, 'id');
        $ids = array_values(array_intersect(array_map('intval', $this->declineDays), $allowed));
        if ($ids === []) {
            $this->addError('declineReason', 'Bitte mindestens einen Tag auswählen.');
            return;
        }

        $note = trim($this->declineNote);
        $updated = app(DispoDecline::class)->apply(
            $this->eventId,
            $ids,
            $groupIds,
            $this->declineReason,
            $note !== '' ? $note : null,
            (bool) $this->declineLock,
            (bool) $this->declineHr,
            auth()->id(),
        );

        if ($updated === 0) {
            $this->addError('declineReason', 'Keine kommende Einbuchung gefunden (bereits abgesagt?).');
            return;
        }

        // Offene Meldungen der Person gelten damit als uebernommen — auch wenn
        // der Disponent nur einen Teil der Tage abgesagt hat: entschieden ist.
        app(DispoDeclineReview::class)->acceptForPerson($this->eventId, $this->chatEmployeeId, auth()->id());

        $this->showDeclineModal = false;
        unset($this->event, $this->sendPreview, $this->declineDayOptions, $this->declineReports, $this->suspectedAssignmentIds);
    }

    /**
     * Manuell bestaetigen (Kunde 04.09., Esra-Fall): telefonische Zusage o. ae. —
     * bestaetigt alle kommenden Tage der Person in dieser VA, holt zur Loeschung
     * Gemeldete zurueck und entsperrt das Portal gruppenweit. Eskalation stoppt
     * von selbst (bestaetigt beendet sie).
     */
    public function manualConfirm(int $employeeId): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $canon = $this->identity['canon'][$employeeId] ?? $employeeId;
        $groupIds = $this->identity['byCanon'][$canon] ?? [$employeeId];

        app(DispoManualConfirm::class)->confirm($this->eventId, $groupIds, auth()->id());

        unset($this->event, $this->sendPreview);
    }

    /**
     * Absage zuruecknehmen (Kunde 18.09.): die Zeile ist wieder offen und laeuft
     * normal in Versand und Eskalation. Versand-Stempel bleiben stehen, damit
     * sichtbar bleibt, dass die Person schon angeschrieben war.
     */
    public function undoDecline(int $assignmentId): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $a = RecDispoAssignment::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->whereKey($assignmentId)
            ->first();
        if ($a === null || $a->rec_employee_id === null) {
            return;
        }
        $canon = $this->identity['canon'][(int) $a->rec_employee_id] ?? (int) $a->rec_employee_id;
        $groupIds = $this->identity['byCanon'][$canon] ?? [(int) $a->rec_employee_id];

        app(DispoDecline::class)->undo($a, $groupIds);

        unset($this->event, $this->sendPreview, $this->declineDayOptions);
    }

    /**
     * Marker „kommt später“ (Kunde 07.09. als „verspätet“; Markus 19./20.11.2026: der Teamleiter markiert,
     * wer sich gemeldet hat, dass er später kommt — nur Planung vor Ort, geht nicht an ZAS). Darum auch
     * mit dem Eventzugang setzbar.
     */
    public function toggleLate(int $assignmentId): void
    {
        $a = RecDispoAssignment::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->whereKey($assignmentId)
            ->first();
        if ($a === null) {
            return;
        }
        $a->late_marked_at = $a->late_marked_at === null ? now() : null;
        $a->late_marked_by_user_id = $a->late_marked_at !== null ? auth()->id() : null;
        $a->save();
        unset($this->event);
    }

    // ---- Zeiterfassung: Spalte „Stempel“ und Fenster „Zeit“ (Spec 2026-11-16 §4) ----

    /** Schalter zeit_stempeln_aktiv: aus heisst keine Spalte, kein Fenster, keine Aktion. */
    #[Computed]
    public function zeitAktiv(): bool
    {
        return app(\Platform\Recruiting\Services\Zeit\ZeitSchalter::class)->aktiv();
    }

    /**
     * Zeitdatensaetze aller Einbuchungen der Veranstaltung nach Einbuchungs-ID —
     * einmal geladen, nicht je Zeile. Leer ohne Abfrage bei Schalter aus.
     *
     * @return array<int, \Platform\Recruiting\Zeit\ZeitEintrag>
     */
    #[Computed]
    public function zeitEintraege(): array
    {
        return $this->zeitAktiv ? app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class)->fuerEvent($this->eventId) : [];
    }

    /** Daten des offenen Fensters; null ohne offenes Fenster, bei Schalter aus oder geaenderter Zeile. */
    #[Computed]
    public function zeitFenster(): ?array
    {
        if (!$this->zeitAktiv || !$this->showZeitModal || $this->zeitAssignmentId === null) {
            return null;
        }
        $a = $this->zeitEinbuchung();

        // Mit Verlauf auch fuer den Eventzugang: der Teamleiter „sieht Bearbeitungshistorie“ (Folie 9).
        return $a === null ? null : app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class)->fenster($a, true);
    }

    /** Die Einbuchung dieser Veranstaltung mit DERSELBEN Person wie beim Oeffnen, frisch geladen — sonst null. */
    private function zeitEinbuchung(): ?RecDispoAssignment
    {
        if ($this->zeitAssignmentId === null || $this->zeitEmployeeId === null) {
            return null;
        }

        return RecDispoAssignment::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->where('rec_employee_id', $this->zeitEmployeeId)
            ->whereKey($this->zeitAssignmentId)
            ->first();
    }

    /** Einbuchung weg oder Person gewechselt: Fenster zu (sonst bliebe der Poll aus), Hinweis ausserhalb. */
    private function zeitWeg(): void
    {
        $this->closeZeit();
        $this->zeitHinweis = 'Die Einbuchung hat sich geändert – bitte neu öffnen.';
    }

    /** Vor jedem Rendern: ein offenes Fenster, dessen Einbuchung nicht mehr passt, wird geschlossen. */
    private function zeitPruefeFenster(): void
    {
        if ($this->showZeitModal && (!$this->zeitAktiv || $this->zeitEinbuchung() === null)) {
            $this->zeitWeg();
        }
    }

    public const ZEIT_EVENTZUGANG = \Platform\Recruiting\Services\Zeit\DispoZeiten::EVENTZUGANG;
    public const ZEIT_NAME_FEHLT = 'Bitte zuerst den eigenen Namen auswählen.';

    /**
     * Wer bucht. Eigenes Konto: der Kontoname. Eventzugang (Sammelkonto, mehrere Teamleiter): der gewaehlte
     * Name mit dem Zusatz „(Eventzugang)“ — null, solange keiner gewaehlt ist (dann wird nichts geschrieben).
     */
    private function zeitAkteur(): ?\Platform\Recruiting\Zeit\ZeitAkteur
    {
        if (!$this->blockedForEventOnly()) {
            return new \Platform\Recruiting\Zeit\ZeitAkteur('user', auth()->id(), (string) auth()->user()?->name);
        }
        $name = $this->zeitTeamleiterName();
        // Listen-Modus: ein Name, der inzwischen aus den Vorschlaegen gefallen ist (Import, Absage), waere im
        // Auswahlfeld unsichtbar — dann gilt er nicht mehr, der Teamleiter waehlt neu.
        $vorschlaege = $this->zeitTeamleiterVorschlaege;
        if (!$this->zeitTeamleiterFrei && $vorschlaege !== [] && !in_array($name, $vorschlaege, true)) {
            $this->zeitTeamleiter = '';

            return null;
        }

        return $name === '' ? null : new \Platform\Recruiting\Zeit\ZeitAkteur('user', auth()->id(), $name . self::ZEIT_EVENTZUGANG);
    }

    /** Bereinigter Name: Steuerzeichen raus, Leerraum zusammengezogen, hoechstens 80 Zeichen. */
    private function zeitTeamleiterName(): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{C}]+/u', ' ', $this->zeitTeamleiter)));

        return mb_substr($name, 0, 80);
    }

    /**
     * Vorschlaege fuers Namensfeld des Eventzugangs: wer an DIESER Veranstaltung als Teamleiter eingebucht ist
     * (Taetigkeit enthaelt „teamleit“ oder ist „TL“), ohne Verschwundene und Abgesagte.
     *
     * @return list<string> „Vorname Nachname“
     */
    #[Computed]
    public function zeitTeamleiterVorschlaege(): array
    {
        $namen = [];
        foreach ($this->event->assignments as $a) {
            if ($a->employee === null || $a->missing_since !== null || $a->deletion_marked_at !== null || $a->declined_at !== null) {
                continue;
            }
            $t = mb_strtolower(trim((string) $a->taetigkeit));
            if ($t !== 'tl' && !str_contains($t, 'teamleit')) {
                continue;
            }
            $name = trim($a->employee->first_name . ' ' . $a->employee->last_name);
            if ($name !== '') {
                $namen[$name] = true;
            }
        }
        $namen = array_keys($namen);
        sort($namen, SORT_NATURAL | SORT_FLAG_CASE);

        return $namen;
    }

    /**
     * Start fuer den Eventzugang (nur bei eingeschalteter Zeiterfassung):
     *  - genau EIN eingebuchter Teamleiter → sein Name ist vorbelegt (bei mehreren muss gewaehlt werden,
     *    sonst stuende still der falsche im Verlauf);
     *  - laeuft die Veranstaltung heute, zeigt die Liste zuerst nur, wer noch fehlt (Markus 17.11.2026:
     *    „Check in erfolgt, Name verschwindet in der Uebersicht“) — als sichtbarer, abwaehlbarer Filter.
     */
    private function zeitStartEventzugang(): void
    {
        try {
            if (!$this->blockedForEventOnly() || !$this->zeitAktiv) {
                return;
            }
            $vorschlaege = $this->zeitTeamleiterVorschlaege;
            if (count($vorschlaege) === 1) {
                $this->zeitTeamleiter = $vorschlaege[0];
            }
            $heute = \Platform\Recruiting\Services\Zeit\ZeitAnzeige::ortszeit(now())->format('Y-m-d');
            foreach ($this->event->assignments as $a) {
                if ($a->datum !== null && $a->datum->format('Y-m-d') === $heute) {
                    $this->rowStempel = ['offen'];
                    break;
                }
            }
        } catch (\Throwable) {
            // Vorbelegung ist Komfort — ein Fehler hier darf die Seite nicht kosten.
        }
    }

    /** Eventzugang: zwischen Vorschlagsliste und freiem Namensfeld wechseln. */
    public function zeitTeamleiterFreiUmschalten(): void
    {
        $this->zeitTeamleiterFrei = !$this->zeitTeamleiterFrei;
        if (!$this->zeitTeamleiterFrei && !in_array($this->zeitTeamleiter, $this->zeitTeamleiterVorschlaege, true)) {
            $this->zeitTeamleiter = '';
        }
    }

    /**
     * Haken „Zeiten erfasst nur der Teamleiter“ an der Veranstaltung (Markus 17.11.2026). Nur mit eigener
     * Anmeldung. Query-Builder-Update: kein Model-Event, kein Export-Marker.
     */
    public function zeitNurTeamleiterSetzen(bool $an): void
    {
        if (!$this->zeitAktiv || $this->blockedForEventOnly()) {
            return;
        }
        // Setzen, nicht umschalten: klicken zwei Disponenten kurz nacheinander dasselbe an, bleibt es dabei.
        $neu = $an;
        RecDispoEvent::query()->whereKey($this->eventId)->update(['zeit_nur_teamleiter' => $neu]);
        unset($this->event);
        $this->zeitHinweis = $neu
            ? 'Bei dieser Veranstaltung erfasst nur noch der Teamleiter die Zeiten. Die Mitarbeiter können nicht selbst stempeln.'
            : 'Die Mitarbeiter können bei dieser Veranstaltung wieder selbst stempeln.';
    }

    /** Oeffnet das Fenster — auch fuer den Eventzugang (der Teamleiter bucht dort mit seinem Namen). */
    public function openZeit(int $assignmentId): void
    {
        if (!$this->zeitAktiv) {
            return;
        }
        $a = RecDispoAssignment::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->whereNotNull('rec_employee_id')
            ->whereKey($assignmentId)
            ->first();
        if ($a === null) {
            return;
        }
        $this->zeitAssignmentId = (int) $a->id;
        $this->zeitEmployeeId = (int) $a->rec_employee_id;
        $this->zeitMeldung = null;
        $this->zeitHinweis = null;
        $this->ueberhangFreigeber = '';
        $this->resetErrorBag();
        $this->zeitFormFuellen($a);
        $this->showZeitModal = true;
        unset($this->zeitFenster);
    }

    public function closeZeit(): void
    {
        $this->showZeitModal = false;
        $this->zeitAssignmentId = null;
        $this->zeitEmployeeId = null;
        $this->zeitStand = [];
        $this->zeitMeldung = null;
        $this->zeitGrund = '';
        $this->zeitOeffnenGrund = '';
        $this->waescheArtikel = 'hemd';
        $this->waescheAnzahl = '1';
        $this->waescheName = '';
        $this->waescheEuro = '';
        $this->ueberhangFreigeber = '';
        $this->resetErrorBag();
        unset($this->zeitFenster, $this->zeitWaesche);
    }

    /** Fuellt Formular und Schnappschuss aus dem Datensatz neu; der Grund wird geleert, ausser $grundBehalten. */
    private function zeitFormFuellen(RecDispoAssignment $a, bool $grundBehalten = false): void
    {
        $dienst = app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class);
        $f = $dienst->fenster($a, false);
        $this->zeitStand = $dienst->stand($f);
        $this->zeitKommen = $this->zeitStand['kommen'];
        $this->zeitGehen = $this->zeitStand['gehen'];
        $this->zeitPause = $this->zeitStand['pause'];
        $this->zeitBemerkung = (string) $f['bemerkung'];
        if (!$grundBehalten) {
            $this->zeitGrund = '';
            $this->zeitOeffnenGrund = '';
        }
    }

    private function zeitFehler(string $feld, string $text): void
    {
        $this->addError($feld, $text);
        $this->zeitMeldung = $text;
    }

    /** Weichen die Formularfelder vom Schnappschuss beim Oeffnen ab? (Grund zaehlt nicht — er ist kein Wert des Datensatzes.) */
    private function zeitUngespeichert(): bool
    {
        $s = $this->zeitStand;

        return trim($this->zeitKommen) !== ($s['kommen'] ?? '') || trim($this->zeitGehen) !== ($s['gehen'] ?? '')
            || trim($this->zeitPause) !== ($s['pause'] ?? '') || trim($this->zeitBemerkung) !== ($s['bemerkung'] ?? '');
    }

    /** Korrektur (art = korrektur). Zeiten sind Ortszeit; gespeichert wird UTC. */
    public function zeitSpeichern(): void
    {
        if (!$this->zeitAktiv) {
            return;
        }
        $a = $this->zeitEinbuchung();
        if ($a === null) {
            $this->zeitWeg();

            return;
        }
        $dienst = app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class);
        $this->resetErrorBag();
        $this->zeitMeldung = null;
        $akteur = $this->zeitAkteur();
        if ($akteur === null) {
            $this->zeitFehler('zeitTeamleiter', self::ZEIT_NAME_FEHLT);

            return;
        }

        // 1. Hat sich der Datensatz seit dem Oeffnen geaendert? Dann nichts schreiben (kein stilles Zurueckschreiben).
        $frisch = $dienst->stand($dienst->fenster($a, false));
        if ($frisch !== $this->zeitStand) {
            $this->zeitFormFuellen($a, true);
            unset($this->zeitVergessen, $this->zeitenZeilen, $this->zeitenOptionen, $this->zeitenAbweichend, $this->zeitenUeberZehn, $this->zeitenSumme, $this->zeitEintraege, $this->zeitFenster);
            $this->zeitMeldung = 'Der Eintrag wurde inzwischen geändert – bitte prüfen und erneut speichern.';

            return;
        }

        // 2. Eingaben pruefen, bevor der Dienst gefragt wird (damit jede Meldung zum Fehler passt).
        $kommenText = trim($this->zeitKommen);
        $gehenText = trim($this->zeitGehen);
        $kommen = $kommenText === '' ? null : \Platform\Recruiting\Services\Zeit\ZeitAnzeige::ausEingabe($kommenText);
        $gehen = $gehenText === '' ? null : \Platform\Recruiting\Services\Zeit\ZeitAnzeige::ausEingabe($gehenText);
        if ($kommenText !== '' && $kommen === null) {
            $this->zeitFehler('zeitKommen', 'Bitte Datum und Uhrzeit prüfen.');

            return;
        }
        if ($gehenText !== '' && $gehen === null) {
            $this->zeitFehler('zeitGehen', 'Bitte Datum und Uhrzeit prüfen.');

            return;
        }
        $pause = trim($this->zeitPause);
        if ($pause !== '' && (!ctype_digit($pause) || (int) $pause > 600)) {
            $this->zeitFehler('zeitPause', 'Bitte eine ganze Zahl zwischen 0 und 600 eingeben.');

            return;
        }
        $grund = trim($this->zeitGrund);
        if (mb_strlen($grund) > 255) {
            $this->zeitFehler('zeitGrund', 'Bitte höchstens 255 Zeichen.');

            return;
        }
        if ($kommen === null && $gehen !== null) {
            $this->zeitFehler('zeitKommen', 'Kommen kann nur zusammen mit Gehen geleert werden.');

            return;
        }
        if ($kommen !== null && $gehen !== null && $gehen->lt($kommen)) {
            $this->zeitFehler('zeitGehen', 'Gehen liegt vor Kommen.');

            return;
        }

        // 3. Nur senden, was vom Schnappschuss abweicht. Das Feld ist minutengenau, der Stempel sekundengenau —
        //    ein unveraendertes Feld darf die Sekunden nicht ueberschreiben.
        $stand = $this->zeitStand;
        $werte = [];
        if ($kommenText !== $stand['kommen']) {
            $werte['kommen_at'] = $kommen;
        }
        if ($gehenText !== $stand['gehen']) {
            $werte['gehen_at'] = $gehen;
        }
        if ($pause !== $stand['pause']) {
            $werte['pause_minuten'] = $pause === '' ? null : (int) $pause;
        }
        $bemerkung = trim($this->zeitBemerkung);
        if ($bemerkung !== $stand['bemerkung']) {
            $werte['bemerkung'] = $bemerkung === '' ? null : $bemerkung;
        }

        $status = $dienst->korrigieren($a, $akteur, $werte, $grund);
        if ($grund === '') {
            $this->addError('zeitGrund', 'Bitte einen Grund angeben.');
        }
        $this->zeitNachSchreiben($a, $status);
    }

    public function zeitJetztKommen(): void
    {
        if (!$this->zeitAktiv) {
            return;
        }
        $a = $this->zeitEinbuchung();
        if ($a === null) {
            $this->zeitWeg();

            return;
        }
        $this->resetErrorBag();
        $akteur = $this->zeitAkteur();
        if ($akteur === null) {
            $this->zeitFehler('zeitTeamleiter', self::ZEIT_NAME_FEHLT);

            return;
        }
        // Ungespeicherte Eingaben wuerden beim Neu-Fuellen kommentarlos verschwinden.
        if ($this->zeitUngespeichert()) {
            $this->zeitMeldung = 'Bitte erst speichern oder die Eingaben verwerfen.';

            return;
        }
        $this->zeitNachSchreiben($a, app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class)->jetztKommen($a, $akteur), 'kommen');
    }

    public function zeitJetztGehen(): void
    {
        if (!$this->zeitAktiv) {
            return;
        }
        $a = $this->zeitEinbuchung();
        if ($a === null) {
            $this->zeitWeg();

            return;
        }
        $this->resetErrorBag();
        $akteur = $this->zeitAkteur();
        if ($akteur === null) {
            $this->zeitFehler('zeitTeamleiter', self::ZEIT_NAME_FEHLT);

            return;
        }
        // Ungespeicherte Eingaben wuerden beim Neu-Fuellen kommentarlos verschwinden.
        if ($this->zeitUngespeichert()) {
            $this->zeitMeldung = 'Bitte erst speichern oder die Eingaben verwerfen.';

            return;
        }
        $this->zeitNachSchreiben($a, app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class)->jetztGehen($a, $akteur), 'gehen');
    }

    /** Ausgecheckte, noch nicht gesperrte Datensaetze unter den aktuell GEFILTERTEN Zeilen. */
    #[Computed]
    public function zeitErledigbar(): int
    {
        if (!$this->zeitAktiv) {
            return 0;
        }
        $karte = $this->zeitEintraege;
        $n = 0;
        foreach ($this->filteredAssignments as $a) {
            if (($karte[(int) $a->id] ?? null)?->zustand() === 'ausgecheckt') {
                $n++;
            }
        }

        return $n;
    }

    /** Wieder oeffnen: eigene Anmeldung ja (Liste in den Einstellungen kann einschraenken), Eventzugang nie. */
    #[Computed]
    public function zeitDarfOeffnen(): bool
    {
        return $this->zeitAktiv && !$this->blockedForEventOnly()
            && app(\Platform\Recruiting\Services\Zeit\ZeitSchalter::class)->darfEntsperren(auth()->user());
    }

    /** „Erledigt“ im Fenster: sperrt fuer alle. Nur den gesehenen, gespeicherten Stand — nie ungespeicherte Eingaben. */
    public function zeitErledigt(): void
    {
        if (!$this->zeitAktiv) {
            return;
        }
        $a = $this->zeitEinbuchung();
        if ($a === null) {
            $this->zeitWeg();

            return;
        }
        $dienst = app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class);
        $this->resetErrorBag();
        $this->zeitMeldung = null;
        $akteur = $this->zeitAkteur();
        if ($akteur === null) {
            $this->zeitFehler('zeitTeamleiter', self::ZEIT_NAME_FEHLT);

            return;
        }

        // 1. Hat sich der Datensatz seit dem Oeffnen geaendert? Dann nichts besiegeln, was der Disponent nie gesehen hat.
        $frisch = $dienst->stand($dienst->fenster($a, false));
        if ($frisch !== $this->zeitStand) {
            $this->zeitFormFuellen($a, true);
            unset($this->zeitVergessen, $this->zeitenZeilen, $this->zeitenOptionen, $this->zeitenAbweichend, $this->zeitenUeberZehn, $this->zeitenSumme, $this->zeitEintraege, $this->zeitFenster, $this->zeitErledigbar);
            $this->zeitMeldung = 'Der Eintrag wurde inzwischen geändert – bitte prüfen und erneut speichern.';

            return;
        }

        // 2. Ungespeicherte Formular-Eingaben werden nicht mitgespeichert — also auch nicht stillschweigend verworfen.
        if ($this->zeitUngespeichert()) {
            $this->zeitMeldung = 'Bitte erst speichern, dann als erledigt markieren.';

            return;
        }

        $this->zeitNachSchreiben($a, $dienst->erledigt($a, $akteur), 'erledigt');
    }

    /** Sammel-Aktion ueber die aktuell gefilterten Zeilen; die Anzahl wird HIER neu ermittelt. */
    public function zeitAlleErledigt(): void
    {
        if (!$this->zeitAktiv) {
            return;
        }
        $akteur = $this->zeitAkteur();
        if ($akteur === null) {
            $this->zeitHinweis = self::ZEIT_NAME_FEHLT;

            return;
        }
        unset($this->filteredAssignments, $this->zeitenZeilen, $this->zeitenOptionen, $this->zeitenAbweichend, $this->zeitenUeberZehn, $this->zeitenSumme);
        $dienst = app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class);
        $n = $dienst->alleErledigt($this->filteredAssignments, $akteur);
        unset($this->zeitVergessen, $this->zeitenZeilen, $this->zeitenOptionen, $this->zeitenAbweichend, $this->zeitenUeberZehn, $this->zeitenSumme, $this->zeitEintraege, $this->zeitFenster, $this->zeitErledigbar, $this->filteredAssignments, $this->rowStempelOptions, $this->rowFilterCounts);
        $this->zeitHinweis = $n === 0
            ? 'Keine ausgecheckten Einträge zu markieren.'
            : ($n === 1 ? '1 Eintrag als erledigt markiert.' : $n . ' Einträge als erledigt markiert.');
        if ($dienst->uebersprungen > 0) {
            $this->zeitHinweis = ($n === 0 ? '' : $this->zeitHinweis . ' ')
                . ($dienst->uebersprungen === 1 ? '1 Eintrag' : $dienst->uebersprungen . ' Einträge')
                . ' über dem Bedarf: bitte erst festhalten, ob der Kunde zahlt.';
        }
        unset($this->zeitUeberhaenge);
        if ($this->showZeitModal && ($a = $this->zeitEinbuchung()) !== null) {
            $this->zeitFormFuellen($a, true);
        }
    }

    /** „Wieder oeffnen“: nie mit dem Eventzugang; Recht serverseitig geprueft, Pflicht-Grund. */
    public function zeitOeffnen(): void
    {
        if (!$this->zeitAktiv || $this->blockedForEventOnly()) {
            return;
        }
        $a = $this->zeitEinbuchung();
        if ($a === null) {
            $this->zeitWeg();

            return;
        }
        $this->resetErrorBag();
        // Hier nie null: der Riegel oben laesst den Eventzugang nicht durch.
        $akteur = $this->zeitAkteur();
        if ($akteur === null) {
            return;
        }
        $status = app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class)->oeffnen($a, $akteur, $this->zeitOeffnenGrund, auth()->user());
        if ($status === 'ungueltig') {
            $this->addError('zeitOeffnenGrund', 'Bitte einen Grund angeben.');
        }
        $this->zeitNachSchreiben($a, $status, 'oeffnen');
    }

    // ---- Über Bedarf eingecheckt (DispoUeberhang) ----

    /**
     * Vormerkungen „ueber Bedarf“ der Veranstaltung nach Einbuchungs-ID — fuer das Zeichen in der
     * Stempel-Spalte. Leer ohne Abfrage bei Schalter aus; ein Fehler heisst „keine“.
     *
     * @return array<int, \Platform\Recruiting\Models\RecZeitUeberhang>
     */
    #[Computed]
    public function zeitUeberhaenge(): array
    {
        if (!$this->zeitAktiv) {
            return [];
        }
        try {
            return app(\Platform\Recruiting\Services\Zeit\DispoUeberhang::class)->fuerEvent($this->eventId);
        } catch (\Throwable) {
            return [];
        }
    }

    public function ueberhangKundeZahlt(): void
    {
        $this->ueberhangEntscheiden(\Platform\Recruiting\Models\RecZeitUeberhang::KUNDE_ZAHLT);
    }

    public function ueberhangKundeZahltNicht(): void
    {
        $this->ueberhangEntscheiden(\Platform\Recruiting\Models\RecZeitUeberhang::KUNDE_ZAHLT_NICHT);
    }

    /** Gleicher Riegel wie bei Zeit und Wäsche: Schalter, Einbuchung unveraendert, Name am Eventzugang. */
    private function ueberhangEntscheiden(string $entscheidung): void
    {
        if (!$this->zeitAktiv) {
            return;
        }
        $a = $this->zeitEinbuchung();
        if ($a === null) {
            $this->zeitWeg();

            return;
        }
        $this->resetErrorBag();
        $akteur = $this->zeitAkteur();
        if ($akteur === null) {
            $this->zeitFehler('zeitTeamleiter', self::ZEIT_NAME_FEHLT);

            return;
        }
        $status = app(\Platform\Recruiting\Services\Zeit\DispoUeberhang::class)->entscheiden($a, $akteur, $entscheidung, $this->ueberhangFreigeber);
        unset($this->zeitFenster, $this->zeitUeberhaenge);
        if ($status === 'ungueltig') {
            $this->addError('ueberhangFreigeber', 'Bitte den Namen der Person eintragen, die beim Kunden freigegeben hat.');
        }
        $this->zeitMeldung = match ($status) {
            'ok', 'unveraendert' => null,
            'ungueltig' => 'Für „Kunde zahlt“ bitte den Namen des Freigebenden eintragen.',
            'gesperrt' => 'Der Eintrag ist erledigt und gesperrt.',
            'keiner' => 'Für diese Person ist nichts zu entscheiden.',
            default => 'Das geht gerade nicht.',
        };
        if ($status === 'ok') {
            $this->ueberhangFreigeber = '';
        }
    }

    // ---- Ende vom Mitarbeiter nachgemeldet (ZeitNachmelden) ----

    /**
     * Offene Nachmeldungen der Veranstaltung nach Einbuchungs-ID (Uhrzeit) — fuer das Zeichen in der
     * Stempel-Spalte und die Hinweiszeile ueber der Tabelle. Leer bei Schalter aus; ein Fehler heisst „keine“.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function zeitNachmeldungen(): array
    {
        if (!$this->zeitAktiv) {
            return [];
        }
        try {
            return app(\Platform\Recruiting\Services\Zeit\ZeitNachmelden::class)->fuerEvent($this->eventId);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * „So übernehmen“ im Fenster „Zeit“ (Markus 16.12.2026: Freigabe durch den Projektleiter im HCM).
     * Gleicher Riegel wie bei den anderen Zeit-Aktionen: Schalter, Einbuchung unveraendert, Name am Eventzugang,
     * keine ungespeicherten Eingaben. $gesehen = die Angabe, wie sie im Fenster stand: hat der Mitarbeiter sie
     * inzwischen geaendert, wird nichts geschrieben.
     * Der Eventzugang (Teamleiter vor Ort) gibt nicht frei — Markus: „durch den Projektleiter … im HCM nicht
     * durch den Teamleiter“. Zeiten von Hand eintragen kann er weiter wie bisher.
     */
    public function nachmeldungUebernehmen(?string $gesehen = null): void
    {
        if (!$this->zeitAktiv) {
            return;
        }
        if ($this->zeitAssignmentId === null) {
            return;
        }
        if ($this->blockedForEventOnly()) {
            $this->zeitMeldung = 'Nachgemeldete Zeiten gibt die Projektleitung mit eigener Anmeldung frei.';

            return;
        }
        $a = $this->zeitEinbuchung();
        if ($a === null) {
            $this->zeitWeg();

            return;
        }
        $this->resetErrorBag();
        $akteur = $this->zeitAkteur();
        if ($akteur === null) {
            $this->zeitFehler('zeitTeamleiter', self::ZEIT_NAME_FEHLT);

            return;
        }
        if ($this->zeitUngespeichert()) {
            $this->zeitMeldung = 'Bitte erst speichern oder die Eingaben verwerfen.';

            return;
        }
        $status = app(\Platform\Recruiting\Services\Zeit\DispoZeiten::class)->nachmeldungUebernehmen($a, $akteur, $gesehen === null ? null : mb_substr($gesehen, 0, 40));
        if ($status === 'aus') {
            return;
        }
        $this->zeitNachSchreiben($a, $status, 'nachmeldung');
    }

    // ---- Wäsche im Fenster „Zeit“ ----

    /** Posten und Rechnung der offenen Einbuchung; null ohne offenes Fenster. */
    #[Computed]
    public function zeitWaesche(): ?array
    {
        if (!$this->zeitAktiv || !$this->showZeitModal) {
            return null;
        }
        $a = $this->zeitEinbuchung();

        return $a === null ? null : app(\Platform\Recruiting\Services\Zeit\DispoWaesche::class)->liste($a);
    }

    public function waescheAusgeben(): void
    {
        $preisCent = 0;
        if ($this->waescheArtikel === \Platform\Recruiting\Services\Zeit\Waesche\WaescheArtikel::SONSTIGES) {
            $euro = str_replace(',', '.', trim($this->waescheEuro));
            $preisCent = preg_match('/^\d{1,4}(\.\d{1,2})?$/', $euro) ? (int) round(((float) $euro) * 100) : -1;
            if ($preisCent < 0 || $preisCent > \Platform\Recruiting\Services\Zeit\DispoWaesche::MAX_PREIS_CENT) {
                $this->zeitFehler('waescheEuro', 'Bitte einen Preis bis 1.000 € angeben, z. B. 19,90.');

                return;
            }
        }
        $anzahl = ctype_digit(trim($this->waescheAnzahl)) ? (int) trim($this->waescheAnzahl) : 0;
        $status = $this->waescheSchreiben(fn ($dienst, $a, $akteur) => $dienst->ausgeben($a, $this->waescheArtikel, $anzahl, $akteur, $this->waescheName, $preisCent));
        if ($status === 'ok') {
            $this->waescheAnzahl = '1';
            $this->waescheName = '';
            $this->waescheEuro = '';
        }
    }

    /** $zurueck kommt als Text aus der Auswahl ($event.target.value). */
    public function waescheZurueck(int $postenId, mixed $zurueck): void
    {
        $wert = is_int($zurueck) ? $zurueck : (ctype_digit(trim((string) $zurueck)) ? (int) trim((string) $zurueck) : -1);
        $this->waescheSchreiben(fn ($dienst, $a, $akteur) => $dienst->zurueck($a, $postenId, $wert, $akteur));
    }

    public function waescheEntfernen(int $postenId): void
    {
        $this->waescheSchreiben(fn ($dienst, $a, $akteur) => $dienst->entfernen($a, $postenId));
    }

    /**
     * Gemeinsamer Riegel: Schalter, Einbuchung unverändert, Name des Teamleiters am Eventzugang.
     *
     * @param \Closure(\Platform\Recruiting\Services\Zeit\DispoWaesche, RecDispoAssignment, \Platform\Recruiting\Zeit\ZeitAkteur): string $schritt
     */
    private function waescheSchreiben(\Closure $schritt): string
    {
        if (!$this->zeitAktiv) {
            return 'aus';
        }
        $a = $this->zeitEinbuchung();
        if ($a === null) {
            $this->zeitWeg();

            return 'weg';
        }
        $this->resetErrorBag();
        $akteur = $this->zeitAkteur();
        if ($akteur === null) {
            $this->waescheStand++;
            $this->zeitFehler('zeitTeamleiter', self::ZEIT_NAME_FEHLT);

            return 'name';
        }
        $status = $schritt(app(\Platform\Recruiting\Services\Zeit\DispoWaesche::class), $a, $akteur);
        $this->waescheStand++;
        unset($this->zeitWaesche);
        $this->zeitMeldung = match ($status) {
            'ok' => null,
            'gesperrt' => 'Die Zeit ist erledigt – die Wäsche ist damit gesperrt.',
            'ungueltig' => 'Bitte Artikel, Anzahl (1–' . \Platform\Recruiting\Services\Zeit\DispoWaesche::MAX_ANZAHL . ') und bei „Sonstiges“ Bezeichnung und Preis prüfen.',
            'weg' => 'Der Posten ist nicht mehr da – die Liste ist neu geladen.',
            default => 'Das geht gerade nicht.',
        };

        return $status;
    }

    /** Meldung zum Ergebnis; bei ok Formular und Schnappschuss neu fuellen. Cache der Spalte und des Fensters verwerfen. */
    private function zeitNachSchreiben(RecDispoAssignment $a, string $status, string $aktion = 'speichern'): void
    {
        // Auch die gefilterten Zeilen und Zaehler: der Stempel-Filter haengt am Zustand, der sich gerade geaendert hat.
        unset($this->zeitVergessen, $this->zeitenZeilen, $this->zeitenOptionen, $this->zeitenAbweichend, $this->zeitenUeberZehn, $this->zeitenSumme, $this->zeitEintraege, $this->zeitFenster, $this->filteredAssignments, $this->rowStempelOptions, $this->zeitErledigbar, $this->rowFilterCounts, $this->zeitUeberhaenge, $this->zeitNachmeldungen);
        $this->zeitMeldung = match (true) {
            $status === 'ok' => null,
            $status === 'keine' => 'Dazu gibt es keine offene Nachmeldung mehr.',
            $status === 'geaendert' => 'Der Mitarbeiter hat seine Angabe inzwischen geändert – bitte neu prüfen.',
            $status === 'ungueltig' && $aktion === 'nachmeldung' => 'Das gemeldete Ende liegt vor dem eingetragenen Kommen – bitte die Zeiten prüfen.',
            $status === 'unveraendert' && $aktion === 'nachmeldung' => 'Das Gehen stand schon so da.',
            $status === 'ungueltig' && $aktion === 'oeffnen' => 'Bitte einen Grund angeben (höchstens 255 Zeichen).',
            $status === 'ungueltig' && $aktion === 'gehen' => 'Gehen liegt vor dem eingetragenen Kommen – bitte die Zeiten prüfen.',
            $status === 'ungueltig' => 'Bitte Grund angeben und Zeiten prüfen (Gehen nicht vor Kommen).',
            $status === 'gesperrt' => 'Der Eintrag ist erledigt und gesperrt.',
            $status === 'schon' && $aktion === 'erledigt' => 'Schon erledigt.',
            $status === 'nicht_ausgecheckt' => 'Erledigt geht nur bei ausgecheckten Einträgen.',
            $status === 'ueberhang_offen' => 'Über dem Bedarf eingecheckt – bitte erst festhalten, ob der Kunde zahlt.',
            $status === 'nicht_berechtigt' => 'Dazu fehlt die Berechtigung.',
            $status === 'nicht_gesperrt' => 'Der Eintrag ist nicht gesperrt.',
            $status === 'an_zas' => 'Schon an ZAS übergeben – bitte direkt in ZAS korrigieren.',
            $status === 'unveraendert' => 'Nichts geändert.',
            $status === 'schon' && $aktion === 'gehen' => 'Schon ausgecheckt.',
            $status === 'schon' => 'Schon eingecheckt.',
            $status === 'kein_kommen' => 'Es gibt noch kein Kommen.',
            default => 'Das geht gerade nicht.',
        };
        if ($status === 'ok') {
            $this->zeitFormFuellen($a);
        } elseif ($status === 'unveraendert') {
            // Die Eingabe rundete auf den gespeicherten Wert: Felder zurueck auf den Stand, sonst gaelten sie
            // als „ungespeichert“ und sperrten Jetzt kommen/gehen und Erledigt. Der Grund bleibt stehen.
            $this->zeitFormFuellen($a, true);
        }
    }

    /** Doku-Haken (Kunde 04.09.): 'in ZAS rausgenommen' — reines Abhaken, kein ZAS-Schreibzugriff. */
    public function toggleZasRemoved(int $assignmentId): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $a = RecDispoAssignment::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->whereKey($assignmentId)
            ->first();
        if ($a === null) {
            return;
        }
        $a->zas_removed_at = $a->zas_removed_at === null ? now() : null;
        $a->zas_removed_by_user_id = $a->zas_removed_at !== null ? auth()->id() : null;
        $a->save();
        unset($this->event);
    }

    #[Computed]
    public function chatThread(): ?\Platform\Crm\Models\CommsWhatsAppThread
    {
        if ($this->chatEmployeeId === null) {
            return null;
        }
        $info = $this->threadsByEmployee[$this->chatEmployeeId] ?? null;
        if ($this->channelIds === []) {
            return null;
        }
        // Manuell gewaehltes Gespraech gewinnt (Umschalter), sonst das beste.
        $threadId = $this->chatThreadId ?? ($info['thread_id'] ?? null);
        if ($threadId === null) {
            return null;
        }

        // Sicherheit: nur Threads AUS DEM DISPO-KANAL-SET laden.
        return \Platform\Crm\Models\CommsWhatsAppThread::query()
            ->whereKey($threadId)
            ->whereIn('comms_channel_id', $this->channelIds)
            ->first();
    }

    /**
     * Kopf + Nachrichten fuer das Panel. Filter 'seit_versand' = ab dem ersten
     * Bestaetigungs-Versand dieser Person fuer DIESE VA (sonst ab Anlage der
     * Einbuchung); 'alle' = kompletter Verlauf.
     */
    #[Computed]
    public function chat(): ?array
    {
        $thread = $this->chatThread;
        if ($thread === null || $this->chatEmployeeId === null) {
            return null;
        }

        // Re-Mark: waehrend das Panel offen ist, kann per wire:poll eine neue
        // eingehende Nachricht eintreffen (Thread wird dabei is_unread=true) —
        // bei jedem Render sofort wieder als gelesen markieren.
        if ($thread->is_unread) {
            $thread->markAsRead();
            $this->dispatch('sidebar-refresh');
        }

        // byCanon statt groups: $this->chatEmployeeId ist die KANONISCHE id, groupsFor()
        // schluesselt aber ueber die angefragten Einbuchungs-ids — bei Disposition nur
        // unter dem hoeheren Doppel-MA-Datensatz waere groups[$chatEmployeeId] leer.
        $groupIds = $this->identity['byCanon'][$this->chatEmployeeId] ?? [$this->chatEmployeeId];
        $contacts = app(DispoEmployeeGateway::class)->contacts($groupIds);
        $name = $contacts[$this->chatEmployeeId]['name'] ?? (string) $thread->remote_phone_number;
        $pnrs = collect($groupIds)->map(fn ($id) => $contacts[$id]['personnel_number'] ?? '')->filter()->values()->all();

        // Portal-Token der kanonischen id, sonst (wie beim Telefon in sendPreview())
        // das erste nicht-leere Token eines anderen Gruppen-Mitglieds.
        $token = (string) ($contacts[$this->chatEmployeeId]['portal_token'] ?? '');
        if ($token === '') {
            foreach ($groupIds as $memberId) {
                $candidate = (string) ($contacts[$memberId]['portal_token'] ?? '');
                if ($candidate !== '') {
                    $token = $candidate;
                    break;
                }
            }
        }

        $own = $this->event->assignments->filter(fn ($a) => in_array((int) $a->rec_employee_id, $groupIds, true));
        $since = null;
        if ($this->chatFilter === 'seit_versand') {
            $sent = $own->pluck('reminder_sent_at')->filter()->min();
            $since = $sent ?? $own->pluck('created_at')->filter()->min();
        }

        $teamId = (int) (config('recruiting.zas.inbound_team_id') ?: auth()->user()->currentTeam->id);
        $labels = DispoTemplateLabels::forTeam($teamId);

        // "Alte Nummer"-Erkennung (Vorfall Vesa): Thread-Nummer passt zu keiner
        // aktuellen Akten-Nummer der Gruppe -> Banner + Sende-Sperre im Panel.
        $groupPhones = array_values(array_filter(array_map(fn ($gid) => $contacts[$gid]['phone'] ?? null, $groupIds)));
        $staleNumber = $groupPhones !== []
            && !DispoThreadDirectory::matchesAnyPhone((string) $thread->remote_phone_number, $groupPhones);

        return [
            'name'       => $name,
            'stale_number' => $staleNumber,
            'phone'      => (string) $thread->remote_phone_number,
            'pnrs'       => $pnrs,
            'portal_url' => $token !== '' ? route('recruiting.public.employee-assignments', ['token' => $token]) : null,
            'window'     => DispoReplyWindow::info($thread->last_inbound_at, now()),
            'since'      => $since ? \Illuminate\Support\Carbon::instance($since)->format('d.m.Y H:i') : null,
            'messages'   => app(DispoThreadDirectory::class)->messages($thread, $labels, $since),
        ];
    }

    public function setChatFilter(string $filter): void
    {
        $this->chatFilter = $filter === 'alle' ? 'alle' : 'seit_versand';
        unset($this->chat);
    }

    // ------------------------------------------------------------------
    // "Info an Crew" (Kunde 03.09.): Anhang/Hinweis gefiltert nach
    // Qualifikation an viele MA auf einmal + Info-WhatsApp mit Link.
    // ------------------------------------------------------------------
    public bool $showInfoModal = false;
    /**
     * Filter: '' = alle, 'confirmed' = nur wer ALLE kommenden Tage bestaetigt hat,
     * 'open' = die uebrigen, 't:<Taetigkeit>' (aus den Einbuchungen) oder
     * 'q:<Lookup-value>' (Qualifikation).
     */
    public string $infoFilter = '';
    /** Abgewaehlte Personen (kanonische ids) — Checkboxen in der Vorschau. @var list<int> */
    public array $infoExcluded = [];
    /**
     * Nach „Keine“: NUR diese Personen (kanonische ids) sind angehakt. Positivliste
     * statt Abwahl — sonst waere jemand, der bis zum Senden neu eingebucht wird,
     * automatisch dabei und bekaeme ein persoenliches Ticket mit (Review 15.11.).
     * Null = Abwahl-Modus ueber $infoExcluded.
     *
     * @var list<int>|null
     */
    public ?array $infoNur = null;
    public string $infoNote = '';
    /** truthy = Info-WhatsApp mitschicken (Standard); leer/false = nur zuweisen ohne Versand (Kunde 03.09.: Erstbefuellung vor dem Bestaetigungs-Versand). Untypisiert — die Checkbox liefert bool (Muster escalationEnabled). */
    public $infoSendWhatsApp = true;
    /** @var list<\Livewire\Features\SupportFileUploads\TemporaryUploadedFile> mehrere Dateien je Sendung (Kunde 07.09.) */
    public $infoUploads = [];
    /** @var ?array{sent:int, failed:list<array{employee_id:int, error:string}>, attached:int, noted:int, no_phone:int} */
    public ?array $infoResult = null;

    /**
     * „Infos mitschicken“ ist im Bestaetigungs-Fenster aufgeklappt (Sheran 15.11.:
     * die Mitarbeiter-Auswahl direkt im ersten Fenster, kein Umweg ueber ein
     * zweites). Auswahl, Dateien und Hinweis teilen sich die info*-Felder mit
     * „Info an Crew“ — es ist immer nur eines der beiden Fenster offen.
     */
    public bool $infoImSenden = false;

    /**
     * Was mit der Bestaetigung hinterlegt wurde — bleibt im Fenster stehen, falls
     * der Versand danach scheitert (kein zweites Hinterlegen beim naechsten Klick).
     *
     * @var array{attached:int, noted:int}|null
     */
    public ?array $infoBeiBestaetigung = null;

    public function openInfoModal(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->infoFormLeeren();
        $this->infoImSenden = false;
        $this->showInfoModal = true;
    }

    public function closeInfoModal(): void
    {
        $this->showInfoModal = false;
    }

    /**
     * „Infos mitschicken“ im Bestaetigungs-Fenster auf-/zuklappen (Markus 12.11.:
     * Ticket, Ablauf, Video sollen MIT der Bestaetigung raus, keine zweite
     * Nachricht). Zuklappen verwirft die Eingaben — sonst ginge beim Senden
     * etwas mit, das niemand mehr sieht.
     */
    public function infoImSendenUmschalten(): void
    {
        $this->infoFormLeeren();
        $this->infoImSenden = !$this->infoImSenden;
    }

    /** Im Bestaetigungs-Fenster stehen Infos an, die „Jetzt senden“ mit hinterlegt. */
    private function infoStehtAn(): bool
    {
        return $this->infoImSenden && ($this->infoUploads !== [] || trim($this->infoNote) !== '');
    }

    private function infoFormLeeren(): void
    {
        $this->infoFilter = '';
        $this->infoExcluded = [];
        $this->infoNur = null;
        $this->infoNote = '';
        $this->infoSendWhatsApp = true;
        $this->infoUploads = [];
        $this->infoResult = null;
        unset($this->infoPreview);
        $this->resetErrorBag('infoNote');
    }

    /** Filterwechsel verwirft die Einzel-Abwahl — sie bezog sich auf die alte Menge. */
    public function updatedInfoFilter(): void
    {
        $this->infoExcluded = [];
        $this->infoNur = null;
        unset($this->infoPreview);
    }

    /** Einzelne Person der Vorschau an-/abwaehlen (Checkbox). */
    public function toggleInfoPerson(int $canonical): void
    {
        if ($this->infoNur !== null) {
            $this->infoNur = in_array($canonical, $this->infoNur, true)
                ? array_values(array_diff($this->infoNur, [$canonical]))
                : array_values(array_merge($this->infoNur, [$canonical]));
        } elseif (in_array($canonical, $this->infoExcluded, true)) {
            $this->infoExcluded = array_values(array_diff($this->infoExcluded, [$canonical]));
        } else {
            $this->infoExcluded[] = $canonical;
        }
        unset($this->infoPreview);
    }

    /** Alle der Vorschau anhaken. */
    public function infoAlle(): void
    {
        $this->infoExcluded = [];
        $this->infoNur = null;
        unset($this->infoPreview);
    }

    /** Alle der Vorschau abwaehlen — fuer „nur diese eine Person“ (Sheran 15.11.). */
    public function infoKeine(): void
    {
        $this->infoExcluded = [];
        $this->infoNur = [];
        unset($this->infoPreview);
    }

    /** In der VA vorkommende Taetigkeiten (aus den kommenden Einbuchungen) fuer den Filter. */
    #[Computed]
    public function infoTaetigkeitOptions(): array
    {
        $today = now()->toDateString();

        return $this->event->assignments
            ->filter(fn ($a) => $a->datum->format('Y-m-d') >= $today && trim((string) $a->taetigkeit) !== '')
            ->pluck('taetigkeit')
            ->map(fn ($t) => trim((string) $t))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /** In der VA vertretene Qualifikationen (value => label) fuer den Filter. */
    #[Computed]
    public function infoQualOptions(): array
    {
        $ids = array_keys($this->identity['groups']);
        $all = [];
        foreach ($this->identity['groups'] as $group) {
            foreach ($group as $gid) {
                $all[] = (int) $gid;
            }
        }
        $data = app(DispoEmployeeGateway::class)->qualifications(array_values(array_unique($all)));

        $present = [];
        foreach ($data['byEmployee'] as $values) {
            foreach ($values as $value) {
                $present[$value] = $data['labels'][$value] ?? $value;
            }
        }
        ksort($present);

        return $present;
    }

    /**
     * Zielpersonen der Crew-Info: kommende Auftrags-Einsaetze (nicht missing/
     * geloescht, MA gematcht), Person-dedupliziert; Qualifikations-Filter
     * matcht, wenn IRGENDEIN Datensatz der Person den Wert traegt.
     *
     * @return array{persons: list<array{canonical:int, booked:int, name:string, phone:?string, portal_token:string, first_name:string, assignment_ids:list<int>, has_note:bool}>, no_phone:int}
     */
    #[Computed]
    public function infoPreview(): array
    {
        $today = now()->toDateString();
        // Abgesagte/krank Gemeldete bekommen keine nachtraeglichen Infos mehr
        // (Kunde 09.09.) — gleiche Regel wie Versand und Eskalation.
        $rows = $this->event->assignments->filter(fn ($a) => $a->status_id === RecDispoAssignment::STATUS_AUFTRAG
            && $a->missing_since === null && $a->deletion_marked_at === null && $a->declined_at === null
            && $a->rec_employee_id !== null && $a->datum->format('Y-m-d') >= $today);

        $canon = $this->identity['canon'];
        $byCanon = [];
        foreach ($rows as $a) {
            $c = $canon[(int) $a->rec_employee_id] ?? (int) $a->rec_employee_id;
            $byCanon[$c]['booked'] = $byCanon[$c]['booked'] ?? (int) $a->rec_employee_id;
            $byCanon[$c]['assignment_ids'][] = (int) $a->id;
            $byCanon[$c]['has_note'] = ($byCanon[$c]['has_note'] ?? false) || trim((string) $a->individual_note) !== '';
            $byCanon[$c]['taetigkeiten'][trim((string) $a->taetigkeit)] = true;
            // Fuer den Filter "nur Bestaetigte" (Kunde 30.09.): bestaetigt ist,
            // wer JEDEN seiner kommenden Tage bestaetigt hat — wer noch einen
            // offenen Tag hat, gehoert nicht in eine Info an die Zugesagten.
            $byCanon[$c]['all_confirmed'] = ($byCanon[$c]['all_confirmed'] ?? true) && $a->confirmed_at !== null;
            $byCanon[$c]['any_confirmed'] = ($byCanon[$c]['any_confirmed'] ?? false) || $a->confirmed_at !== null;
            // Sieht die Person den Einsatz schon auf ihrer Einsatz-Seite? Dieselbe Regel wie dort
            // (EmployeeAssignments::sichtbareEinsaetze): angeschrieben oder bestaetigt.
            $byCanon[$c]['sichtbar'] = ($byCanon[$c]['sichtbar'] ?? false) || $a->reminder_sent_at !== null || $a->confirmed_at !== null;
        }
        if ($byCanon === []) {
            return ['persons' => [], 'no_phone' => 0];
        }

        $groups = $this->identity['byCanon'];
        $allIds = [];
        foreach (array_keys($byCanon) as $c) {
            foreach ($groups[$c] ?? [$c] as $gid) {
                $allIds[] = (int) $gid;
            }
        }
        $allIds = array_values(array_unique($allIds));
        $contacts = app(DispoEmployeeGateway::class)->contacts($allIds);
        $quals = app(DispoEmployeeGateway::class)->qualifications($allIds)['byEmployee'];

        $persons = [];
        $noPhone = 0;
        foreach ($byCanon as $c => $data) {
            $group = $groups[$c] ?? [$c];

            if ($this->infoFilter === 'confirmed') {
                if (empty($data['all_confirmed'])) {
                    continue;
                }
            } elseif ($this->infoFilter === 'open') {
                if (!empty($data['all_confirmed'])) {
                    continue;
                }
            } elseif (str_starts_with($this->infoFilter, 't:')) {
                // Taetigkeit aus den Einbuchungen DIESER VA (immer gefuellt, ZAS liefert sie mit).
                if (!isset($data['taetigkeiten'][substr($this->infoFilter, 2)])) {
                    continue;
                }
            } elseif (str_starts_with($this->infoFilter, 'q:')) {
                $wanted = substr($this->infoFilter, 2);
                $hit = false;
                foreach ($group as $gid) {
                    if (in_array($wanted, $quals[$gid] ?? [], true)) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    continue;
                }
            }

            $phone = null;
            $token = '';
            $firstName = '';
            $name = '';
            // Eingebuchter Datensatz zuerst (Vorfall RG19734) — dann kanonisch, dann Gruppe.
            foreach (array_unique(array_merge([$data['booked'], $c], $group)) as $gid) {
                $contact = $contacts[$gid] ?? null;
                if ($contact === null) {
                    continue;
                }
                $name = $name !== '' ? $name : $contact['name'];
                $firstName = $firstName !== '' ? $firstName : $contact['first_name'];
                $phone ??= $contact['phone'];
                $token = $token !== '' ? $token : $contact['portal_token'];
            }
            if ($phone === null) {
                $noPhone++;
            }

            $persons[] = [
                'canonical'      => (int) $c,
                'booked'         => (int) $data['booked'],
                'name'           => $name,
                'phone'          => $phone,
                'portal_token'   => $token,
                'first_name'     => $firstName,
                'assignment_ids' => $data['assignment_ids'],
                'has_note'       => (bool) $data['has_note'],
                'sichtbar'       => (bool) ($data['sichtbar'] ?? false),
                'selected'       => $this->infoNur !== null
                    ? in_array((int) $c, $this->infoNur, true)
                    : !in_array((int) $c, $this->infoExcluded, true),
            ];
        }

        return ['persons' => $persons, 'no_phone' => $noPhone];
    }

    /**
     * „Info an Crew“ OHNE WhatsApp: trotzdem die Benachrichtigung im Portal (Sebastian 10.12.2026, wie beim
     * Dokument ohne WhatsApp-Haken) — aber NUR an die, die den Einsatz schon sehen. Vor dem
     * Bestaetigungs-Versand zeigt die Einsatz-Seite ihn noch nicht; „Neue Infos zu deinem Einsatz“ fuehrte
     * dann ins Leere. Ein Auftrag fuer alle; wirft nie. MIT WhatsApp kommt sie ueber den DispoInfoSender.
     *
     * @param list<array<string, mixed>> $persons die Angehakten aus infoPreview
     */
    private function infoPortalHinweis(array $persons): void
    {
        \Platform\Recruiting\Services\Push\PortalPushHinweis::fuerViele(
            array_values(array_map(fn ($p) => (int) $p['canonical'], array_filter($persons, fn ($p) => !empty($p['sichtbar'])))),
            \Platform\Recruiting\Jobs\SendPortalPush::ART_EINSATZ_INFO
        );
    }

    /** Anhang speichern + Hinweis setzen + Info-WhatsApp an die gefilterte Auswahl. */
    public function sendCrewInfo(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        // Aus dem Bestaetigungs-Fenster NIE die WhatsApp „Neue Infos“ (Review 12.11.):
        // dort hinterlegt allein „Jetzt senden“ — auch nicht per direktem Aufruf.
        if ($this->infoImSenden) {
            return;
        }

        $note = trim($this->infoNote);
        if ($this->infoUploads === [] && $note === '') {
            $this->addError('infoNote', 'Bitte mindestens eine Datei anhängen oder einen Hinweis eingeben.');
            return;
        }
        $this->infoDateienPruefen();
        $sendWhatsApp = (bool) $this->infoSendWhatsApp;
        $templateId = (int) (RecApplicantSettings::getOrCreateForTeam($this->settingsTeamId())->getSetting('dispo_info_template_id') ?: 0);
        if ($sendWhatsApp && $templateId === 0) {
            $this->addError('infoNote', 'Kein Info-Template konfiguriert (Disposition → Einstellungen) — oder „WhatsApp senden" abwählen.');
            return;
        }

        // Doppelklick-Riegel wie beim Bestaetigungs-Versand.
        try {
            $lock = \Illuminate\Support\Facades\Cache::lock('dispo-info-' . $this->eventId, 180);
            if (!$lock->get()) {
                $this->addError('infoNote', 'Versand läuft bereits — bitte einen Moment warten.');
                return;
            }
        } catch (\Throwable) {
            $lock = null;
        }

        try {
            $preview = $this->infoPreview;
            $persons = array_values(array_filter($preview['persons'], fn ($p) => $p['selected']));
            if ($persons === []) {
                $this->addError('infoNote', 'Die Auswahl trifft keine Mitarbeiter.');
                return;
            }

            ['attached' => $attached, 'noted' => $noted] = $this->infoHinterlegen($persons, $note);

            // 3) Info-WhatsApp an alle mit Nummer — nur wenn der Schalter an ist
            //    (aus = reine Zuweisung, z. B. Erstbefuellung vor dem Bestaetigungs-
            //    Versand: die Infos haengen dann schon dran, wenn der Link rausgeht).
            if (!$sendWhatsApp) {
                // Nur wenn wirklich etwas Neues hinterlegt wurde — ein zweiter Klick mit demselben Hinweis
                // hinterlegt nichts und soll auch nicht noch einmal benachrichtigen (Review 10.12.).
                if ($attached + (int) $noted > 0) {
                    $this->infoPortalHinweis($persons);
                }
                $this->infoResult = [
                    'sent'     => 0,
                    'failed'   => [],
                    'attached' => $attached,
                    'noted'    => (int) $noted,
                    'no_phone' => 0,
                ];
                $this->infoUploads = [];
                unset($this->event, $this->attachmentsByEmployee, $this->infoPreview);
                return;
            }

            $recipients = [];
            foreach ($persons as $person) {
                if ($person['phone'] === null || $person['portal_token'] === '') {
                    continue;
                }
                $recipients[] = [
                    'employee_id'  => $person['canonical'],
                    'phone'        => $person['phone'],
                    'first_name'   => $person['first_name'],
                    'portal_token' => $person['portal_token'],
                ];
            }
            $result = app(DispoInfoSender::class)->send(RecDispoEvent::findOrFail($this->eventId), $recipients, $templateId);
            if (!$result['ok']) {
                $this->addError('infoNote', (string) $result['message']);
                return;
            }

            $this->infoResult = [
                'sent'     => $result['sent'],
                'failed'   => $result['failed'],
                'attached' => $attached,
                'noted'    => (int) $noted,
                'no_phone' => count(array_filter($persons, fn ($p) => $p['phone'] === null)),
            ];
            $this->infoUploads = [];
            unset($this->event, $this->attachmentsByEmployee, $this->infoPreview);
        } finally {
            $lock?->release();
        }
    }

    /** Datei-Regeln von „Info an Crew“ — wirft bei Verstoss (Livewire zeigt den Fehler am Feld). */
    private function infoDateienPruefen(): void
    {
        if ($this->infoUploads === []) {
            return;
        }
        $this->validate(
            [
                'infoUploads'   => 'array|max:10',
                'infoUploads.*' => 'file|max:10240|mimes:' . implode(',', DispoAttachmentStore::ALLOWED_EXTENSIONS),
            ],
            [], ['infoUploads' => 'Dateien', 'infoUploads.*' => 'Datei']
        );
    }

    /**
     * Dateien ($this->infoUploads) und Hinweis bei den Personen ablegen — ohne
     * Nachricht. Gemeinsamer Kern von „Info an Crew“ und „Infos mitschicken“ im
     * Bestaetigungs-Fenster.
     *
     * @param list<array{booked:int, assignment_ids:list<int>}> $persons
     * @return array{attached:int, noted:int}
     */
    private function infoHinterlegen(array $persons, string $note): array
    {
        $attached = 0;
        $noted = 0;
        $now = now();

        // 1) Anhang: identische Datei je Person (am gebuchten Datensatz — die
        //    Einsatz-Seite liest ueber die ganze Identitaetsgruppe).
        if ($this->infoUploads !== []) {
            // Kunde 07.09.: MEHRERE Dateien in EINER Sendung (Funktion, Einteilung,
            // Tischplan, ...) statt je Datei eine eigene Nachricht. Inhalte einmal
            // lesen, dann pro Person alle ablegen.
            $files = array_map(fn ($f) => [
                'contents' => (string) file_get_contents($f->getRealPath()),
                'name'     => $f->getClientOriginalName(),
                'mime'     => $f->getClientMimeType(),
            ], $this->infoUploads);
            $store = DispoAttachmentStore::default();
            foreach ($persons as $person) {
                foreach ($files as $file) {
                    $store->putContents(
                        $this->eventId,
                        $person['booked'],
                        $file['contents'],
                        $file['name'],
                        $file['mime'],
                        auth()->id()
                    );
                    $attached++;
                }
            }
        }

        // 2) Hinweis: identischer Text auf allen KOMMENDEN Einbuchungen der
        //    Getroffenen — ERGAENZT einen bestehenden Hinweis als neue Zeile
        //    (User 03.09.: ein Bulk-Treffpunkt darf das individuelle
        //    "15 Min frueher" nicht wegwerfen). Doppeltes Anfuegen desselben
        //    Textes wird uebersprungen (Doppelklick/zweiter Lauf).
        if ($note !== '') {
            $ids = array_merge(...array_map(fn ($p) => $p['assignment_ids'], $persons));
            foreach (RecDispoAssignment::query()->whereIn('id', $ids)->get(['id', 'individual_note']) as $assignment) {
                $existing = trim((string) $assignment->individual_note);
                if ($existing === $note || str_contains($existing, $note)) {
                    continue;
                }
                RecDispoAssignment::query()->whereKey($assignment->id)->update([
                    'individual_note'            => $existing !== '' ? $existing . "\n" . $note : $note,
                    'individual_note_updated_at' => $now,
                ]);
                $noted++;
            }
        }

        return ['attached' => $attached, 'noted' => $noted];
    }

    /** Anker-Team der dispo_*-Settings (gleiche Regel wie dispoSettings()). */
    private function settingsTeamId(): int
    {
        return (int) (config('recruiting.zas.inbound_team_id') ?: auth()->user()->currentTeam->id);
    }

    /**
     * Die in DIESEM Fenster waehlbaren Pakete: aktive des Teams PLUS die, die
     * an dieser VA bereits zugeordnet sind.
     *
     * Fix-Runde 3, Befund 2: mit reinem active()-Filter verschwand ein
     * inzwischen ausgemustertes, aber zugeordnetes Paket aus dem <select>.
     * Der Browser zeigte dann "— kein Paket —", serverseitig trug die
     * Property weiter die alte ID, ein change-Ereignis feuerte nie — und
     * beim naechsten Speichern wurde die ausgemusterte ID unveraendert
     * zurueckgeschrieben. Die Zuordnung muss sichtbar bleiben, damit die
     * Dispo sie bewusst wegnehmen oder ersetzen kann.
     *
     * @return \Illuminate\Support\Collection<int, \Platform\Recruiting\Models\RecDispoDressPackage>
     */
    private function dressPackageChoices(): \Illuminate\Support\Collection
    {
        $assigned = \Platform\Recruiting\Models\RecDispoEventDress::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->pluck('rec_dispo_dress_package_id')
            ->map(fn ($v) => (int) $v)
            ->filter()
            ->unique()
            ->values()
            ->all();

        // settingsTeamId() ist die vorhandene Team-Regel dieser Komponente —
        // dieselbe, nach der die Pflegemaske und der Seeder schreiben. Die
        // zugeordneten IDs kommen ohne Team-Filter dazu: ein bereits
        // zugeordnetes Paket muss sichtbar bleiben, egal woher es stammt.
        $teamId = $this->settingsTeamId();

        return \Platform\Recruiting\Models\RecDispoDressPackage::query()
            ->where(function ($q) use ($teamId, $assigned) {
                $q->where(fn ($inner) => $inner->where('team_id', $teamId)->where('is_active', true));
                if ($assigned !== []) {
                    $q->orWhereIn('id', $assigned);
                }
            })
            ->orderBy('sort_order')->orderBy('name')
            ->get();
    }

    /** @return array<int,string> waehlbare Pakete als id => Label */
    #[Computed]
    public function dressPackages(): array
    {
        $out = [];
        foreach ($this->dressPackageChoices() as $package) {
            $out[(int) $package->id] = $package->is_active
                ? (string) $package->name
                : (string) $package->name . ' (ausgemustert)';
        }

        return $out;
    }

    /**
     * Paket-Texte fuer die Vorschau unter jeder Auswahl — Schluessel als
     * String, weil die Selects Strings liefern.
     *
     * @return array<string,string>
     */
    #[Computed]
    public function dressTexts(): array
    {
        $out = [];
        foreach ($this->dressPackageChoices() as $package) {
            $out[(string) $package->id] = (string) $package->items_text;
        }

        return $out;
    }

    /**
     * Eine Quelle fuer die Kleidung-Zeilen — Karte auf der VA-Seite UND
     * Zusammenfassung im Sende-Fenster lesen beide von hier (Umzug 10/2026).
     * Nur tatsaechlich gesetzte Zuordnungen, "Alle uebrigen" zuerst, der Rest
     * in der Reihenfolge des Taetigkeits-Schnappschusses (Fenster bereits
     * geoeffnet) bzw. der frischen eventTaetigkeiten()-Berechnung (Karte vor
     * dem ersten Oeffnen — der Schnappschuss ist dann noch leer).
     *
     * @return list<array{label:string, paket:string}>
     */
    #[Computed]
    public function dressSummary(): array
    {
        $rows = \Platform\Recruiting\Models\RecDispoEventDress::query()
            ->where('rec_dispo_event_id', $this->eventId)
            ->get()
            ->keyBy('taetigkeit');

        if ($rows->isEmpty()) {
            return [];
        }

        $packageIds = $rows->pluck('rec_dispo_dress_package_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $packageNames = \Platform\Recruiting\Models\RecDispoDressPackage::query()
            ->whereIn('id', $packageIds)
            ->pluck('name', 'id');

        $out = [];

        $allRow = $rows->get(\Platform\Recruiting\Models\RecDispoEventDress::ALL);
        if ($allRow !== null) {
            $out[] = [
                'label' => 'Alle übrigen',
                'paket' => (string) ($packageNames[(int) $allRow->rec_dispo_dress_package_id] ?? ''),
            ];
        }

        $taetigkeiten = $this->dressTaetigkeitenSnapshot !== [] ? $this->dressTaetigkeitenSnapshot : $this->eventTaetigkeiten;
        foreach ($taetigkeiten as $taetigkeit) {
            $row = $rows->get($taetigkeit);
            if ($row === null) {
                continue;
            }
            $out[] = [
                'label' => $taetigkeit,
                'paket' => (string) ($packageNames[(int) $row->rec_dispo_dress_package_id] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Uebernimmt den ZAS-Text in unser Hinweisfeld. Haengt an, statt zu
     * ersetzen — ein bereits getippter Hinweis darf nicht verlorengehen.
     */
    public function copyZasToHinweis(): void
    {
        $zas = trim((string) ($this->event->dresscode ?? ''));
        if ($zas === '') {
            return;
        }

        $current = trim($this->eventHinweis);
        $this->eventHinweis = $current === '' ? $zas : ($current . "\n\n" . $zas);
    }

    /**
     * Taetigkeiten, die in DIESER VA vorkommen — aus den Einbuchungen, nicht
     * aus einem Katalog. Freitext aus ZAS, deshalb nur trimmen und sortieren.
     *
     * Fix-Runde 1: nur eindeutig tote Einbuchungen werden herausgefiltert
     * (storniert, aus ZAS verschwunden, zur Loeschung gemeldet, abgesagt) —
     * bewusst NICHT das Empfaenger-Praedikat aus sendPreview()/infoPreview().
     * Wuerde man auf aktive Empfaenger filtern, waere die Auswahl bei einem
     * Nachversand leer (alle schon angeschrieben) und die Dispo koennte gar
     * kein Paket mehr setzen. Vergangene Tage und bereits Angeschriebene
     * bleiben deshalb absichtlich waehlbar.
     *
     * Fix-Runde 2: diese Methode ist #[Computed] und wird bei JEDEM
     * Livewire-Roundtrip NEU berechnet — die Reihenfolge kann sich also
     * zwischen zwei Aufrufen verschieben (neue/stornierte/abgesagte
     * Einbuchung waehrend das Sende-Fenster offen ist). loadDressForm(),
     * persistDress() und das Blade-Partial verlassen sich deshalb NICHT
     * mehr auf diese Methode direkt, sondern auf den einmalig beim Oeffnen
     * gezogenen Schnappschuss $dressTaetigkeitenSnapshot — siehe dort.
     *
     * @return list<string>
     */
    #[Computed]
    public function eventTaetigkeiten(): array
    {
        $values = $this->event->assignments
            ->filter(function ($a) {
                return $a->status_id !== RecDispoAssignment::STATUS_STORNO
                    && $a->missing_since === null
                    && $a->deletion_marked_at === null
                    && $a->declined_at === null;
            })
            ->map(fn ($a) => trim((string) $a->taetigkeit))
            ->filter(fn (string $t) => $t !== '')
            ->unique()
            ->values()
            ->all();
        sort($values);

        return $values;
    }

    private function loadDressForm(): void
    {
        $event = $this->event;
        $rows = \Platform\Recruiting\Models\RecDispoEventDress::query()
            ->where('rec_dispo_event_id', $event->id)
            ->get();

        $byTaetigkeit = [];
        $this->dressAll = '';
        foreach ($rows as $row) {
            $id = (string) $row->rec_dispo_dress_package_id;
            if ((string) $row->taetigkeit === \Platform\Recruiting\Models\RecDispoEventDress::ALL) {
                $this->dressAll = $id;
                continue;
            }
            $byTaetigkeit[(string) $row->taetigkeit] = $id;
        }

        // Schnappschuss JETZT festschreiben — dieselbe Reihenfolge, in der
        // dressByTaetigkeit aufgebaut wird. persistDress() und das
        // Blade-Partial lesen spaeter GEGEN DIESEN Schnappschuss, nicht
        // gegen eine zwischenzeitlich neu berechnete eventTaetigkeiten()
        // (Fix-Runde 2: sonst Drift bei ZAS-Lieferung waehrend das Fenster offen ist).
        $this->dressTaetigkeitenSnapshot = $this->eventTaetigkeiten;
        $this->dressByTaetigkeit = [];
        foreach ($this->dressTaetigkeitenSnapshot as $taetigkeit) {
            $this->dressByTaetigkeit[] = $byTaetigkeit[$taetigkeit] ?? '';
        }

        $this->eventHinweis = (string) ($event->hinweis ?? '');
        // Ein bereits bestaetigter Text zaehlt nur, solange ZAS ihn nicht
        // geaendert hat — sonst muss die Dispo erneut hinsehen.
        $this->dressAck = $event->dresscode_ack_at !== null
            && trim((string) $event->dresscode_ack) === trim((string) $event->dresscode);
    }

    private function persistDress(\Platform\Recruiting\Models\RecDispoEvent $event): void
    {
        // dressByTaetigkeit ist index-indiziert (siehe Property-Kommentar) —
        // gegen den SCHNAPPSCHUSS vom Oeffnen, NICHT gegen eine frische
        // eventTaetigkeiten()-Berechnung (Fix-Runde 2: die waere bei einer
        // zwischenzeitlich eingegangenen ZAS-Lieferung eine ANDERE Reihenfolge
        // als die, mit der die Dispo ihre Auswahl getroffen hat).
        $wanted = [];
        foreach ($this->dressTaetigkeitenSnapshot as $index => $taetigkeit) {
            $wanted[$taetigkeit] = $this->dressByTaetigkeit[$index] ?? '';
        }
        $wanted[\Platform\Recruiting\Models\RecDispoEventDress::ALL] = $this->dressAll;

        // Fix-Runde 3, Befund 2: serverseitige Pruefung der eingereichten
        // Paket-ID. Die Menge ist genau die, die das Fenster anbietet (aktive
        // Pakete des Teams plus die an dieser VA bereits zugeordneten) —
        // damit faellt sowohl eine von Hand untergeschobene fremde ID durch
        // als auch eine, die zwischen Oeffnen und Speichern ausgemustert
        // UND abgewaehlt wurde.
        $erlaubt = array_map('intval', array_keys($this->dressPackages));

        foreach ($wanted as $taetigkeit => $packageId) {
            $key = ['rec_dispo_event_id' => $event->id, 'taetigkeit' => (string) $taetigkeit];

            if (trim((string) $packageId) === '') {
                \Platform\Recruiting\Models\RecDispoEventDress::query()->where($key)->delete();
                continue;
            }

            if (!in_array((int) $packageId, $erlaubt, true)) {
                // Bestehende Zeile bleibt unberuehrt — lieber der alte Stand
                // als ein Paket, das diese VA gar nicht waehlen durfte.
                \Illuminate\Support\Facades\Log::warning('dispo_dress_package_not_allowed', [
                    'event_id' => $event->id, 'taetigkeit' => (string) $taetigkeit, 'package_id' => (int) $packageId,
                ]);
                continue;
            }

            \Platform\Recruiting\Models\RecDispoEventDress::updateOrCreate(
                $key,
                ['rec_dispo_dress_package_id' => (int) $packageId]
            );
        }
    }

    /**
     * Braucht dieser Versand die Bestaetigung „ZAS-Text gesehen"?
     *
     * Ja, sobald irgendein Paket gesetzt ist UND in ZAS noch Text steht — denn
     * ab dann verschwindet dieser Text von der Einsatz-Seite. Statisch, damit
     * die Regel ohne Livewire-Aufbau testbar bleibt.
     *
     * @param list<string> $chosen Paket-IDs als String, '' = keins
     */
    public static function dressNeedsAck(array $chosen, ?string $zasText, bool $acked): bool
    {
        if ($acked) {
            return false;
        }
        if (trim((string) $zasText) === '') {
            return false;
        }

        foreach ($chosen as $value) {
            if (trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Riegel fuer BEIDE Speicherwege (Senden und „Nur Kleidung speichern").
     *
     * @return bool true = geblockt, der Aufrufer muss abbrechen
     */
    private function dressGateBlocks(RecDispoEvent $event): bool
    {
        $chosen = array_values($this->dressByTaetigkeit);
        $chosen[] = $this->dressAll;

        if (!self::dressNeedsAck($chosen, $event->dresscode, $this->dressAck)) {
            return false;
        }

        $this->addError('dressAck', 'Bitte einmal bestätigen, dass der bisherige Kleidungstext aus ZAS gesehen wurde — er verschwindet für die Empfänger.');

        return true;
    }

    /**
     * Die Kleidungs-Spalten der VA — eine Quelle fuer den Sende-Weg (dort in
     * dasselbe update() wie Vorlaufzeit/Ansprechpartner) und fuer saveDress().
     *
     * @return array<string, mixed>
     */
    private function dressEventAttributes(RecDispoEvent $event): array
    {
        return [
            'hinweis'          => trim($this->eventHinweis) === '' ? null : trim($this->eventHinweis),
            'dresscode_ack'    => $this->dressAck ? $event->dresscode : $event->dresscode_ack,
            'dresscode_ack_at' => $this->dressAck ? now() : $event->dresscode_ack_at,
        ];
    }

    /**
     * „Nur Kleidung speichern" im Sende-Fenster (Fix-Runde 3, Befund 1):
     * Paketauswahl, Hinweis und Ack festhalten, OHNE zu senden — Muster
     * saveEscalation(). Der Senden-Knopf ist bei einer durchbestaetigten VA
     * dauerhaft deaktiviert; ohne diesen Weg waere die Auswahl dann gar nicht
     * mehr speicherbar.
     */
    public function saveDress(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }

        $this->dressSaved = false;
        $event = RecDispoEvent::findOrFail($this->eventId);

        if ($this->dressGateBlocks($event)) {
            return;
        }
        $this->resetErrorBag('dressAck');

        $event->update($this->dressEventAttributes($event));
        $this->persistDress($event);
        // Computed-Cache der VA verwerfen, damit der Kasten den gespeicherten
        // Stand zeigt (Muster persistEscalation()).
        unset($this->event);

        $this->dressSaved = true;
    }

    /** Crew-Modal (Kunde 02.09.): abgespecktes Personal-Kaertchen statt Link in die MA-Akte. */
    #[Locked]
    public ?int $crewEmployeeId = null;

    public function openCrew(int $employeeId): void
    {
        // Nur MA, die in DIESER VA disponiert sind — canon ist nach den
        // Assignment-ids dieser VA gekeyt, ein fremdes id-Argument faellt durch.
        $canon = $this->identity['canon'][$employeeId] ?? null;
        if ($canon === null) {
            return;
        }
        $this->crewEmployeeId = $canon;
        unset($this->crewCard);
    }

    public function closeCrew(): void
    {
        $this->crewEmployeeId = null;
        unset($this->crewCard);
    }

    /**
     * Vereinigt die ZAS-Taetigkeiten ueber die Identitaetsgruppe. Dieselbe
     * Person kann einen RG- und einen MA-Datensatz haben, und ZAS liefert fuer
     * beide Qualifikationen — "erster nicht leerer" zeigte nur eine Haelfte.
     *
     * Entdoppelt schreibungsunabhaengig, erste Schreibweise gewinnt; der
     * kanonische Datensatz steht vorn. Der Zeitstempel ist der juengste der
     * Gruppe und bleibt ROH (Y-m-d H:i:s) — die Anzeigeform d.m. H:i sortiert
     * sich als String falsch (09.11. < 10.10.).
     *
     * Pur und statisch, damit die Regel ohne Event, Einbuchungen und
     * Identitaetsaufloesung pruefbar ist.
     *
     * @param array<int, array{qualifications: list<string>, qualifications_synced_at: ?string}> $cards
     * @return array{values: list<string>, synced_at: ?string}
     */
    public static function mergeQualifications(array $cards, int $primaryId): array
    {
        $reihenfolge = [];
        if (isset($cards[$primaryId])) {
            $reihenfolge[] = $cards[$primaryId];
        }
        foreach ($cards as $id => $card) {
            if ($id !== $primaryId) {
                $reihenfolge[] = $card;
            }
        }

        $values = [];
        $syncedAt = null;
        foreach ($reihenfolge as $card) {
            foreach ($card['qualifications'] as $q) {
                $values[mb_strtolower((string) $q)] ??= (string) $q;
            }
            $stand = $card['qualifications_synced_at'] ?? null;
            // Leerstring/Blanks zaehlen als "nie synchronisiert" (Carbon::parse('') = jetzt).
            if ($stand !== null && trim((string) $stand) !== '' && ($syncedAt === null || $stand > $syncedAt)) {
                $syncedAt = $stand;
            }
        }

        // Gleiche Reihenfolge wie die MA-Akte (Employees\Show): der Deckel der Karte
        // schneidet sonst eine Zufallsreihenfolge des ZAS-Exports ab. Die Regel
        // "erste Schreibweise gewinnt" haengt an der Einfuegereihenfolge oben.
        $values = array_values($values);
        sort($values, SORT_NATURAL | SORT_FLAG_CASE);

        return ['values' => array_values($values), 'synced_at' => $syncedAt];
    }

    /**
     * Kaertchen-Daten der Person: Selfie, Sterne, Qualifikationen (aus dem
     * Gateway) + Anzahl bestaetigter Einsaetze bisher (vergangene Auftrags-
     * Einsatztage mit Bestaetigung, ueber ALLE Datensaetze der Gruppe).
     */
    #[Computed]
    public function crewCard(): ?array
    {
        if ($this->crewEmployeeId === null) {
            return null;
        }
        $groupIds = $this->identity['byCanon'][$this->crewEmployeeId] ?? [$this->crewEmployeeId];
        $cards = app(DispoEmployeeGateway::class)->profileCards($groupIds);
        if ($cards === []) {
            return null;
        }

        // Kanonischer Datensatz zuerst; Luecken (Selfie/Sterne/Qualis) fuellt die Gruppe.
        $primary = $cards[$this->crewEmployeeId] ?? reset($cards);
        $ratings = $primary['ratings'];
        $selfie = $primary['selfie_url'];
        $selfieFull = $primary['selfie_full_url'];
        $pnrs = [];
        foreach ($cards as $card) {
            if ($card['personnel_number'] !== '') {
                $pnrs[] = $card['personnel_number'];
            }
            if ($ratings === []) {
                $ratings = $card['ratings'];
            }
            if ($selfie === null) {
                $selfie = $card['selfie_url'];
                $selfieFull = $card['selfie_full_url'];
            }
        }

        $merged = self::mergeQualifications($cards, (int) $this->crewEmployeeId);

        $confirmedPast = RecDispoAssignment::query()
            ->whereIn('rec_employee_id', $groupIds)
            ->where('status_id', RecDispoAssignment::STATUS_AUFTRAG)
            ->whereNotNull('confirmed_at')
            ->whereDate('datum', '<', now()->toDateString())
            ->count();

        return [
            'name'           => $primary['name'],
            'pnrs'           => array_values(array_unique($pnrs)),
            'ratings'        => $ratings,
            'selfie_url'     => $selfie,
            'selfie_full_url' => $selfieFull,
            'qualifications' => $merged['values'],
            'qualifications_synced_at' => $merged['synced_at'] === null
                ? null
                : \Illuminate\Support\Carbon::parse($merged['synced_at'])->format('d.m. H:i'),
            'confirmed_past' => $confirmedPast,
        ];
    }

    /** Die drei festen Chat-Vorlagen (config) — Buttons im Panel, wenn kein Fenster offen ist. */
    #[Computed]
    public function chatTemplates(): array
    {
        return DispoChatTemplateSender::options();
    }

    /** Vorlage aus dem VA-Chat senden (Kunde 01.09.) — gleiche Regel wie in der Kommunikation. */
    public function sendChatTemplate(string $key): void
    {
        $thread = $this->chatThread;
        if ($thread === null || $this->chatEmployeeId === null) {
            $this->chatError = 'Kein Thread verfuegbar.';
            return;
        }

        if (!empty($this->chat['stale_number'])) {
            $this->chatError = 'Dieses Gespräch läuft auf einer Nummer, die nicht mehr in der Akte steht — Senden gesperrt.';
            return;
        }
        $groupIds = $this->identity['byCanon'][$this->chatEmployeeId] ?? [$this->chatEmployeeId];
        $firstName = '';
        foreach (app(DispoEmployeeGateway::class)->contacts($groupIds) as $contact) {
            if (trim($contact['first_name']) !== '') {
                $firstName = trim($contact['first_name']);
                break;
            }
        }

        $r = app(DispoChatTemplateSender::class)->send($thread, $key, $firstName, auth()->user());
        if (!$r['ok']) {
            $this->chatError = $r['error'];
            return;
        }
        $this->chatError = null;
        unset($this->threadsByEmployee, $this->chatThread, $this->chat);
    }

    public function sendChatReply(): void
    {
        $thread = $this->chatThread;
        if ($thread === null) {
            $this->chatError = 'Kein Thread verfügbar.';
            return;
        }
        if (!empty($this->chat['stale_number'])) {
            $this->chatError = 'Dieses Gespräch läuft auf einer Nummer, die nicht mehr in der Akte steht — Senden gesperrt.';
            return;
        }
        $r = app(DispoReplySender::class)->send($thread, $this->chatReply, auth()->user());
        if (!$r['ok']) {
            $this->chatError = $r['error'];
            return; // Text NICHT leeren
        }
        $this->chatReply = '';
        $this->chatError = null;
        unset($this->threadsByEmployee, $this->chatThread, $this->chat);
        $this->dispatch('reply-sent');
    }

    #[Computed]
    public function sendPreview(): array
    {
        $assignments = $this->event->assignments->map(fn ($a) => [
            'id'                 => $a->id,
            'employee_id'        => $a->rec_employee_id,
            'status_id'          => $a->status_id,
            'confirmed_at'       => $a->confirmed_at?->toDateTimeString(),
            'declined_at'        => $a->declined_at?->toDateTimeString(),
            'reminder_sent_at'   => $a->reminder_sent_at?->toDateTimeString(),
            'missing_since'      => $a->missing_since?->toDateTimeString(),
            'deletion_marked_at' => $a->deletion_marked_at?->toDateTimeString(),
            'datum'              => $a->datum->format('Y-m-d'),
            'reconfirm_required_at' => $a->reconfirm_required_at?->toDateTimeString(),
            // Gleiches Praedikat wie Dispo-Karte/Tabellen-Filter: nur AKTIVE Zustellfehler.
            'failed'             => $a->hasActiveDeliveryFailure(),
        ])->all();

        // Dispo-Identitaet: Datensaetze derselben Person (gleicher CRM-Kontakt) auf die
        // kanonische id umschreiben -> Dedup im Planner ist damit "pro Person".
        $groups = $this->identity['groups'];
        $canon = $this->identity['canon'];
        $assignments = DispoIdentityGroups::canonicalize($assignments, $canon);

        // Tages-Auswahl (Mehrtages-VA): VOR der Vergangenheits-Filterung
        // anwenden, damit "past"-Zaehlung nur den gewaehlten Tag betrifft.
        if ($this->sendDay !== '') {
            $assignments = array_values(array_filter(
                $assignments,
                fn ($a) => $a['datum'] === $this->sendDay
            ));
        }

        // Vergangene Einsatztage nie anschreiben (Public-Seite/confirm() filtern
        // ebenfalls datum >= heute) — nichts wird still uebersprungen, daher zaehlen.
        $today = now()->toDateString();
        $pastCount = 0;
        $upcoming = [];
        foreach ($assignments as $assignment) {
            if ($assignment['datum'] < $today) {
                $pastCount++;
                continue;
            }
            $upcoming[] = $assignment;
        }

        // Telefon fuer die kanonische id — Rangfolge (Vorfall RG19734, 04.09.):
        // 1. Nummer des EINGEBUCHTEN Datensatzes (den pflegt ZAS/HR aktuell),
        // 2. Nummer des kanonischen Datensatzes, 3. irgendein Gruppen-Mitglied.
        // Vorher gewann der aelteste (kanonische) Datensatz — bei Personen mit
        // mehreren Akten (z. B. zwei Gesellschaften) ggf. ein veralteter Stand.
        $bookedByCanon = [];
        foreach ($upcoming as $u) {
            if (!empty($u['employee_id'])) {
                $bookedByCanon[(int) $u['employee_id']][] = (int) $u['employee_id'];
            }
        }
        $employeeIds = $groups === [] ? [] : array_values(array_unique(array_merge(...array_values($groups))));
        $phones = app(DispoEmployeeGateway::class)->phones($employeeIds);
        foreach ($groups as $id => $group) {
            $c = $canon[$id];
            $candidates = array_merge($bookedByCanon[$c] ?? [], [$c], $group);
            foreach ($candidates as $m) {
                if (!empty($phones[$m])) {
                    $phones[$c] = $phones[$m];
                    break;
                }
            }
        }

        // Nur-Zustellfehler-Modus: Zielmenge VOR dem Planner eingrenzen; die
        // Aussortierten werden gezaehlt (nichts wird still uebersprungen). Die
        // Betroffenen sind bereits gestempelt, intern also immer Reminder-Modus.
        $notFailed = 0;
        if ($this->onlyFailed) {
            $notFailed = count(array_filter($upcoming, fn ($a) => empty($a['failed'])));
            $upcoming = array_values(array_filter($upcoming, fn ($a) => !empty($a['failed'])));
        }

        $result = (new DispoRecipientPlanner())
            ->plan($upcoming, $phones, $this->onlyFailed ? true : $this->includeReminders);
        if ($notFailed > 0) {
            $result['skipped']['not_failed'] = $notFailed;
        }

        // Runde 4 (#2): wie viele der Empfaenger-Einbuchungen sind Rebestaetigungen (Zeit geaendert)?
        // array_merge([], ...) statt array_merge(..., []): "Cannot use positional
        // argument after argument unpacking" bei leerem Spread (PHP 8.1+).
        $recipientIds = array_merge([], ...array_map(fn ($r) => $r['assignment_ids'], $result['recipients']));
        $result['reconfirm'] = count(array_filter($upcoming, fn ($a) => in_array((int) $a['id'], $recipientIds, true) && !empty($a['reconfirm_required_at'])));

        if ($pastCount > 0) {
            $result['skipped']['past'] = $pastCount;
        }

        return $result;
    }

    public function openSendModal(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        $this->vorlaufMinuten = (string) ($this->event->vorlauf_minuten ?? '');
        $this->includeReminders = false;
        $this->onlyFailed = false;
        $this->sendDay = '';
        // Nachzuegler-Vorbelegung: ist der VA-Plan ein Datum in der VERGANGENHEIT,
        // wuerden neue Empfaenger nie mehr automatisch eskalieren -> eigener Plan ab
        // morgen mit den VA-Uhrzeiten vorschlagen. Bei Datum == heute laeuft der Tag
        // noch -> Standard bleibt der VA-Plan (bewusst, laufender Betrieb unberuehrt).
        $eff = $this->escalationEffective;
        $this->escPlanMode = ($eff['day'] === DispoEscalationConfig::DAY_DATUM && (string) ($eff['date'] ?? '') < now()->toDateString()) ? 'own' : 'va';
        $this->escPlanDate = now()->addDay()->toDateString();
        $this->escPlanT1 = $eff['times'][1];
        $this->escPlanT2 = $eff['times'][2];
        $this->escPlanT3 = $eff['times'][3];
        $this->sendResult = null;
        // Laeuft fuer diese Veranstaltung schon ein Versand (anderer Tab, andere
        // Person, Seite neu geladen)? Dann den Fortschritt zeigen, kein Formular.
        $this->sendLiefSchon = false;
        if (!$this->laufendenVersandAufnehmen()) {
            // Fenster war beim Ende des letzten Versands zu: ein Ergebnis mit
            // Fehlern oder Abbruch darf nicht ungesehen verschwinden.
            $this->letztesErgebnisAufnehmen();
        }
        $this->loadEscalationForm();
        $this->eskalationAngebotLaden();
        $this->resetErrorBag('escTime1');
        $this->escSaved = false;

        // Ansprechpartner: Teamleitung ist Standard, gespeicherte manuelle Eingabe gewinnt.
        $this->loadContactForm();

        $this->loadDressForm();
        $this->dressSaved = false;
        $this->resetErrorBag('dressAck');

        $this->infoFormLeeren();
        $this->infoImSenden = false;
        $this->infoBeiBestaetigung = null;

        $this->showSendModal = true;
    }

    public function sendConfirmations(): void
    {
        if ($this->blockedForEventOnly()) {
            return;
        }
        // Doppelklick-Riegel (Kunde 01.09.): ein Versand je VA zur Zeit. Der zweite
        // Klick landet hier, waehrend der erste noch in der Meta-Schleife steckt —
        // ohne Lock wuerde er dieselben Empfaenger erneut planen (die
        // reminder_sent_at-Stempel sind dann noch nicht gesetzt).
        try {
            $lock = \Illuminate\Support\Facades\Cache::lock('dispo-send-' . $this->eventId, 180);
            if (!$lock->get()) {
                $this->addError('vorlaufMinuten', 'Versand läuft bereits — bitte einen Moment warten.');
                return;
            }
        } catch (\Throwable $e) {
            // Cache-Store ohne Lock-Faehigkeit: Versand nicht blockieren — der
            // Button-Riegel (wire:loading) bleibt als erste Verteidigung.
            \Illuminate\Support\Facades\Log::warning('dispo_send_lock_unavailable', ['error' => $e->getMessage()]);
            $this->doSendConfirmations();
            return;
        }

        try {
            $this->doSendConfirmations();
        } finally {
            $lock->release();
        }
    }

    private function doSendConfirmations(): void
    {
        // Ein Versand je Veranstaltung: laeuft schon einer, wird nichts gespeichert
        // und nichts gestartet — das Fenster wechselt auf dessen Fortschritt.
        if ($this->laufendenVersandAufnehmen()) {
            $this->sendLiefSchon = true;
            return;
        }

        $this->validate([
            'vorlaufMinuten'  => 'required|integer|min:0|max:480',
            'ansprechpartner' => 'nullable|string|max:255',
        ], [], ['vorlaufMinuten' => 'Vorlaufzeit']);

        // Infos mitschicken (Sheran 15.11.): VOR allem Speichern pruefen — ein
        // Fehler hier darf weder Eskalation noch Kleidung halb sichern.
        $infoPersonen = null;
        if ($this->infoStehtAn()) {
            $this->infoDateienPruefen();
            $infoPersonen = array_values(array_filter($this->infoPreview['persons'], fn ($p) => $p['selected']));
            if ($infoPersonen === []) {
                $this->addError('infoNote', 'Für die Infos ist niemand angehakt.');
                return;
            }
        }

        if (!$this->persistEscalation()) {
            return;
        }
        $this->eskalationMerken();

        $templateId = $this->dispoSettings['template_id'];
        if ($templateId === null) {
            $this->addError('vorlaufMinuten', 'Kein Bestätigungs-Template konfiguriert (Disposition → Einstellungen).');
            return;
        }

        $event = RecDispoEvent::findOrFail($this->eventId);

        // Derselbe Riegel wie in saveDress() — beide Speicherwege muessen ihn
        // durchlaufen (Fix-Runde 3, Befund 1).
        if ($this->dressGateBlocks($event)) {
            return;
        }

        $event->update(array_merge([
            'vorlauf_minuten' => (int) $this->vorlaufMinuten,
            // Nur manuelle Ueberschreibung speichern; Standard-Teamleitung -> null (zieht live mit).
            'ansprechpartner' => DispoContactResolver::toStore($this->ansprechpartner, $this->teamLeads),
        ], $this->dressEventAttributes($event)));

        $this->persistDress($event);

        // Eskalation pro Sendung: eigenen Plan validieren und als konkrete
        // Zeitpunkte mitgeben — der Sender stempelt sie den Empfaengern.
        $escDue = null;
        if ($this->escPlanMode === 'own') {
            $today = now()->toDateString();
            if ($this->escPlanT1 === '' || $this->escPlanT2 === '' || $this->escPlanT3 === '') {
                $this->addError('escPlanDate', 'Bitte alle drei Uhrzeiten setzen.');
                return;
            }
            // Kein firstDatum-/Schichtbeginn-Zwang wie beim VA-Plan: der Sendungs-Plan
            // zielt oft auf spaetere Einsatztage einer laufenden VA. Fairness-Guard und
            // Schonfrist schuetzen zur Laufzeit weiterhin pro Person.
            $errors = DispoEscalationConfig::validate(
                DispoEscalationConfig::DAY_DATUM, $this->escPlanT1, $this->escPlanT2, $this->escPlanT3,
                null, $this->dispoSettings['escalation_defaults'], $this->escPlanDate, $today, null
            );
            if ($errors !== []) {
                $this->addError('escPlanDate', $errors[0]);
                return;
            }
            $escDue = [
                1 => \Illuminate\Support\Carbon::parse($this->escPlanDate . ' ' . $this->escPlanT1),
                2 => \Illuminate\Support\Carbon::parse($this->escPlanDate . ' ' . $this->escPlanT2),
                3 => \Illuminate\Support\Carbon::parse($this->escPlanDate . ' ' . $this->escPlanT3),
            ];
        }

        // Erst hinterlegen, dann senden: die Infos stehen auf der Einsatz-Seite,
        // bevor der Link rausgeht. Die Auswahl gilt NUR fuer die Infos — wer die
        // Bestaetigung bekommt, bestimmt allein sendPreview. Danach ist das
        // Formular leer, ein zweiter Klick (Versand gescheitert) legt nichts doppelt ab.
        if ($infoPersonen !== null) {
            $abgelegt = $this->infoHinterlegen($infoPersonen, trim($this->infoNote));
            $this->infoBeiBestaetigung = [
                'attached' => (int) ($this->infoBeiBestaetigung['attached'] ?? 0) + $abgelegt['attached'],
                'noted'    => (int) ($this->infoBeiBestaetigung['noted'] ?? 0) + $abgelegt['noted'],
            ];
            $this->infoFormLeeren();
            $this->infoImSenden = false;
            unset($this->event, $this->attachmentsByEmployee);
        }

        $preview = $this->sendPreview;
        $recipients = array_values($preview['recipients']);
        if ($recipients === []) {
            $this->sendResult = ['sent' => 0, 'skipped' => 0, 'message' => null, 'failed' => []];
            unset($this->event, $this->sendPreview);
            return;
        }

        $this->versandImHintergrund($recipients, (int) $templateId, $escDue);
    }

    /**
     * Hintergrund-Versand (Vorfall 19.11.2026): 170 Nachrichten dauern rund drei
     * Minuten, der Lastverteiler kappt den Seitenaufruf nach einer. Der Klick
     * legt den Versand nur noch in die Warteschlange.
     *
     * @param list<array<string, mixed>> $recipients
     * @param array{1:\DateTimeInterface,2:\DateTimeInterface,3:\DateTimeInterface}|null $escDue
     */
    private function versandImHintergrund(array $recipients, int $templateId, ?array $escDue): void
    {
        $uuid = (string) \Symfony\Component\Uid\UuidV7::generate();
        $laufKey = SendDispoConfirmations::laufKey($this->eventId);
        // add() ist atomar: von zwei gleichzeitigen Klicks gewinnt genau einer.
        if (!\Illuminate\Support\Facades\Cache::add($laufKey, $uuid, SendDispoConfirmations::LAUF_TTL_SECONDS)) {
            if ($this->laufendenVersandAufnehmen()) {
                $this->sendLiefSchon = true;
            } else {
                // Merker da, Stand nicht (Bruchteil einer Sekunde zwischen zwei Klicks): nie still enden.
                $this->addError('vorlaufMinuten', 'Der Versand konnte nicht gestartet werden. Bitte erneut versuchen.');
            }
            return;
        }

        try {
            \Illuminate\Support\Facades\Cache::put(
                SendDispoConfirmations::cacheKey($uuid),
                SendDispoConfirmations::initialProgress(count($recipients)),
                SendDispoConfirmations::CACHE_TTL_SECONDS
            );
            \Illuminate\Support\Facades\Cache::put(SendDispoConfirmations::letzterKey($this->eventId), $uuid, SendDispoConfirmations::CACHE_TTL_SECONDS);
            $this->versandStarten(new SendDispoConfirmations(
                (int) $this->eventId,
                $recipients,
                $templateId,
                $escDue === null ? null : [
                    1 => $escDue[1]->format('Y-m-d H:i:s'),
                    2 => $escDue[2]->format('Y-m-d H:i:s'),
                    3 => $escDue[3]->format('Y-m-d H:i:s'),
                ],
                $uuid,
                now()->toDateTimeString(),
            ));
        } catch (\Throwable $e) {
            // Nicht in die Warteschlange gekommen: Veranstaltung wieder freigeben.
            \Illuminate\Support\Facades\Cache::forget($laufKey);
            \Illuminate\Support\Facades\Log::error('dispo_send_dispatch_failed', ['event_id' => $this->eventId, 'error' => $e->getMessage()]);
            $this->addError('vorlaufMinuten', 'Der Versand konnte nicht gestartet werden. Bitte erneut versuchen.');
            return;
        }

        $this->sendJobUuid = $uuid;
        $this->sendProgress = ['total' => count($recipients), 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'started' => false, 'wartet_lange' => false];
        unset($this->event, $this->sendPreview); // Computed-Caches invalidieren
    }

    /** In die Warteschlange — getrennt, damit Tests ohne Bus den Auftrag nur sehen. */
    protected function versandStarten(SendDispoConfirmations $job): void
    {
        dispatch($job);
    }

    /**
     * Laeuft fuer diese Veranstaltung ein Versand? Dann dessen Kennung und Stand
     * uebernehmen. Sonst beides leeren. Ein Cache-Fehler heisst „laeuft nicht“.
     */
    private function laufendenVersandAufnehmen(): bool
    {
        try {
            $uuid = \Illuminate\Support\Facades\Cache::get(SendDispoConfirmations::laufKey($this->eventId));
        } catch (\Throwable) {
            $uuid = null;
        }
        if (!is_string($uuid) || $uuid === '') {
            $this->sendJobUuid = null;
            $this->sendProgress = null;

            return false;
        }
        $this->sendJobUuid = $uuid;
        $this->sendFortschritt();

        return $this->sendJobUuid !== null;
    }

    /**
     * Ergebnis des letzten Versands nachreichen, wenn es niemand gesehen hat und
     * etwas zu tun bleibt (Fehlgeschlagene, Abbruch, fehlende Vorlage). Ein glatt
     * durchgelaufener Versand wird nicht noch einmal gezeigt — er steht in der Tabelle.
     */
    private function letztesErgebnisAufnehmen(): void
    {
        try {
            $key = SendDispoConfirmations::letzterKey($this->eventId);
            $uuid = \Illuminate\Support\Facades\Cache::get($key);
            if (!is_string($uuid) || $uuid === '') {
                return;
            }
            $p = \Illuminate\Support\Facades\Cache::get(SendDispoConfirmations::cacheKey($uuid));
            if (!is_array($p) || empty($p['done'])) {
                return;
            }
            \Illuminate\Support\Facades\Cache::forget($key);
            $failed = array_values((array) ($p['failed'] ?? []));
            $meldung = isset($p['message']) ? (string) $p['message'] : null;
            if ($failed === [] && ($meldung === null || $meldung === '')) {
                return;
            }
            $this->sendResult = [
                'sent'    => (int) ($p['sent'] ?? 0),
                'skipped' => (int) ($p['skipped'] ?? 0),
                'message' => $meldung,
                'failed'  => $failed,
            ];
        } catch (\Throwable) {
            // Cache-Fehler: dann eben das normale Formular.
        }
    }

    /**
     * Fortschritt des laufenden Versands lesen (vom Fenster alle 2 Sekunden gerufen).
     * Ist er fertig, wird daraus das Ergebnis; das Formular kommt nicht zurueck.
     */
    public function sendFortschritt(): void
    {
        if ($this->sendJobUuid === null) {
            return;
        }
        try {
            $p = \Illuminate\Support\Facades\Cache::get(SendDispoConfirmations::cacheKey($this->sendJobUuid));
        } catch (\Throwable) {
            return; // naechster Aufruf versucht es erneut
        }
        if (!is_array($p)) {
            // Stand verloren (Cache geleert): nicht endlos warten.
            $this->sendJobUuid = null;
            $this->sendProgress = null;
            unset($this->event, $this->sendPreview);

            return;
        }

        // Gestartet, nicht fertig, aber kein Lebenszeichen mehr (Worker hart beendet):
        // als abgebrochen schliessen und die Veranstaltung freigeben — sonst bliebe
        // sie bis zum Verfall des Merkers gesperrt und das Fenster wartete endlos.
        if (empty($p['done']) && !empty($p['started']) && !SendDispoConfirmations::lebt($p)) {
            $p['done'] = true;
            $p['message'] = SendDispoConfirmations::ABGEBROCHEN;
            try {
                \Illuminate\Support\Facades\Cache::put(SendDispoConfirmations::cacheKey($this->sendJobUuid), $p, SendDispoConfirmations::CACHE_TTL_SECONDS);
                if (\Illuminate\Support\Facades\Cache::get(SendDispoConfirmations::laufKey($this->eventId)) === $this->sendJobUuid) {
                    \Illuminate\Support\Facades\Cache::forget(SendDispoConfirmations::laufKey($this->eventId));
                }
            } catch (\Throwable) {
                // Anzeige geht vor; der Merker verfaellt sonst von selbst.
            }
        }

        $failed = array_values((array) ($p['failed'] ?? []));
        $this->sendProgress = [
            'total'   => (int) ($p['total'] ?? 0),
            'sent'    => (int) ($p['sent'] ?? 0),
            'skipped' => (int) ($p['skipped'] ?? 0),
            'failed'  => count($failed),
            'started' => !empty($p['started']),
            // Nach einer Minute noch nicht gestartet: die Warteschlange steht oder ist voll.
            'wartet_lange' => empty($p['started']) && (time() - (int) ($p['beat'] ?? time())) > 60,
        ];

        if (!empty($p['done'])) {
            try {
                // Ergebnis ist jetzt gesehen — beim naechsten Oeffnen nicht noch einmal zeigen.
                if (\Illuminate\Support\Facades\Cache::get(SendDispoConfirmations::letzterKey($this->eventId)) === $this->sendJobUuid) {
                    \Illuminate\Support\Facades\Cache::forget(SendDispoConfirmations::letzterKey($this->eventId));
                }
            } catch (\Throwable) {
            }
            $this->sendResult = [
                'sent'    => (int) ($p['sent'] ?? 0),
                'skipped' => (int) ($p['skipped'] ?? 0),
                'message' => isset($p['message']) ? (string) $p['message'] : null,
                'failed'  => $failed,
            ];
            $this->sendJobUuid = null;
            $this->sendProgress = null;
            unset($this->event, $this->sendPreview);
        }
    }

    public function render()
    {
        $this->zeitPruefeFenster();

        return view('recruiting::livewire.dispo.events.show')
            ->layout('platform::layouts.app');
    }
}

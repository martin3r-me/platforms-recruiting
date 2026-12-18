<?php

namespace Platform\Recruiting\Livewire\Dispo;

use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Platform\Recruiting\Models\RecApplicantSettings;
use Platform\Recruiting\Models\RecDispoDeclineCheck;
use Platform\Recruiting\Models\RecDispoFilialeSettings;
use Platform\Recruiting\Services\Zas\Dispo\DispoDeclineAlarm;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobAnlass;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\DispoJobVersandweg;
use Platform\Recruiting\Services\Zas\ZasContactLinkReport;
use Platform\Recruiting\Services\Zas\Dispo\Jobs\ZasAustragenSchalter;
use Platform\Recruiting\Services\Zeit\ZeitSchalter;
use Platform\Recruiting\Support\Filialen;

/**
 * Disposition → Einstellungen (getrennt von den Bewerber-Einstellungen).
 *
 * PITFALL-AUFLAGE (Spec): schlichte Selects/Inputs mit wire:model +
 * explizitem Speichern-Button — NICHT x-ui-input-select + @entangle
 * (bekannter Speicher-Bug). Gilt auch fuer die Filial-Kanal-Selects
 * unten (eigene Tabelle rec_dispo_filiale_settings, Zeilen-Speichern).
 */
class Settings extends Component
{
    public string $templateId = '';
    public bool $saved = false;

    // Eskalation (teamweit) — bewusst als String-Properties gebunden
    // (Livewire-Falle: typed bool/int-Properties an wire:model crashen).
    public string $escalationEnabled = '';
    public string $escalationTime1 = '14:00';
    public string $escalationTime2 = '15:00';
    public string $escalationTime3 = '16:00';

    /** Schonfrist vor Stufe 3: Rausnahme erst, wenn die letzte Ansprache so viele Stunden her ist (0 = aus). */
    public string $escalationGraceHours = '6';
    public string $escalationTemplate1Id = '';
    public string $escalationTemplate2Id = '';
    public string $alarmTemplateId = '';
    public string $infoTemplateId = '';
    /** Jobs anbieten: je Anlass eine Vorlage (DispoJobAnlass). */
    public string $jobTemplateVierWochenId = '';
    public string $jobTemplateNaechsteWocheId = '';
    public string $jobTemplateDringendId = '';
    /** Jobs anbieten: Versandweg-Schalter ('1' = an) und Freigeber-E-Mail (Spec 2026-11-13, 6.1). */
    public string $versandwegAktiv = '';

    /** Austragen an ZAS ('1' = an; gespeichert wird der Zeitpunkt des Einschaltens, Sebastian 01.12.2026). */
    public string $zasAustragenAktiv = '';

    /** Beim Ausschalten noch nicht abgeholte Austragungen — die muss das Büro jetzt in ZAS von Hand austragen. */
    public int $austragenOffenBeimAus = 0;
    public string $freigeberEmail = '';

    /**
     * Der Freigeber-Eintrag, wie er beim Laden der Seite gespeichert war (Review 09.12.2026). Seit es mehrere
     * Freigeber gibt, können zwei gleichzeitig speichern: ein altes Fenster darf die Liste nicht still auf seinen
     * alten Stand zurückdrehen. Gesperrt — der Browser kann den Vergleichsstand nicht setzen.
     */
    #[\Livewire\Attributes\Locked]
    public string $freigeberGeladen = '';
    /** Alarm ans Diensthandy bei moeglicher Absage (Spec 2026-10-08). */
    public string $declineAlarmTemplateId = '';

    // Kill-Switch fuer den stuendlichen CRM-Abgleich (Runde 4 Final-Review).
    // Fehlende Einstellung = AN, deshalb Default '1'.
    public string $contactBackfillEnabled = '1';

    /** Stufe "Nur Veranstaltungen" (Gate Stufe 1): eine E-Mail pro Zeile (Textarea, String-Prop). */
    public string $eventOnlyEmails = '';
    /** Zeiterfassung: Schalter ('1' = an) und Liste derer, die erledigte Zeiten wieder oeffnen duerfen. */
    public string $zeitStempelnAktiv = '';

    /** Über Bedarf eingecheckt: Abfrage beim Teamleiter + Spalte „Rabatt“ an ZAS (DispoUeberhang). */
    public string $zeitUeberhangAktiv = '';
    /** Erinnerung ans Auschecken per Benachrichtigung (Markus 16.12.2026). */
    public string $zeitAuscheckErinnerung = '';
    /** Ende nachmelden nach dem Zeitfenster, Freigabe durch die Projektleitung (Markus 16.12.2026). */
    public string $zeitNachmelden = '';
    /** Portal als App am Handy: Pflicht-Seite mit „Geht bei mir nicht“ (Markus 16.12.2026, Baustein D). */
    public string $portalAppPflicht = '';
    /** Kurze Tour im Portal für alle, die sie noch nie gesehen haben (Sebastian 17.12.2026). */
    public string $portalTourFuerAlle = '';
    /** Alle aktiven Mitarbeiter im neuen Portal, auch neu angelegte und wieder aktive (Sebastian 17.12.2026). */
    public string $portalNeuFuerAlle = '';

    /** Karte „Jobangebote“ im neuen Portal: Adresse des bisherigen Portals, leer = keine Karte (18.12.2026). */
    public string $jobangeboteUrl = '';
    public string $zeitEntsperrenEmails = '';
    /** Stufe "Schulungsbewertung" (14.09.2026) — getrennte Liste, siehe DispoAccess. */
    public string $trainingLeaderEmails = '';

    // Pro-Filiale-Konfiguration — Arrays von Strings, Key = Filialnummer.
    /** @var array<int, string> */
    public array $filialeChannelId = [];
    /** @var array<int, string> */
    public array $filialeDutyPhone = [];
    /** E-Mail je Filiale fuer die Sammelmeldung „nachgemeldete Zeiten“ (Markus 16.12.2026). */
    public array $filialeZeitMeldungEmail = [];
    /** Absage-Erkennung je Filiale (Checkbox, Livewire liefert bool). @var array<int, bool|string> */
    public array $filialeDeclineCheck = [];
    /** Checkbox-Stand beim Laden — trennt einen frischen Klick vom Haken einer ueber Nacht offenen Seite. @var array<int, bool> */
    #[Locked]
    public array $filialeDeclineCheckLoaded = [];
    public ?int $savedFilialNr = null;

    /** Auf der Seite „Einstellungen“ eingebettet (Sebastian 30.11.2026): ohne eigene Überschrift. */
    #[Locked]
    public bool $eingebettet = false;

    /**
     * Welche Abschnitte zu sehen sind (Einstellungen-Seite, Sebastian 30.11.2026): alle, disposition (Vorlagen,
     * Eskalation, Filialen, Versandweg, CRM), mitarbeiter (Zeiterfassung) oder zugriffe (Freigeber, Nur
     * Veranstaltungen, Schulungsbewertung, Wieder-Öffnen-Liste). Gespeichert wird immer der ganze Stand;
     * die Sperren (Freigeber) gelten unverändert.
     */
    #[Locked]
    public string $bereich = 'alle';

    public const BEREICHE = ['alle', 'disposition', 'mitarbeiter', 'zugriffe'];

    public function mount(bool $eingebettet = false, string $bereich = 'alle'): void
    {
        $this->eingebettet = $eingebettet;
        $this->bereich = in_array($bereich, self::BEREICHE, true) ? $bereich : 'alle';
        // dispo_*-Settings haengen am ZAS-Anker-Team, damit Public-Seite/Scheduler
        // dieselben Werte lesen; Fallback currentTeam wenn unkonfiguriert.
        $settings = RecApplicantSettings::getOrCreateForTeam($this->teamId());
        $this->templateId    = (string) ($settings->getSetting('dispo_confirmation_template_id') ?? '');
        $this->eventOnlyEmails = implode("\n", (array) ($settings->getSetting('dispo_event_only_emails') ?? []));
        $this->trainingLeaderEmails = implode("\n", (array) ($settings->getSetting('dispo_training_leader_emails') ?? []));
        $this->zeitStempelnAktiv    = $settings->getSetting(ZeitSchalter::SETTING_AKTIV) ? '1' : '';
        $this->zeitUeberhangAktiv   = $settings->getSetting(\Platform\Recruiting\Services\Zeit\DispoUeberhang::SETTING_AKTIV) ? '1' : '';
        $this->zeitAuscheckErinnerung = $settings->getSetting(\Platform\Recruiting\Services\Zeit\AuscheckErinnerung::SETTING_AKTIV) ? '1' : '';
        $this->zeitNachmelden       = $settings->getSetting(\Platform\Recruiting\Services\Zeit\ZeitNachmelden::SETTING_AKTIV) ? '1' : '';
        $this->portalAppPflicht     = $settings->getSetting(\Platform\Recruiting\Services\PortalAppStand::SETTING_AKTIV) ? '1' : '';
        $this->portalTourFuerAlle   = $settings->getSetting(\Platform\Recruiting\Services\PortalTour::SETTING_ALLE) ? '1' : '';
        $this->portalNeuFuerAlle    = $settings->getSetting(\Platform\Recruiting\Services\PortalNeuFuerAlle::SETTING) ? '1' : '';
        $this->jobangeboteUrl       = (string) ($settings->getSetting(\Platform\Recruiting\Services\PortalJobangebote::SETTING) ?? '');
        $this->zeitEntsperrenEmails = implode("\n", (array) ($settings->getSetting(ZeitSchalter::SETTING_ENTSPERREN) ?? []));

        $this->escalationEnabled     = $settings->getSetting('dispo_escalation_enabled') ? '1' : '';
        $this->escalationTime1       = (string) ($settings->getSetting('dispo_escalation_time_1') ?: '14:00');
        $this->escalationTime2       = (string) ($settings->getSetting('dispo_escalation_time_2') ?: '15:00');
        $this->escalationTime3       = (string) ($settings->getSetting('dispo_escalation_time_3') ?: '16:00');
        $graceRaw = $settings->getSetting('dispo_escalation_grace_hours');
        $this->escalationGraceHours  = ($graceRaw === null || $graceRaw === '') ? '6' : (string) (int) $graceRaw;
        $this->escalationTemplate1Id = (string) ($settings->getSetting('dispo_escalation_template_1_id') ?? '');
        $this->escalationTemplate2Id = (string) ($settings->getSetting('dispo_escalation_template_2_id') ?? '');
        $this->alarmTemplateId       = (string) ($settings->getSetting('dispo_alarm_template_id') ?? '');
        $this->jobTemplateVierWochenId    = (string) ($settings->getSetting(DispoJobAnlass::settingsKey('vier_wochen')) ?? '');
        $this->jobTemplateNaechsteWocheId = (string) ($settings->getSetting(DispoJobAnlass::settingsKey('naechste_woche')) ?? '');
        $this->jobTemplateDringendId      = (string) ($settings->getSetting(DispoJobAnlass::settingsKey('dringend')) ?? '');
        $this->versandwegAktiv       = DispoJobVersandweg::aktiv($settings) ? '1' : '';
        $this->zasAustragenAktiv     = ZasAustragenSchalter::lesen($settings->getSetting(ZasAustragenSchalter::SETTING_AB)) !== null ? '1' : '';
        $this->freigeberEmail        = (string) ($settings->getSetting(DispoJobVersandweg::SETTING_FREIGEBER) ?? '');
        $this->freigeberGeladen      = (string) (DispoJobVersandweg::freigeberEmail($settings) ?? '');
        $this->infoTemplateId        = (string) ($settings->getSetting('dispo_info_template_id') ?? '');
        $this->declineAlarmTemplateId = (string) ($settings->getSetting(DispoDeclineAlarm::SETTINGS_KEY) ?? '');

        // Nur ein ausdrueckliches false schaltet ab — fehlender/null-Wert = AN.
        $this->contactBackfillEnabled = $settings->getSetting('dispo_contact_backfill_enabled') === false ? '' : '1';

        foreach (Filialen::options() as $nr => $code) {
            $row = $this->filialeSettings->get($nr);
            $this->filialeChannelId[$nr] = $row ? (string) $row->comms_channel_id : '';
            $this->filialeDutyPhone[$nr] = $row ? (string) $row->duty_phone : '';
            $this->filialeZeitMeldungEmail[$nr] = $row ? (string) $row->getAttribute('zeit_meldung_email') : '';
            $this->filialeDeclineCheck[$nr] = RecDispoFilialeSettings::isDeclineCheckActive($row?->decline_check_enabled_at, now());
            $this->filialeDeclineCheckLoaded[$nr] = $this->filialeDeclineCheck[$nr];
        }
    }

    private function teamId(): int
    {
        return (int) (config('recruiting.zas.inbound_team_id') ?: auth()->user()->currentTeam->id);
    }

    /** Der angemeldete Nutzer; eigene Methode, damit Tests ohne Auth-System einen Nutzer setzen koennen. */
    protected function nutzer(): mixed
    {
        return auth()->user();
    }

    /**
     * Schalter und Freigeber sind gesperrt, sobald ein Freigeber hinterlegt ist und der
     * Nutzer nicht er selbst ist (Sebastian 13.11.2026). Geprueft wird gegen den
     * GESPEICHERTEN Freigeber, nie gegen das Eingabefeld.
     */
    #[Computed]
    public function versandwegGesperrt(): bool
    {
        $settings = RecApplicantSettings::getOrCreateForTeam($this->teamId());

        return !DispoJobVersandweg::darfEinstellungenAendern(DispoJobVersandweg::freigeberEmail($settings), $this->nutzer());
    }

    /** Zeit-Schalter und Rechteliste: dieselbe Sperre wie der Versandweg. */
    public function zeitGesperrt(): bool
    {
        return $this->versandwegGesperrt();
    }

    /** Aktive Anstellungen des Anker-Teams, die noch im alten Portal sind (Kasten „Neues Mitarbeiterportal für alle“). */
    public function nochImAltenPortal(): int
    {
        try {
            $team = app(\Platform\Recruiting\Services\PortalNeuFuerAlle::class)->teamId();

            return $team === 0 ? 0 : (int) \Illuminate\Support\Facades\DB::table('rec_employees')
                ->where('team_id', $team)->where('is_active', true)->whereNull('portal_v2_since')->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Portal als App (Baustein D): Zahlen und Meldungen, nur lesend. Jeder Fehler heisst „leer“.
     *
     * @return array{als_app:int, push_an:int, push_abgelehnt:int, befreit:int, gruende:array<string,int>, meldungen:int}
     */
    public function portalAppUebersicht(): array
    {
        try {
            return app(\Platform\Recruiting\Services\PortalAppStand::class)->uebersicht($this->teamId());
        } catch (\Throwable) {
            return ['als_app' => 0, 'push_an' => 0, 'push_abgelehnt' => 0, 'befreit' => 0,
                    'gruende' => array_fill_keys(array_keys(\Platform\Recruiting\Support\PortalAppRegel::GRUENDE), 0), 'meldungen' => 0];
        }
    }

    /** Aktive GO/MA-Mitarbeiter ohne neues Portal (Spec 6.3) — Warnung neben dem Schalter. */
    #[Computed]
    public function ohneNeuesPortal(): int
    {
        return DispoJobVersandweg::ohneNeuesPortal($this->teamId());
    }

    #[Computed]
    public function templates(): array
    {
        if (!class_exists(\Platform\Integrations\Models\IntegrationsWhatsAppTemplate::class)) {
            return [];
        }

        return \Platform\Integrations\Models\IntegrationsWhatsAppTemplate::query()
            ->where('status', 'APPROVED')
            ->orderBy('name')
            ->get(['id', 'name', 'whatsapp_account_id'])
            ->map(fn ($t) => ['id' => (int) $t->id, 'name' => (string) $t->name])
            ->all();
    }

    /** Bekannte Filialen (Nummer => Code), fuer die Pro-Filiale-Zeilen. */
    #[Computed]
    public function filialen(): array
    {
        return Filialen::options();
    }

    /** Bestehende Filial-Konfiguration, keyed by filial_nr. */
    #[Computed]
    public function filialeSettings(): \Illuminate\Support\Collection
    {
        return RecDispoFilialeSettings::where('team_id', $this->teamId())->get()->keyBy('filial_nr');
    }

    /** WhatsApp-Kanaele fuer die Filial-Selects (gleiches Muster wie DispoConfirmationSender). */
    #[Computed]
    public function whatsappChannels(): array
    {
        return \Platform\Crm\Models\CommsChannel::where('type', 'whatsapp')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])
            ->all();
    }

    /**
     * Offene CRM-Zuordnungen (Runde 4, #0). Dokumentierte Ausnahme der Dispo-
     * Leitplanke (Recruiting-Service statt Gateway): der Report gehoert zum
     * Linker/Backfill in Services/Zas und zieht beim Staffing-Auszug NICHT mit.
     */
    #[Computed]
    public function contactLinkReport(): array
    {
        return app(ZasContactLinkReport::class)->openCases($this->teamId());
    }

    public function save(): void
    {
        $this->saved = false;
        $this->validate([
            'templateId'            => 'nullable|string|max:20',
            'escalationTime1'       => 'required|date_format:H:i',
            'escalationTime2'       => 'required|date_format:H:i',
            'escalationTime3'       => 'required|date_format:H:i',
            'escalationGraceHours'  => 'required|integer|min:0|max:24',
            'escalationTemplate1Id' => 'nullable|string|max:20',
            'escalationTemplate2Id' => 'nullable|string|max:20',
            'alarmTemplateId'       => 'nullable|string|max:20',
            'infoTemplateId'        => 'nullable|string|max:20',
            'declineAlarmTemplateId' => 'nullable|string|max:20',
            'jobTemplateVierWochenId'    => 'nullable|string|max:20',
            'jobTemplateNaechsteWocheId' => 'nullable|string|max:20',
            'jobTemplateDringendId'      => 'nullable|string|max:20',
            // freigeberEmail NICHT hier: erst Sperre, dann Pruefung (siehe unten),
            // sonst kann ein Gesperrter mit altem Feldinhalt den Rest nicht speichern.
        ]);

        // dispo_*-Settings haengen am ZAS-Anker-Team, damit Public-Seite/Scheduler
        // dieselben Werte lesen; Fallback currentTeam wenn unkonfiguriert.
        $settings = RecApplicantSettings::getOrCreateForTeam($this->teamId());

        // Konvertiere templateId-String zu Int oder null
        $templateId = ($this->templateId !== '' && ctype_digit($this->templateId)) ? (int) $this->templateId : null;
        $settings->setSetting('dispo_confirmation_template_id', $templateId);

        // "Nur Veranstaltungen"-Zugaenge: eine E-Mail pro Zeile, kleingeschrieben, dedupliziert.
        $emails = array_values(array_unique(array_filter(array_map(
            fn ($line) => mb_strtolower(trim($line)),
            preg_split('/\r?\n/', $this->eventOnlyEmails) ?: []
        ))));
        $settings->setSetting('dispo_event_only_emails', $emails);
        $this->eventOnlyEmails = implode("\n", $emails);

        // Stufe "Schulungsbewertung": gleiche Normalisierung, getrennte Liste.
        $leaders = array_values(array_unique(array_filter(array_map(
            fn ($line) => mb_strtolower(trim($line)),
            preg_split('/\r?\n/', $this->trainingLeaderEmails) ?: []
        ))));
        $settings->setSetting('dispo_training_leader_emails', $leaders);
        $this->trainingLeaderEmails = implode("\n", $leaders);

        // Zeiterfassung: Schalter + Rechteliste. Gleiche Sperre wie der Versandweg (gegen den
        // GESPEICHERTEN Freigeber); wer nicht darf, dessen Eingaben werden verworfen.
        $jobangeboteFehler = null;
        if (!$this->zeitGesperrt()) {
            $zeitEmails = array_values(array_unique(array_filter(
                array_map(fn ($e) => mb_strtolower(trim($e)), preg_split('/[\r\n,;\s]+/', $this->zeitEntsperrenEmails) ?: []),
                fn ($e) => $e !== '' && str_contains($e, '@')
            )));
            $settings->setSetting(ZeitSchalter::SETTING_AKTIV, $this->zeitStempelnAktiv !== '');
            $settings->setSetting(\Platform\Recruiting\Services\Zeit\DispoUeberhang::SETTING_AKTIV, $this->zeitUeberhangAktiv !== '');
            $settings->setSetting(\Platform\Recruiting\Services\Zeit\AuscheckErinnerung::SETTING_AKTIV, $this->zeitAuscheckErinnerung !== '');
            $settings->setSetting(\Platform\Recruiting\Services\Zeit\ZeitNachmelden::SETTING_AKTIV, $this->zeitNachmelden !== '');
            $settings->setSetting(\Platform\Recruiting\Services\PortalAppStand::SETTING_AKTIV, $this->portalAppPflicht !== '');
            $settings->setSetting(\Platform\Recruiting\Services\PortalTour::SETTING_ALLE, $this->portalTourFuerAlle !== '');
            $settings->setSetting(\Platform\Recruiting\Services\PortalNeuFuerAlle::SETTING, $this->portalNeuFuerAlle !== '');
            $jobangebote = \Platform\Recruiting\Services\PortalJobangebote::pruefe($this->jobangeboteUrl);
            if ($jobangebote['fehler'] === null) {
                $settings->setSetting(\Platform\Recruiting\Services\PortalJobangebote::SETTING, $jobangebote['wert']);
            } else {
                $jobangeboteFehler = $jobangebote['fehler'];
            }
            $settings->setSetting(ZeitSchalter::SETTING_ENTSPERREN, $zeitEmails);
        }
        $this->portalAppPflicht     = $settings->getSetting(\Platform\Recruiting\Services\PortalAppStand::SETTING_AKTIV) ? '1' : '';
        $this->portalTourFuerAlle   = $settings->getSetting(\Platform\Recruiting\Services\PortalTour::SETTING_ALLE) ? '1' : '';
        $this->portalNeuFuerAlle    = $settings->getSetting(\Platform\Recruiting\Services\PortalNeuFuerAlle::SETTING) ? '1' : '';
        if ($jobangeboteFehler !== null) {
            // Eingabe bleibt zum Korrigieren stehen; gespeichert ist dafuer nichts.
            $this->addError('jobangeboteUrl', $jobangeboteFehler);
        } else {
            $this->jobangeboteUrl = (string) ($settings->getSetting(\Platform\Recruiting\Services\PortalJobangebote::SETTING) ?? '');
        }
        $this->zeitStempelnAktiv    = $settings->getSetting(ZeitSchalter::SETTING_AKTIV) ? '1' : '';
        $this->zeitUeberhangAktiv   = $settings->getSetting(\Platform\Recruiting\Services\Zeit\DispoUeberhang::SETTING_AKTIV) ? '1' : '';
        $this->zeitAuscheckErinnerung = $settings->getSetting(\Platform\Recruiting\Services\Zeit\AuscheckErinnerung::SETTING_AKTIV) ? '1' : '';
        $this->zeitNachmelden       = $settings->getSetting(\Platform\Recruiting\Services\Zeit\ZeitNachmelden::SETTING_AKTIV) ? '1' : '';
        $this->zeitEntsperrenEmails = implode("\n", (array) ($settings->getSetting(ZeitSchalter::SETTING_ENTSPERREN) ?? []));

        \Platform\Recruiting\Services\Zas\Dispo\DispoAccess::flush();

        $settings->setSetting('dispo_escalation_enabled', $this->escalationEnabled !== '');
        $settings->setSetting('dispo_escalation_time_1', $this->escalationTime1);
        $settings->setSetting('dispo_escalation_time_2', $this->escalationTime2);
        $settings->setSetting('dispo_escalation_time_3', $this->escalationTime3);
        $settings->setSetting('dispo_escalation_grace_hours', (int) $this->escalationGraceHours);
        $settings->setSetting('dispo_escalation_template_1_id', $this->toNullableId($this->escalationTemplate1Id));
        $settings->setSetting('dispo_escalation_template_2_id', $this->toNullableId($this->escalationTemplate2Id));
        $settings->setSetting('dispo_alarm_template_id', $this->toNullableId($this->alarmTemplateId));
        $settings->setSetting('dispo_info_template_id', $this->toNullableId($this->infoTemplateId));
        $settings->setSetting(DispoJobAnlass::settingsKey('vier_wochen'), $this->toNullableId($this->jobTemplateVierWochenId));
        $settings->setSetting(DispoJobAnlass::settingsKey('naechste_woche'), $this->toNullableId($this->jobTemplateNaechsteWocheId));
        $settings->setSetting(DispoJobAnlass::settingsKey('dringend'), $this->toNullableId($this->jobTemplateDringendId));
        $settings->setSetting(DispoDeclineAlarm::SETTINGS_KEY, $this->toNullableId($this->declineAlarmTemplateId));
        $settings->setSetting('dispo_contact_backfill_enabled', $this->contactBackfillEnabled !== '');

        // Schalter + Freigeber nur, wenn der Nutzer sie aendern darf (gegen den GESPEICHERTEN
        // Freigeber, serverseitig). Sonst bleiben beide unveraendert, der Rest wird gespeichert.
        // Gesamtpruefung I1: ein Tippfehler im Freigeber sperrte alle aus (Rettung nur per
        // SQL) — deshalb nur gueltige Adressen vorhandener Plattform-Nutzer.
        $freigeberFehler = null;
        $freigeberVorher = DispoJobVersandweg::freigeberEmail($settings);
        if (DispoJobVersandweg::darfEinstellungenAendern(DispoJobVersandweg::freigeberEmail($settings), $this->nutzer())) {
            // Mehrere Adressen möglich (09.12.2026), jede einzeln geprüft; gespeichert einheitlich mit „, “.
            $freigeberListe = DispoJobVersandweg::freigeberListe($this->freigeberEmail);
            $eingabe = implode(', ', $freigeberListe);
            // Die Liste wird nur angefasst, wenn sie in DIESEM Fenster geändert wurde. Hat inzwischen ein anderer
            // Freigeber sie geändert, wird die Eingabe nicht darübergeschrieben (Review 09.12.2026).
            $listeGeaendert = $eingabe !== $this->freigeberGeladen;
            if ($listeGeaendert && (string) ($freigeberVorher ?? '') !== $this->freigeberGeladen) {
                $freigeberFehler = 'Nicht gespeichert: Die Freigeber wurden inzwischen von jemand anderem geändert (jetzt: '
                    . ($freigeberVorher ?? 'keiner') . '). Bitte die Seite neu laden. Schalter und Freigeber bleiben wie vorher.';
            }
            if ($listeGeaendert) {
                foreach ($freigeberListe as $adresse) {
                    $freigeberFehler ??= $this->freigeberFehler($adresse);
                }
            }
            if ($freigeberFehler === null) {
                $settings->setSetting(DispoJobVersandweg::SETTING_AKTIV, $this->versandwegAktiv !== '');
                if ($listeGeaendert) {
                    $settings->setSetting(DispoJobVersandweg::SETTING_FREIGEBER, $freigeberListe === [] ? null : $eingabe);
                }
            }
        }
        // Austragen an ZAS: dieselbe Sperre wie der Versandweg (aendert, was ZAS loescht). Beim Einschalten
        // zaehlt der Zeitpunkt — aeltere Austragungen hat das Buero von Hand erledigt und gehen nie raus.
        if (DispoJobVersandweg::darfEinstellungenAendern($freigeberVorher, $this->nutzer())) {
            $warAn = ZasAustragenSchalter::lesen($settings->getSetting(ZasAustragenSchalter::SETTING_AB)) !== null;
            if ($this->zasAustragenAktiv !== '' && !$warAn) {
                $settings->setSetting(ZasAustragenSchalter::SETTING_AB, now()->toIso8601String());
            } elseif ($this->zasAustragenAktiv === '' && $warAn) {
                try {
                    $this->austragenOffenBeimAus = app(\Platform\Recruiting\Services\Zas\Dispo\ZasDispoBookingExport::class)
                        ->offeneAustragungen(ZasAustragenSchalter::lesen($settings->getSetting(ZasAustragenSchalter::SETTING_AB)));
                } catch (\Throwable) {
                    $this->austragenOffenBeimAus = 0;
                }
                $settings->setSetting(ZasAustragenSchalter::SETTING_AB, null);
            }
        }
        $this->zasAustragenAktiv = ZasAustragenSchalter::lesen($settings->getSetting(ZasAustragenSchalter::SETTING_AB)) !== null ? '1' : '';

        if ($freigeberFehler !== null) {
            // Eingabe bleibt zum Korrigieren stehen; gespeichert ist fuer beide Felder nichts.
            $this->addError('freigeberEmail', $freigeberFehler);
        } else {
            $this->versandwegAktiv = DispoJobVersandweg::aktiv($settings) ? '1' : '';
            $this->freigeberEmail  = (string) ($settings->getSetting(DispoJobVersandweg::SETTING_FREIGEBER) ?? '');
            $this->freigeberGeladen = (string) (DispoJobVersandweg::freigeberEmail($settings) ?? '');
        }

        $settings->save();
        $this->freigeberWechselMelden($freigeberVorher, DispoJobVersandweg::freigeberEmail($settings), $settings);

        unset($this->versandwegGesperrt);
        $this->saved = !$this->getErrorBag()->any();
    }

    /**
     * Der Freigeber schützt auch Firmenkonto und Vorschuss-Freigaben (IBAN-Schutz 30.11.2026). Wechselt er, erfahren es
     * der alte und der neue Freigeber und die Vorschuss-Empfänger — wer sich selbst einträgt, tut das nicht still.
     */
    private function freigeberWechselMelden(?string $vorher, ?string $nachher, RecApplicantSettings $settings): void
    {
        $vorher = mb_strtolower(trim((string) $vorher));
        $nachher = mb_strtolower(trim((string) $nachher));
        if ($vorher === $nachher) {
            return;
        }
        $wer = (string) ($this->nutzer()?->email ?? 'unbekannt');
        \Illuminate\Support\Facades\Log::notice('recruiting.freigeber_geaendert', ['von' => $wer, 'vorher' => $vorher, 'nachher' => $nachher]);
        $empf = (array) ($settings->getSetting(\Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::SETTING_MAIL) ?? []);
        $text = "Hallo,\n\nim HCM wurden die Freigeber geändert:\n- vorher: " . ($vorher === '' ? '(keiner)' : $vorher) . "\n- jetzt: " . ($nachher === '' ? '(keiner)' : $nachher)
            . "\n\nGeändert von: {$wer}, " . now()->setTimezone('Europe/Berlin')->format('d.m.Y H:i') . " Uhr.\n"
            . "Jeder Freigeber entscheidet allein über Versandweg, Zeiterfassung, das zahlende Konto und Vorschüsse auf neue Bankverbindungen. War das nicht abgesprochen, bitte sofort prüfen.\n";
        // Jede Adresse einzeln: alle bisherigen und alle neuen Freigeber erfahren es.
        $beteiligte = [...DispoJobVersandweg::freigeberListe($vorher), ...DispoJobVersandweg::freigeberListe($nachher)];
        app(\Platform\Recruiting\Services\Vorschuss\SicherheitsMail::class)->senden((int) $settings->team_id, [...$beteiligte, ...$empf], 'Freigeber geändert', $text, 'freigeber-wechsel');
    }

    /** Fehlertext fuer die (normalisierte) Freigeber-Adresse oder null; leer = kein Freigeber, erlaubt. */
    private function freigeberFehler(string $email): ?string
    {
        if ($email === '') {
            return null;
        }
        if (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Nicht gespeichert: „' . mb_substr($email, 0, 80) . '“ ist keine gültige E-Mail-Adresse. Mehrere Adressen bitte mit Komma trennen. Schalter und Freigeber bleiben wie vorher.';
        }
        if (!$this->istPlattformNutzer($email)) {
            return 'Nicht gespeichert: Kein Nutzer der Plattform hat die E-Mail-Adresse „' . $email . '“. Schalter und Freigeber bleiben wie vorher.';
        }

        return null;
    }

    /** Gibt es einen Plattform-Nutzer mit dieser (kleingeschriebenen) Adresse? Eigene Methode, damit Tests ohne users-Tabelle auskommen. */
    protected function istPlattformNutzer(string $email): bool
    {
        return \Platform\Core\Models\User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->exists();
    }

    private function toNullableId(string $value): ?int
    {
        return ($value !== '' && ctype_digit($value)) ? (int) $value : null;
    }

    /**
     * Adresse fuer die Sammelmeldung „nachgemeldete Zeiten“: bereinigt und klein geschrieben, null = leer,
     * false = keine gueltige einzelne Adresse (hoechstens 190 Zeichen).
     */
    public static function zeitMeldungEmail(string $roh): string|false|null
    {
        $mail = mb_strtolower(trim($roh));
        if ($mail === '') {
            return null;
        }

        return mb_strlen($mail) <= 190 && filter_var($mail, FILTER_VALIDATE_EMAIL) !== false ? $mail : false;
    }

    /** Gibt es die Spalte schon? (Deploy ohne migrate: Speichern der Filiale darf nicht scheitern.) */
    private static function zeitMeldungSpalteDa(): bool
    {
        try {
            return (new RecDispoFilialeSettings())->getConnection()->getSchemaBuilder()->hasColumn('rec_dispo_filiale_settings', 'zeit_meldung_email');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Speichert Kanal + Diensthandy fuer genau eine Filiale (Zeilen-Speichern, kein @entangle). */
    public function saveFiliale(int $filialNr): void
    {
        $this->resetErrorBag('filialeZeitMeldungEmail.' . $filialNr);
        $zeitMail = self::zeitMeldungEmail((string) ($this->filialeZeitMeldungEmail[$filialNr] ?? ''));
        if ($zeitMail === false) {
            $this->addError('filialeZeitMeldungEmail.' . $filialNr, 'Bitte eine einzelne gültige E-Mail-Adresse eintragen.');

            return;
        }

        $channelRaw = $this->filialeChannelId[$filialNr] ?? '';
        $channelId  = ($channelRaw !== '' && ctype_digit($channelRaw)) ? (int) $channelRaw : null;
        $dutyPhone  = trim((string) ($this->filialeDutyPhone[$filialNr] ?? ''));

        // Absage-Erkennung: Regel siehe RecDispoFilialeSettings::declineCheckStampOnSave
        // (Start bleibt am selben Tag; Haken von gestern auf offener Seite = aus).
        $existing = RecDispoFilialeSettings::where('team_id', $this->teamId())->where('filial_nr', $filialNr)->first();
        $declineCheckAt = RecDispoFilialeSettings::declineCheckStampOnSave(
            !empty($this->filialeDeclineCheck[$filialNr]),
            !empty($this->filialeDeclineCheckLoaded[$filialNr]),
            $existing?->decline_check_enabled_at,
            now(),
        );

        RecDispoFilialeSettings::updateOrCreate(
            ['team_id' => $this->teamId(), 'filial_nr' => $filialNr],
            [
                'comms_channel_id'         => $channelId,
                'duty_phone'               => $dutyPhone !== '' ? $dutyPhone : null,
                'decline_check_enabled_at' => $declineCheckAt,
            ] + (self::zeitMeldungSpalteDa() ? ['zeit_meldung_email' => $zeitMail] : [])
        );
        $this->filialeZeitMeldungEmail[$filialNr] = (string) $zeitMail;
        $this->filialeDeclineCheck[$filialNr] = $this->filialeDeclineCheckLoaded[$filialNr] = $declineCheckAt !== null;
        unset($this->filialeSettings, $this->declineCheckCounts);

        $this->savedFilialNr = $filialNr;
    }

    /**
     * Zaehler je Filiale fuer den laufenden Monat (Spec 2026-10-08,
     * Entscheidung 8): vom Sprachmodell gepruefte Nachrichten und daraus
     * entstandene Meldungen. Gezaehlt werden Nachrichten, nicht Zeilen — eine
     * Nachricht kann mehrere VAs betreffen.
     *
     * @return array<int, array{checked:int, failed:int, reported:int}>
     */
    #[Computed]
    public function declineCheckCounts(): array
    {
        $rows = RecDispoDeclineCheck::query()
            ->where('team_id', $this->teamId())
            ->where('created_at', '>=', now()->startOfMonth())
            ->get(['filial_nr', 'comms_whatsapp_message_id', 'used_llm', 'outcome', 'review_status']);

        $out = [];
        foreach ($rows->groupBy('filial_nr') as $nr => $group) {
            $out[(int) $nr] = [
                // "failed" zaehlt nicht als geprueft — sonst zeigt der Zaehler
                // Arbeit an, wo das Modell gar nicht geantwortet hat.
                'checked'  => $group->where('used_llm', true)->where('outcome', '!=', RecDispoDeclineCheck::OUTCOME_FAILED)->pluck('comms_whatsapp_message_id')->unique()->count(),
                'failed'   => $group->where('outcome', RecDispoDeclineCheck::OUTCOME_FAILED)->pluck('comms_whatsapp_message_id')->unique()->count(),
                'reported' => $group->whereNotNull('review_status')->pluck('comms_whatsapp_message_id')->unique()->count(),
            ];
        }

        return $out;
    }

    public function render()
    {
        return view('recruiting::livewire.dispo.settings')
            ->layout('platform::layouts.app');
    }
}

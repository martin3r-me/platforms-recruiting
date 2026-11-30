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
    public string $freigeberEmail = '';
    /** Alarm ans Diensthandy bei moeglicher Absage (Spec 2026-10-08). */
    public string $declineAlarmTemplateId = '';

    // Kill-Switch fuer den stuendlichen CRM-Abgleich (Runde 4 Final-Review).
    // Fehlende Einstellung = AN, deshalb Default '1'.
    public string $contactBackfillEnabled = '1';

    /** Stufe "Nur Veranstaltungen" (Gate Stufe 1): eine E-Mail pro Zeile (Textarea, String-Prop). */
    public string $eventOnlyEmails = '';
    /** Zeiterfassung: Schalter ('1' = an) und Liste derer, die erledigte Zeiten wieder oeffnen duerfen. */
    public string $zeitStempelnAktiv = '';
    public string $zeitEntsperrenEmails = '';

    /** Wäsche-Preise (Euro mit Komma) je fester Artikel: [key => ['preis' => '25,00', 'reinigung' => '4,00']]. */
    public array $waeschePreise = [];

    /** Vorschuss (Markus 11./12.11., Clara 20.11.2026) — alles hinter derselben Sperre wie die Zeiterfassung. */
    public string $vorschussAktiv = '';
    public string $vorschussOhneFreigabe = '';
    public string $vorschussProzent = '80';
    public string $vorschussProzentStkl6 = '70';
    public string $vorschussMail = '';
    /** [RG|MA => ['inhaber' => '', 'iban' => '', 'bic' => '']] */
    public array $vorschussKonten = [];
    /** Stufe "Schulungsbewertung" (14.09.2026) — getrennte Liste, siehe DispoAccess. */
    public string $trainingLeaderEmails = '';

    // Pro-Filiale-Konfiguration — Arrays von Strings, Key = Filialnummer.
    /** @var array<int, string> */
    public array $filialeChannelId = [];
    /** @var array<int, string> */
    public array $filialeDutyPhone = [];
    /** Absage-Erkennung je Filiale (Checkbox, Livewire liefert bool). @var array<int, bool|string> */
    public array $filialeDeclineCheck = [];
    /** Checkbox-Stand beim Laden — trennt einen frischen Klick vom Haken einer ueber Nacht offenen Seite. @var array<int, bool> */
    #[Locked]
    public array $filialeDeclineCheckLoaded = [];
    public ?int $savedFilialNr = null;

    public function mount(): void
    {
        // dispo_*-Settings haengen am ZAS-Anker-Team, damit Public-Seite/Scheduler
        // dieselben Werte lesen; Fallback currentTeam wenn unkonfiguriert.
        $settings = RecApplicantSettings::getOrCreateForTeam($this->teamId());
        $this->templateId    = (string) ($settings->getSetting('dispo_confirmation_template_id') ?? '');
        $this->eventOnlyEmails = implode("\n", (array) ($settings->getSetting('dispo_event_only_emails') ?? []));
        $this->trainingLeaderEmails = implode("\n", (array) ($settings->getSetting('dispo_training_leader_emails') ?? []));
        $this->zeitStempelnAktiv    = $settings->getSetting(ZeitSchalter::SETTING_AKTIV) ? '1' : '';
        $this->zeitEntsperrenEmails = implode("\n", (array) ($settings->getSetting(ZeitSchalter::SETTING_ENTSPERREN) ?? []));
        $this->vorschussUndWaescheLaden($settings);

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
        $this->freigeberEmail        = (string) ($settings->getSetting(DispoJobVersandweg::SETTING_FREIGEBER) ?? '');
        $this->infoTemplateId        = (string) ($settings->getSetting('dispo_info_template_id') ?? '');
        $this->declineAlarmTemplateId = (string) ($settings->getSetting(DispoDeclineAlarm::SETTINGS_KEY) ?? '');

        // Nur ein ausdrueckliches false schaltet ab — fehlender/null-Wert = AN.
        $this->contactBackfillEnabled = $settings->getSetting('dispo_contact_backfill_enabled') === false ? '' : '1';

        foreach (Filialen::options() as $nr => $code) {
            $row = $this->filialeSettings->get($nr);
            $this->filialeChannelId[$nr] = $row ? (string) $row->comms_channel_id : '';
            $this->filialeDutyPhone[$nr] = $row ? (string) $row->duty_phone : '';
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
        if (!$this->zeitGesperrt()) {
            $zeitEmails = array_values(array_unique(array_filter(
                array_map(fn ($e) => mb_strtolower(trim($e)), preg_split('/[\r\n,;\s]+/', $this->zeitEntsperrenEmails) ?: []),
                fn ($e) => $e !== '' && str_contains($e, '@')
            )));
            $settings->setSetting(ZeitSchalter::SETTING_AKTIV, $this->zeitStempelnAktiv !== '');
            $settings->setSetting(ZeitSchalter::SETTING_ENTSPERREN, $zeitEmails);
        }
        $this->zeitStempelnAktiv    = $settings->getSetting(ZeitSchalter::SETTING_AKTIV) ? '1' : '';
        $this->zeitEntsperrenEmails = implode("\n", (array) ($settings->getSetting(ZeitSchalter::SETTING_ENTSPERREN) ?? []));

        // Wäsche-Preise und Vorschuss: dieselbe Sperre; Konten nur mit gültiger IBAN (sonst nichts davon speichern).
        // Nie geladen (kein mount): nichts überschreiben.
        if (!$this->zeitGesperrt() && $this->waeschePreise !== []) {
            $this->vorschussUndWaescheSpeichern($settings);
        }
        if (!$this->getErrorBag()->hasAny(['vorschussKonten.RG.iban', 'vorschussKonten.MA.iban', 'vorschussKonten.RG.inhaber', 'vorschussKonten.MA.inhaber', 'vorschussKonten.RG.bic', 'vorschussKonten.MA.bic', 'waeschePreise', 'vorschussProzent'])) {
            $this->vorschussUndWaescheLaden($settings);
        }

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
        if (DispoJobVersandweg::darfEinstellungenAendern(DispoJobVersandweg::freigeberEmail($settings), $this->nutzer())) {
            $freigeber = mb_strtolower(trim($this->freigeberEmail));
            $freigeberFehler = $this->freigeberFehler($freigeber);
            if ($freigeberFehler === null) {
                $settings->setSetting(DispoJobVersandweg::SETTING_AKTIV, $this->versandwegAktiv !== '');
                $settings->setSetting(DispoJobVersandweg::SETTING_FREIGEBER, $freigeber ?: null);
            }
        }
        if ($freigeberFehler !== null) {
            // Eingabe bleibt zum Korrigieren stehen; gespeichert ist fuer beide Felder nichts.
            $this->addError('freigeberEmail', $freigeberFehler);
        } else {
            $this->versandwegAktiv = DispoJobVersandweg::aktiv($settings) ? '1' : '';
            $this->freigeberEmail  = (string) ($settings->getSetting(DispoJobVersandweg::SETTING_FREIGEBER) ?? '');
        }

        $settings->save();

        unset($this->versandwegGesperrt);
        $this->saved = true;
    }

    /** Fehlertext fuer die (normalisierte) Freigeber-Adresse oder null; leer = kein Freigeber, erlaubt. */
    private function freigeberFehler(string $email): ?string
    {
        if ($email === '') {
            return null;
        }
        if (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Nicht gespeichert: bitte eine gültige E-Mail-Adresse eintragen. Schalter und Freigeber bleiben wie vorher.';
        }
        if (!$this->istPlattformNutzer($email)) {
            return 'Nicht gespeichert: Kein Nutzer der Plattform hat diese E-Mail-Adresse. Schalter und Freigeber bleiben wie vorher.';
        }

        return null;
    }

    /** Gibt es einen Plattform-Nutzer mit dieser (kleingeschriebenen) Adresse? Eigene Methode, damit Tests ohne users-Tabelle auskommen. */
    protected function istPlattformNutzer(string $email): bool
    {
        return \Platform\Core\Models\User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->exists();
    }

    private function vorschussUndWaescheLaden(RecApplicantSettings $settings): void
    {
        $preise = \Platform\Recruiting\Services\Zeit\Waesche\WaescheKatalog::mitPreisen((array) ($settings->getSetting(\Platform\Recruiting\Services\Zeit\Waesche\WaescheKatalog::SETTING) ?? []));
        $this->waeschePreise = [];
        foreach ($preise as $key => $a) {
            $this->waeschePreise[$key] = ['preis' => self::euro($a->preisCent), 'reinigung' => self::euro($a->reinigungLohnCent)];
        }
        $V = \Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::class;
        $this->vorschussAktiv = $settings->getSetting($V::SETTING_AKTIV) ? '1' : '';
        $this->vorschussOhneFreigabe = $settings->getSetting($V::SETTING_OHNE_FREIGABE) ? '1' : '';
        $p = $settings->getSetting($V::SETTING_PROZENT);
        $p6 = $settings->getSetting($V::SETTING_PROZENT_STKL6);
        $this->vorschussProzent = is_numeric($p) ? (string) (int) $p : (string) $V::STANDARD_PROZENT;
        $this->vorschussProzentStkl6 = is_numeric($p6) ? (string) (int) $p6 : (string) $V::STANDARD_PROZENT_STKL6;
        $this->vorschussMail = implode("\n", (array) ($settings->getSetting($V::SETTING_MAIL) ?? []));
        $konten = (array) ($settings->getSetting($V::SETTING_KONTEN) ?? []);
        $this->vorschussKonten = [];
        foreach (array_keys($V::FIRMEN) as $firma) {
            $k = is_array($konten[$firma] ?? null) ? $konten[$firma] : [];
            $this->vorschussKonten[$firma] = [
                'inhaber' => (string) ($k['inhaber'] ?? ''),
                'iban'    => (string) ($k['iban'] ?? ''),
                'bic'     => (string) ($k['bic'] ?? ''),
            ];
        }
    }

    private function vorschussUndWaescheSpeichern(RecApplicantSettings $settings): void
    {
        $V = \Platform\Recruiting\Services\Vorschuss\VorschussEinstellungen::class;
        $fehler = false;

        $preise = [];
        foreach (array_keys(\Platform\Recruiting\Services\Zeit\Waesche\WaescheArtikel::fest()) as $key) {
            $preis = self::cent((string) ($this->waeschePreise[$key]['preis'] ?? ''));
            $reinigung = self::cent((string) ($this->waeschePreise[$key]['reinigung'] ?? '0'));
            if ($preis === null || $reinigung === null) {
                $this->addError('waeschePreise', 'Bitte alle Wäsche-Preise als Euro-Betrag eingeben, z. B. 25,00.');
                $fehler = true;
                continue;
            }
            $preise[$key] = ['preis_cent' => $preis, 'reinigung_cent' => $reinigung];
        }

        $prozent = ctype_digit(trim($this->vorschussProzent)) ? (int) trim($this->vorschussProzent) : -1;
        $prozent6 = ctype_digit(trim($this->vorschussProzentStkl6)) ? (int) trim($this->vorschussProzentStkl6) : -1;
        if ($prozent < 0 || $prozent > 100 || $prozent6 < 0 || $prozent6 > 100) {
            $this->addError('vorschussProzent', 'Prozent bitte als ganze Zahl von 0 bis 100.');
            $fehler = true;
        }

        $konten = [];
        foreach (array_keys($V::FIRMEN) as $firma) {
            $k = (array) ($this->vorschussKonten[$firma] ?? []);
            $inhaber = trim((string) preg_replace('/\s+/u', ' ', (string) ($k['inhaber'] ?? '')));
            $iban = \Platform\Recruiting\Services\Vorschuss\Iban::normal((string) ($k['iban'] ?? ''));
            $bic = strtoupper((string) preg_replace('/\s+/', '', (string) ($k['bic'] ?? '')));
            if ($inhaber === '' && $iban === '' && $bic === '') {
                continue; // leer = kein Konto für diese Firma
            }
            if ($inhaber === '' || mb_strlen($inhaber) > 70) {
                $this->addError("vorschussKonten.{$firma}.inhaber", 'Bitte den Kontoinhaber angeben (höchstens 70 Zeichen).');
                $fehler = true;
            }
            if (!\Platform\Recruiting\Services\Vorschuss\Iban::gueltig($iban)) {
                $this->addError("vorschussKonten.{$firma}.iban", 'Die IBAN ist nicht gültig.');
                $fehler = true;
            }
            if ($bic !== '' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic)) {
                $this->addError("vorschussKonten.{$firma}.bic", 'Die BIC ist nicht gültig (oder leer lassen).');
                $fehler = true;
            }
            $konten[$firma] = ['inhaber' => $inhaber, 'iban' => $iban, 'bic' => $bic];
        }
        if ($fehler) {
            return; // nichts aus diesem Block speichern, Eingaben bleiben zum Korrigieren stehen
        }

        $mails = array_values(array_unique(array_filter(
            array_map(fn ($e) => mb_strtolower(trim($e)), preg_split('/[\r\n,;\s]+/', $this->vorschussMail) ?: []),
            fn ($e) => $e !== '' && str_contains($e, '@')
        )));
        $settings->setSetting(\Platform\Recruiting\Services\Zeit\Waesche\WaescheKatalog::SETTING, $preise);
        $settings->setSetting($V::SETTING_AKTIV, $this->vorschussAktiv !== '');
        $settings->setSetting($V::SETTING_OHNE_FREIGABE, $this->vorschussOhneFreigabe !== '');
        $settings->setSetting($V::SETTING_PROZENT, $prozent);
        $settings->setSetting($V::SETTING_PROZENT_STKL6, $prozent6);
        $settings->setSetting($V::SETTING_MAIL, $mails);
        $settings->setSetting($V::SETTING_KONTEN, $konten);
    }

    /** „25,00“ / „25“ / „25.5“ → Cent; null bei ungültig oder über 1.000 €. */
    private static function cent(string $euro): ?int
    {
        $euro = str_replace(',', '.', trim($euro));
        if (!preg_match('/^\d{1,4}(\.\d{1,2})?$/', $euro)) {
            return null;
        }
        $c = (int) round(((float) $euro) * 100);

        return $c > 100000 ? null : $c;
    }

    private static function euro(int $cent): string
    {
        return number_format($cent / 100, 2, ',', '');
    }

    private function toNullableId(string $value): ?int
    {
        return ($value !== '' && ctype_digit($value)) ? (int) $value : null;
    }

    /** Speichert Kanal + Diensthandy fuer genau eine Filiale (Zeilen-Speichern, kein @entangle). */
    public function saveFiliale(int $filialNr): void
    {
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
            ]
        );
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

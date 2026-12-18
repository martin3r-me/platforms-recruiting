<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Platform\Recruiting\Support\MessageCooldown;

class RecApplicantSettings extends Model
{
    protected $table = 'rec_applicant_settings';

    protected $fillable = [
        'team_id', 'settings',
    ];

    protected $casts = [
        'settings' => 'array',
    ];

    /**
     * Verlauf der Einstellungen (Sebastian 09.12.2026): jede Änderung wird mit altem und neuem Wert, Nutzer und
     * Zeitpunkt festgehalten — hier am Modell, damit keine Seite daran vorbeikommt. Siehe EinstellungsVerlauf.
     */
    protected static function booted(): void
    {
        static::updated(function (self $s) {
            if (!$s->wasChanged('settings')) {
                return;
            }
            $roh = $s->getOriginal('settings');
            $alt = is_array($roh) ? $roh : (is_string($roh) ? (json_decode($roh, true) ?: []) : []);
            $nutzer = null;
            try {
                $nutzer = \Illuminate\Support\Facades\Auth::user();
            } catch (\Throwable) {
            }
            \Platform\Recruiting\Support\EinstellungsVerlauf::schreibe((int) $s->team_id, $alt, (array) ($s->settings ?? []), $nutzer, $s->getConnectionName());
        });
    }

    const DEFAULT_SETTINGS = [
        'use_informal_address' => false,
        'default_status_id' => null,
        // Jugendschutz-Gate: Auto-Absage <16 (WhatsApp-Template + Bewerbungsstatus).
        // Solange nicht konfiguriert, landen U16-Fälle auf dem HR-Schreibtisch.
        'minor_rejection_template_id' => null,
        'minor_rejection_status_id' => null,
        'auto_assign_owner' => false,
        'default_contact_user_id' => null,
        'auto_pilot_enabled' => true,
        'auto_pilot_channel_priority' => 'whatsapp_first',
        'auto_pilot_wa_account_id' => null,
        'auto_pilot_wa_initial_template_id' => null,
        'auto_pilot_wa_reminder_template_id' => null,
        'auto_pilot_reminder_interval_hours' => 24,
        'auto_pilot_max_reminders' => 3,
        // Ruhefrist nach einer Nachricht von einem FREMDEN Sender an den
        // Bewerber (Kampagne, Warteliste). Schuetzt vor dem Muster
        // vom 15.09.2026: die Kampagne schloss die Ort-Warteliste, damit fiel
        // die Auto-Pilot-Pause weg, und die faellige Erinnerung ging Sekunden
        // hinter die Kampagnen-Nachricht raus (174 von 355 Empfaengern).
        // Details in Support/MessageCooldown. 0 schaltet den Waechter ab.
        MessageCooldown::SETTING_KEY => 24,
        'auto_start_auto_pilot' => false,
        'send_initial_whatsapp_template' => false,
        'enrichment_wa_template_id' => null,
        'interview_booking_wa_template_id' => null,
        // Warteliste: "Termin frei geworden"-Benachrichtigung (eigenes
        // Wording, gleicher Buchungslink-Token wie interview_booking).
        'interview_waitlist_wa_template_id' => null,
        // Termin-Warteliste (Dauerabo): "Platz im Termin frei" mit
        // {{name}}/{{termin}}-Variablen; ohne Wert greift der Fallback
        // aufs generische interview_waitlist_wa_template_id.
        'interview_waitlist_termin_wa_template_id' => null,
        // Kampagne „Neue Termine" (Statistik → Ohne Termin). Zwei Templates,
        // weil die Zielgruppe in zwei Lagen sitzt: vor dem Buchungsschritt
        // (Formular-Link) und ab dem Buchungsschritt (Terminauswahl-Link).
        // Beide brauchen einen dynamischen URL-Button an Position 0; der
        // Personen-Token wird vom Sender eingesetzt. Ohne Wert kann HR im
        // Modal ein beliebiges approved Template waehlen.
        'campaign_form_wa_template_id' => null,
        'campaign_booking_wa_template_id' => null,
        // Kampagne „Schulung voll" (05.10.2026): Pille „N ohne Termin" an einem
        // ausgebuchten Termin in Tabelle 2 der Statistik. Gleicher Buchungslink
        // wie Kampagne B, anderer Text („freie Termine an deinem Wunschort").
        // Ohne Wert faellt das Modal auf campaign_booking_wa_template_id zurueck.
        'campaign_full_training_wa_template_id' => null,
        'no_assignment_campaign_wa_template_id' => null,
        // Dokumente (Spec 2026-10-08, §4): "im Portal liegt etwas fuer dich".
        // Genehmigte Vorlage mit Platzhalter {{vorname}} und einem URL-Knopf,
        // der das Portal-Token als Suffix traegt. Ohne Wert liegt jedes
        // Dokument bereit, aber niemand bekommt eine WhatsApp.
        'document_wa_template_id' => null,
        // Vertrag aus der Akte (Spec 2026-10-09, §2.4): Hinweis "Vertrag zur
        // Unterschrift im Portal". Leer = VertragHinweisSender nimmt
        // document_wa_template_id.
        'employee_contract_wa_template_id' => null,
        // MA-Vertragscheck der Einsatz-Pruefung (Spec 2026-10-09 §3.2): fuer
        // Buchungen dieser Gesellschaften muss ein unterschriebener AV den
        // Tag decken. Checkboxen statt Select (Select-Speicherproblem).
        // [] = Pruefung aus — und das ist der STANDARD (Schlussreview I2):
        // ZAS-Bestand hat hier meist keinen AV, eingeschaltet oeffnete der
        // erste Stundenlauf Hunderte Faelle. Deploy: Trockenlauf, Zahl
        // melden, dann bewusst einschalten.
        'contract_check_companies' => [],
        'minimum_wage_hourly' => 13.90,
        // Grenze der kurzfristigen Beschaeftigung in Arbeitstagen je
        // Kalenderjahr (§8 Abs. 1 Nr. 2 SGB IV). Als Einstellung, weil es
        // eine Rechtsgroesse ist und keine Eigenschaft unseres Codes.
        'short_term_day_limit' => 70,
        'contract_wa_template_id' => null,
        'contract_wa_account_id' => null,
        'contract_wa_template_variables' => [],
        // Schulungszertifikat: Hauptschalter fuer die Ausstellung (HR-Absage
        // mit Zertifikat-Haken und MA-Anlage). Der Inhalt des Zertifikats ist
        // festes HTML im Code, es gibt also keine Vorlage, deren Fehlen das
        // Feature stilllegen wuerde — ohne diesen Schalter waere ein Deploy der
        // einzige Weg dazu. Default AUS: ein Team, das nichts konfiguriert hat,
        // stellt keine Zertifikate aus. Gelesen ueber
        // IssueTrainingCertificateService::SETTING_ENABLED.
        'issue_training_certificates' => false,
        // Schulungszertifikat: genehmigtes WhatsApp-Template, mit dem Weg (a)
        // den PDF-Link nach der Ablehnung zustellt. Das Template MUSS einen
        // dynamischen URL-Button an erster Position haben — der Link steckt im
        // Button, nicht im Fliesstext. Fehlt er, verweigert der Guard in
        // TrainingCertificateWhatsAppDelivery den Versand, statt eine Nachricht
        // ohne Link rauszuschicken. Leer = es wird trotzdem ausgestellt, nur
        // nicht zugestellt: der Versand ist die Zugabe, nicht die Bedingung.
        // Schluesselname steht in
        // Support/TrainingCertificateWaTemplate::SETTINGS_KEY.
        'training_certificate_wa_template_id' => null,
        // Mitarbeiter-Portal — eigenes Template (Wording: "Willkommen
        // im Team, hier dein Portal-Zugang"). Greift wenn ein RecEmployee
        // angelegt wurde (Phase-Config-Flag creates_employee_on_completion).
        'employee_portal_wa_template_id' => null,
        'employee_portal_wa_account_id' => null,
        // Fristenlauf Nachweise (recruiting:nachweise-erinnern): genehmigtes
        // Template MUSS einen dynamischen URL-Button haben — der Portal-Link
        // steckt im Button (Muster training_certificate_wa_template_id), nicht
        // im Fliesstext. Aufloesung inkl. Kanal ueber
        // HoldingTemplateSender::resolveTarget() — eigener Account-Schluessel
        // ist hier bewusst NICHT noetig, das teilt sich den Account mit
        // auto_pilot_wa_account_id (siehe resolveChannelFor). Schluesselname
        // steht in Services/ProofReminderSender::SETTINGS_KEY.
        // Platzhalter (Kundenentscheidung Markus 12.10.2026: eine Nachricht je
        // Person fuer ALLE faelligen Nachweise): {{anzahl}} = Zahl der
        // faelligen Nachweise, {{nachweis}}/{{datum}} = der dringendste,
        // Vorname ({{name}}/{{vorname}}/{{1}}). Alle optional — eine
        // universelle Vorlage nur mit Vorname + URL-Knopf ist der Kundenwunsch.
        // Jeder ANDERE Platzhalter blockiert den Versand.
        'proof_reminder_wa_template_id' => null,
        // Mitarbeiterportal-Vorlagen (Support/PortalVorlagen): Einmalcode je Zweck,
        // Hinweis an die alte Nummer, Aufgaben-Nachrichten. Nicht gesetzt = kein
        // Versand (Logzeile mit Grund), kein Rueckfall auf .env.
        'konto_code_passwort_wa_template_id' => null,
        'konto_code_nummernwechsel_wa_template_id' => null,
        'konto_code_notfall_wa_template_id' => null,
        'konto_hinweis_alte_nummer_wa_template_id' => null,
        'aufgaben_neu_wa_template_id' => null,
        // Einladung zum Konto (EinladungSender): leer = HR gibt Link + Code
        // von Hand weiter, wie vor dem 19.10.2026.
        'konto_einladung_wa_template_id' => null,
        // aufgaben_erinnerung_wa_template_id entfallen (Markus 12.10.2026: keine
        // Erinnerung vor dem Einsatz, HR-Erinnerung nutzt aufgaben_neu). Ein
        // gespeicherter Altwert bleibt in der DB stehen und wird nicht gelesen.
        // Einsatz-Pruefung im Portal: Team-Schalter, Vorgabe aus.
        'einsatz_pruefung_aktiv' => false,
        // HR-Faelle (Arbeitserlaubnis, Vertrag) nur fuer die Pilotgruppe
        // (PilotKreis), Vorgabe an — Sebastian 19.10.2026: neue Features erst
        // im Pilot. Fuer alle erst nach dem Pilot oeffnen.
        'einsatz_pruefung_nur_pilot' => true,
        // Kommunikations-Übersicht / Eskalation (WhatsApp 24h-Fenster).
        // Restzeit-Schwellen IM offenen Fenster (NICHT "Stunden seit Eingang"):
        // grün > yellow, gelb <= yellow, rot <= red, verpasst = Fenster zu.
        'comms_window_yellow_hours_left' => 12,
        'comms_window_red_hours_left' => 3,
        // In-App-Eskalation: zusätzlicher Verantwortlicher, der verpasste/rote
        // Fälle team-weit sieht (greift auch bei Krankheit/Urlaub des Owners).
        'comms_escalation_user_id' => null,
        // Allgemeines, von Meta genehmigtes Template, das ein geschlossenes
        // 24h-Fenster wieder öffnet ("deine Nachricht wird bearbeitet" o.ä.).
        'comms_holding_template_id' => null,
        // Auto-Antwort auf eingehende Sprachnachrichten: genehmigtes Template
        // mit Hinweis, dass Sprachnachrichten nicht bearbeitet werden koennen.
        // Leer = Feature aus. Gedrosselt auf 1x/24h je Konversation.
        'comms_voice_not_supported_template_id' => null,
        // HR-Abwesenheitsmodus (OOO): Template + Zeitraum. enabled/from/until/
        // back_at werden von der Conversations-Seite gesetzt; Template im
        // Einstellungen-Modal. Auto-Off lazy via OooMode (today >= back_at).
        'comms_ooo_template_id' => null,
        'comms_ooo_enabled' => false,
        'comms_ooo_from' => null,
        'comms_ooo_until' => null,
        'comms_ooo_back_at' => null,
        // Eigener Text der Themen-Frage waehrend der Abwesenheit (21.12.2026):
        // steht dann anstelle des automatischen Satzes vor der normalen Frage.
        // {von}, {bis}, {wieder_da} = Daten. null = automatischer Satz.
        'comms_ooo_topic_text' => null,
        // Team-Timezone fuer datumsbasierte Features (OOO "heute"-Berechnung).
        // null = Fallback Europe/Berlin (aufgeloest NUR in TeamClock, nie an
        // Call-Sites). Bewusst noch nicht im Einstellungen-Modal editierbar.
        'comms_timezone' => null,
        // Themen-Auswahl fuer Mitarbeiter (S-Themen §2.1/§2.4).
        'comms_topic_enabled' => false,          // Default aus, Rollout bewusst
        'comms_topic_quiet_hours' => 8,          // Ruhezeit in Stunden, in beide Richtungen
        'comms_topic_nur_pilot' => true,         // Nur Pilotgruppe (PilotKreis); Sebastian 19.10.2026: neue Features erst im Pilot
        'portal_tour_fuer_alle' => false,        // Kurze Tour im Portal fuer alle, die sie nie sahen (17.12.2026)
        'portal_neu_fuer_alle' => false,         // Alle aktiven Mitarbeiter im neuen Portal, auch neu angelegte und wieder aktive (17.12.2026)
        'portal_jobangebote_url' => null,        // Karte „Jobangebote“ im neuen Portal: Adresse des bisherigen Portals; leer = keine Karte (18.12.2026)
        'portal_app_pflicht' => false,           // Portal als App am Handy: Pflicht-Seite (12/2026); erst nach Geraetetest an
        'comms_topic_portal_link' => false,      // Vierter Punkt „Link zum Portal“ (12/2026); Default aus
        'comms_topic_lohn_url' => null,          // Login-Anleitung fuer den Lohn-Zweig; leer = Text ohne Knopf
        'comms_topic_text_ask' => null,          // Team-Texte (null = Vorgabe aus ThemenTexte)
        'comms_topic_text_lohn_offen' => null,
        'comms_topic_text_lohn_ok' => null,
        'comms_topic_text_lohn_frei' => null,    // Dank, wenn ein geparkter Lohn-Chat freigegeben wird (26.10.2026)
        // Steuerklasse + Haupt-/Nebenarbeitgeber gelten je Gesellschaft (RG/MA) statt je Person: dann spiegelt PersonenSpiegel sie nicht
        // wirkungslos seit 12.10.2026 (Kundenentscheidung Markus, E7/E8): die Felder gelten immer je
        // Anstellung (PersonenFelder::JE_GESELLSCHAFT), der Schalter ist aus dem Einstellungsfenster
        // entfernt. Key bleibt, damit gespeicherte Einstellungen nicht als unbekannt auffallen.
        'tax_class_per_company' => false,
        // HR-Bereich "Mitarbeiter" (Spec 2026-10-12 §6/§7.2): Notfallweg je
        // Team (zweiter Riegel hinter recruiting.konto.weg4_aktiv), Schwelle
        // der Liste "Erinnert, aber keine Reaktion" und Ruhezeit nach
        // "Kontaktiert". Gelesen NUR ueber Support\HrEinstellungen.
        'konto_notfall_weg_aktiv' => false,
        'hr_erinnert_tage' => 5,
        'hr_kontaktiert_ruhe_tage' => 3,
        // Payroll-Tracking: welche Felder als lohnrelevant gelten
        'employee_payroll_tracked_fields' => [
            'iban', 'bic', 'bank_institute', 'account_holder',
            'tax_class', 'steuer_id', 'sozialversicherungsnummer',
            'health_insurance', 'is_main_employer',
            'street', 'house_number', 'zip', 'city',
        ],
    ];

    /**
     * Felder auf rec_employees, die als lohnrelevant getrackt werden
     * koennen. Gruppiert fuer die Settings-UI, gelabelt fuer Anzeige.
     * Single source of truth fuer Observer, View und Settings-Modal.
     */
    const PAYROLL_TRACKABLE_FIELDS = [
        'Bank' => [
            'iban'           => 'IBAN',
            'bic'            => 'BIC',
            'bank_institute' => 'Bank',
            'account_holder' => 'Kontoinhaber',
        ],
        'Steuer / SV' => [
            'tax_class'                 => 'Steuerklasse',
            'steuer_id'                 => 'Steuer-ID',
            'sozialversicherungsnummer' => 'Sozialversicherungsnummer',
            'health_insurance'          => 'Krankenkasse',
            // Entscheidet, ob nach Steuerklasse VI abgerechnet wird — steht
            // deshalb neben der Steuerklasse und nicht bei "Sonstiges".
            // Der NAME des anderen Arbeitgebers bleibt bewusst draussen: er
            // aendert an der Abrechnung nichts und wuerde die Liste mit
            // Umbenennungen fluten.
            'is_main_employer'          => 'Hauptarbeitgeber',
        ],
        'Adresse' => [
            'street'       => 'Strasse',
            'house_number' => 'Hausnummer',
            'zip'          => 'PLZ',
            'city'         => 'Ort',
        ],
    ];

    /**
     * Felder, die in der Lohnaenderungs-Liste und im CSV-Export ein Label
     * brauchen, aber NICHT vom Observer getrackt werden koennen — weil es
     * keine Spalte auf rec_employees ist.
     *
     * Der Zuschlag steht auf rec_applicants; gemeldet wird er ausdruecklich
     * von ReissueContractService, wenn HR einen Vertrag im laufenden
     * Verhaeltnis erhoeht. Er gehoert deshalb NICHT in
     * PAYROLL_TRACKABLE_FIELDS: diese Liste fuellt die Checkbox-Auswahl im
     * Settings-Modal, und ein Haken dort wuerde auf eine Spalte zeigen, die
     * der Observer nie in getChanges() sieht — ein Schalter, der nichts tut.
     */
    const PAYROLL_DISPLAY_ONLY_FIELDS = [
        'zuschlag' => 'Zuschlag',
    ];

    public static function payrollFieldLabels(): array
    {
        return array_merge(
            ...array_values(self::PAYROLL_TRACKABLE_FIELDS),
            ...[self::PAYROLL_DISPLAY_ONLY_FIELDS],
        );
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(\Platform\Core\Models\Team::class, 'team_id');
    }

    public function serviceHours(): HasMany
    {
        return $this->hasMany(RecServiceHours::class, 'rec_applicant_settings_id');
    }

    public static function getOrCreateForTeam(int $teamId): self
    {
        return static::firstOrCreate(
            ['team_id' => $teamId],
            ['settings' => self::DEFAULT_SETTINGS]
        );
    }

    public function getSetting(string $key, $default = null)
    {
        $settings = $this->settings ?? self::DEFAULT_SETTINGS;
        return $settings[$key] ?? $default ?? (self::DEFAULT_SETTINGS[$key] ?? null);
    }

    /**
     * Konfigurierter Absage-Status für Jugendschutz-Fälle (U16-Automatik und
     * HR-Schreibtisch-Ablehnung lesen ihn hier — eine Quelle, eine Sentinel-
     * Regel: 0/null/leer = nicht konfiguriert).
     */
    public function minorRejectionStatusId(): ?int
    {
        $value = (int) ($this->getSetting('minor_rejection_status_id') ?? 0);

        return $value > 0 ? $value : null;
    }

    public function setSetting(string $key, $value): void
    {
        $settings = $this->settings ?? self::DEFAULT_SETTINGS;
        $settings[$key] = $value;
        $this->settings = $settings;
    }
}

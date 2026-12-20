<?php

namespace Platform\Recruiting;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Platform\Core\PlatformCore;
use Platform\Core\Routing\ModuleRouter;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class RecruitingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Platform\Recruiting\Console\Commands\ProcessAutoPilotApplicants::class,
                \Platform\Recruiting\Console\Commands\LohnParkenFreigeben::class,
                \Platform\Recruiting\Console\Commands\PersonalreportSenden::class,
                \Platform\Recruiting\Console\Commands\VorschussSepaLauf::class,
                \Platform\Recruiting\Console\Commands\IbanWacheLauf::class,
                \Platform\Recruiting\Console\Commands\AktenZusammenfuehren::class,
                \Platform\Recruiting\Console\Commands\PersonenZusammenlegen::class,
                \Platform\Recruiting\Console\Commands\AuscheckErinnerungSenden::class,
                \Platform\Recruiting\Console\Commands\ZeitNachmeldungenMelden::class,
                \Platform\Recruiting\Console\Commands\ZeitFrueheCheckins::class,
                \Platform\Recruiting\Console\Commands\SyncContactPhonesCommand::class,
                \Platform\Recruiting\Console\Commands\DispatchAutoPilotApplicants::class,
                \Platform\Recruiting\Console\Commands\EnrichInboxApplicants::class,
                \Platform\Recruiting\Console\Commands\DispatchEnrichInboxApplicants::class,
                \Platform\Recruiting\Console\Commands\SyncPhases::class,
                \Platform\Recruiting\Console\Commands\MarkLegacyApplicants::class,
                \Platform\Recruiting\Console\Commands\SendInterviewReminders::class,
                \Platform\Recruiting\Console\Commands\BackfillBookingConfirmations::class,
                \Platform\Recruiting\Console\Commands\PersonPairAudit::class,
                \Platform\Recruiting\Console\Commands\EmployeeEdgeCases::class,
                \Platform\Recruiting\Console\Commands\BackfillPersons::class,
                \Platform\Recruiting\Console\Commands\MigrateProofsFromColumns::class,
                \Platform\Recruiting\Console\Commands\SwitchPortalVersion::class,
                \Platform\Recruiting\Console\Commands\PortalTourFreigeben::class,
                \Platform\Recruiting\Console\Commands\PortalNeuNachziehen::class,
                \Platform\Recruiting\Console\Commands\PersonendatenAbgleich::class,
                \Platform\Recruiting\Console\Commands\NachweisdatenAbgleich::class,
                \Platform\Recruiting\Console\Commands\IfsgBelehrungAbgleich::class,
                \Platform\Recruiting\Console\Commands\KrankenkasseRealAuffuellen::class,
                \Platform\Recruiting\Console\Commands\GeschlechtZuruecksetzen::class,
                \Platform\Recruiting\Console\Commands\SeedDemoEmployees::class,
                \Platform\Recruiting\Console\Commands\KontoZuruecksetzen::class,
                \Platform\Recruiting\Console\Commands\SitzungenAufraeumen::class,
                \Platform\Recruiting\Console\Commands\KontoEinladen::class,
                \Platform\Recruiting\Console\Commands\ReleaseStaleSeats::class,
                \Platform\Recruiting\Console\Commands\RelinkOrphanedThreads::class,
                \Platform\Recruiting\Console\Commands\RelinkWhatsAppThreads::class,
                \Platform\Recruiting\Console\Commands\ToteChatVerknuepfungen::class,
                \Platform\Recruiting\Console\Commands\NachweiseAusAltakte::class,
                \Platform\Recruiting\Console\Commands\MigrateLegalStatusExtraFields::class,
                \Platform\Recruiting\Console\Commands\CopyHcmContractTemplates::class,
                \Platform\Recruiting\Console\Commands\DeactivateHcmContractTemplates::class,
                \Platform\Recruiting\Console\Commands\CopyHcmContractExtraFields::class,
                \Platform\Recruiting\Console\Commands\SeedRecContractExtraFields::class,
                \Platform\Recruiting\Console\Commands\CreateArbeitsvertragVariants::class,
                \Platform\Recruiting\Console\Commands\DiagnoseContractExtraFields::class,
                \Platform\Recruiting\Console\Commands\DebugContractFieldResolution::class,
                \Platform\Recruiting\Console\Commands\BackfillApplicantCrmFromExtraFields::class,
                \Platform\Recruiting\Console\Commands\CancelContract::class,
                \Platform\Recruiting\Console\Commands\FixAppliedAt::class,
                \Platform\Recruiting\Console\Commands\FixApplicantPhase::class,
                \Platform\Recruiting\Console\Commands\ReconcileApplicantPositions::class,
                \Platform\Recruiting\Console\Commands\FeldwerteNachziehen::class,
                \Platform\Recruiting\Console\Commands\ResetAutoPilotCycle::class,
                \Platform\Recruiting\Console\Commands\DuplicatePosition::class,
                \Platform\Recruiting\Console\Commands\CopyPhaseFields::class,
                \Platform\Recruiting\Console\Commands\ImportApplicantsCsv::class,
                \Platform\Recruiting\Console\Commands\ZasExportBackfill::class,
                \Platform\Recruiting\Console\Commands\ZasEmployeeExportBackfill::class,
                \Platform\Recruiting\Console\Commands\BackfillImageVariants::class,
                \Platform\Recruiting\Console\Commands\DeleteEmployee::class,
                \Platform\Recruiting\Console\Commands\ZasReExportByBookingDate::class,
                \Platform\Recruiting\Console\Commands\ZasCrmContactBackfill::class,
                \Platform\Recruiting\Console\Commands\NormalizeEmployeePhonesCommand::class,
                \Platform\Recruiting\Console\Commands\SyncEmployeeContactList::class,
                \Platform\Recruiting\Console\Commands\FlynkReconcile::class,
                \Platform\Recruiting\Console\Commands\BackfillEmployeeFieldsFromApplicant::class,
                \Platform\Recruiting\Console\Commands\BackfillEmployeeCompany::class,
                \Platform\Recruiting\Console\Commands\BackfillNationality::class,
                \Platform\Recruiting\Console\Commands\BackfillEmployerDeclaration::class,
                \Platform\Recruiting\Console\Commands\BackfillShortTermDayBudget::class,
                \Platform\Recruiting\Console\Commands\LohnMaExport::class,
                \Platform\Recruiting\Console\Commands\MetaAbrechnungCommand::class,
                \Platform\Recruiting\Console\Commands\DispoRawHistory::class,
                \Platform\Recruiting\Console\Commands\CleanupInterviewWaitlist::class,
                \Platform\Recruiting\Console\Commands\MigrateNonEuCases::class,
                \Platform\Recruiting\Console\Commands\BackfillPhaseTransitions::class,
                \Platform\Recruiting\Console\Commands\ZasInboundReprocess::class,
                \Platform\Recruiting\Console\Commands\ZasInboundColumns::class,
                \Platform\Recruiting\Console\Commands\DispoReprocessCommand::class,
                \Platform\Recruiting\Console\Commands\DispoZusagenEntdoppelnCommand::class,
                \Platform\Recruiting\Console\Commands\DispoEscalateCommand::class,
                \Platform\Recruiting\Console\Commands\DispoResetCommand::class,
                \Platform\Recruiting\Console\Commands\DispoTestVaCommand::class,
                \Platform\Recruiting\Console\Commands\CreateTestEmployee::class,
                \Platform\Recruiting\Console\Commands\DispoJobsTestCommand::class,
                \Platform\Recruiting\Console\Commands\EnableManualBookingForPhases::class,
                \Platform\Recruiting\Console\Commands\BackfillApplicantPosition::class,
                \Platform\Recruiting\Console\Commands\ReportSignedWithoutEmployee::class,
                \Platform\Recruiting\Console\Commands\ZasExportMarkerCleanup::class,
                \Platform\Recruiting\Console\Commands\ZasPnrLookup::class,
                \Platform\Recruiting\Console\Commands\ArchiveOldConversations::class,
                \Platform\Recruiting\Console\Commands\SendProofReminders::class,
                \Platform\Recruiting\Console\Commands\DispoSeedDressPackages::class,
                \Platform\Recruiting\Console\Commands\DispoUnfreezeDress::class,
                \Platform\Recruiting\Console\Commands\DispoBuchungenErneutCommand::class,
                \Platform\Recruiting\Console\Commands\EinsatzPruefung::class,
                \Platform\Recruiting\Console\Commands\VertraegeAnAnstellung::class,
            ]);
        }

        // ZAS-Signed-URL-Generator: braucht Sekret + TTL aus der Config,
        // deshalb explizit gebunden statt Auto-Resolution.
        // scoped: merkt sich die Zusatzfragen je Request bzw. Queue-Job, nicht laenger.
        $this->app->scoped(\Platform\Recruiting\Services\PostingQuestions::class);

        $this->app->singleton(
            \Platform\Recruiting\Services\Zas\ZasSignedUrlGenerator::class,
            fn ($app) => new \Platform\Recruiting\Services\Zas\ZasSignedUrlGenerator(
                secret:  (string) config('recruiting.zas.signed_url_secret', ''),
                ttlDays: (int) config('recruiting.zas.signed_url_ttl_days', 7),
            )
        );

        $this->app->singleton(
            \Platform\Recruiting\Services\Flynk\FlynkClient::class,
            fn ($app) => new \Platform\Recruiting\Services\Flynk\FlynkClient(
                baseUrl: (string) config('recruiting.flynk.base_url', 'https://app.flynk.me/api'),
                token:   (string) config('recruiting.flynk.token', ''),
                timeout: (int) config('recruiting.flynk.timeout', 10),
                uploadTimeout: (int) config('recruiting.flynk.upload_timeout', 60),
            )
        );

        // Ablage der Anzeige-Dateien: Filesystem + Disk-Name sind keine
        // autowire-baren Parameter, deshalb explizit gebunden.
        $this->app->bind(
            \Platform\Recruiting\Services\Flynk\PostingAnzeigeStore::class,
            fn () => \Platform\Recruiting\Services\Flynk\PostingAnzeigeStore::default()
        );

        // Zeiterfassung: der generische Kern kennt nur die Schnittstelle, die Rheingedeck-Regeln kommen hier.
        $this->app->bind(
            \Platform\Recruiting\Zeit\ZeitRegeln::class,
            \Platform\Recruiting\Services\Zeit\RheingedeckZeitRegeln::class,
        );

        // Automatischer Versand vorgemerkter Vertraege (Spec Versand vormerken §4).
        $this->app->bind(
            \Platform\Recruiting\Services\ReservedSendTrigger::class,
            \Platform\Recruiting\Services\QueueReservedSendTrigger::class,
        );

        // Push ans Mitarbeiter-Portal (Spec Jobs anbieten 6.7): ohne VAPID-Schluessel oder
        // Bibliothek ist WebPortalPush inaktiv und reiht nichts ein.
        $this->app->bind(
            \Platform\Recruiting\Services\Push\PortalPush::class,
            \Platform\Recruiting\Services\Push\WebPortalPush::class,
        );
        $this->app->bind(
            \Platform\Recruiting\Services\Push\PushTransport::class,
            \Platform\Recruiting\Services\Push\WebPushTransport::class,
        );
    }

    public function boot(): void
    {
        // Schedule FIRST — before any DB calls that could fail
        $this->registerSchedule();

        // Zugriffsstufe "Nur Veranstaltungen" (Gate Stufe 1): haengt in der
        // web-Gruppe, ist fuer alle Nicht-Recruiting-Requests ein No-op.
        $this->app['router']->pushMiddlewareToGroup('web', \Platform\Recruiting\Http\Middleware\RecruitingAccessGate::class);

        // "Auf diesem Geraet angemeldet bleiben" (Konto, 180 Tage): die
        // Lebensdauer muss VOR StartSession feststehen, deshalb sitzt die
        // Middleware in der web-Gruppe direkt davor (Begruendung an
        // LangeSitzungVerlaengern::einhaengen). Und die Lotterie-Aufraeumung
        // des Datenbank-Treibers ist fuer JEDE Anfrage aus — auch fuer
        // Sitzungen ausserhalb der web-Gruppe —, weil eine gewinnende
        // 2-Stunden-Anfrage alle langen Sitzungen abraeumte. Aufgeraeumt wird
        // stattdessen stuendlich (recruiting:sitzungen-aufraeumen, unten im
        // Zeitplan). Bei einem anderen Treiber als database: beides No-op.
        \Platform\Recruiting\Http\Middleware\LangeSitzungVerlaengern::einhaengen($this->app['router']);
        \Platform\Recruiting\Support\LangeSitzung::schalteLotterieAb();

        Relation::morphMap([
            'rec_applicant' => \Platform\Recruiting\Models\RecApplicant::class,
            'rec_position' => \Platform\Recruiting\Models\RecPosition::class,
            'rec_phase' => \Platform\Recruiting\Models\RecPhase::class,
            'rec_contract_template' => \Platform\Recruiting\Models\RecContractTemplate::class,
            'rec_contract' => \Platform\Recruiting\Models\RecContract::class,
        ]);

        // EntityLinkProvider registrieren (loose Kopplung mit Organization-Modul)
        try {
            resolve(\Platform\Organization\Services\EntityLinkRegistry::class)
                ->register(new \Platform\Recruiting\Organization\RecruitingEntityLinkProvider());
        } catch (\Throwable $e) {
            // Organization-Modul nicht geladen
        }

        $this->mergeConfigFrom(__DIR__.'/../config/recruiting.php', 'recruiting');

        if (
            config()->has('recruiting.routing') &&
            config()->has('recruiting.navigation') &&
            PlatformCore::modulesTableExists()
        ) {
            PlatformCore::registerModule([
                'key'        => 'recruiting',
                'maturity'   => 'v1',
                'frozen'     => true,
                'title'      => 'Recruiting',
                'group'      => 'sales',
                'routing'    => config('recruiting.routing'),
                'guard'      => config('recruiting.guard'),
                'navigation' => config('recruiting.navigation'),
            ]);
        }

        if (PlatformCore::getModule('recruiting')) {
            ModuleRouter::group('recruiting', function () {
                $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
            });
        }

        Route::prefix('recruiting')->middleware(['web', \Platform\Core\Http\Middleware\NoCacheHeaders::class])->group(function () {
            $this->loadRoutesFrom(__DIR__.'/../routes/public.php');
        });

        // ZAS-Export: eigene Route-Gruppe ohne `web`-Middleware
        // (kein Session, kein CSRF). Auth via ZasBearerAuth bzw. signed URL.
        Route::prefix('recruiting/zas')->group(function () {
            $this->loadRoutesFrom(__DIR__.'/../routes/zas.php');
        });

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        $this->publishes([
            __DIR__.'/../config/recruiting.php' => config_path('recruiting.php'),
        ], 'config');

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'recruiting');
        $this->registerLivewireComponents();

        $this->registerCommsListeners();
        $this->registerTools();

        // ZAS-Bewerber-Export: Observer markiert export_changed_at bei
        // relevanten Aenderungen. Der Endpoint liefert markierte Datensaetze
        // aus und nullt den Marker. Siehe docs/meingedeck/zas-applicant-export.md
        \Platform\Recruiting\Observers\RecApplicantExportObserver::register();
        \Platform\Recruiting\Observers\RecEmployeeExportObserver::register();

        // Schulung-Warteliste: Slot wird verfügbar → wartende Bewerber
        // benachrichtigen; Bewerber-Dropout → offene Warteliste-Zeile canceln.
        \Platform\Recruiting\Observers\RecInterviewWaitlistObserver::register();

        // Nicht-EU-Abzweig nach der Schulung: attended → HR-Schreibtisch.
        \Platform\Recruiting\Observers\RecInterviewBookingComplianceObserver::register();

        // Buchung → Warteliste und Termin-Abos schließen. Am Model und nicht im
        // Buchungs-Dialog, damit HR-Dialog, MCP-Tool und CSV-Sammelbuchung
        // gleich behandelt werden (der öffentliche Pfad tut es schon selbst).
        \Platform\Recruiting\Observers\RecInterviewBookingWaitlistObserver::register();

        // Versand vormerken: Phasenwechsel/Rechtsstatus stossen den vorgemerkten
        // Vertragsversand an; Absage/Parken/Ablehnung nehmen die Vormerkung zurueck.
        \Platform\Recruiting\Observers\RecContractSendReservationObserver::register();

        // Phasen-Statistik: schreibt rec_phase_transitions bei jedem
        // Eloquent-Pfad, der rec_phase_id setzt/aendert (Ausnahmen siehe
        // Observer-Docblocks und FixApplicantPhase).
        \Platform\Recruiting\Models\RecApplicant::observe(\Platform\Recruiting\Observers\RecApplicantPhaseObserver::class);

        // Phasen-Statistik: DB-Kaskaden (nullOnDelete/cascadeOnDelete) feuern
        // keine Eloquent-Events auf RecApplicant — diese beiden Observer
        // schreiben die Transition VOR der Kaskade an ihrem Ausgangspunkt.
        \Platform\Recruiting\Models\RecPhase::observe(\Platform\Recruiting\Observers\RecPhaseObserver::class);
        \Platform\Recruiting\Models\RecPosition::observe(\Platform\Recruiting\Observers\RecPositionObserver::class);

        // MA-Kontaktbuch: haelt die sync-verwaltete CRM-Kontaktliste bei
        // Einzel-Aenderungen (is_active/employment_ended_at) aktuell.
        \Platform\Recruiting\Models\RecEmployee::observe(\Platform\Recruiting\Observers\RecEmployeeContactListObserver::class);
        \Platform\Recruiting\Models\RecEmployee::observe(\Platform\Recruiting\Observers\RecEmployeePhoneSyncObserver::class);
    }

    protected function registerSchedule(): void
    {
        Schedule::command('recruiting:dispatch-enrich-inbox-applicants')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->runInBackground();

        Schedule::command('recruiting:dispatch-auto-pilot-applicants')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->runInBackground();

        Schedule::command('recruiting:send-interview-reminders')
            ->everyFiveMinutes()
            ->withoutOverlapping(5)
            ->runInBackground();

        // Sperre 60 statt 15 Minuten: seit die Anzeige als Datei mitgeht, kann ein
        // Lauf bei haengender Gegenstelle deutlich laenger dauern — eine zu frueh
        // verfallene Sperre liesse zwei Laeufe dieselbe Meldung senden.
        Schedule::command('recruiting:flynk-reconcile')
            ->everyThirtyMinutes()
            ->withoutOverlapping(60)
            ->runInBackground();

        // MA-Kontaktbuch: Konvergenz-Garantie fuer alle Pfade, die der Observer
        // nicht sieht (Link-Anlage, Hard-Deletes). BEWUSST ohne --force —
        // Guard-Faelle sollen liegen bleiben und im Command/Panel auffallen.
        Schedule::command('recruiting:sync-employee-contact-list')
            ->hourly()
            ->withoutOverlapping(10)
            ->runInBackground();

        Schedule::command('recruiting:cleanup-interview-waitlist')
            ->hourly()
            ->withoutOverlapping(10)
            ->runInBackground();

        // Dispo-Eskalation (Runde 2): 14/15 Uhr Reminder, 16 Uhr Rausnahme +
        // Portalsperre + Alarm. No-op solange dispo_escalation_enabled=false.
        Schedule::command('recruiting:dispo-escalate')
            ->everyFiveMinutes()
            ->withoutOverlapping(5)
            ->runInBackground();

        // Lohn-Chats parken (Variante B, 26.10.2026): Akte vollstaendig → an HR.
        Schedule::command('recruiting:lohn-parken-freigeben')
            ->everyFiveMinutes()
            ->withoutOverlapping(5)
            ->runInBackground();

        // CRM-Kontakt-Backfill (Runde 4, #0): MA aus dem ZAS-Import haben keinen
        // CRM-Link; ohne Link greift die Dispo-Identitaet nicht (Doppel-MA RG/MA
        // erscheinen als zwei Personen). Idempotent (nur MA ohne Link). Legt fuer
        // MA ohne passenden Kontakt einen neuen Kontakt an. Ausgabe in eigene
        // Log-Datei, Fehler zusaetzlich ueber Log::error im Command.
        // --scheduled: Team-Anker aus recruiting.zas.inbound_team_id (ohne Anker
        // fail-closed = No-op statt Lauf ueber alle Mandanten) und Kill-Switch
        // dispo_contact_backfill_enabled (Disposition -> Einstellungen).
        // Taeglicher Personalreport (Markus 19.11.2026): Mo–Fr 08:00 deutscher Zeit. No-op, solange
        // er in Statistik → Mitarbeiter → Einstellungen nicht eingeschaltet ist; hoechstens ein
        // Versand pro Tag (Merker im Kommando).
        // Vorschuss (Markus 11.11.2026): täglich 17 Uhr die freigegebenen Vorschüsse je Firma zu einer
        // SEPA-Datei bündeln und Hinweis senden. No-op, solange der Vorschuss ausgeschaltet ist.
        // IBAN-Schutz (30.11.2026): stündlich die IBANs abgleichen und offene Nachrichten schicken (eine neue IBAN
        // fällt spätestens nach einer Stunde auf).
        // Die tägliche Sammel-Mail ans Büro (--buero, 07:25) läuft NICHT mehr automatisch (Sebastian 11.12.2026):
        // geänderte Bankverbindungen stehen schon unter Mitarbeiter → Lohnänderungen, die Mail an alle Freigeber
        // war doppelt. Das Kommando gibt es weiter, von Hand: recruiting:iban-wache --buero
        Schedule::command('recruiting:iban-wache')
            ->hourlyAt(10)
            ->timezone('Europe/Berlin')
            ->withoutOverlapping(30)
            ->runInBackground();

        // Erinnerung ans Auschecken (Markus 16.12.2026): nur Benachrichtigung, keine WhatsApp. Laeuft leer,
        // solange der Schalter in den Dispo-Einstellungen aus ist.
        Schedule::command('recruiting:auscheck-erinnerung')
            ->everyTenMinutes()
            ->timezone('Europe/Berlin')
            ->withoutOverlapping(10)
            ->runInBackground();

        // Nachgemeldete Zeiten (Markus 16.12.2026: „müssen wir irgendwie bündeln“): einmal am Morgen je Filiale
        // EINE Mail. Laeuft leer, solange der Schalter „Ende nachmelden“ aus ist.
        Schedule::command('recruiting:zeit-nachmeldungen-melden')
            ->dailyAt('08:00')
            ->timezone('Europe/Berlin')
            ->withoutOverlapping(30)
            ->runInBackground();

        Schedule::command('recruiting:vorschuss-sepa')
            ->dailyAt('17:00')
            ->timezone('Europe/Berlin')
            ->withoutOverlapping(30)
            ->runInBackground();

        Schedule::command('recruiting:personalreport')
            ->weekdays()
            ->dailyAt('08:00')
            ->timezone('Europe/Berlin')
            ->withoutOverlapping(30)
            ->runInBackground();

        // Nachweise aus der alten Akte (Pilot-Feedback 29.10.2026): neue
        // Bestands-MA bekommen ihren Vermerk, ein neueres AusweisBis aus ZAS
        // erneuert ihn. Idempotent; ohne Team-Anker No-op.
        Schedule::command('recruiting:nachweise-altakte --scheduled')
            ->dailyAt('05:40')
            ->withoutOverlapping(60)
            ->runInBackground();

        Schedule::command('recruiting:zas-crm-contact-backfill --scheduled')
            ->hourly()
            ->withoutOverlapping(30)
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/zas-contact-backfill.log'));

        // Weg 4 des Mitarbeiterkontos (Spec §5): der beantragte
        // Nummernwechsel wird erst 24 Stunden nach dem Beweis faellig — und
        // in diesem Augenblick ist niemand mehr da, der ihn ausloesen
        // koennte. Die Person kommt ja gerade NICHT in ihr Konto, und HR
        // soll nur STOPPEN muessen, nicht bestaetigen. Ohne diesen Eintrag
        // bliebe jeder Antrag ewig liegen, und Weg 4 waere ein Formular ohne
        // Wirkung.
        //
        // STUENDLICH, nicht minuetlich: die Frist ist eine Schutzfrist und
        // keine Zusage auf die Minute. Der Preis steht hier, damit ihn
        // niemand spaeter entdeckt — ein Wechsel wird bis zu einer Stunde
        // SPAETER wirksam als die 24 Stunden, die der Mensch auf dem
        // Bildschirm gelesen hat. In die andere Richtung kann es nicht
        // gehen: KontoWriter::wendeNummernwechselAn() prueft die
        // Faelligkeit selbst und laesst nichts zu frueh durch.
        //
        // Ohne offene Antraege ist der Lauf ein No-op (eine Abfrage, keine
        // Nachricht).
        Schedule::command('recruiting:konto-zuruecksetzen --faellig')
            ->hourly()
            ->withoutOverlapping(10)
            ->runInBackground();

        // DER EINSATZ-TRIGGER. Stuendlich und NACH dem Dispo-Import (Spec
        // 3.3): der Import soll importieren, und stolpert die Pruefung, darf
        // das die Lieferung nicht gefaehrden. Ein eigener Lauf statt eines
        // Anhaengsels am Import macht genau das moeglich.
        //
        // KEIN --welle IM EINTRAG, UND DAS IST ABSICHT: ohne die Flagge
        // verschickt das Kommando NICHTS. Der Zeitplan fuehrt damit bis auf
        // Weiteres nur die PRUEFUNG aus — HR-Faelle entstehen, Signaturen
        // werden geraeumt, der Bericht steht im Protokoll, aber niemand wird
        // angeschrieben. Der scharfe Versand wird von Hand gefahren, bis die
        // Aufgaben-Vorlagen in den Einstellungen (Einstellungen →
        // Kommunikation → Mitarbeiterportal) gewaehlt und bei Meta
        // genehmigt sind und der Probelauf gezeigt hat, wie viele Menschen eine Welle wirklich
        // trifft. Wer hier --welle ergaenzt, schaltet den Versand scharf —
        // das ist eine Entscheidung und kein Versehen.
        //
        // UND DER TEAM-SCHALTER: ohne einsatz_pruefung_aktiv (Einstellungen →
        // Kommunikation → Mitarbeiterportal, Vorgabe aus) ueberspringt der
        // Lauf das Team vollstaendig — keine HR-Faelle, kein Raeumen, keine
        // Vertragspruefung, kein Versand. Ist kein Team eingeschaltet, ist
        // dieser Eintrag ein No-op (nur der Bericht mit "uebersprungen").
        //
        // withoutOverlapping, weil der Lauf ueber den ganzen Bestand geht und
        // zwei gleichzeitige Laeufe denselben Menschen zweimal anschreiben
        // koennten (die Signatur wird erst NACH dem Versand geschrieben).
        Schedule::command('recruiting:einsatz-pruefung')
            ->hourly()
            ->withoutOverlapping(30)
            ->runInBackground();

        // Hauptschalter „Alle Mitarbeiter im neuen Portal“ (17.12.2026): Nachzug fuer
        // alles, was an keinem Modell-Ereignis vorbeikommt — vor allem der ZAS-Import,
        // der per Datenbank-Update reaktiviert. Bei ausgeschaltetem Schalter ein No-op.
        Schedule::command('recruiting:portal-neu-nachziehen')
            ->everyTenMinutes()
            ->withoutOverlapping(30)
            ->runInBackground();

        // Die Sitzungstabelle aufraeumen — ANSTELLE der Lotterie des
        // Datenbank-Treibers, die der ServiceProvider abschaltet (s. boot()
        // und Support\LangeSitzung). Ohne diesen Eintrag waechst die
        // Tabelle unbegrenzt. Stuendlich: eine kurze Sitzung liegt damit
        // hoechstens eine Stunde laenger als ihre 2 Stunden in der Tabelle;
        // GELESEN wird sie nach 2 Stunden trotzdem nicht mehr (die Pruefung
        // beim Lesen bleibt die des Treibers).
        Schedule::command('recruiting:sitzungen-aufraeumen')
            ->hourly()
            ->withoutOverlapping(30)
            ->runInBackground();

        // recruiting:nachweise-erinnern ABSICHTLICH OHNE Zeitplan-Eintrag
        // (Fixrunde 1, Aufgabe 4 — Ruling gegen einen fest auf --dry-run
        // stehenden Eintrag hier): ein Eintrag, der dauerhaft im Trockenlauf
        // steht, ist eine Falle — der naechste, der ihn sieht, haelt
        // --dry-run fuer ein Versehen und entfernt es, und dann gehen ohne
        // Stichtag ueber 500 WhatsApps auf einen Schlag raus (siehe
        // Beschreibung des Kommandos). Bis Markus den Stichtag entschieden
        // hat und die Meta-Vorlage genehmigt ist, wird das Kommando von Hand
        // gefahren.
        // STAND 13.10.2026: der Stichtag ist entschieden — es gibt KEINEN
        // (Markus: alle bekommen eine Nachricht, Lauf mit --ohne-stichtag).
        // Die Start-Wellen laufen von Hand (--limit, jede erst --dry-run).
        // DANACH kommt hier ein TAEGLICHER Eintrag hin, in einem eigenen
        // Commit — sonst wird nach dem Start niemand mehr erinnert (Deploy-
        // Checkliste ma-konto, Abschnitt "dunkel bleibt"). Bis dahin bleibt
        // der Eintrag absichtlich weg.
    }

    protected function registerLivewireComponents(): void
    {
        $basePath = __DIR__ . '/Livewire';
        $baseNamespace = 'Platform\\Recruiting\\Livewire';
        $prefix = 'recruiting';

        if (!is_dir($basePath)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($basePath)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relativePath = str_replace($basePath . DIRECTORY_SEPARATOR, '', $file->getPathname());
            $classPath = str_replace(['/', '.php'], ['\\', ''], $relativePath);
            $class = $baseNamespace . '\\' . $classPath;

            if (!class_exists($class)) {
                continue;
            }

            $segments = explode('/', str_replace(['\\', '.php'], ['/', ''], $relativePath));
            $aliasPath = implode('.', array_map([Str::class, 'kebab'], $segments));
            $alias = $prefix . '.' . $aliasPath;

            Livewire::component($alias, $class);
        }
    }

    protected function registerCommsListeners(): void
    {
        // Email inbound → automatic application creation
        if (class_exists(\Platform\Crm\Events\CommsInboundReceived::class)) {
            \Illuminate\Support\Facades\Event::listen(
                \Platform\Crm\Events\CommsInboundReceived::class,
                \Platform\Recruiting\Listeners\HandleCommsInboundForRecruiting::class
            );
        }

        // WhatsApp inbound → automatic application creation
        if (class_exists(\Platform\Crm\Events\CommsWhatsAppInboundReceived::class)) {
            \Illuminate\Support\Facades\Event::listen(
                \Platform\Crm\Events\CommsWhatsAppInboundReceived::class,
                \Platform\Recruiting\Listeners\HandleWhatsAppInboundForRecruiting::class
            );
        }
    }

    protected function registerTools(): void
    {
        try {
            $registry = resolve(\Platform\Core\Tools\ToolRegistry::class);

            // Overview + Lookups
            $registry->register(new \Platform\Recruiting\Tools\RecruitingOverviewTool());
            $registry->register(new \Platform\Recruiting\Tools\RecruitingLookupsTool());
            $registry->register(new \Platform\Recruiting\Tools\GetRecruitingLookupTool());

            // Positions (CRUD)
            $registry->register(new \Platform\Recruiting\Tools\ListPositionsTool());
            $registry->register(new \Platform\Recruiting\Tools\GetPositionTool());
            $registry->register(new \Platform\Recruiting\Tools\CreatePositionTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdatePositionTool());
            $registry->register(new \Platform\Recruiting\Tools\DeletePositionTool());

            // Postings (CRUD)
            $registry->register(new \Platform\Recruiting\Tools\ListPostingsTool());
            $registry->register(new \Platform\Recruiting\Tools\GetPostingTool());
            $registry->register(new \Platform\Recruiting\Tools\CreatePostingTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdatePostingTool());
            $registry->register(new \Platform\Recruiting\Tools\DeletePostingTool());

            // Applicants (Read + Write)
            $registry->register(new \Platform\Recruiting\Tools\ListApplicantsTool());
            $registry->register(new \Platform\Recruiting\Tools\GetApplicantTool());
            $registry->register(new \Platform\Recruiting\Tools\CreateApplicantTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdateApplicantTool());
            $registry->register(new \Platform\Recruiting\Tools\DeleteApplicantTool());

            // Enrichment Logs
            $registry->register(new \Platform\Recruiting\Tools\GetEnrichmentLogsTool());

            // Schulung-Warteliste (Liste + Reset/Storno)
            $registry->register(new \Platform\Recruiting\Tools\ListWaitlistTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdateWaitlistTool());

            // Applicant ↔ CRM Contact Links
            $registry->register(new \Platform\Recruiting\Tools\LinkApplicantContactTool());
            $registry->register(new \Platform\Recruiting\Tools\UnlinkApplicantContactTool());

            // Applicant ↔ Posting Links
            $registry->register(new \Platform\Recruiting\Tools\LinkApplicantPostingTool());
            $registry->register(new \Platform\Recruiting\Tools\UnlinkApplicantPostingTool());
            $registry->register(new \Platform\Recruiting\Tools\DeleteApplicantPostingTool());

            // Bulk Operations - Applicants
            $registry->register(new \Platform\Recruiting\Tools\BulkCreateApplicantsTool());
            $registry->register(new \Platform\Recruiting\Tools\BulkUpdateApplicantsTool());
            $registry->register(new \Platform\Recruiting\Tools\BulkDeleteApplicantsTool());

            // Bulk Operations - Positions
            $registry->register(new \Platform\Recruiting\Tools\BulkCreatePositionsTool());
            $registry->register(new \Platform\Recruiting\Tools\BulkUpdatePositionsTool());
            $registry->register(new \Platform\Recruiting\Tools\BulkDeletePositionsTool());

            // Bulk Operations - Postings
            $registry->register(new \Platform\Recruiting\Tools\BulkCreatePostingsTool());
            $registry->register(new \Platform\Recruiting\Tools\BulkUpdatePostingsTool());
            $registry->register(new \Platform\Recruiting\Tools\BulkDeletePostingsTool());

            // Contract Templates (CRUD)
            $registry->register(new \Platform\Recruiting\Tools\ListContractTemplatesTool());
            $registry->register(new \Platform\Recruiting\Tools\CreateContractTemplateTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdateContractTemplateTool());
            $registry->register(new \Platform\Recruiting\Tools\DeleteContractTemplateTool());

            // Contracts (CRUD + FillFields + RePersonalize)
            $registry->register(new \Platform\Recruiting\Tools\ListContractsTool());
            $registry->register(new \Platform\Recruiting\Tools\CreateContractTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdateContractTool());
            $registry->register(new \Platform\Recruiting\Tools\DeleteContractTool());
            $registry->register(new \Platform\Recruiting\Tools\FillContractFieldsTool());
            $registry->register(new \Platform\Recruiting\Tools\RePersonalizeContractsTool());
            $registry->register(new \Platform\Recruiting\Tools\SendContractsTool());

            // Event Locations (CRUD-light)
            $registry->register(new \Platform\Recruiting\Tools\ListEventLocationsTool());
            $registry->register(new \Platform\Recruiting\Tools\CreateEventLocationTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdateEventLocationTool());

            // Interview Types (CRUD)
            $registry->register(new \Platform\Recruiting\Tools\ListInterviewTypesTool());
            $registry->register(new \Platform\Recruiting\Tools\CreateInterviewTypeTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdateInterviewTypeTool());
            $registry->register(new \Platform\Recruiting\Tools\DeleteInterviewTypeTool());

            // Interviews (CRUD + Get)
            $registry->register(new \Platform\Recruiting\Tools\ListInterviewsTool());
            $registry->register(new \Platform\Recruiting\Tools\GetInterviewTool());
            $registry->register(new \Platform\Recruiting\Tools\CreateInterviewTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdateInterviewTool());
            $registry->register(new \Platform\Recruiting\Tools\DeleteInterviewTool());

            // Interview Bookings (CRUD)
            $registry->register(new \Platform\Recruiting\Tools\ListInterviewBookingsTool());
            $registry->register(new \Platform\Recruiting\Tools\CreateInterviewBookingTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdateInterviewBookingTool());
            $registry->register(new \Platform\Recruiting\Tools\DeleteInterviewBookingTool());

            // Phases (CRUD + Extra Fields)
            $registry->register(new \Platform\Recruiting\Tools\ListPhasesTool());
            $registry->register(new \Platform\Recruiting\Tools\CreatePhaseTool());
            $registry->register(new \Platform\Recruiting\Tools\UpdatePhaseTool());
            $registry->register(new \Platform\Recruiting\Tools\DeletePhaseTool());
            $registry->register(new \Platform\Recruiting\Tools\ManagePhaseExtraFieldsTool());
        } catch (\Throwable $e) {
            \Log::warning('Recruiting: Tool-Registrierung fehlgeschlagen', ['error' => $e->getMessage()]);
        }
    }
}

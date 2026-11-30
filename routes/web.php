<?php

use Illuminate\Support\Facades\Route;
use Platform\Recruiting\Livewire\Dashboard\Dashboard;
use Platform\Recruiting\Livewire\Position\Index as PositionIndex;
use Platform\Recruiting\Livewire\Position\Show as PositionShow;
use Platform\Recruiting\Livewire\Posting\Index as PostingIndex;
use Platform\Recruiting\Livewire\Posting\Show as PostingShow;
use Platform\Recruiting\Livewire\Applicant\Index as ApplicantIndex;
use Platform\Recruiting\Livewire\Applicant\Show as ApplicantShow;
use Platform\Recruiting\Livewire\InterviewTypes\Index as InterviewTypeIndex;
use Platform\Recruiting\Livewire\InterviewSchedule\Index as InterviewScheduleIndex;
use Platform\Recruiting\Livewire\InterviewBookings\Index as InterviewBookingsIndex;
use Platform\Recruiting\Livewire\Contracts\Index as ContractsIndex;
use Platform\Recruiting\Livewire\ContractTemplates\Index as ContractTemplatesIndex;

// Dashboard
Route::get('/', Dashboard::class)->name('recruiting.dashboard');
Route::get('/parked', Dashboard::class)->name('recruiting.dashboard.parked');

// Dashboard-alt (Legacy): zeigt Stellen mit '_old'-Suffix + alte
// 2-Phasen-Logik. Temporaere Bruecke bis Migration alter Bewerber durch.
Route::get('/dashboard-alt', \Platform\Recruiting\Livewire\Dashboard\DashboardLegacy::class)
    ->name('recruiting.dashboard.legacy');

// Test-Dashboard fuer Sandbox-Positionen (Direct-URL, nicht im Sidebar)
Route::get('/testdashboard', \Platform\Recruiting\Livewire\Dashboard\TestDashboard::class)
    ->name('recruiting.dashboard.test');

// HR-Schreibtisch eigene Komponente (nicht mehr Dashboard-conditional)
Route::get('/hr-desk', \Platform\Recruiting\Livewire\HrDesk\Index::class)
    ->name('recruiting.dashboard.hr-desk');

// Statistik (KPI-Seite; Sidebar-Eintrag unter Uebersicht → Kommunikation)
Route::get('/statistik', \Platform\Recruiting\Livewire\Statistics\Index::class)
    ->name('recruiting.statistics.index');
Route::get('/statistik/mitarbeiter', \Platform\Recruiting\Livewire\Statistics\Mitarbeiter::class)
    ->name('recruiting.statistics.employees');
// Vorschüsse (Clara/Markus 20.11.2026): Freigabe, Büro-Vorschuss, SEPA-Dateien. Eventzugang/Schulungskonten: Routen-Sperre.
Route::get('/vorschuss', \Platform\Recruiting\Livewire\Vorschuss\Index::class)
    ->name('recruiting.vorschuss.index');

// Stellen
Route::get('/positions', PositionIndex::class)->name('recruiting.positions.index');
Route::get('/positions/{position}', PositionShow::class)->name('recruiting.positions.show');

// Direkteinstellung (Wizard: Stelle + Ausschreibung + Eingang in einem Schritt)
Route::get('/direkteinstellungen/neu', \Platform\Recruiting\Livewire\DirectHire\Create::class)
    ->name('recruiting.direct-hire.create');
Route::get('/direkteinstellungen', \Platform\Recruiting\Livewire\DirectHire\Index::class)
    ->name('recruiting.direct-hire.index');

// Ausschreibungen
Route::get('/postings', PostingIndex::class)->name('recruiting.postings.index');
Route::get('/postings/{posting}', PostingShow::class)->name('recruiting.postings.show');

// Bewerber
Route::get('/applicants', ApplicantIndex::class)->name('recruiting.applicants.index');
Route::get('/applicants/{applicant}', ApplicantShow::class)->name('recruiting.applicants.show');

// Mitarbeiter (HR-Backend, getrennt vom Bewerber-Funnel)
Route::get('/employees', \Platform\Recruiting\Livewire\Employees\Index::class)
    ->name('recruiting.employees.index');
Route::get('/employees/payroll-changes', \Platform\Recruiting\Livewire\Employees\PayrollChanges::class)
    ->name('recruiting.employees.payroll-changes');
Route::get('/employees/payroll-changes.csv', \Platform\Recruiting\Http\Controllers\PayrollChangesExportController::class)
    ->name('recruiting.employees.payroll-changes.csv');
Route::get('/employees/contact-book', \Platform\Recruiting\Livewire\Employees\ContactBook::class)
    ->name('recruiting.employees.contact-book');
// Nachweise-Inbox: was ist eingegangen, was wartet auf Bestaetigung. VOR der
// {employee}-Wildcard-Route eingetragen, sonst wuerde "proof-inbox" als
// employee-Parameter verschluckt.
Route::get('/employees/proof-inbox', \Platform\Recruiting\Livewire\Employees\ProofInbox::class)
    ->name('recruiting.employees.proof-inbox');
// Dokumente (Spec 2026-10-08): Datei-Download und Nachweisblatt fuer HR.
// VOR der {employee}-Wildcard. (Die Seite /employees/documents kommt in Task 14.)
Route::get('/employees/documents', \Platform\Recruiting\Livewire\Employees\Documents::class)
    ->name('recruiting.employees.documents');
Route::get('/employees/dokumente/{uuid}/datei', [\Platform\Recruiting\Http\Controllers\DokumentHrController::class, 'datei'])
    ->name('recruiting.employees.dokument.datei');
Route::get('/employees/dokumente/{uuid}/nachweis', [\Platform\Recruiting\Http\Controllers\DokumentHrController::class, 'nachweis'])
    ->name('recruiting.employees.dokument.nachweis');
// Vertrag aus der Akte (Spec 2026-10-09 §2.7): PDF fuer HR auch ohne Bewerbung.
Route::get('/employees/vertraege/{contractId}/pdf', [\Platform\Recruiting\Http\Controllers\VertragPdfController::class, 'hr'])
    ->name('recruiting.employees.vertrag-pdf')
    ->whereNumber('contractId');
Route::get('/employees/{employee}', \Platform\Recruiting\Livewire\Employees\Show::class)
    ->name('recruiting.employees.show');
Route::get('/employees/{employee}/files/{slot}', \Platform\Recruiting\Http\Controllers\EmployeeFileController::class)
    ->name('recruiting.employees.files');

// Eingangs-Inbox: Bewerbungen ohne erkannte Quelle (is_unrouted = true)
Route::get('/inbox', \Platform\Recruiting\Livewire\Inbox\Index::class)->name('recruiting.inbox.index');

// Kommunikation: Postfach mit Chat, Ampel und Erledigt-Zustand.
// Umgeschwenkt am 16.09.2026 — die alte Tabellen-Ansicht (Conversations\Index)
// ist damit ersetzt und geloescht; der Routenname bleibt, damit vorhandene
// Links und der Sidebar-Eintrag weiter zeigen.
Route::get('/conversations', \Platform\Recruiting\Livewire\Conversations\Inbox::class)
    ->name('recruiting.conversations.index');

// Die Vorschau-Route /conversations-neu entfaellt mit dem Umschwenken.
// Wer sie noch im Verlauf hat, landet auf der richtigen Seite.
Route::redirect('/conversations-neu', '/recruiting/conversations');

// Interview-Termine
Route::get('/interview-types', InterviewTypeIndex::class)->name('recruiting.interview-types.index');
Route::get('/interview-schedule', InterviewScheduleIndex::class)->name('recruiting.interview-schedule.index');
Route::get('/interview-bookings/{interview}', InterviewBookingsIndex::class)->name('recruiting.interview-bookings.index');
// Teamleiter-Bewertungsansicht (14.09.2026): schlanke Nachbereitung fuer
// Konten der Stufe "Schulungsbewertung". EIGENE Routen — die grosse
// Buchungsliste darf hier NICHT eingetragen werden, sie traegt Lohnfelder
// und Vertragsversand (siehe RecruitingRouteGate).
Route::get('/training-review', \Platform\Recruiting\Livewire\TrainingReview\Index::class)
    ->name('recruiting.training-review.index');
Route::get('/training-review/{interview}', \Platform\Recruiting\Livewire\TrainingReview\Show::class)
    ->name('recruiting.training-review.show');

Route::get('/interview-waitlist', \Platform\Recruiting\Livewire\Waitlist\Index::class)->name('recruiting.interview-waitlist.index');

// Verträge
Route::get('/contracts', ContractsIndex::class)->name('recruiting.contracts.index');
Route::get('/contract-templates', ContractTemplatesIndex::class)->name('recruiting.contract-templates.index');

// WhatsApp-Kosten
Route::get('/whatsapp-costs', \Platform\Recruiting\Livewire\WhatsAppCosts\Index::class)
    ->name('recruiting.whatsapp-costs.index');

// Disposition (Zwischenstation im Recruiting-Modul — Zielbild eigenes
// Staffing-Modul, siehe docs/superpowers/specs/2026-08-06-zas-dispo-inbound-design.md)
Route::get('/dispo-inbound', \Platform\Recruiting\Livewire\Dispo\Index::class)
    ->name('recruiting.dispo.index');
Route::get('/dispo-inbound/{fileId}', \Platform\Recruiting\Livewire\Dispo\Show::class)
    ->name('recruiting.dispo.show')
    ->whereNumber('fileId');
Route::get('/dispo-events', \Platform\Recruiting\Livewire\Dispo\Events\Index::class)
    ->name('recruiting.dispo.events.index');
Route::get('/dispo-events/{eventId}', \Platform\Recruiting\Livewire\Dispo\Events\Show::class)
    ->name('recruiting.dispo.events.show')
    ->whereNumber('eventId');
Route::get('/dispo-attachments/{uuid}', \Platform\Recruiting\Http\Controllers\DispoAttachmentHrController::class)
    ->name('recruiting.dispo.attachments.download')
    ->where('uuid', '[0-9a-fA-F-]{36}');
// Einstellungen (Sebastian 30.11.2026): ein Ort mit Reitern. Die alte Dispo-Adresse leitet auf den Reiter weiter.
Route::get('/einstellungen', \Platform\Recruiting\Livewire\Einstellungen\Index::class)
    ->name('recruiting.einstellungen.index');
Route::get('/dispo-settings', fn () => redirect()->route('recruiting.einstellungen.index', ['tab' => 'disposition']))
    ->name('recruiting.dispo.settings');
Route::get('/dispo-dress-packages', \Platform\Recruiting\Livewire\Dispo\DressPackages::class)
    ->name('recruiting.dispo.dress-packages');
Route::get('/dispo-kommunikation', \Platform\Recruiting\Livewire\Dispo\Conversations\Index::class)
    ->name('recruiting.dispo.conversations');
// Jobs anbieten (Spec 2026-10-12): Anschreib-Werkzeug mit Rueckmeldungs-Liste. NICHT fuer „Nur Veranstaltungen“-Konten.
Route::get('/dispo-jobs', \Platform\Recruiting\Livewire\Dispo\Jobs\Index::class)->name('recruiting.dispo.jobs.index');
Route::get('/dispo-jobs/neu', \Platform\Recruiting\Livewire\Dispo\Jobs\Create::class)->name('recruiting.dispo.jobs.create');
Route::get('/dispo-jobs/{requestId}', \Platform\Recruiting\Livewire\Dispo\Jobs\Show::class)->name('recruiting.dispo.jobs.show')->whereNumber('requestId');

// Anleitungen (Spec 2026-10-12): Quelle docs/anleitungen/<slug>.md, fuer alle lesbar.
Route::get('/anleitungen', \Platform\Recruiting\Livewire\Anleitungen\Index::class)
    ->name('recruiting.anleitungen.index');
Route::get('/anleitungen/{slug}', \Platform\Recruiting\Livewire\Anleitungen\Show::class)
    ->name('recruiting.anleitungen.show')
    ->where('slug', '[a-z0-9-]+');
Route::get('/anleitungen/{slug}/druck', \Platform\Recruiting\Http\Controllers\AnleitungDruckController::class)
    ->name('recruiting.anleitungen.druck')
    ->where('slug', '[a-z0-9-]+');
Route::get('/anleitungen/{slug}/bild/{datei}', \Platform\Recruiting\Http\Controllers\AnleitungBildController::class)
    ->name('recruiting.anleitungen.bild')
    ->where('slug', '[a-z0-9-]+')
    ->where('datei', '[A-Za-z0-9][A-Za-z0-9._-]*');

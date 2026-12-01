<?php

use Illuminate\Support\Facades\Route;
use Platform\Recruiting\Http\Controllers\ZasDispoInboundController;
use Platform\Recruiting\Http\Controllers\ZasEmployeeFileController;
use Platform\Recruiting\Http\Controllers\ZasEmployeeFileUploadController;
use Platform\Recruiting\Http\Controllers\ZasEmployeeInitialExportController;
use Platform\Recruiting\Http\Controllers\ZasEmployeeUpdateExportController;
use Platform\Recruiting\Http\Controllers\ZasExportController;
use Platform\Recruiting\Http\Controllers\ZasFileController;
use Platform\Recruiting\Http\Controllers\ZasInboundController;
use Platform\Recruiting\Http\Middleware\ZasBearerAuth;

/*
|--------------------------------------------------------------------------
| ZAS Bewerber- + Mitarbeiter-Export (externe IBEI-Schnittstelle)
|--------------------------------------------------------------------------
|
| Eigene Route-Gruppe ohne `web`-Middleware (kein Session, kein CSRF —
| ZAS spricht maschinell auf den Endpoint).
|
| Auth-Strategie:
|   - CSV-Endpoints                 → Bearer-Token via ZasBearerAuth
|   - File-Streams (/files, /employee-files) → signierte URL (Signatur ist die Auth)
*/

// CSV-Export-Endpoints (Bewerber + Mitarbeiter)
Route::middleware([ZasBearerAuth::class])->group(function () {
    // Bewerber-Export (alter Pfad, unangetastet)
    Route::get('/applicants/export.csv', ZasExportController::class)
        ->name('recruiting.zas.applicants.export');

    // Mitarbeiter-Initial-Export — frisch angelegte MAs, einmalig
    Route::get('/employees/initial.csv', ZasEmployeeInitialExportController::class)
        ->name('recruiting.zas.employees.initial');

    // Mitarbeiter-Update-Export — Delta-Sync bei Aenderungen
    Route::get('/employees/updates.csv', ZasEmployeeUpdateExportController::class)
        ->name('recruiting.zas.employees.updates');

    // Eingang: ZAS spielt uns eine CSV zurueck (Push-Richtung).
    // Phase 1: nur annehmen + roh speichern. ?dry_run=true markiert Tests.
    Route::post('/inbound', ZasInboundController::class)
        ->name('recruiting.zas.inbound');

    // Datei-Eingang: ZAS schickt eine Mitarbeiter-Datei (z. B. das Selfie der
    // Bestands-MA, fuer die es keine andere Quelle als ZAS gibt). Schluessel
    // ist die PERSONALNUMMER — unsere UUID kennt ZAS fuer diese Leute nicht.
    // Gegenstueck zum Abruf weiter unten; nur freigegebene Slots, nie
    // ueberschreibend (siehe ZasEmployeeFileIntake).
    Route::post('/employee-files/{personnelNumber}/{slot}', ZasEmployeeFileUploadController::class)
        ->name('recruiting.zas.employee-files.store')
        ->where('personnelNumber', '[A-Za-z0-9]{1,64}')
        ->where('slot', 'emp-[a-z0-9-]+');

    // Dispo-Eingang: Veranstaltungen + eingebuchtes Personal aus ZAS.
    // Phase 1: nur annehmen + roh speichern (Sichtung: Disposition → ZAS-Eingang).
    Route::post('/dispo-inbound', ZasDispoInboundController::class)
        ->name('recruiting.zas.dispo-inbound');

    // Rueckkanal: Bestaetigungs-Stand der Disposition (Voll-Snapshot, kein
    // Marker) — ZAS setzt beim Import die Haken ueber die DS-ID.
    Route::get('/dispo/confirmations.csv', \Platform\Recruiting\Http\Controllers\ZasDispoConfirmationExportController::class)
        ->name('recruiting.zas.dispo.confirmations');

    // Rueckkanal: Zusagen aus „Jobs anbieten“ als Buchungen (Olafs Importformat
    // PNr;Projekt;Dispo;VDatum). MIT Marker: jede Zusage geht genau einmal raus.
    // ?dry_run=1 liefert ohne zu markieren, ?einsatz= begrenzt auf eine VA.
    Route::get('/dispo/bookings.csv', \Platform\Recruiting\Http\Controllers\ZasDispoBookingExportController::class)
        ->name('recruiting.zas.dispo.bookings');

    // Rueckkanal: erledigte Zeiten im Format des bisherigen Webportals (Olaf 19./20.11.2026).
    // MIT Marker: jeder Zeiteintrag genau einmal. ?dry_run liefert ohne zu markieren, ?einsatz= begrenzt auf eine VA.
    Route::get('/dispo/zeiten.csv', \Platform\Recruiting\Http\Controllers\ZasZeitenExportController::class)
        ->name('recruiting.zas.dispo.zeiten');

    // Rueckkanal: bezahlte Vorschuesse als Zusatzlohn „Vorschuss“ (Olaf 01.12.2026), PNr;Datum;Betrag.
    // MIT Marker: jede Zahlung genau einmal. ?dry_run liefert ohne zu markieren.
    Route::get('/vorschuss.csv', \Platform\Recruiting\Http\Controllers\ZasVorschussExportController::class)
        ->name('recruiting.zas.vorschuss');
});

// Bewerber-Datei-Stream (Slot-Prefix `upl-*`)
Route::get('/files/{applicantUuid}/{slot}', ZasFileController::class)
    ->name('recruiting.zas.files')
    ->where('slot', 'upl-[a-z0-9-]+');

// Mitarbeiter-Datei-Stream (Slot-Prefix `emp-*`)
Route::get('/employee-files/{employeeUuid}/{slot}', ZasEmployeeFileController::class)
    ->name('recruiting.zas.employee-files')
    ->where('slot', 'emp-[a-z0-9-]+');

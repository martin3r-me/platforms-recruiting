<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ende nachmelden (Markus 16.12.2026): hat ein Mitarbeiter das Auschecken vergessen und das
 * Zeitfenster ist zu, meldet er im Portal, wann er aufgehoert hat. Das ist ein VORSCHLAG neben
 * der Zeit — die Zeit selbst bleibt ohne „Gehen“, bis der Projektleiter im HCM uebernimmt oder
 * selbst eintraegt (Markus: „die Freigabe erfolgt dann durch den Projektleiter … im HCM nicht
 * durch den Teamleiter“). Je Zeit hoechstens eine Zeile; eine neue Angabe ersetzt die alte.
 * gemeldet_tagesmeldung_at / erneut_gemeldet_at: fuer die Sammelmeldung je Filiale.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rec_zeit_nachmeldungen')) {
            return;
        }
        Schema::create('rec_zeit_nachmeldungen', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('zeit_eintrag_id')->unique();
            $table->unsignedBigInteger('rec_dispo_assignment_id')->index();
            $table->unsignedBigInteger('rec_dispo_event_id')->nullable()->index();
            $table->unsignedBigInteger('rec_employee_id')->index();
            $table->dateTime('gemeldet_gehen_at');
            $table->dateTime('gemeldet_at');
            $table->string('entscheidung', 20)->nullable(); // null = offen | uebernommen | ersetzt
            $table->string('entschieden_von', 255)->nullable();
            $table->dateTime('entschieden_at')->nullable();
            $table->dateTime('gemeldet_tagesmeldung_at')->nullable();
            $table->dateTime('erneut_gemeldet_at')->nullable();
            $table->timestamps();
            $table->index(['team_id', 'entscheidung'], 'rec_zeit_nachmeldungen_team_offen_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rec_zeit_nachmeldungen');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ueberhang beim Einchecken (Markus 18.11./02.12.2026, Olaf 14.12.2026): wer als
 * Person „benoetigt + 1“ oder spaeter eincheckt, bekommt hier eine Zeile. Bedarf und
 * Rang sind ein Schnappschuss vom Einchecken — eine spaetere Aenderung des Bedarfs in
 * ZAS rechnet nichts um. Die Entscheidung des Teamleiters (Kunde zahlt / zahlt nicht)
 * steht in derselben Zeile; jede Aenderung zusaetzlich im Verlauf der Zeit
 * (rec_zeit_verlauf, feld „ueberhang“).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rec_zeit_ueberhaenge')) {
            return;
        }
        Schema::create('rec_zeit_ueberhaenge', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('rec_dispo_assignment_id')->unique();
            $table->unsignedBigInteger('rec_employee_id')->index();
            $table->unsignedBigInteger('rec_dispo_event_id')->index();
            $table->date('tag');
            $table->string('taetigkeit', 190); // Taetigkeit der Person, nur zur Anzeige — gezaehlt wird die Gesamtmenge
            $table->unsignedSmallInteger('bedarf');
            $table->unsignedSmallInteger('rang');
            $table->string('entscheidung', 20)->nullable(); // kunde_zahlt | kunde_zahlt_nicht
            $table->string('freigeber_name', 120)->nullable();
            $table->string('entschieden_von', 255)->nullable();
            $table->timestamp('entschieden_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rec_zeit_ueberhaenge');
    }
};

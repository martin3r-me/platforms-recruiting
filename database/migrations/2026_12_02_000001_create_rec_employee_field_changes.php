<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Verlauf der Akte (Sebastian 02.12.2026, Fall Konde): jede Aenderung an einem
 * wichtigen Feld bleibt nachlesbar — alter Wert, neuer Wert, wann, auf welchem
 * Weg (HR, Portal, ZAS, Spiegel, Abgleich) und durch wen. Nur anhaengen, nie
 * aendern. Welche Felder NICHT gefuehrt werden, steht in AktenVerlauf.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rec_employee_field_changes')) {
            return;
        }
        Schema::create('rec_employee_field_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('rec_employee_id')->index();
            $table->unsignedBigInteger('rec_person_id')->nullable()->index();
            $table->string('field', 80);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('source', 20);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('note', 190)->nullable();
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rec_employee_field_changes');
    }
};

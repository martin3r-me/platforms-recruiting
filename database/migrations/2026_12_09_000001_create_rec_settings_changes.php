<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Verlauf der Team-Einstellungen (Sebastian 09.12.2026: „dass geloggt wird, falls wer irgendwas wo ändert, damit
 * man alles nachvollziehen kann“). Je geänderter Einstellung eine Zeile: welcher Schlüssel, alter und neuer Wert,
 * wer, wann. Geschrieben wird beim Speichern von rec_applicant_settings (Modell-Ereignis) — also egal, über
 * welche Seite die Änderung kam. Kontonummern stehen nur maskiert darin, Geheimnisse gar nicht.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rec_settings_changes')) {
            return;
        }
        Schema::create('rec_settings_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id')->index();
            $table->string('setting_key', 150)->index();
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_email', 190)->nullable();
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rec_settings_changes');
    }
};

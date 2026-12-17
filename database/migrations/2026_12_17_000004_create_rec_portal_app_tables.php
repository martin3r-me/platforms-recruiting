<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portal als App am Handy (Check-in-Nachbesserungen 12/2026, Baustein D).
 *
 * rec_portal_app_stand: was die App ueber sich selbst gemeldet hat — je Anstellung eine Zeile,
 * gelesen wird ueber alle Anstellungen der Person. app_seit wird einmal gesetzt und nie zurueckgenommen.
 * rec_portal_app_meldungen: jedes „Trotzdem weiter im Browser“ mit Grund. Daraus errechnet sich,
 * wer in Ruhe gelassen wird (drei Meldungen oder „kein eigenes Handy“); keine eigene Befreiungs-Tabelle.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('rec_portal_app_stand')) {
            Schema::create('rec_portal_app_stand', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('team_id')->index();
                $table->unsignedBigInteger('rec_employee_id')->unique();
                $table->timestamp('app_seit')->nullable();
                $table->timestamp('app_zuletzt_at')->nullable();
                $table->string('push_stand', 12)->nullable();   // an | abgelehnt | offen
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('rec_portal_app_meldungen')) {
            Schema::create('rec_portal_app_meldungen', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('team_id')->index();
                $table->unsignedBigInteger('rec_employee_id')->index();
                $table->string('grund', 24);
                $table->string('geraet', 12);
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rec_portal_app_meldungen');
        Schema::dropIfExists('rec_portal_app_stand');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sammelmeldung „nachgemeldete Zeiten“ (Markus 16.12.2026): je Filiale eine Adresse, an die am Morgen
 * EINE gebuendelte Mail geht. Bisher gab es je Filiale nur das Diensthandy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('rec_dispo_filiale_settings') || Schema::hasColumn('rec_dispo_filiale_settings', 'zeit_meldung_email')) {
            return;
        }
        Schema::table('rec_dispo_filiale_settings', function (Blueprint $table) {
            $table->string('zeit_meldung_email', 190)->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('rec_dispo_filiale_settings', 'zeit_meldung_email')) {
            return;
        }
        Schema::table('rec_dispo_filiale_settings', function (Blueprint $table) {
            $table->dropColumn('zeit_meldung_email');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Austragen an ZAS (Olaf 01.12.2026: „in der bestehenden Datei“): Marker je ausgetragener Zusage,
 * gesetzt, wenn ZAS die Zeile mit Austragen = 1 abgeholt hat. Nullable: Bestand unveraendert.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rec_dispo_job_offer_shifts', function (Blueprint $t) {
            $t->timestamp('zas_austragen_exported_at')->nullable()->after('zas_exported_at');
        });
    }

    public function down(): void
    {
        Schema::table('rec_dispo_job_offer_shifts', fn (Blueprint $t) => $t->dropColumn('zas_austragen_exported_at'));
    }
};

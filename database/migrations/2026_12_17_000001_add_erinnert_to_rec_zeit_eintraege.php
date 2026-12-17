<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Erinnerung ans Auschecken (Markus 16.12.2026): je offener Zeit hoechstens zwei
 * Benachrichtigungen. Die zwei Marker halten fest, welche schon rausging.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('rec_zeit_eintraege')) {
            return;
        }
        foreach (['erinnert_1_at', 'erinnert_2_at'] as $spalte) {
            if (!Schema::hasColumn('rec_zeit_eintraege', $spalte)) {
                Schema::table('rec_zeit_eintraege', function (Blueprint $table) use ($spalte) {
                    $table->dateTime($spalte)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['erinnert_1_at', 'erinnert_2_at'] as $spalte) {
            if (Schema::hasColumn('rec_zeit_eintraege', $spalte)) {
                Schema::table('rec_zeit_eintraege', function (Blueprint $table) use ($spalte) {
                    $table->dropColumn($spalte);
                });
            }
        }
    }
};

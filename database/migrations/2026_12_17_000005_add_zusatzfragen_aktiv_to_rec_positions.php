<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Schalter je Stelle: duerfen deren Ausschreibungen eigene Zusatzfragen haben?
 * Vorgabe aus — gebraucht wird es vorerst nur an der Messe-Stelle (17.12.2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('rec_positions', 'zusatzfragen_aktiv')) {
            Schema::table('rec_positions', function (Blueprint $table) {
                $table->boolean('zusatzfragen_aktiv')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('rec_positions', 'zusatzfragen_aktiv')) {
            Schema::table('rec_positions', function (Blueprint $table) {
                $table->dropColumn('zusatzfragen_aktiv');
            });
        }
    }
};

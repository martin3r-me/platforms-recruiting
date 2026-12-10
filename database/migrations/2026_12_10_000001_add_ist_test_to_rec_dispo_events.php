<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Test-Veranstaltung fest kennzeichnen (Sebastian 10.12.2026): `recruiting:dispo-test-va` setzt `ist_test`.
 * Der ZAS-Import lässt die Einbuchungen einer solchen Veranstaltung in Ruhe (sonst gälten sie beim nächsten
 * Import als „aus ZAS verschwunden“, weil ZAS sie nie liefert), und nichts daraus geht an ZAS zurück.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rec_dispo_events') && !Schema::hasColumn('rec_dispo_events', 'ist_test')) {
            Schema::table('rec_dispo_events', function (Blueprint $table) {
                $table->boolean('ist_test')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rec_dispo_events') && Schema::hasColumn('rec_dispo_events', 'ist_test')) {
            Schema::table('rec_dispo_events', function (Blueprint $table) {
                $table->dropColumn('ist_test');
            });
        }
    }
};

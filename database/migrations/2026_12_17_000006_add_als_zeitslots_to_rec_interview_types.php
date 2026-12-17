<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wie der Bewerber Termine dieser Gespraechsart sieht: false = Liste grosser
 * Karten (Schulungen, wie bisher), true = erst Tag, dann Uhrzeit. Das
 * „Einzelgespräch“ ist genau dieser Fall und wird gleich umgestellt.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('rec_interview_types', 'als_zeitslots')) {
            return;
        }
        Schema::table('rec_interview_types', function (Blueprint $table) {
            $table->boolean('als_zeitslots')->default(false);
        });
        DB::table('rec_interview_types')->where('name', 'Einzelgespräch')->update(['als_zeitslots' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('rec_interview_types', 'als_zeitslots')) {
            Schema::table('rec_interview_types', function (Blueprint $table) {
                $table->dropColumn('als_zeitslots');
            });
        }
    }
};

<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // "Krankenkasse real" (Clara 03.12.2026, Olaf 04.12.2026: Spalte KKreal).
    // ZAS fuehrt zwei Felder: "Krankenkasse" = Meldestelle der Anstellung
    // (Minijob: Knappschaft), "Krankenkasse real" = die Kasse des Menschen.
    // Bei uns gab es nur health_insurance, je Akte. Das neue Feld gehoert dem
    // Menschen und laeuft in allen seinen Akten gleich (PersonenFelder).
    public function up(): void
    {
        Schema::table('rec_employees', function (Blueprint $table) {
            if (!Schema::hasColumn('rec_employees', 'health_insurance_real')) {
                $table->string('health_insurance_real', 64)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('rec_employees', function (Blueprint $table) {
            $table->dropColumn('health_insurance_real');
        });
    }
};

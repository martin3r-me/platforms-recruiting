<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IBAN-Schutz, Lockerung für den Normalfall (Sebastian 08.12.2026): Trägt der Mitarbeiter seine Bankverbindung
 * selbst im neuen Portal ein und bestätigt sie mit seinem Portal-Passwort, gilt sie sofort als vertraut — ohne
 * die Frist und ohne Freigeber. `selbst_bestaetigt_at` hält fest, wann das geschah. Jeder spätere Wechsel der
 * IBAN leert den Wert wieder (IbanWache::beobachte).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rec_iban_beobachtungen') && !Schema::hasColumn('rec_iban_beobachtungen', 'selbst_bestaetigt_at')) {
            Schema::table('rec_iban_beobachtungen', function (Blueprint $table) {
                $table->dateTime('selbst_bestaetigt_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rec_iban_beobachtungen') && Schema::hasColumn('rec_iban_beobachtungen', 'selbst_bestaetigt_at')) {
            Schema::table('rec_iban_beobachtungen', function (Blueprint $table) {
                $table->dropColumn('selbst_bestaetigt_at');
            });
        }
    }
};

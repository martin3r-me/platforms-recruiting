<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IBAN-Schutz (Sebastian 30.11.2026: „so, dass man es anderweitig nicht manipulieren könnte“):
 *  - rec_iban_beobachtungen: je Anstellung und IBAN, wann wir sie ZUERST in der Akte gesehen haben —
 *    unabhängig davon, auf welchem Weg sie dorthin kam (Portal, Akte, ZAS, Datenbank). Gespeichert
 *    wird nur ein Hash und eine Maske, nie die IBAN.
 *  - rec_vorschuesse.iban_hash: auf welche IBAN ein Vorschuss freigegeben wurde.
 *  - rec_vorschuss_laeufe.konto_hash: mit welchem Firmenkonto eine SEPA-Datei erzeugt wurde.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('rec_iban_beobachtungen')) {
            Schema::create('rec_iban_beobachtungen', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('rec_employee_id')->index();
                $table->char('iban_hash', 64);
                $table->string('iban_maske', 40);
                $table->dateTime('zuerst_gesehen_at');
                $table->boolean('bestand')->default(false);
                $table->dateTime('benachrichtigt_at')->nullable();
                $table->string('benachrichtigung', 30)->nullable();
                $table->timestamps();
                $table->unique(['rec_employee_id', 'iban_hash'], 'rec_iban_beob_ma_hash_uq');
            });
        }
        if (Schema::hasTable('rec_vorschuesse') && !Schema::hasColumn('rec_vorschuesse', 'iban_hash')) {
            Schema::table('rec_vorschuesse', function (Blueprint $table) {
                $table->char('iban_hash', 64)->nullable();
            });
        }
        if (Schema::hasTable('rec_vorschuss_laeufe') && !Schema::hasColumn('rec_vorschuss_laeufe', 'konto_hash')) {
            Schema::table('rec_vorschuss_laeufe', function (Blueprint $table) {
                $table->char('konto_hash', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rec_iban_beobachtungen');
        if (Schema::hasColumn('rec_vorschuesse', 'iban_hash')) {
            Schema::table('rec_vorschuesse', fn (Blueprint $t) => $t->dropColumn('iban_hash'));
        }
        if (Schema::hasColumn('rec_vorschuss_laeufe', 'konto_hash')) {
            Schema::table('rec_vorschuss_laeufe', fn (Blueprint $t) => $t->dropColumn('konto_hash'));
        }
    }
};

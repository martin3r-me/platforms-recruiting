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
                // Seit wann diese IBAN (wieder) die aktuelle ist — jeder Wechsel setzt die Uhr neu (Review 30.11.:
                // eine einmal kurz eingetragene IBAN darf nicht „vorgealtert“ zurückkommen).
                $table->dateTime('aktuell_seit')->index();
                $table->boolean('bestand')->default(false);
                $table->dateTime('benachrichtigt_at')->nullable();
                // offen = Nachricht an den Mitarbeiter steht noch aus (wird beim nächsten Versand-Lauf geschickt)
                $table->string('benachrichtigung', 30)->nullable();
                $table->unsignedTinyInteger('versuche')->default(0);
                $table->dateTime('buero_gemeldet_at')->nullable();
                $table->timestamps();
                $table->unique(['rec_employee_id', 'iban_hash'], 'rec_iban_beob_ma_hash_uq');
            });
        }
        if (Schema::hasTable('rec_vorschuesse') && !Schema::hasColumn('rec_vorschuesse', 'iban_hash')) {
            Schema::table('rec_vorschuesse', function (Blueprint $table) {
                $table->char('iban_hash', 64)->nullable();
            });
        }
        // Schon freigegebene, noch nicht ausgezahlte Vorschüsse bekommen die IBAN, die gerade in der Akte steht —
        // sonst schickte der erste 17-Uhr-Lauf sie alle zurück zur Prüfung (Review 30.11.).
        if (Schema::hasTable('rec_vorschuesse') && Schema::hasTable('rec_employees')) {
            $offen = \Illuminate\Support\Facades\DB::table('rec_vorschuesse as v')
                ->join('rec_employees as e', 'e.id', '=', 'v.rec_employee_id')
                ->where('v.status', 'freigegeben')->whereNull('v.rec_vorschuss_lauf_id')->whereNull('v.iban_hash')
                ->get(['v.id', 'e.iban']);
            foreach ($offen as $z) {
                if (\Platform\Recruiting\Services\Vorschuss\Iban::gueltig((string) $z->iban)) {
                    \Illuminate\Support\Facades\DB::table('rec_vorschuesse')->where('id', $z->id)
                        ->update(['iban_hash' => \Platform\Recruiting\Services\Vorschuss\IbanWache::hash((string) $z->iban)]);
                }
            }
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

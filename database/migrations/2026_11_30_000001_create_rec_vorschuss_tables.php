<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vorschuss (Markus 11./12.11., Clara 20.11.2026):
 *  - rec_vorschuesse: je Anforderung bzw. vom Büro angelegtem Vorschuss eine Zeile, je Anstellung
 *    (rec_employee) und Monat. Status angefordert → freigegeben | abgelehnt → bezahlt.
 *  - rec_vorschuss_laeufe: eine gebündelte SEPA-Datei je Firma (RG/MA). Die Datei wird beim Erzeugen
 *    festgehalten, damit ein späterer Kontowechsel eine schon erzeugte Datei nicht verändert.
 *  - rec_employee_hr_data.kein_vorschuss: Haken in der Akte (z. B. Pfändung, Clara 20.11.).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('rec_vorschuss_laeufe')) {
            Schema::create('rec_vorschuss_laeufe', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('team_id')->nullable();
                $table->string('firma', 2);
                $table->string('nachricht_id', 35)->unique();
                $table->unsignedInteger('anzahl');
                $table->unsignedBigInteger('summe_cent');
                $table->longText('datei');
                $table->dateTime('bezahlt_at')->nullable();
                $table->string('bezahlt_von', 120)->nullable();
                $table->dateTime('verworfen_at')->nullable();
                $table->string('verworfen_von', 120)->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('rec_vorschuesse')) {
            Schema::create('rec_vorschuesse', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->unsignedBigInteger('team_id')->nullable();
                $table->unsignedBigInteger('rec_employee_id')->index();
                $table->string('firma', 2);
                $table->string('monat', 7);
                $table->string('quelle', 10);
                $table->string('status', 15)->index();
                $table->unsignedInteger('angefordert_cent');
                $table->unsignedInteger('betrag_cent')->nullable();
                $table->string('notiz', 255)->nullable();
                $table->string('angefordert_von', 120);
                $table->dateTime('entschieden_at')->nullable();
                $table->string('entschieden_von', 120)->nullable();
                $table->unsignedBigInteger('rec_vorschuss_lauf_id')->nullable()->index();
                $table->dateTime('zas_exported_at')->nullable();
                $table->timestamps();
                $table->index(['rec_employee_id', 'monat'], 'rec_vorschuesse_ma_monat_idx');
            });
        }
        if (Schema::hasTable('rec_employee_hr_data') && !Schema::hasColumn('rec_employee_hr_data', 'kein_vorschuss')) {
            Schema::table('rec_employee_hr_data', function (Blueprint $table) {
                $table->boolean('kein_vorschuss')->default(false);
                $table->string('kein_vorschuss_grund', 255)->nullable();
                // Offene Überzahlung aus Vormonaten (Clara 30.11.2026: „Betrag pflege ich dann manuell ein“).
                $table->unsignedInteger('vorschuss_ueberzahlung_cent')->default(0);
                // „Maximale Std.-Zahl“ je Monat laut ZAS (Clara 30.11.2026: Werkstudenten 80 h, Arbeitslose bis zur
                // Minijobgrenze). Lesewert wie das Tagekonto, geht nie zurück; 0/leer = keine Grenze.
                $table->unsignedSmallInteger('zas_max_stunden_monat')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rec_vorschuesse');
        Schema::dropIfExists('rec_vorschuss_laeufe');
        if (Schema::hasColumn('rec_employee_hr_data', 'kein_vorschuss')) {
            Schema::table('rec_employee_hr_data', function (Blueprint $table) {
                $table->dropColumn(['kein_vorschuss', 'kein_vorschuss_grund', 'vorschuss_ueberzahlung_cent', 'zas_max_stunden_monat']);
            });
        }
    }
};

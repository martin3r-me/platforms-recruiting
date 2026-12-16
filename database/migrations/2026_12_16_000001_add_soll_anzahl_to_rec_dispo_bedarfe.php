<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bestellte Menge je Dispoposten (Olaf 15.12.2026). Die bisherige Zahl in der {Dispo2}-Zeile
 * (`anzahl`) ist die „Anzahl der Disponierten“ — beim Testprojekt RG20768 kam 2 bei bestellter 1.
 * Olaf: „Da ist jetzt keine Info der Soll-Dispo-Zahl. Soll ich die hinten dranhängen?“ — seit der
 * Lieferung vom 15.12.2026 16:43 steht sie als zusaetzliche Zelle am Zeilenende.
 *
 * NULL = ZAS hat die Zahl fuer diesen Posten (noch) nicht geliefert. Der Ueberhang beim Einchecken
 * zaehlt nur gegen diese Spalte und fragt ohne sie nicht nach.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rec_dispo_bedarfe') && !Schema::hasColumn('rec_dispo_bedarfe', 'soll_anzahl')) {
            Schema::table('rec_dispo_bedarfe', function (Blueprint $table) {
                $table->unsignedInteger('soll_anzahl')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rec_dispo_bedarfe') && Schema::hasColumn('rec_dispo_bedarfe', 'soll_anzahl')) {
            Schema::table('rec_dispo_bedarfe', function (Blueprint $table) {
                $table->dropColumn('soll_anzahl');
            });
        }
    }
};

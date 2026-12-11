<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kurze Tour durch das neue Portal (Sebastian 11.12.2026).
 *
 *   portal_tour_freigegeben_at — gesetzt per `recruiting:portal-tour`; nur wer
 *                                eine Freigabe hat, bekommt die Tour überhaupt.
 *   portal_tour_gesehen_at     — gesetzt, sobald die Tour einmal beendet oder
 *                                übersprungen wurde; danach startet sie nicht
 *                                mehr von selbst, bleibt aber im Profil abrufbar.
 *
 * Beide werden nur über den Query-Builder geschrieben: keine fachliche Änderung
 * am Mitarbeiter, also auch kein ZAS-/Lohn-Marker.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('rec_employees')) {
            return;
        }

        Schema::table('rec_employees', function (Blueprint $table) {
            if (!Schema::hasColumn('rec_employees', 'portal_tour_freigegeben_at')) {
                $table->timestamp('portal_tour_freigegeben_at')->nullable();
            }
            if (!Schema::hasColumn('rec_employees', 'portal_tour_gesehen_at')) {
                $table->timestamp('portal_tour_gesehen_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('rec_employees')) {
            return;
        }

        Schema::table('rec_employees', function (Blueprint $table) {
            foreach (['portal_tour_freigegeben_at', 'portal_tour_gesehen_at'] as $spalte) {
                if (Schema::hasColumn('rec_employees', $spalte)) {
                    $table->dropColumn($spalte);
                }
            }
        });
    }
};

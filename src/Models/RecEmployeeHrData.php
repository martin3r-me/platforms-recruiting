<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Symfony\Component\Uid\UuidV7;

/**
 * HR-only-Daten zu einem RecEmployee (1:1 Relation). Diese Tabelle
 * ist nur fuer's HR-Backend gedacht — MA-Portal hat keinen Zugriff.
 *
 * Felder werden iterativ vom User ergaenzt. Migrations: jeweils
 * ALTER TABLE rec_employee_hr_data ADD COLUMN ... fuer neue Felder.
 */
class RecEmployeeHrData extends Model
{
    protected $table = 'rec_employee_hr_data';

    protected $fillable = [
        'uuid',
        'rec_employee_id',
        'team_id',
        // Iteration 3 — vollstaendiges HR-Field-Set
        'contract_signed_at',
        'contract_sent_date',
        'contract_end_date',
        'export_status',
        'status_ma_since',
        'employment_classification',
        // Iteration 4
        'linen_package_items',
        'star_rating',
        'qualifications',
        'dispo_taetigkeiten', 'dispo_taetigkeiten_synced_at',
        // Iteration 5 — fuenf Kriterien + Freitext (Spec §1/N1)
        'rating_erscheinungsbild',
        'rating_fachkompetenz',
        'rating_auffassungsgabe',
        'rating_auftreten',
        'rating_teamintegration',
        'evaluation_note',
        // 70-Tage-Kreislauf (Markus 24.09.2026). Nur der erste Wert gehoert
        // uns; die beiden anderen fuehrt ZAS und liefert sie zurueck.
        'short_term_days_allowed',
        'short_term_days_allowed_year',
        'short_term_days_worked',
        'short_term_days_remaining',
        // Lohn laut ZAS (19.10.2026) — reine Lesewerte, gehen nie zurueck.
        'zas_grundlohn',
        'zas_zuschlag',
        // Vorschuss gesperrt (z. B. Pfändung, Clara 20.11.2026) — nur HR, geht nie an ZAS.
        'kein_vorschuss',
        'kein_vorschuss_grund',
        'vorschuss_ueberzahlung_cent',
        'zas_max_stunden_monat',
    ];

    protected $casts = [
        'contract_signed_at'  => 'date',
        'contract_sent_date'  => 'date',
        'contract_end_date'   => 'date',
        'status_ma_since'     => 'date',
        'linen_package_items' => 'array',
        'qualifications'      => 'array',
        'dispo_taetigkeiten'  => 'array',
        'dispo_taetigkeiten_synced_at' => 'datetime',
        'star_rating'         => 'integer',
        'short_term_days_allowed'      => 'integer',
        'short_term_days_allowed_year' => 'integer',
        'short_term_days_worked'    => 'integer',
        'short_term_days_remaining' => 'integer',
        'zas_grundlohn'             => 'decimal:2',
        'zas_zuschlag'              => 'decimal:2',
        'kein_vorschuss'            => 'boolean',
        'vorschuss_ueberzahlung_cent' => 'integer',
        'zas_max_stunden_monat'     => 'integer',
        'rating_erscheinungsbild' => 'integer',
        'rating_fachkompetenz'    => 'integer',
        'rating_auffassungsgabe'  => 'integer',
        'rating_auftreten'        => 'integer',
        'rating_teamintegration'  => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                $model->uuid = UuidV7::generate();
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(RecEmployee::class, 'rec_employee_id');
    }
}

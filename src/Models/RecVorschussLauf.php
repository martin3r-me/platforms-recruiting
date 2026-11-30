<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Eine gebündelte SEPA-Datei je Firma (siehe Migration 2026_11_30_000001). */
class RecVorschussLauf extends Model
{
    protected $table = 'rec_vorschuss_laeufe';

    protected $guarded = [];

    protected $casts = [
        'anzahl'     => 'integer',
        'summe_cent' => 'integer',
        'bezahlt_at' => 'datetime',
        'verworfen_at' => 'datetime',
    ];

    public function vorschuesse(): HasMany
    {
        return $this->hasMany(RecVorschuss::class, 'rec_vorschuss_lauf_id');
    }
}

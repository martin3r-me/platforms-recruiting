<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;

/** Wann eine IBAN einer Anstellung zuerst gesehen wurde (siehe Migration 2026_11_30_000002). */
class RecIbanBeobachtung extends Model
{
    protected $table = 'rec_iban_beobachtungen';

    protected $guarded = [];

    protected $casts = [
        'zuerst_gesehen_at' => 'datetime',
        'benachrichtigt_at' => 'datetime',
        'aktuell_seit'      => 'datetime',
        'buero_gemeldet_at' => 'datetime',
        'selbst_bestaetigt_at' => 'datetime',
        'bestand'           => 'boolean',
        'versuche'          => 'integer',
    ];
}

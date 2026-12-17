<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;

/** Vom Mitarbeiter nachgemeldetes Ende einer Zeit (siehe Migration 2026_12_17_000002). */
class RecZeitNachmeldung extends Model
{
    public const UEBERNOMMEN = 'uebernommen';
    public const ERSETZT = 'ersetzt';

    protected $table = 'rec_zeit_nachmeldungen';

    protected $guarded = [];

    protected $casts = [
        'gemeldet_gehen_at'        => 'datetime',
        'gemeldet_at'              => 'datetime',
        'entschieden_at'           => 'datetime',
        'gemeldet_tagesmeldung_at' => 'datetime',
        'erneut_gemeldet_at'       => 'datetime',
    ];

    public function offen(): bool
    {
        return $this->entscheidung === null;
    }
}

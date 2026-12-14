<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;

/** Eine Person ueber dem Bedarf an einer Einbuchung (siehe Migration 2026_12_14_000001). */
class RecZeitUeberhang extends Model
{
    public const KUNDE_ZAHLT = 'kunde_zahlt';
    public const KUNDE_ZAHLT_NICHT = 'kunde_zahlt_nicht';

    protected $table = 'rec_zeit_ueberhaenge';

    protected $guarded = [];

    protected $casts = [
        'tag'            => 'date',
        'bedarf'         => 'integer',
        'rang'           => 'integer',
        'entschieden_at' => 'datetime',
    ];

    public function offen(): bool
    {
        return $this->entscheidung === null;
    }
}

<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Ein Vorschuss je Anstellung (siehe Migration 2026_11_30_000001). */
class RecVorschuss extends Model
{
    public const ANGEFORDERT = 'angefordert';
    public const FREIGEGEBEN = 'freigegeben';
    public const ABGELEHNT = 'abgelehnt';
    public const BEZAHLT = 'bezahlt';

    /** Zählen gegen das Verfügbare: alles, was nicht abgelehnt ist. */
    public const ZAEHLT = [self::ANGEFORDERT, self::FREIGEGEBEN, self::BEZAHLT];

    public const QUELLE_PORTAL = 'portal';
    public const QUELLE_BUERO = 'buero';

    protected $table = 'rec_vorschuesse';

    protected $guarded = [];

    protected $casts = [
        'angefordert_cent' => 'integer',
        'betrag_cent'      => 'integer',
        'entschieden_at'   => 'datetime',
        'zas_exported_at'  => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $v) {
            $v->uuid ??= (string) Str::uuid();
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(RecEmployee::class, 'rec_employee_id');
    }

    /** Was zählt: der freigegebene Betrag, sonst der angeforderte. */
    public function zaehltCent(): int
    {
        return (int) ($this->betrag_cent ?? $this->angefordert_cent);
    }
}

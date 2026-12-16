<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein Dispoposten aus der ZAS-Bedarfsliste ({Dispo2}): Bedarf fuer eine
 * Taetigkeit an einem Tag einer VA. `anzahl` = Plaetze des Postens gesamt
 * (laut Olaf 15.12.2026 die „Anzahl der Disponierten“, also was die Dispo in ZAS
 * angelegt hat — NICHT die bestellte Menge), `soll_anzahl` = bestellte Menge
 * („Soll-Dispo-Zahl“, seit 15.12.2026 geliefert; null = nicht geliefert),
 * `zeiten` = alle Zeitvarianten, von/bis = die frueheste. Spec 2026-10-29.
 */
class RecDispoBedarf extends Model
{
    public const STATUS_STORNO = 3;

    protected $table = 'rec_dispo_bedarfe';

    protected $fillable = [
        'rec_dispo_event_id', 'dispoposten_id', 'datum', 'von', 'bis', 'zeiten',
        'taetigkeit', 'taetigkeit_id', 'anzahl', 'soll_anzahl', 'status_id', 'last_seen_at', 'missing_since',
    ];

    protected $casts = [
        'datum'         => 'date:Y-m-d',
        'zeiten'        => 'array',
        'anzahl'        => 'integer',
        'soll_anzahl'   => 'integer',
        'status_id'     => 'integer',
        'last_seen_at'  => 'datetime',
        'missing_since' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(RecDispoEvent::class, 'rec_dispo_event_id');
    }
}

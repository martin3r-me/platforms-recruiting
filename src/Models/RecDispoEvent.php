<?php

namespace Platform\Recruiting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Platform\Recruiting\Support\Filialen;
use Symfony\Component\Uid\UuidV7;

/**
 * Veranstaltung aus dem ZAS-Webexport ({Dispo2}, gruppiert ueber Einsatz-ID).
 *
 * Entkopplungs-Leitplanke: Dispo-Klassen duerfen Recruiting kennen —
 * Recruiting darf NIE auf Dispo-Klassen zeigen (Einbahnstrasse, Spec).
 */
class RecDispoEvent extends Model
{
    protected $table = 'rec_dispo_events';

    protected $fillable = [
        'uuid', 'einsatz_ref', 'name', 'venue_text', 'ort', 'einsatzfirma', 'filiale', 'filial_nr',
        'starts_on', 'ends_on', 'anfahrt', 'dresscode',
        'vorlauf_minuten',
        'ansprechpartner',
        'alarm_message_id',
        'escalation_day', 'escalation_time_1', 'escalation_time_2', 'escalation_time_3', 'escalation_date',
        'source_meta',
        'hinweis', 'dresscode_ack', 'dresscode_ack_at',
    ];

    protected $casts = [
        'starts_on'   => 'date:Y-m-d',
        'ends_on'     => 'date:Y-m-d',
        'filial_nr'   => 'integer',
        'vorlauf_minuten' => 'integer',
        'alarm_message_id' => 'integer',
        'source_meta' => 'array',
        'escalation_date' => 'date:Y-m-d',
        'dresscode_ack_at' => 'datetime',
        // Zeiterfassung: nur der Teamleiter stempelt (bewusst NICHT fillable — der Import fasst es nicht an).
        'zeit_nur_teamleiter' => 'boolean',
        // Test-Veranstaltung aus recruiting:dispo-test-va (bewusst NICHT fillable — der Import fasst es nicht an).
        'ist_test' => 'boolean',
    ];

    /**
     * Anzeige-Label der Filiale: kanonisch aus der Nummer (zentrale Map),
     * Fallback auf den ZAS-Roh-Text, sonst null.
     */
    public function getFilialeLabelAttribute(): ?string
    {
        return Filialen::code($this->filial_nr) ?? ($this->filiale ?: null);
    }

    /**
     * Unterabfrage: IDs der Test-Veranstaltungen (recruiting:dispo-test-va). Der ZAS-Import lässt ihre
     * Einbuchungen in Ruhe, und nichts daraus geht an ZAS (Sebastian 10.12.2026).
     *
     * @return \Illuminate\Database\Eloquent\Builder<self>
     */
    public static function testIds(): \Illuminate\Database\Eloquent\Builder
    {
        return self::query()->select('id')->where('ist_test', true);
    }

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) UuidV7::generate();
            }
        });
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(RecDispoAssignment::class, 'rec_dispo_event_id');
    }

    /** Bedarfsposten aus der ZAS-Bedarfsliste (Spec 2026-10-29). */
    public function bedarfe(): HasMany
    {
        return $this->hasMany(RecDispoBedarf::class, 'rec_dispo_event_id');
    }

    /** Anhaenge pro Mitarbeiter (Runde 3, #8). */
    public function attachments(): HasMany
    {
        return $this->hasMany(RecDispoAttachment::class, 'rec_dispo_event_id');
    }

    /** Versendete Alarm-Nachricht (16-Uhr-Alarm ans Diensthandy) — fuer die Zustell-Status-Anzeige. */
    public function alarmMessage(): BelongsTo
    {
        return $this->belongsTo(\Platform\Crm\Models\CommsWhatsAppMessage::class, 'alarm_message_id');
    }
}

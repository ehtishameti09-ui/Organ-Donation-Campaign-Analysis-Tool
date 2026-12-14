<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Module 11 — one governance alert, kept as a record.
 *
 * Status is derived, not stored (see the migration):
 *   open          condition holds, nobody has acknowledged it
 *   acknowledged  condition holds, someone has acknowledged it
 *   cleared       condition stopped holding, nobody has acknowledged it
 *   closed        condition stopped holding and it was acknowledged
 */
class GovernanceAlert extends Model
{
    protected $fillable = [
        'rule', 'severity', 'hospital_id', 'subject_key', 'subject_label', 'active_key',
        'title', 'message', 'value', 'threshold', 'unit', 'data',
        'first_detected_at', 'last_detected_at', 'resolved_at', 'resolved_reason',
        'acknowledged_by', 'acknowledged_at', 'acknowledgement_note',
    ];

    protected function casts(): array
    {
        return [
            'data'              => 'array',
            'value'             => 'float',
            'threshold'         => 'float',
            'first_detected_at' => 'datetime',
            'last_detected_at'  => 'datetime',
            'resolved_at'       => 'datetime',
            'acknowledged_at'   => 'datetime',
        ];
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function status(): string
    {
        if ($this->resolved_at === null) return $this->acknowledged_at ? 'acknowledged' : 'open';
        return $this->acknowledged_at ? 'closed' : 'cleared';
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('resolved_at');
    }

    public function scopeUnacknowledged(Builder $q): Builder
    {
        return $q->whereNull('acknowledged_at');
    }

    /** Filter by a derived status name. */
    public function scopeWithStatus(Builder $q, string $status): Builder
    {
        return match ($status) {
            'open'         => $q->whereNull('resolved_at')->whereNull('acknowledged_at'),
            'acknowledged' => $q->whereNull('resolved_at')->whereNotNull('acknowledged_at'),
            'cleared'      => $q->whereNotNull('resolved_at')->whereNull('acknowledged_at'),
            'closed'       => $q->whereNotNull('resolved_at')->whereNotNull('acknowledged_at'),
            'unacknowledged' => $q->whereNull('acknowledged_at'),
            'active'       => $q->whereNull('resolved_at'),
            default        => $q,
        };
    }
}

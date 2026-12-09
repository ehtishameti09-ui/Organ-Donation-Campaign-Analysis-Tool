<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A scheduled clinic visit for one post-transplant follow-up checkpoint. */
class TransplantFollowUpAppointment extends Model
{
    protected $fillable = [
        'organ_id', 'hospital_id', 'milestone', 'scheduled_at',
        'timezone', 'status', 'location', 'notes', 'scheduled_by',
        'cancelled_at', 'cancelled_by',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function organ(): BelongsTo
    {
        return $this->belongsTo(Organ::class);
    }

    public function scheduler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scheduled_by');
    }

    public function notices(): HasMany
    {
        return $this->hasMany(TransplantFollowUpAppointmentNotice::class, 'appointment_id');
    }
}

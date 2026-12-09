<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransplantFollowUpAppointmentNotice extends Model
{
    protected $fillable = [
        'appointment_id', 'notification_id', 'event', 'in_app_status',
        'email_status', 'email_attempts', 'email_sent_at', 'email_error',
    ];

    protected function casts(): array
    {
        return [
            'email_attempts' => 'integer',
            'email_sent_at' => 'datetime',
        ];
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(TransplantFollowUpAppointment::class, 'appointment_id');
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class);
    }
}

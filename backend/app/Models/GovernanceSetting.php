<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Module 11 — one governance threshold value (see config/governance_alerts.php).
 * hospital_id set: that hospital's own clinical limit. NULL: the network
 * security rule, set by the super admin.
 */
class GovernanceSetting extends Model
{
    protected $fillable = ['hospital_id', 'key', 'value', 'updated_by'];

    public function hospital(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hospital_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

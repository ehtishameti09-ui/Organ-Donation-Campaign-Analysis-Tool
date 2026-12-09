<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Module 10 — one post-transplant checkpoint (30 days / 6 months / 1 year). */
class TransplantFollowUp extends Model
{
    protected $fillable = [
        'organ_id', 'hospital_id', 'recipient_user_id', 'milestone',
        'patient_status', 'graft_status', 'complications', 'cause_of_death',
        'notes', 'assessed_on', 'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'complications' => 'array',
            'assessed_on'   => 'date',
        ];
    }

    /** Milestone keys in chronological order. */
    public static function milestoneKeys(): array
    {
        $m = config('outcomes.milestones', []);
        uasort($m, fn ($a, $b) => $a['days'] <=> $b['days']);
        return array_keys($m);
    }

    public static function milestoneDays(string $key): int
    {
        return (int) config("outcomes.milestones.{$key}.days", 0);
    }

    /** Position of a milestone in the chronological order (0 = earliest). */
    public static function milestoneIndex(string $key): int
    {
        $i = array_search($key, self::milestoneKeys(), true);
        return $i === false ? -1 : $i;
    }

    public function organ(): BelongsTo     { return $this->belongsTo(Organ::class); }
    public function recipient(): BelongsTo { return $this->belongsTo(User::class, 'recipient_user_id'); }
    public function recorder(): BelongsTo  { return $this->belongsTo(User::class, 'recorded_by'); }
}

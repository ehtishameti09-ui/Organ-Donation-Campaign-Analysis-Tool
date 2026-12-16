<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something a waiting patient told their hospital: being in hospital, unwell,
 * away, a change of medicines, or anything else.
 */
class PatientReport extends Model
{
    /** Must match the patient-facing list in MyCaseController::CHANGE_KINDS. */
    public const KINDS = ['admitted', 'unwell', 'away', 'medicines', 'other'];

    /** Kinds that say whether the patient can come in for an offer right now. */
    public const AVAILABILITY_KINDS = ['admitted', 'unwell', 'away'];

    /** An open-ended report ("I am unwell") stops counting as current after this. */
    public const UNDATED_DAYS = 30;

    /** A planned absence shows this many days before it starts. */
    public const LOOKAHEAD_DAYS = 14;

    protected $fillable = [
        'patient_id', 'hospital_id', 'kind', 'starts_on', 'ends_on', 'note', 'summary',
        'acknowledged_at', 'acknowledged_by', 'reply', 'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo { return $this->belongsTo(User::class, 'patient_id'); }
    public function hospital(): BelongsTo { return $this->belongsTo(User::class, 'hospital_id'); }

    /** Not yet marked as seen by the hospital. */
    public function scopeUnseen(Builder $q): Builder
    {
        return $q->whereNull('acknowledged_at');
    }

    /**
     * Availability reports that still apply today (or start within the
     * look-ahead), and have not been closed by the patient.
     */
    public function scopeCurrent(Builder $q): Builder
    {
        $today = Carbon::today();
        return $q->whereIn('kind', self::AVAILABILITY_KINDS)
            ->whereNull('resolved_at')
            ->where(fn ($w) => $w->whereNull('starts_on')->orWhere('starts_on', '<=', $today->copy()->addDays(self::LOOKAHEAD_DAYS)))
            ->where(fn ($w) => $w->where('ends_on', '>=', $today)
                ->orWhere(fn ($u) => $u->whereNull('ends_on')->where('created_at', '>=', $today->copy()->subDays(self::UNDATED_DAYS))));
    }

    public function isCurrent(): bool
    {
        if (!in_array($this->kind, self::AVAILABILITY_KINDS, true) || $this->resolved_at) {
            return false;
        }
        $today = Carbon::today();
        if ($this->starts_on && $this->starts_on->gt($today->copy()->addDays(self::LOOKAHEAD_DAYS))) {
            return false;
        }
        return $this->ends_on
            ? $this->ends_on->gte($today)
            : $this->created_at->gte($today->copy()->subDays(self::UNDATED_DAYS));
    }

    /**
     * A short label for staff screens, e.g. "Away 20 Dec - 5 Jan" or
     * "In hospital since 15 Dec". Never includes the patient's free text.
     */
    public function flagLabel(): string
    {
        $d = fn (Carbon $c) => $c->format('j M');
        $s = $this->starts_on;
        $e = $this->ends_on;
        $upcoming = $s && $s->isFuture();

        return match ($this->kind) {
            'admitted' => 'In hospital'.($e ? ' until '.$d($e) : ($s ? ($upcoming ? ' from ' : ' since ').$d($s) : '')),
            'unwell'   => 'Unwell'.($s ? ' since '.$d($s) : ' (reported '.$d($this->created_at).')'),
            'away'     => 'Away'.($s && $e ? ' '.$d($s).' – '.$d($e) : ($s ? ' from '.$d($s) : ($e ? ' until '.$d($e) : ''))),
            default    => 'Update',
        };
    }

    /** "danger" for an inpatient stay, "warning" otherwise. */
    public function flagTone(): string
    {
        return $this->kind === 'admitted' ? 'danger' : 'warning';
    }

    /** The shape both the patient and the hospital see. */
    public function toCard(bool $forStaff): array
    {
        return array_filter([
            'id'             => $this->id,
            'kind'           => $this->kind,
            'summary'        => $this->summary,
            'reportedAt'     => $this->created_at?->toIso8601String(),
            'startsOn'       => $this->starts_on?->toDateString(),
            'endsOn'         => $this->ends_on?->toDateString(),
            'current'        => $this->isCurrent(),
            'flag'           => in_array($this->kind, self::AVAILABILITY_KINDS, true) ? $this->flagLabel() : null,
            'tone'           => $this->flagTone(),
            'acknowledgedAt' => $this->acknowledged_at?->toIso8601String(),
            'reply'          => $this->reply,
            'resolvedAt'     => $this->resolved_at?->toIso8601String(),
            // Staff see who it concerns; the patient already knows.
            'patient'        => $forStaff ? $this->patientCard() : null,
        ], fn ($v) => $v !== null);
    }

    private function patientCard(): array
    {
        $p = $this->patient;
        $rp = $p?->recipientProfile;
        return [
            'id'          => $p?->id,
            'name'        => $rp?->account_type === 'guardian' && $rp?->patient_name ? $rp->patient_name : $p?->name,
            'guardian'    => $rp?->account_type === 'guardian' ? $p?->name : null,
            'organNeeded' => $rp?->organ_needed,
            'phone'       => $rp?->account_type === 'guardian' ? ($rp?->guardian_phone ?: $p?->phone) : $p?->phone,
        ];
    }
}

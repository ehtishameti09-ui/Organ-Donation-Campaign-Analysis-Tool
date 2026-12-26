<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecipientProfile extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'blood_type', 'organ_needed', 'diagnosis',
        'urgency_score', 'comorbidity', 'survival_estimate',
        'treating_doctor', 'current_hospital', 'days_on_waitlist',
        'verification_status', 'case_status', 'consent_signed',
        'consent_date', 'submission_date',
        'blood_compatibility', 'urgency_self', 'waiting_list_visibility',
        'travel_ready', 'notify_on_match', 'preferred_hospital_notes',
        'document_statuses', 'documents_resubmitted', 'resubmission_date',
        'rejected_by', 'rejection_reason', 'rejected_at',
        'account_type', 'patient_name', 'guardian_name',
        'guardian_relationship', 'guardian_cnic', 'guardian_phone',
        'lab_values', 'clinical_notes', 'case_updated_at', 'case_updated_by',
        'contact_confirmed_at', 'readiness_checklist',
    ];

    protected function casts(): array
    {
        return [
            'urgency_score' => 'float',
            'comorbidity' => 'float',
            'case_updated_at' => 'datetime',
            'contact_confirmed_at' => 'datetime',
            'readiness_checklist' => 'array',
            'consent_signed' => 'boolean',
            'waiting_list_visibility' => 'boolean',
            'travel_ready' => 'boolean',
            'notify_on_match' => 'boolean',
            'documents_resubmitted' => 'boolean',
            'document_statuses' => 'array',
            'consent_date' => 'datetime',
            'submission_date' => 'datetime',
            'resubmission_date' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    /**
     * Days waited, counted up to today while the patient is on the list. The
     * column alone never moved after it was written, so waiting time - a
     * quarter of the default matching score - stood still, and stayed at zero
     * for everyone who registered through the site.
     */
    public function getDaysOnWaitlistAttribute($value): int
    {
        $stored = (int) $value;
        if (($this->attributes['case_status'] ?? null) !== 'approved' || !$this->submission_date) return $stored;

        return max($stored, (int) $this->submission_date->diffInDays(now()));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

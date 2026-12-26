<?php

namespace App\Services;

use App\Models\CaseApproval;
use App\Models\User;

/**
 * Alerts the patient's hospital when an approved match has gone unanswered:
 * no tap from the patient, and no phone call recorded by staff.
 *
 * Called by the five-minute sweep and whenever the approval board is opened, so
 * the alert does not depend on the scheduler alone. Whoever claims the row
 * sends it, once.
 */
class PatientReplyMonitor
{
    /** @return array<int, int> ids of the cases alerted on */
    public function sweep(?int $hospitalId = null, bool $immediateEmail = false, bool $dry = false): array
    {
        $minutes = CaseApproval::patientReplyMinutes();
        $due = CaseApproval::matchLive()
            ->whereNull('patient_chased_at')
            ->whereNull('patient_responded_at')
            ->whereDoesntHave('calls')
            ->where('approved_at', '<=', now()->subMinutes($minutes))
            ->when($hospitalId, fn ($q) => $q->forPatientHospital($hospitalId))
            ->orderBy('approved_at')->get();

        $alerted = [];
        foreach ($due as $case) {
            if ($dry) { $alerted[] = $case->id; continue; }

            $claimed = CaseApproval::whereKey($case->id)->whereNull('patient_chased_at')->whereNull('patient_responded_at')
                ->update(['patient_chased_at' => now()]);
            if (!$claimed) continue;

            $hospital = User::find($case->patientHospitalId());
            $organ = $case->organ ? strtolower($case->organ) : 'organ';
            $title = "Please phone your patient: no reply about their {$organ} match";
            // The email names no patient; the case number is enough to find them.
            $message = "Case #{$case->id} was approved more than {$minutes} minutes ago and the patient has not answered.\n\n"
                .'Please phone them now, then record the call on the Approval Board (open the case, "Reaching the patient").';
            Notifier::persistent($hospital?->id, 'patient_no_reply', $title, $message, ['approval_id' => $case->id, 'organ' => $case->organ]);
            Notifier::email($hospital?->email, $title, $message, $immediateEmail);
            $alerted[] = $case->id;
        }

        return $alerted;
    }
}

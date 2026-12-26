<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\AuthController;
use App\Models\RecipientProfile;
use App\Models\ClinicalProfile;
use App\Models\Notification;
use App\Models\User;
use App\Support\CaseScope;
use App\Services\ActivityLogger;
use App\Services\PatientAvailability;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;

class RecipientController extends Controller
{
    /** GET /api/recipients */
    public function index(Request $request): JsonResponse
    {
        $authUser = $request->user();
        $query = User::where('role', 'recipient')->with(array_merge(
            ['recipientProfile', 'donorProfile', 'hospitalProfile', 'clinicalProfile'],
            AuthController::LIST_RELATIONS,
        ));

        CaseScope::scopePatientList($query, $authUser);

        if ($status = $request->query('status')) $query->where('status', $status);
        if ($organ = $request->query('organ_needed')) {
            $query->whereHas('recipientProfile', fn ($q) => $q->where('organ_needed', $organ));
        }

        $recipients = $query->orderByDesc('created_at')->paginate(self::perPage($request));
        // Whether each patient can come in for an offer, from what they have
        // reported: one query for the whole page.
        $availability = PatientAvailability::forPatients($recipients->getCollection()->pluck('id')->all());
        $resource = app(AuthController::class); // one instance: it remembers hospitals it has looked up
        $recipients->getCollection()->transform(fn ($u) => array_merge(
            $resource->userResource($u),
            ['availability' => $availability[$u->id] ?? ['flags' => [], 'unseen' => 0]],
        ));
        return response()->json($recipients);
    }

    /** POST /api/me/recipient/complete-registration */
    public function completeRegistration(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->role !== 'recipient') {
            return response()->json(['message' => 'Only recipient accounts can complete recipient registration.'], 403);
        }

        // An approved case is changed from the dashboard and by the hospital.
        // Registering again would put a listed patient back to "under review" and
        // rewrite the details a match in progress was made on.
        if ($user->status === 'approved') {
            return response()->json(['message' => 'Your registration is already approved. Changes are made from your dashboard or by your hospital.'], 422);
        }

        if (is_string($request->input('organ_needed'))) $request->merge(['organ_needed' => strtolower(trim($request->input('organ_needed')))]);
        $data = $request->validate([
            'cnic' => ['required', new \App\Rules\ValidCnic],
            'dob' => ['required', 'date_format:Y-m-d', 'before:today', 'after:1900-01-01'],
            'gender' => ['required', Rule::in(['Male', 'Female', 'Other'])],
            'blood_type' => ['required', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'phone' => ['required', 'string', 'max:30', new \App\Rules\ValidPhone],
            'address' => ['required', 'string', 'max:500', MeaningfulText::freeText()],
            'organ_needed' => ['required', 'string', Rule::in(array_keys(config('governance.cold_ischemia_minutes')))],
            'diagnosis' => ['nullable', 'string', 'max:500', MeaningfulText::label()],
            'urgency_score' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'comorbidity' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'treating_doctor' => ['nullable', 'string', 'max:191', new PersonName],
            'current_hospital' => ['nullable', 'string', 'max:191', MeaningfulText::label()],
            'medical_history' => ['nullable', 'string', 'max:5000', MeaningfulText::freeText()],
            'current_medications' => ['nullable', 'string', 'max:2000', MeaningfulText::freeText()],
            'emergency_contact_name' => ['nullable', 'string', 'max:191', new PersonName],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30', new \App\Rules\ValidPhone],
            'emergency_contact_relation' => ['nullable', 'string', 'max:50', MeaningfulText::label()],
            'preferred_hospital_id' => ['required', 'integer', Rule::exists('users', 'id')->where('role', 'hospital')->where('status', 'approved')],

            // Account type: 'personal' (adult patient manages own account) or
            // 'guardian' (a parent/legal guardian manages the account for a child patient).
            'account_type' => ['nullable', Rule::in(['personal', 'guardian'])],
            'patient_name' => ['required_if:account_type,guardian', 'nullable', 'string', 'max:120', new PersonName],
            'guardian_name' => ['required_if:account_type,guardian', 'nullable', 'string', 'max:120', new PersonName],
            'guardian_relationship' => ['required_if:account_type,guardian', 'nullable', 'string', 'max:40', MeaningfulText::label()],
            'guardian_cnic' => ['required_if:account_type,guardian', 'nullable', 'different:cnic', new \App\Rules\ValidCnic],
            'guardian_phone' => ['required_if:account_type,guardian', 'nullable', 'string', 'max:30', new \App\Rules\ValidPhone],
        ], [
            'patient_name.required_if' => "The patient's (child's) full name is required for a guardian account.",
            'guardian_name.required_if' => "The guardian's full name is required.",
            'guardian_relationship.required_if' => 'Please state your relationship to the patient.',
            'guardian_cnic.required_if' => "The guardian's CNIC is required.",
            'guardian_cnic.different' => "The guardian's CNIC and the patient's cannot be the same.",
            'guardian_phone.required_if' => "The guardian's phone number is required.",
        ]);

        $accountType = $data['account_type'] ?? 'personal';

        $dobDate = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $data['dob'])->startOfDay();
        $age = (int) $dobDate->diffInYears(\Illuminate\Support\Carbon::today());

        // A PERSONAL recipient account holder must be an adult (≥18). A child
        // patient must be registered through a Parent/Guardian account instead.
        if ($accountType === 'personal' && $age < 18) {
            return response()->json([
                'message' => 'A personal account holder must be at least 18 years old. To register a child, use a Parent/Guardian account.',
            ], 422);
        }

        // Auto-calculate survival estimate (basic formula based on urgency and comorbidity)
        $urgency = (float) ($data['urgency_score'] ?? 5);
        $comorb = (float) ($data['comorbidity'] ?? 3);
        $survivalPct = max(20, min(95, 100 - ($urgency * 5) - ($comorb * 3)));
        $survivalEstimate = round($survivalPct).'%';

        $user->update([
            'phone' => $data['phone'],
            'preferred_hospital_id' => $data['preferred_hospital_id'],
            'status' => 'submitted',
            'registration_complete' => true,
        ]);

        ClinicalProfile::updateOrCreate(['user_id' => $user->id], [
            'cnic' => $data['cnic'], 'dob' => $data['dob'], 'gender' => $data['gender'], 'age' => $age,
            'medical_history' => $data['medical_history'] ?? null,
            'current_medications' => $data['current_medications'] ?? null,
            'address' => $data['address'],
            'emergency_contact_name' => $data['emergency_contact_name'] ?? null,
            'emergency_contact_phone' => $data['emergency_contact_phone'] ?? null,
            'emergency_contact_relation' => $data['emergency_contact_relation'] ?? null,
        ]);

        RecipientProfile::updateOrCreate(['user_id' => $user->id], [
            'blood_type' => $data['blood_type'],
            'organ_needed' => $data['organ_needed'],
            'diagnosis' => $data['diagnosis'] ?? null,
            'urgency_score' => $urgency,
            'comorbidity' => $comorb,
            'survival_estimate' => $survivalEstimate,
            'treating_doctor' => $data['treating_doctor'] ?? null,
            'current_hospital' => $data['current_hospital'] ?? null,
            'verification_status' => 'submitted',
            'case_status' => 'submitted',
            'submission_date' => now(),
            'account_type' => $accountType,
            'patient_name' => $accountType === 'guardian' ? ($data['patient_name'] ?? null) : null,
            'guardian_name' => $accountType === 'guardian' ? ($data['guardian_name'] ?? null) : null,
            'guardian_relationship' => $accountType === 'guardian' ? ($data['guardian_relationship'] ?? null) : null,
            'guardian_cnic' => $accountType === 'guardian' ? ($data['guardian_cnic'] ?? null) : null,
            'guardian_phone' => $accountType === 'guardian' ? ($data['guardian_phone'] ?? null) : null,
        ]);

        ActivityLogger::logActivity('recipient_submitted', 'Recipient submitted case', $user->name.' submitted recipient registration', [
            'user_id' => $user->id, 'actor_id' => $user->id, 'scope_hospital_id' => $data['preferred_hospital_id'],
        ]);
        Notification::create([
            'user_id' => $data['preferred_hospital_id'], 'type' => 'new_case',
            'title' => 'New Recipient Case', 'message' => $user->name.' submitted a recipient registration for review.',
            'data' => ['recipient_id' => $user->id, 'organ_needed' => $data['organ_needed']],
        ]);

        return response()->json([
            'message' => 'Recipient registration submitted.',
            'survival_estimate' => $survivalEstimate,
            'user' => app(AuthController::class)->userResource($user->fresh()->load(['recipientProfile', 'clinicalProfile'])),
        ]);
    }

    /**
     * PATCH /api/recipients/{recipient}/case — the Recipients page case editor.
     *
     * This used to go through the generic profile update, which accepts none of
     * these fields, so the editor reported success and saved nothing. Urgency
     * and comorbidity feed the allocation ranking, so who may edit is the same
     * as who may review the case, and every change is recorded with old and new
     * values.
     */
    public function updateCase(Request $request, User $recipient): JsonResponse
    {
        if ($recipient->role !== 'recipient') return response()->json(['message' => 'Not a recipient.'], 422);

        if ($denied = CaseScope::denyReview($request->user(), $recipient)) {
            return response()->json(['message' => $denied], 403);
        }

        $data = $request->validate([
            'organ_needed'    => ['required', 'string', Rule::in(array_keys(config('governance.cold_ischemia_minutes')))],
            'blood_type'      => ['nullable', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'diagnosis'       => ['required', 'string', 'min:3', 'max:500', MeaningfulText::label()],
            'age'             => ['required', 'integer', 'min:0', 'max:120'],
            'urgency_score'   => ['required', 'numeric', 'min:1', 'max:10'],
            'comorbidity'     => ['required', 'numeric', 'min:0', 'max:10'],
            'lab_values'      => ['nullable', 'string', 'max:1000', MeaningfulText::freeText()],
            'clinical_notes'  => ['nullable', 'string', 'max:2000', MeaningfulText::freeText()],
        ], [
            'organ_needed.in' => 'Please choose an organ from the list.',
        ], [
            'urgency_score' => 'urgency score',
            'comorbidity'   => 'comorbidity score',
            'lab_values'    => 'lab values',
            'clinical_notes' => 'clinical notes',
        ]);

        $recipient->loadMissing(['recipientProfile', 'clinicalProfile']);
        $profile  = $recipient->recipientProfile ?? $recipient->recipientProfile()->create([]);
        $clinical = $recipient->clinicalProfile;

        // Allocation computes age from the date of birth. A typed age that
        // disagrees with it would show one number here and rank on another, so
        // with a date of birth on file the age follows it.
        if ($clinical?->dob) {
            $fromDob = (int) abs(now()->diffInYears($clinical->dob));
            if ((int) $data['age'] !== $fromDob && (int) $data['age'] !== (int) $clinical->age) {
                return response()->json([
                    'message' => "Age is worked out from the date of birth on file ({$clinical->dob->format('j M Y')}), which gives {$fromDob}. Correct the date of birth to change it.",
                    'errors'  => ['age' => ["Age follows the date of birth on file ({$fromDob})."]],
                ], 422);
            }
            $data['age'] = $fromDob;
        }

        $new = [
            'organ_needed'      => strtolower($data['organ_needed']),
            'blood_type'        => $data['blood_type'] ?? $profile->blood_type,
            'diagnosis'         => trim($data['diagnosis']),
            'urgency_score'     => (float) $data['urgency_score'],
            'comorbidity'       => (float) $data['comorbidity'],
            'lab_values'        => isset($data['lab_values']) ? trim($data['lab_values']) : null,
            'clinical_notes'    => isset($data['clinical_notes']) ? trim($data['clinical_notes']) : null,
            'survival_estimate' => (string) self::survivalEstimate((int) $data['age'], (float) $data['urgency_score'], (float) $data['comorbidity']),
        ];

        $changes = [];
        foreach ($new as $field => $value) {
            $old = $profile->{$field};
            $same = is_float($value) ? abs((float) $old - $value) < 0.001 : (string) $old === (string) $value;
            if (!$same) $changes[$field] = ['old' => $old, 'new' => $value];
        }
        if ($clinical && (int) $clinical->age !== (int) $data['age']) {
            $changes['age'] = ['old' => $clinical->age, 'new' => (int) $data['age']];
        }

        if ($changes) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($profile, $clinical, $new, $data, $request, $recipient) {
                $profile->update($new + ['case_updated_at' => now(), 'case_updated_by' => $request->user()->id]);
                if ($clinical) {
                    $clinical->update(['age' => (int) $data['age']]);
                } else {
                    ClinicalProfile::create(['user_id' => $recipient->id, 'age' => (int) $data['age']]);
                }
            });

            \App\Support\DataCache::bump();
            // Notes are summarised rather than copied into the audit trail.
            $summary = collect($changes)->map(function ($c, $field) {
                $label = str_replace('_', ' ', $field);
                return in_array($field, ['lab_values', 'clinical_notes', 'diagnosis'], true)
                    ? "{$label} updated"
                    : "{$label}: " . ($c['old'] ?? '—') . ' → ' . $c['new'];
            })->implode('; ');

            ActivityLogger::logActivity('recipient_case_updated', 'Recipient case updated', "{$recipient->name}: {$summary}", [
                'user_id'  => $recipient->id,
                'actor_id' => $request->user()->id,
                'metadata' => ['changes' => collect($changes)->map(fn ($c, $f) => in_array($f, ['lab_values', 'clinical_notes'], true) ? ['changed' => true] : $c)->all()],
            ]);
        }

        return response()->json([
            'message' => $changes ? 'Recipient case updated.' : 'No changes to save.',
            'changed' => array_keys($changes),
            'user'    => app(AuthController::class)->userResource($recipient->fresh()->load(['recipientProfile', 'clinicalProfile'])),
        ]);
    }

    /**
     * Rule-based survival estimate, in percent. Same formula as the preview in
     * the case editor (calculateSurvivalEstimate in src/utils/auth.js).
     */
    public static function survivalEstimate(int $age, float $urgency, float $comorbidity): int
    {
        $base = 80;
        $base += match (true) {
            $age < 18 => 10, $age < 30 => 8, $age < 45 => 5, $age < 60 => 0, $age < 70 => -8, default => -15,
        };
        $base += match (true) {
            $urgency <= 3 => 5, $urgency <= 5 => 0, $urgency <= 7 => -5, $urgency <= 9 => -12, default => -20,
        };
        $base += match (true) {
            $comorbidity <= 2 => 5, $comorbidity <= 4 => 0, $comorbidity <= 6 => -8, $comorbidity <= 8 => -15, default => -22,
        };
        return max(10, min(95, $base));
    }

    /** POST /api/recipients/{recipient}/verify (hospital/admin) */
    public function verify(Request $request, User $recipient): JsonResponse
    {
        if ($recipient->role !== 'recipient') return response()->json(['message' => 'Not a recipient.'], 422);

        // Same gap as DonorController::verify - unguarded clinical approval.
        if ($denied = CaseScope::denyReview($request->user(), $recipient)) {
            return response()->json(['message' => $denied], 403);
        }

        if ($recipient->banned || $recipient->is_deleted) {
            return response()->json(['message' => 'This account is banned or deleted. Lift that before reviewing the case.'], 422);
        }
        if ($recipient->status === 'registered') {
            return response()->json(['message' => 'This person has not submitted their registration yet.'], 422);
        }

        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject', 'request_info'])],
            'notes' => ['nullable', 'string', 'max:2000', MeaningfulText::freeText()],
        ]);

        $done = ['approve' => 'approved', 'reject' => 'rejected', 'request_info' => 'sent back for more information'][$data['action']];
        $statusMap = ['approve' => 'approved', 'reject' => 'rejected', 'request_info' => 'info_requested'];
        $verificationMap = ['approve' => 'approved', 'reject' => 'rejected', 'request_info' => 'under_review'];

        $recipient->update(['status' => $statusMap[$data['action']]]);
        $profileUpdate = [
            'verification_status' => $verificationMap[$data['action']],
            'case_status' => $data['action'] === 'approve' ? 'approved' : ($data['action'] === 'reject' ? 'rejected' : 'submitted'),
        ];
        if ($data['action'] === 'reject') {
            $profileUpdate['rejected_by'] = $request->user()->id;
            $profileUpdate['rejection_reason'] = $data['notes'] ?? null;
            $profileUpdate['rejected_at'] = now();
        } elseif ($data['action'] === 'approve') {
            $profileUpdate['rejected_by'] = null;
            $profileUpdate['rejection_reason'] = null;
            $profileUpdate['rejected_at'] = null;
        }
        $recipient->recipientProfile()->update($profileUpdate);

        Notification::create([
            'user_id' => $recipient->id, 'type' => 'case_'.$data['action'],
            'title' => $data['action'] === 'request_info' ? 'Your hospital needs more information' : 'Recipient case '.$done,
            'message' => $data['notes'] ?? 'Your case status has been updated.',
        ]);
        ActivityLogger::logActivity('recipient_'.$data['action'].'d', 'Recipient '.$done, $recipient->name, [
            'user_id' => $recipient->id, 'actor_id' => $request->user()->id,
            'scope_hospital_id' => $recipient->preferred_hospital_id,
            // Shown to the patient on their case timeline (never the reviewer's name).
            'metadata' => ['notes' => $data['notes'] ?? null],
        ]);

        \App\Support\DataCache::bump();

        return response()->json(['message' => 'Recipient case '.$done.'.']);
    }
}

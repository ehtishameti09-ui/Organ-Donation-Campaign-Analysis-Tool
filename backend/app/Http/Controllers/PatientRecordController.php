<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\AuthController;
use App\Models\ClinicalProfile;
use App\Models\DonorProfile;
use App\Models\Notification;
use App\Models\RecipientProfile;
use App\Models\User;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;
use App\Services\ActivityLogger;
use App\Support\CaseScope;
use App\Support\EmailDomainPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Patients entered by the hospital's own staff (the data entry workspace).
 *
 * That page used to call the public sign-up: it signed the operator out and into
 * the new patient's account, gave every patient the same password, and lost the
 * blood type, organ and diagnosis on the way. A record made here belongs to the
 * operator's hospital, waits for a doctor's review like any other, and has no
 * password: the patient sets one with "Forgot password".
 */
class PatientRecordController extends Controller
{
    private const EDITORS = ['hospital', 'admin', 'doctor', 'data_entry'];

    /** What matching is decided on. Changing it after approval is a clinical act. */
    private const MATCHING = ['blood_type', 'pledged_organs', 'donation_type', 'organ_needed'];

    /** POST /api/patient-records */
    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        $hospitalId = CaseScope::hospitalIdFor($actor);
        if (!$hospitalId || !in_array($actor->role, self::EDITORS, true)) {
            return response()->json(['message' => 'Only hospital staff can add patient records.'], 403);
        }

        $role = $request->input('role');
        $data = $this->validated($request, $role, null);
        if ($error = $this->ageError($role, $data)) return $error;

        $user = DB::transaction(function () use ($data, $role, $hospitalId) {
            $user = User::create([
                'name' => $data['name'],
                // An address that can never receive mail, for people without one.
                'email' => $data['email'] ?? 'patient-'.Str::lower(Str::random(16)).'@odcat.local',
                'password' => null,
                'phone' => $data['phone'] ?? null,
                'role' => $role,
                'status' => 'submitted',
                'registration_complete' => true,
                'email_verified_at' => now(),
                'preferred_hospital_id' => $hospitalId,
                'two_factor_enabled' => false,
            ]);
            $user->update(['unique_id' => ($role === 'donor' ? 'DON' : 'REC').'-'.date('Y').'-'.str_pad($user->id, 4, '0', STR_PAD_LEFT)]);
            $user->assignRole($role);
            $this->saveProfiles($user, $data, [
                'verification_status' => 'submitted', 'case_status' => 'submitted', 'submission_date' => now(),
            ]);

            return $user;
        });

        ActivityLogger::logActivity($role.'_submitted', ucfirst($role).' record added', "{$actor->name} added {$user->name}", [
            'user_id' => $user->id, 'actor_id' => $actor->id, 'scope_hospital_id' => $hospitalId,
        ]);
        ActivityLogger::logAction($user->id, 'patient_record_created', "Added by {$actor->name} ({$actor->role})", [], $actor->id);
        if ($actor->id !== $hospitalId) {
            Notification::create([
                'user_id' => $hospitalId, 'type' => 'new_case', 'title' => 'New '.ucfirst($role).' Case',
                'message' => "{$actor->name} added {$user->name} for review.", 'data' => [$role.'_id' => $user->id],
            ]);
        }

        return response()->json(['message' => ucfirst($role).' record added.', 'user' => $this->present($user)], 201);
    }

    /** PATCH /api/patient-records/{patient} */
    public function update(Request $request, User $patient): JsonResponse
    {
        $actor = $request->user();
        if (!in_array($patient->role, ['donor', 'recipient'], true)) {
            return response()->json(['message' => 'Not a patient record.'], 422);
        }
        if (!in_array($actor->role, self::EDITORS, true)) {
            return response()->json(['message' => 'Your role cannot edit patient records.'], 403);
        }
        if ($denied = CaseScope::denyRead($actor, $patient)) return response()->json(['message' => $denied], 403);
        if ($patient->banned || $patient->is_deleted) {
            return response()->json(['message' => 'This account is banned or deleted. Lift that first.'], 422);
        }

        $patient->loadMissing(['donorProfile', 'recipientProfile', 'clinicalProfile']);
        $data = $this->validated($request, $patient->role, $patient);
        $data += ['dob' => $patient->clinicalProfile?->dob?->toDateString()];
        if ($error = $this->ageError($patient->role, $data)) return $error;

        $profile = $patient->role === 'donor' ? $patient->donorProfile : $patient->recipientProfile;
        $changed = array_values(array_filter(self::MATCHING, fn ($f) => array_key_exists($f, $data)
            && json_encode($this->plain($data[$f])) !== json_encode($this->plain($profile?->{$f}))));

        if ($changed && $patient->status === 'approved' && $actor->role === 'data_entry') {
            return response()->json([
                'message' => 'This case is approved, so its blood type and organ can only be changed by a doctor or the hospital.',
            ], 422);
        }

        \App\Support\DataCache::bump();
        $before = array_map(fn ($f) => $profile?->{$f}, array_combine($changed, $changed));
        DB::transaction(function () use ($patient, $data) {
            $patient->update(array_intersect_key($data, array_flip(['name', 'phone'])));
            $this->saveProfiles($patient, $data);
        });

        ActivityLogger::logActivity('patient_record_updated', 'Patient record updated', "{$actor->name} updated {$patient->name}", [
            'user_id' => $patient->id, 'actor_id' => $actor->id, 'scope_hospital_id' => $patient->preferred_hospital_id,
            'metadata' => ['matching_changes' => collect($changed)->mapWithKeys(fn ($f) => [$f => ['old' => $before[$f], 'new' => $data[$f]]])->all()],
        ]);

        return response()->json(['message' => 'Record updated.', 'user' => $this->present($patient->fresh())]);
    }

    private function validated(Request $request, ?string $role, ?User $patient): array
    {
        $lower = fn ($v) => is_string($v) ? strtolower(trim($v)) : $v;
        $request->merge(array_filter([
            'pledged_organs' => is_array($request->input('pledged_organs')) ? array_map($lower, $request->input('pledged_organs')) : null,
            'organ_needed'   => $lower($request->input('organ_needed')),
            'gender'         => is_string($request->input('gender')) ? ucfirst(strtolower($request->input('gender'))) : null,
        ], fn ($v) => $v !== null && $v !== ''));

        // Untouched text passes: some stored values are older than these rules.
        $clinical = $patient?->clinicalProfile;
        $text = fn (string $field, ?string $current, $rule) =>
            $patient && trim((string) $request->input($field)) === trim((string) $current) ? [] : [$rule];
        $required = $patient ? 'sometimes' : 'required';

        return $request->validate([
            'role'            => $patient ? ['prohibited'] : ['required', Rule::in(['donor', 'recipient'])],
            'name'            => [$required, 'string', 'min:2', 'max:60', ...$text('name', $patient?->name, new PersonName)],
            'email'           => $patient ? ['prohibited'] : ['nullable', 'email:rfc,strict', 'max:191', Rule::unique('users', 'email'),
                fn ($a, $v, $fail) => EmailDomainPolicy::isAcceptable($v) ? null : $fail('That email domain looks like a typo of a recognized provider.')],
            'phone'           => ['sometimes', 'nullable', 'string', 'max:30', ...$text('phone', $patient?->phone, new \App\Rules\ValidPhone)],
            'dob'             => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after:1900-01-01'],
            'age'             => ['sometimes', 'nullable', 'integer', 'min:0', 'max:120'],
            'gender'          => ['sometimes', 'nullable', Rule::in(['Male', 'Female', 'Other'])],
            'address'         => ['sometimes', 'nullable', 'string', 'max:500', ...$text('address', $clinical?->address, MeaningfulText::freeText())],
            'medical_history' => ['sometimes', 'nullable', 'string', 'max:5000', ...$text('medical_history', $clinical?->medical_history, MeaningfulText::freeText())],
            'blood_type'      => [$required, Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
        ] + ($role === 'donor' ? [
            'pledged_organs'   => [$required, 'array', 'min:1'],
            'pledged_organs.*' => ['string', 'distinct', Rule::in(MyCaseController::PLEDGEABLE)],
        ] : [
            'organ_needed' => [$required, 'string', Rule::in(array_keys(config('governance.cold_ischemia_minutes')))],
            'diagnosis'    => ['sometimes', 'nullable', 'string', 'max:500', ...$text('diagnosis', $patient?->recipientProfile?->diagnosis, MeaningfulText::label())],
        ]), [
            'organ_needed.required'   => 'Please choose the organ needed.',
            'pledged_organs.required' => 'Please choose at least one organ.',
            'pledged_organs.min'      => 'Please choose at least one organ.',
            'blood_type.required'     => 'Please choose the blood type.',
        ]);
    }

    /** Donors are adults; and the age follows the date of birth when there is one. */
    private function ageError(string $role, array &$data): ?JsonResponse
    {
        if (!empty($data['dob'])) {
            $data['age'] = (int) Carbon::parse($data['dob'])->diffInYears(Carbon::today());
        }
        if ($role === 'donor' && isset($data['age']) && $data['age'] < 18) {
            return response()->json(['message' => 'Donor must be at least 18 years old.'], 422);
        }

        return null;
    }

    private function saveProfiles(User $user, array $data, array $case = []): void
    {
        $clinical = array_intersect_key($data, array_flip(['dob', 'age', 'gender', 'address', 'medical_history']));
        ClinicalProfile::updateOrCreate(['user_id' => $user->id], $clinical);

        $isDonor = $user->role === 'donor';
        $fields = array_intersect_key($data, array_flip($isDonor ? ['blood_type', 'pledged_organs'] : ['blood_type', 'organ_needed', 'diagnosis']));
        $model = $isDonor ? DonorProfile::class : RecipientProfile::class;
        $model::updateOrCreate(['user_id' => $user->id], $fields + $case);
    }

    private function plain($value)
    {
        if (!is_array($value)) return strtolower((string) $value);
        $value = array_map('strtolower', $value);
        sort($value);

        return $value;
    }

    private function present(User $user): array
    {
        return app(AuthController::class)->userResource($user->load(['donorProfile', 'recipientProfile', 'clinicalProfile']));
    }
}

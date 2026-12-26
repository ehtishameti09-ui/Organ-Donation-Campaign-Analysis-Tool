<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\AuthController;
use App\Models\DonorProfile;
use App\Models\ClinicalProfile;
use App\Models\ConsentForm;
use App\Models\Notification;
use App\Models\User;
use App\Support\CaseScope;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;

class DonorController extends Controller
{
    /** GET /api/donors */
    public function index(Request $request): JsonResponse
    {
        $authUser = $request->user();
        $query = User::where('role', 'donor')->with(array_merge(
            ['donorProfile', 'recipientProfile', 'hospitalProfile', 'clinicalProfile', 'documents'],
            AuthController::LIST_RELATIONS,
        ));

        CaseScope::scopePatientList($query, $authUser);

        if ($status = $request->query('status')) $query->where('status', $status);
        if ($blood = $request->query('blood_type')) {
            $query->whereHas('donorProfile', fn ($q) => $q->where('blood_type', $blood));
        }

        $donors = $query->orderByDesc('created_at')->paginate(self::perPage($request));
        $resource = app(AuthController::class); // one instance: it remembers hospitals it has looked up
        $donors->getCollection()->transform(fn ($u) => $resource->userResource($u));
        return response()->json($donors);
    }

    /** POST /api/me/donor/complete-registration */
    public function completeRegistration(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->role !== 'donor') {
            return response()->json(['message' => 'Only donor accounts can complete donor registration.'], 403);
        }

        // An approved case is changed from the dashboard and by the hospital.
        // Registering again would put a listed patient back to "under review" and
        // rewrite the details a match in progress was made on.
        if ($user->status === 'approved') {
            return response()->json(['message' => 'Your registration is already approved. Changes are made from your dashboard or by your hospital.'], 422);
        }

        if (is_array($request->input('pledged_organs'))) {
            $request->merge(['pledged_organs' => array_map(fn ($o) => is_string($o) ? strtolower(trim($o)) : $o, $request->input('pledged_organs'))]);
        }
        $data = $request->validate([
            'cnic' => ['required', new \App\Rules\ValidCnic],
            'dob' => ['required', 'date_format:Y-m-d', 'before:today', 'after:1900-01-01'],
            'gender' => ['required', Rule::in(['Male', 'Female', 'Other'])],
            'blood_type' => ['required', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'phone' => ['required', 'string', 'max:30', new \App\Rules\ValidPhone],
            'address' => ['required', 'string', 'max:500', MeaningfulText::freeText()],
            'pledged_organs' => ['required', 'array', 'min:1'],
            'pledged_organs.*' => ['string', 'distinct', Rule::in(MyCaseController::PLEDGEABLE)],
            'donation_type' => ['required', Rule::in(['deceased', 'living', 'both'])],
            'family_informed' => ['required', 'boolean'],
            'next_of_kin' => ['nullable', 'string', 'max:191', new PersonName],
            'medical_history' => ['nullable', 'string', 'max:5000', MeaningfulText::freeText()],
            'current_medications' => ['nullable', 'string', 'max:2000', MeaningfulText::freeText()],
            'emergency_contact_name' => ['nullable', 'string', 'max:191', new PersonName],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30', new \App\Rules\ValidPhone],
            'emergency_contact_relation' => ['nullable', 'string', 'max:50', MeaningfulText::label()],
            'preferred_hospital_id' => ['required', 'integer', Rule::exists('users', 'id')->where('role', 'hospital')->where('status', 'approved')],
        ]);

        if ($data['donation_type'] === 'living' && array_diff($data['pledged_organs'], MyCaseController::LIVING_DONATABLE)) {
            return response()->json([
                'message' => 'A living donor can give a kidney, part of the liver, or bone marrow. Choose "both" to also give other organs after death.',
            ], 422);
        }

        // Use date-only comparison (today() at midnight) to avoid timezone/time-of-day edge cases
        $dobDate = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $data['dob'])->startOfDay();
        $age = (int) $dobDate->diffInYears(\Illuminate\Support\Carbon::today());
        if ($age < 18) {
            return response()->json(['message' => 'Donor must be at least 18 years old. Please check your date of birth.'], 422);
        }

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

        DonorProfile::updateOrCreate(['user_id' => $user->id], [
            'blood_type' => $data['blood_type'],
            'pledged_organs' => $data['pledged_organs'],
            'donation_type' => $data['donation_type'],
            'family_informed' => $data['family_informed'],
            'next_of_kin' => $data['next_of_kin'] ?? null,
            'verification_status' => 'submitted',
            'case_status' => 'submitted',
            'submission_date' => now(),
        ]);

        ActivityLogger::logActivity('donor_submitted', 'Donor submitted case', $user->name.' submitted donor registration', [
            'user_id' => $user->id, 'actor_id' => $user->id, 'scope_hospital_id' => $data['preferred_hospital_id'],
        ]);
        Notification::create([
            'user_id' => $data['preferred_hospital_id'], 'type' => 'new_case',
            'title' => 'New Donor Case', 'message' => $user->name.' submitted a new donor registration for review.',
            'data' => ['donor_id' => $user->id],
        ]);

        return response()->json([
            'message' => 'Donor registration submitted for review.',
            'user' => app(AuthController::class)->userResource($user->fresh()->load(['donorProfile', 'clinicalProfile', 'documents'])),
        ]);
    }

    /** POST /api/donors/{donor}/verify (hospital/admin) */
    public function verify(Request $request, User $donor): JsonResponse
    {
        if ($donor->role !== 'donor') return response()->json(['message' => 'Not a donor.'], 422);

        // This endpoint sat behind `auth` alone - no role middleware, no check
        // here - so ANY authenticated account could approve ANY donor straight
        // into the allocation pool. Verified exploitable from a recipient
        // account before this was added.
        if ($denied = CaseScope::denyReview($request->user(), $donor)) {
            return response()->json(['message' => $denied], 403);
        }

        if ($donor->banned || $donor->is_deleted) {
            return response()->json(['message' => 'This account is banned or deleted. Lift that before reviewing the case.'], 422);
        }
        if ($donor->status === 'registered') {
            return response()->json(['message' => 'This person has not submitted their registration yet.'], 422);
        }

        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject', 'request_info'])],
            'notes' => ['nullable', 'string', 'max:2000', MeaningfulText::freeText()],
        ]);

        $done = ['approve' => 'approved', 'reject' => 'rejected', 'request_info' => 'sent back for more information'][$data['action']];
        $statusMap = ['approve' => 'approved', 'reject' => 'rejected', 'request_info' => 'info_requested'];
        $verificationMap = ['approve' => 'approved', 'reject' => 'rejected', 'request_info' => 'under_review'];

        $donor->update(['status' => $statusMap[$data['action']]]);
        $profileUpdate = [
            'verification_status' => $verificationMap[$data['action']],
            'case_status' => $data['action'] === 'approve' ? 'approved' : ($data['action'] === 'reject' ? 'rejected' : 'submitted'),
        ];
        if ($data['action'] === 'reject') {
            // Record who rejected so an appeal is routed to a DIFFERENT admin.
            $profileUpdate['rejected_by'] = $request->user()->id;
            $profileUpdate['rejection_reason'] = $data['notes'] ?? null;
            $profileUpdate['rejected_at'] = now();
        } elseif ($data['action'] === 'approve') {
            $profileUpdate['rejected_by'] = null;
            $profileUpdate['rejection_reason'] = null;
            $profileUpdate['rejected_at'] = null;
        }
        $donor->donorProfile()->update($profileUpdate);

        Notification::create([
            'user_id' => $donor->id, 'type' => 'case_'.$data['action'],
            'title' => $data['action'] === 'request_info' ? 'Your hospital needs more information' : 'Donor case '.$done,
            'message' => $data['notes'] ?? 'Your case status has been updated.',
        ]);
        ActivityLogger::logActivity('donor_'.$data['action'].'d', 'Donor '.$done, $donor->name, [
            'user_id' => $donor->id, 'actor_id' => $request->user()->id,
            'scope_hospital_id' => $donor->preferred_hospital_id,
            // Shown to the patient on their case timeline (never the reviewer's name).
            'metadata' => ['notes' => $data['notes'] ?? null],
        ]);

        \App\Support\DataCache::bump();

        return response()->json(['message' => 'Donor case '.$done.'.']);
    }

    /** POST /api/me/consent — sign consent form */
    public function signConsent(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!in_array($user->role, ['donor', 'recipient'], true)) {
            return response()->json(['message' => 'Only donors and recipients sign this form.'], 403);
        }
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:191', new PersonName],
            'cnic' => ['required', new \App\Rules\ValidCnic],
            'signature' => ['required', 'string', 'max:191', new PersonName],
            'free_will_declared' => ['required', 'accepted'],
        ]);

        ConsentForm::updateOrCreate(['user_id' => $user->id], [
            'user_type' => $user->role === 'donor' ? 'donor' : 'recipient',
            'full_name' => $data['full_name'],
            'cnic' => $data['cnic'],
            'signature' => $data['signature'],
            'free_will_declared' => true,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string)$request->userAgent(), 0, 255),
            'submitted_at' => now(),
        ]);

        if ($user->role === 'donor') {
            $user->donorProfile()->update(['consent_signed' => true, 'consent_date' => now()]);
        } else {
            $user->recipientProfile()->update(['consent_signed' => true, 'consent_date' => now()]);
        }

        return response()->json(['message' => 'Consent recorded.']);
    }
}

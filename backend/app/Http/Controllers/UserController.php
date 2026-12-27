<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\AuthController;
use App\Models\ClinicalProfile;
use App\Models\DonorProfile;
use App\Models\Notification;
use App\Models\RecipientProfile;
use App\Models\User;
use App\Rules\StrongPassword;
use App\Services\ActivityLogger;
use App\Support\AccountStatus;
use App\Support\CaseScope;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;

class UserController extends Controller
{
    /** GET /api/users — list users (scoped by role) */
    public function index(Request $request): JsonResponse
    {
        $authUser = $request->user();
        $query = User::query()->with(array_merge(
            ['hospitalProfile', 'donorProfile', 'recipientProfile', 'clinicalProfile'],
            AuthController::LIST_RELATIONS,
        ));

        // Role-based scoping, matching CaseScope: a hospital and its linked
        // staff (admin, doctor, data entry, auditor) see that hospital's
        // people; the super admin sees hospitals and staff but never patient
        // records; everyone else sees only themselves.
        $hospitalId = \App\Support\CaseScope::hospitalIdFor($authUser);
        if ($hospitalId !== null) {
            $query->where(function ($q) use ($hospitalId) {
                $q->where('preferred_hospital_id', $hospitalId)
                  ->orWhere('linked_hospital_id', $hospitalId);
            });
        } elseif ($authUser->isSuperAdmin()) {
            if ($request->boolean('hospitals_only', false) || !$request->filled('role')) {
                $query->where('role', 'hospital');
            }
            $query->whereNotIn('role', ['donor', 'recipient']);
        } else {
            $query->whereKey($authUser->id);
        }

        // Filters
        if ($role = $request->query('role')) {
            $query->where('role', $role);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('unique_id', 'like', "%{$search}%");
                // Early records have no stored ID; see User::patientCode().
                if (preg_match('/^(DON|REC)-2026-(\d{4,})$/i', trim($search), $m)) {
                    $role = strtoupper($m[1]) === 'DON' ? 'donor' : 'recipient';
                    $q->orWhere(fn ($w) => $w->whereNull('unique_id')->where('role', $role)->whereKey((int) $m[2]));
                }
            });
        }

        $users = $query->orderByDesc('created_at')->paginate(self::perPage($request));
        $resource = app(AuthController::class);
        $users->getCollection()->transform(fn ($u) => $resource->userResource($u));
        return response()->json($users);
    }

    /** POST /api/users/admin — create an unlinked admin (super admin only).
     *  Hospital-linked admins can ONLY be created via the admin-request approval flow. */
    public function createAdmin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', new PersonName],
            'email' => ['required', ...\App\Rules\EmailAddress::rules(), Rule::unique('users', 'email')],
            'password' => ['required', new StrongPassword],
            'phone' => ['nullable', 'string', 'max:30', new \App\Rules\ValidPhone],
            'linked_hospital_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        // Minting administrators is a governance action, not an operational one.
        // A hospital-linked admin creating further admins sidesteps the whole
        // AdminRequest -> super admin approval workflow this system is built on,
        // so it is restricted to the super admin and to general (unlinked) admins.
        $actor = $request->user();
        if ($actor->role === 'admin' && !empty($actor->linked_hospital_id)) {
            return response()->json([
                'message' => 'Hospital-linked admins cannot create admin accounts. Submit an admin request for the super admin to review.',
            ], 403);
        }

        // Bias prevention: super_admin cannot unilaterally create hospital-linked admins.
        // Those must come through the admin-request approval flow initiated by the hospital itself.
        if (!empty($data['linked_hospital_id'])) {
            return response()->json([
                'message' => 'Hospital-linked admin accounts can only be created by approving an admin request submitted by that hospital. Use the Admin Requests page.',
            ], 403);
        }

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'phone' => $data['phone'] ?? null,
            'role' => 'admin',
            'status' => 'approved',
            'email_verified_at' => now(),
            'registration_complete' => true,
            'linked_hospital_id' => null,
            // Email 2FA off by default; user can opt in from Account Settings.
            'two_factor_enabled' => false,
        ]);
        $user->assignRole('admin');

        ActivityLogger::logActivity('admin_added', 'Admin added', $user->name.' was added as admin', [
            'user_id' => $user->id, 'actor_id' => $request->user()->id,
        ]);
        ActivityLogger::logAction($user->id, 'admin_created', 'New admin account created');

        return response()->json([
            'message' => 'Admin created.',
            'user' => app(AuthController::class)->userResource($user),
        ], 201);
    }

    /** POST /api/users/create-employee — hospital + linked admin can create employees (doctor/data_entry/auditor) directly.
     *  Every action is logged immutably with actor, target, hospital scope, and timestamp. */
    public function createEmployee(Request $request): JsonResponse
    {
        $actor = $request->user();

        // Permission gate: only hospital users + admins linked to a hospital can create employees
        $allowedRoles = ['hospital', 'admin'];
        if (!in_array($actor->role, $allowedRoles, true)) {
            return response()->json(['message' => 'Only hospital admins can create employees.'], 403);
        }
        if ($actor->role === 'admin' && empty($actor->linked_hospital_id)) {
            return response()->json(['message' => 'Only hospital-linked admins can create employees.'], 403);
        }

        // Resolve the hospital scope
        $hospitalId = $actor->role === 'hospital' ? $actor->id : (int) $actor->linked_hospital_id;

        $data = $request->validate([
            'name'           => ['required', 'string', 'max:60', new PersonName],
            'email'          => ['required', ...\App\Rules\EmailAddress::rules(), Rule::unique('users', 'email')],
            'password'       => ['required', new StrongPassword],
            'phone'          => ['nullable', 'string', 'max:30', new \App\Rules\ValidPhone],
            'role'           => ['required', Rule::in(['doctor', 'data_entry', 'auditor'])],
            'department'     => ['nullable', 'string', 'max:100', MeaningfulText::label()],
            'specialization' => ['nullable', 'string', 'max:100', MeaningfulText::label()],
        ]);

        $employee = User::create([
            'name'                  => $data['name'],
            'email'                 => $data['email'],
            'password'              => $data['password'],
            'phone'                 => $data['phone'] ?? null,
            'role'                  => $data['role'],
            'department'            => $data['department'] ?? null,
            'specialization'        => $data['specialization'] ?? null,
            'status'                => 'approved',
            'email_verified_at'     => now(),
            'registration_complete' => true,
            'linked_hospital_id'    => $hospitalId,
            // Email 2FA off by default; user can opt in from Account Settings.
            'two_factor_enabled'    => false,
        ]);
        $employee->assignRole($data['role']);

        // Immutable audit-log entry — actor, target, scope, event, when, all in one row
        ActivityLogger::logActivity(
            'employee_created',
            'Employee added',
            "{$actor->name} added {$employee->name} as {$employee->role}",
            [
                'actor_id'          => $actor->id,
                'user_id'           => $employee->id,        // target
                'scope_hospital_id' => $hospitalId,
                'metadata'          => [
                    'actor_name'   => $actor->name,
                    'actor_role'   => $actor->role,
                    'target_name'  => $employee->name,
                    'target_role'  => $employee->role,
                    'target_email' => $employee->email,
                ],
            ]
        );
        ActivityLogger::logAction($employee->id, 'employee_created', "Created by {$actor->name} ({$actor->role})");

        return response()->json([
            'message' => 'Employee created.',
            'user' => app(AuthController::class)->userResource($employee),
        ], 201);
    }

    /** GET /api/users/{user} */
    public function show(Request $request, User $user): JsonResponse
    {
        if (!$this->canView($request->user(), $user)) {
            return response()->json(['message' => 'You cannot view this user.'], 403);
        }
        $user->load(['hospitalProfile', 'donorProfile', 'recipientProfile', 'clinicalProfile', 'documents', 'consentForm']);
        return response()->json(['user' => app(AuthController::class)->userResource($user)]);
    }

    /** PATCH /api/users/{user} — update user fields */
    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60', ...$this->ifChanged($request, 'name', $user->name, new PersonName)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', ...$this->ifChanged($request, 'phone', $user->phone, new \App\Rules\ValidPhone)],
            // Bans and deletions have their own actions, which record who and why.
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'info_requested', 'registered', 'submitted', 'rejected'])],
            'role' => ['sometimes', Rule::in(['super_admin', 'admin', 'hospital', 'doctor', 'data_entry', 'auditor', 'donor', 'recipient'])],
            'linked_hospital_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'department' => ['sometimes', 'nullable', 'string', 'max:100', ...$this->ifChanged($request, 'department', $user->department, MeaningfulText::label())],
            'specialization' => ['sometimes', 'nullable', 'string', 'max:100', ...$this->ifChanged($request, 'specialization', $user->specialization, MeaningfulText::label())],
            'email_notifications' => ['sometimes', 'boolean'],
            'app_notifications' => ['sometimes', 'boolean'],
            'status_updates' => ['sometimes', 'boolean'],
            'opportunity_alerts' => ['sometimes', 'boolean'],
            'notification_prefs' => ['sometimes', 'array'],
            'notification_prefs.*' => ['sometimes', 'boolean'],

            // Hospital profile fields — accepted as flat keys for convenience
            'hospitalName'        => ['sometimes', 'nullable', 'string', 'max:120', ...$this->ifChanged($request, 'hospitalName', $user->hospitalProfile?->hospital_name, MeaningfulText::label())],
            'registrationNumber'  => ['sometimes', 'nullable', 'string', 'max:50', ...$this->ifChanged($request, 'registrationNumber', $user->hospitalProfile?->registration_number, new \App\Rules\HospitalNumber)],
            'licenseNumber'       => ['sometimes', 'nullable', 'string', 'max:50', ...$this->ifChanged($request, 'licenseNumber', $user->hospitalProfile?->license_number, new \App\Rules\HospitalNumber)],
            'hospitalAddress'     => ['sometimes', 'nullable', 'string', 'max:255', ...$this->ifChanged($request, 'hospitalAddress', $user->hospitalProfile?->hospital_address, MeaningfulText::freeText())],
            'contactPerson'       => ['sometimes', 'nullable', 'string', 'max:120', ...$this->ifChanged($request, 'contactPerson', $user->hospitalProfile?->contact_person, new PersonName)],
            'city'                => ['sometimes', 'nullable', 'string', 'max:80', ...$this->ifChanged($request, 'city', $user->hospitalProfile?->city, MeaningfulText::label())],

            // Or as nested object — both work. The two numbers were missing here,
            // so a hospital that signed up with Google sent them and they were
            // silently dropped.
            'hospital_profile'    => ['sometimes', 'array'],
            'hospital_profile.registration_number' => ['sometimes', 'nullable', 'string', 'min:5', 'max:50', ...$this->ifChanged($request, 'hospital_profile.registration_number', $user->hospitalProfile?->registration_number, new \App\Rules\HospitalNumber)],
            'hospital_profile.license_number'      => ['sometimes', 'nullable', 'string', 'min:5', 'max:50', 'different:hospital_profile.registration_number', ...$this->ifChanged($request, 'hospital_profile.license_number', $user->hospitalProfile?->license_number, new \App\Rules\HospitalNumber)],
            'hospital_profile.hospital_name'    => ['sometimes', 'nullable', 'string', 'max:191', ...$this->ifChanged($request, 'hospital_profile.hospital_name', $user->hospitalProfile?->hospital_name, MeaningfulText::label())],
            'hospital_profile.hospital_address' => ['sometimes', 'nullable', 'string', 'max:500', ...$this->ifChanged($request, 'hospital_profile.hospital_address', $user->hospitalProfile?->hospital_address, MeaningfulText::freeText())],
            'hospital_profile.contact_person'   => ['sometimes', 'nullable', 'string', 'max:191', ...$this->ifChanged($request, 'hospital_profile.contact_person', $user->hospitalProfile?->contact_person, new PersonName)],
            'hospital_profile.city'             => ['sometimes', 'nullable', 'string', 'max:80', ...$this->ifChanged($request, 'hospital_profile.city', $user->hospitalProfile?->city, MeaningfulText::label())],

            // Donor-profile fields — accepted as flat camelCase keys
            'donationConsent'    => ['sometimes', 'boolean'],
            'donationWillingness'=> ['sometimes', 'string', 'max:20', 'regex:/^[A-Za-z _\-]+$/D'],
            'familyNotified'     => ['sometimes', 'boolean'],
            'pledgedOrgans'      => ['sometimes', 'array', 'max:20'],
            'pledgedOrgans.*'    => ['string', 'max:40', 'regex:/^[A-Za-z _\-]+$/D'],
            'donationType'       => ['sometimes', Rule::in(['deceased', 'living', 'both'])],
            'familyInformed'     => ['sometimes', 'boolean'],
            'nextOfKin'          => ['sometimes', 'nullable', 'string', 'max:191', ...$this->ifChanged($request, 'nextOfKin', $user->donorProfile?->next_of_kin, new PersonName)],
            'contactPreference'  => ['sometimes', 'nullable', Rule::in(['phone', 'email'])],
            'availableForUrgent' => ['sometimes', 'boolean'],

            // Recipient-profile fields — accepted as flat camelCase keys
            'organNeeded'        => ['sometimes', 'nullable', 'string', 'max:60', 'regex:/^[A-Za-z _\-]+$/D'],
            'bloodCompatibility' => ['sometimes', 'nullable', 'string', 'max:191', 'regex:/^[ABOabo+\-,\/ ]+$/D'],
            'urgencySelf'        => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10'],
            'waitingListVisibility' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Za-z _\-]+$/D'],
            'travelReady'        => ['sometimes', 'boolean'],
        ]);

        // ---------------------------------------------------------------- authorization
        //
        // This route sits in the plain authenticated group, because every user
        // edits their own profile through it. It previously performed no
        // actor-side check at all, while accepting `role` and
        // `linked_hospital_id` — so any logged-in account could promote itself
        // to super_admin, or edit anybody else's record, with a single PATCH.
        //
        // Two separate rules apply:
        //   1. Role and hospital linkage ARE the privilege model. Only a super
        //      admin may ever change them, on anyone, including themselves.
        //   2. Editing your own profile is fine; editing someone else's needs
        //      the same hospital scoping that ban/delete/restore use.
        $actor = $request->user();

        // Forms send every field back, so an unchanged value is not a change.
        foreach (['role', 'linked_hospital_id'] as $f) {
            if (array_key_exists($f, $data) && (string) $data[$f] === (string) $user->{$f}) unset($data[$f]);
        }

        // A hospital already chooses freely between these three when it adds an
        // employee, so it may also move its own employee between them.
        $staffRoles = ['doctor', 'data_entry', 'auditor'];
        $ownStaffMove = isset($data['role'])
            && in_array($data['role'], $staffRoles, true) && in_array($user->role, $staffRoles, true)
            && in_array($actor->role, ['hospital', 'admin'], true)
            && CaseScope::hospitalIdFor($actor) !== null
            && CaseScope::hospitalIdFor($actor) === (int) $user->linked_hospital_id;

        foreach (['role', 'linked_hospital_id'] as $privilegedField) {
            if ($privilegedField === 'role' && $ownStaffMove) continue;
            if (array_key_exists($privilegedField, $data) && $actor->role !== 'super_admin') {
                return response()->json([
                    'message' => 'Only the super admin can change a user\'s role or hospital assignment.',
                ], 403);
            }
        }

        if ($actor->id !== $user->id) {
            if ($authError = $this->checkUserActionPermission($actor, $user, 'edit')) {
                return response()->json(['message' => $authError], 403);
            }
        }

        // `status` is the case-review workflow state, and it belongs to the
        // reviewing hospital - not to the person being reviewed. Letting a user
        // set it on themselves meant a donor could PATCH status to 'approved'
        // and walk straight into the allocation pool: AllocationController gates
        // donor and recipient eligibility on exactly this column, so a
        // self-approved patient becomes matchable with no clinical verification
        // at all. Verified against the running app before this was added.
        //
        // One self-transition is legitimate and must keep working: a patient
        // resubmitting after the hospital asked for more information, which
        // DonorRecipientWizard does via resubmitCaseInfo() and which sets
        // 'submitted'. That is the only value allowed, and only from a state
        // that has not already been decided.
        if (array_key_exists('status', $data) && $actor->id === $user->id && $actor->role !== 'super_admin') {
            $resubmittableFrom = ['pending', 'info_requested', 'rejected', 'submitted'];

            if ($data['status'] !== 'submitted' || !in_array($user->status, $resubmittableFrom, true)) {
                return response()->json([
                    'message' => 'You cannot set your own account status. Submitting your case for review is the only change you can make here; approval is decided by your hospital.',
                ], 403);
            }
        }

        // Somebody else's status: a clinical decision for a patient, a network
        // decision for a hospital, and meaningless for staff.
        if (array_key_exists('status', $data)) {
            $isPatient = in_array($user->role, ['donor', 'recipient'], true);
            if ($actor->id !== $user->id) {
                $denied = match (true) {
                    $user->banned || $user->is_deleted => 'This account is banned or deleted. Lift that first.',
                    $isPatient => CaseScope::denyReview($actor, $user),
                    $actor->role !== 'super_admin' => 'You cannot change the status of this account.',
                    default => null,
                };
                if ($denied) return response()->json(['message' => $denied], 403);
            }
            // The hospital review list has no "submitted"; a hospital that sends
            // its registration again goes back to waiting for review.
            if ($user->role === 'hospital' && $data['status'] === 'submitted') $data['status'] = 'pending';

            if ($isPatient && in_array($data['status'], ['approved', 'rejected', 'submitted', 'info_requested'], true)) {
                $case = $data['status'] === 'info_requested' ? 'submitted' : $data['status'];
                $profile = $user->role === 'donor' ? $user->donorProfile() : $user->recipientProfile();
                $profile->update([
                    'case_status' => $case,
                    'verification_status' => $data['status'] === 'info_requested' ? 'under_review' : $data['status'],
                ]);
            }
        }

        // Pull out hospital-profile fields and apply only user fields to the user model
        $hospitalProfileFlat = array_filter([
            'hospital_name'       => $data['hospitalName']       ?? null,
            'registration_number' => isset($data['registrationNumber']) ? strtoupper($data['registrationNumber']) : null,
            'license_number'      => isset($data['licenseNumber'])      ? strtoupper($data['licenseNumber'])      : null,
            'hospital_address'    => $data['hospitalAddress']   ?? null,
            'contact_person'      => $data['contactPerson']     ?? null,
            'city'                => $data['city']              ?? null,
        ], fn($v) => $v !== null);

        $hospitalProfileNested = $data['hospital_profile'] ?? [];
        $hpData = array_merge($hospitalProfileNested, $hospitalProfileFlat);

        if ($user->role === 'hospital' && !empty($hpData)) {
            $hp = \App\Models\HospitalProfile::firstOrNew(['user_id' => $user->id]);
            // If creating a new profile (no DB row yet) and hospital_name is missing, fall back to user's name
            // so the NOT NULL constraint on hospital_profiles.hospital_name doesn't blow up.
            if (!$hp->exists && empty($hpData['hospital_name'])) {
                $hpData['hospital_name'] = $user->name ?: 'Unnamed Hospital';
            }
            foreach (['registration_number' => 'registration number', 'license_number' => 'licence number'] as $field => $label) {
                if (isset($hpData[$field])) $hpData[$field] = strtoupper(trim($hpData[$field]));
                $value = $hpData[$field] ?? $hp->{$field};
                $error = match (true) {
                    empty($value) => "Please enter the hospital's {$label}.",
                    \App\Models\HospitalProfile::where($field, $value)->where('user_id', '!=', $user->id)->exists() => "Another hospital is already registered with this {$label}.",
                    default => null,
                };
                if ($error) return response()->json(['message' => $error, 'errors' => [$field => [$error]]], 422);
                if (array_key_exists($field, $hpData)) $hpData[$field] = $value;
            }
            $hp->fill($hpData);
            $hp->save();
            // The Google sign-up form is finished here; without this the hospital
            // was sent back to it at every sign-in.
            if (!$user->registration_complete) $user->update(['registration_complete' => true]);
            // Bust the cached hospital list so super admin sees the updated info immediately
            \Illuminate\Support\Facades\Cache::forget('hospitals:overview:v1');
        }

        // A patient's own clinical record is not edited through this general
        // profile route. A donor changes their pledge through
        // /me/donor/decision, which enforces what a living donor can give and
        // tells their hospital. A recipient's organ is what allocation matches
        // on, so after the case is submitted only the hospital changes it.
        // Unchanged values pass, so a form that resends the whole profile works.
        if ($actor->id === $user->id) {
            $same = fn ($a, $b) => json_encode(array_map('strtolower', (array) $a)) === json_encode(array_map('strtolower', (array) $b));
            if ($user->role === 'donor' && (
                (array_key_exists('pledgedOrgans', $data) && !$same($data['pledgedOrgans'], $user->donorProfile?->pledged_organs ?? []))
                || (array_key_exists('donationType', $data) && $data['donationType'] !== $user->donorProfile?->donation_type)
            )) {
                return response()->json([
                    'message' => 'Change what you donate from your dashboard, under "My decision".',
                    'errors' => ['pledgedOrgans' => ['Change what you donate from your dashboard, under "My decision".']],
                ], 422);
            }
            if ($user->role === 'recipient' && array_key_exists('organNeeded', $data)
                && strtolower((string) $data['organNeeded']) !== strtolower((string) $user->recipientProfile?->organ_needed)
                && !in_array($user->status, ['registered', 'pending'], true)) {
                return response()->json([
                    'message' => 'Your hospital records the organ you need. Please contact them to change it.',
                    'errors' => ['organNeeded' => ['Your hospital records the organ you need. Please contact them to change it.']],
                ], 422);
            }
        }

        // Donor profile preferences (camelCase → snake_case mapping)
        $donorMap = [
            'donationConsent'    => 'donation_consent',
            'donationWillingness'=> 'donation_willingness',
            'familyNotified'     => 'family_notified',
            'pledgedOrgans'      => 'pledged_organs',
            'donationType'       => 'donation_type',
            'familyInformed'     => 'family_informed',
            'nextOfKin'          => 'next_of_kin',
            'contactPreference'  => 'contact_preference',
            'availableForUrgent' => 'available_for_urgent',
        ];
        $donorUpdates = collect($donorMap)
            ->filter(fn($_v, $camel) => array_key_exists($camel, $data))
            ->mapWithKeys(fn($snake, $camel) => [$snake => $data[$camel]])
            ->toArray();
        if ($user->role === 'donor' && !empty($donorUpdates)) {
            \App\Models\DonorProfile::updateOrCreate(['user_id' => $user->id], $donorUpdates);
        }

        // Recipient profile preferences
        $recipientMap = [
            'organNeeded'           => 'organ_needed',
            'bloodCompatibility'    => 'blood_compatibility',
            'urgencySelf'           => 'urgency_self',
            'waitingListVisibility' => 'waiting_list_visibility',
            'travelReady'           => 'travel_ready',
        ];
        $recipientUpdates = collect($recipientMap)
            ->filter(fn($_v, $camel) => array_key_exists($camel, $data))
            ->mapWithKeys(fn($snake, $camel) => [$snake => $data[$camel]])
            ->toArray();
        if ($user->role === 'recipient' && !empty($recipientUpdates)) {
            \App\Models\RecipientProfile::updateOrCreate(['user_id' => $user->id], $recipientUpdates);
        }

        // Strip the hospital + donor + recipient flat keys before updating the user model
        $userData = collect($data)->except([
            'hospitalName', 'registrationNumber', 'licenseNumber', 'hospitalAddress',
            'contactPerson', 'city', 'hospital_profile',
            ...array_keys($donorMap),
            ...array_keys($recipientMap),
        ])->toArray();

        if (!empty($userData)) {
            $user->update($userData);
            if (isset($userData['role'])) $user->syncRoles([$userData['role']]);
        }
        ActivityLogger::logAction($user->id, 'user_updated', 'User profile updated', $data, $request->user()->id);

        // Hospital-scoped audit trail (visible in Recent Activity for the relevant hospital).
        // $actor is already resolved by the authorization block above.
        $scopeHospital = $user->linked_hospital_id ?? $user->preferred_hospital_id ?? ($actor->role === 'hospital' ? $actor->id : $actor->linked_hospital_id);
        if ($scopeHospital) {
            ActivityLogger::logActivity(
                'user_updated',
                'User updated',
                "{$actor->name} updated {$user->name}",
                [
                    'actor_id'          => $actor->id,
                    'user_id'           => $user->id,
                    'scope_hospital_id' => $scopeHospital,
                    'metadata'          => ['changed_fields' => array_keys($data)],
                ]
            );
        }

        return response()->json([
            'message' => 'Updated.',
            'user' => app(AuthController::class)->userResource($user->fresh()),
        ]);
    }

    /** DELETE /api/users/{user} — soft-delete user */
    public function destroy(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000', MeaningfulText::freeText()],
            'category' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9 _\-]+$/D'],
        ]);

        if ($user->is_deleted) {
            return response()->json(['message' => 'This account is already deleted.'], 422);
        }
        if ($request->user()->id === $user->id) {
            return response()->json(['message' => 'You cannot delete your own account from here. Use Account Settings.'], 403);
        }
        // Role hierarchy: an admin cannot delete another admin. Only super admin OR the
        // hospital that owns the linked admin can delete admin accounts.
        if ($user->role === 'admin') {
            $actor = $request->user();
            $isSuperAdmin = $actor->role === 'super_admin';
            $isOwningHospital = $actor->role === 'hospital' && (int) $user->linked_hospital_id === (int) $actor->id;
            if (!$isSuperAdmin && !$isOwningHospital) {
                return response()->json([
                    'message' => 'Admins can only be deleted by the super admin or by the hospital they are linked to.',
                ], 403);
            }
        }

        // Hospital scoping. Deleting is the most destructive action here, yet it
        // was the only one that never consulted this guard — unban() and restore()
        // did. The REVERSING actions were scoped while the destructive ones were
        // not, which let any hospital admin delete any patient in the system.
        if ($authError = $this->checkUserActionPermission($request->user(), $user, 'delete')) {
            return response()->json(['message' => $authError], 403);
        }

        $user->update([
            'is_deleted' => true,
            'status' => 'deleted',
            'deletion_details' => [
                'previous_status' => AccountStatus::underlying($user),
                'category' => $data['category'],
                'reason' => $data['reason'],
                'admin_id' => $request->user()->id,
                'deletion_date' => now()->toIso8601String(),
                'recovery_deadline' => now()->addDays(30)->toIso8601String(),
            ],
            'recovery_deadline' => now()->addDays(30),
        ]);
        $user->tokens()->delete();
        \App\Support\DataCache::bump();

        ActivityLogger::logAction($user->id, 'delete', $data['reason'], $data, $request->user()->id);
        ActivityLogger::logActivity('user_deleted', 'User deleted', $user->name.' was deleted', [
            'user_id' => $user->id, 'actor_id' => $request->user()->id,
        ]);
        Notification::create([
            'user_id' => $user->id, 'type' => 'delete',
            'title' => 'Account marked for deletion',
            'message' => 'Your account has been deleted. You can recover within 30 days.',
            'data' => $data,
        ]);

        return response()->json(['message' => 'User deleted (soft).']);
    }

    /** POST /api/users/{user}/ban */
    public function ban(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9 _\-]+$/D'],
            'category_label' => ['nullable', 'string', 'max:120'],
            'detailed_reason' => ['required', 'string', 'min:10', 'max:2000', MeaningfulText::freeText()],
            'ban_type' => ['required', Rule::in(['warning', 'temporary', 'permanent'])],
            'duration' => ['nullable', 'required_if:ban_type,temporary', 'integer', 'min:1', 'max:3650'], // days for temporary
        ]);

        if ($request->user()->id === $user->id) {
            return response()->json(['message' => 'You cannot ban your own account.'], 403);
        }
        // Role hierarchy: an admin cannot ban another admin. Only the super admin OR the
        // hospital that owns the linked admin can take action against admins.
        if ($user->role === 'admin') {
            $actor = $request->user();
            $isSuperAdmin = $actor->role === 'super_admin';
            $isOwningHospital = $actor->role === 'hospital' && (int) $user->linked_hospital_id === (int) $actor->id;
            if (!$isSuperAdmin && !$isOwningHospital) {
                return response()->json([
                    'message' => 'Admins can only be banned by the super admin or by the hospital they are linked to.',
                ], 403);
            }
        }

        // Hospital scoping — see the matching note in destroy(). Banning a user
        // at another hospital is not a thing any hospital admin should be able
        // to do, and until now nothing stopped them.
        if ($authError = $this->checkUserActionPermission($request->user(), $user, 'ban')) {
            return response()->json(['message' => $authError], 403);
        }

        $expiry = $data['ban_type'] === 'temporary' && !empty($data['duration'])
            ? now()->addDays((int)$data['duration'])
            : null;

        // A warning is a message, not a sanction: it used to change the account's
        // status, which quietly took a waiting patient off the matching list.
        $warning = $data['ban_type'] === 'warning';
        if ($warning && $user->banned) {
            return response()->json(['message' => 'This account is already banned.'], 422);
        }
        $previous = AccountStatus::underlying($user);
        $user->update([
            'banned' => !$warning,
            'status' => $warning ? ($user->is_deleted ? 'deleted' : $previous) : 'banned',
            'ban_details' => array_merge($data, [
                'previous_status' => $previous,
                'ban_date' => now()->toIso8601String(),
                'admin_id' => $request->user()->id,
                'expiry_date' => optional($expiry)->toIso8601String(),
            ]),
        ]);
        if (!$warning) $user->tokens()->delete();
        \App\Support\DataCache::bump();

        ActivityLogger::logAction($user->id, $warning ? 'warning' : 'ban', $data['detailed_reason'], $data, $request->user()->id);
        $actor = $request->user();
        $scopeHospital = $user->linked_hospital_id ?? $user->preferred_hospital_id ?? ($actor->role === 'hospital' ? $actor->id : $actor->linked_hospital_id);
        if ($scopeHospital) {
            ActivityLogger::logActivity(
                $data['ban_type'] === 'warning' ? 'user_warned' : 'user_banned',
                ($data['ban_type'] === 'warning' ? 'User warned' : 'User banned'),
                $actor->name.($warning ? ' warned ' : ' banned ').$user->name.": {$data['detailed_reason']}",
                ['actor_id' => $actor->id, 'user_id' => $user->id, 'scope_hospital_id' => $scopeHospital, 'metadata' => $data]
            );
        }
        Notification::create([
            'user_id' => $user->id, 'type' => 'ban',
            'title' => 'Account '.($data['ban_type'] === 'warning' ? 'warned' : 'banned'),
            'message' => $data['detailed_reason'],
            'data' => $data,
        ]);

        return response()->json([
            'message' => 'User '.($data['ban_type'] === 'warning' ? 'warned' : 'banned').'.',
            'user' => app(AuthController::class)->userResource($user->fresh()),
        ]);
    }

    /** POST /api/users/{user}/unban */
    public function unban(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        $authError = $this->checkUserActionPermission($actor, $user, 'unban');
        if ($authError) return response()->json(['message' => $authError], 403);

        if (!$user->banned && $user->status !== 'warned') {
            return response()->json(['message' => 'This account is not currently banned.'], 422);
        }
        AccountStatus::liftBan($user);
        ActivityLogger::logAction($user->id, 'ban_reversed', 'Ban reversed by admin', [], $actor->id);
        $scopeHospital = $user->linked_hospital_id ?? $user->preferred_hospital_id ?? ($actor->role === 'hospital' ? $actor->id : $actor->linked_hospital_id);
        if ($scopeHospital) {
            ActivityLogger::logActivity(
                'user_unbanned',
                'User unbanned',
                "{$actor->name} reversed ban on {$user->name}",
                ['actor_id' => $actor->id, 'user_id' => $user->id, 'scope_hospital_id' => $scopeHospital]
            );
        }
        Notification::create([
            'user_id' => $user->id, 'type' => 'info',
            'title' => 'Account restored',
            'message' => 'Your account has been restored. You can log in normally.',
        ]);
        return response()->json([
            'message' => 'User unbanned.',
            'user' => app(AuthController::class)->userResource($user->fresh()),
        ]);
    }

    /** POST /api/users/{user}/restore — admin/hospital restores a soft-deleted user.
     *  Mirrors unban; the user keeps their data because the row was never actually destroyed. */
    public function restore(Request $request, User $user): JsonResponse
    {
        $actor = $request->user();
        $authError = $this->checkUserActionPermission($actor, $user, 'restore');
        if ($authError) return response()->json(['message' => $authError], 403);
        if (!$user->is_deleted) {
            return response()->json(['message' => 'This account is not currently deleted.'], 422);
        }

        AccountStatus::liftDeletion($user);

        ActivityLogger::logAction($user->id, 'account_restored', 'Account restored by admin', [], $actor->id);
        $scopeHospital = $user->linked_hospital_id ?? $user->preferred_hospital_id ?? ($actor->role === 'hospital' ? $actor->id : $actor->linked_hospital_id);
        if ($scopeHospital) {
            ActivityLogger::logActivity(
                'user_restored',
                'User account restored',
                "{$actor->name} restored {$user->name}'s account",
                ['actor_id' => $actor->id, 'user_id' => $user->id, 'scope_hospital_id' => $scopeHospital]
            );
        }
        Notification::create([
            'user_id' => $user->id, 'type' => 'info',
            'title'   => 'Account restored',
            'message' => 'Your account has been restored by an administrator. You can log in normally.',
        ]);

        return response()->json([
            'message' => 'User restored.',
            'user'    => app(AuthController::class)->userResource($user->fresh()),
        ]);
    }

    /**
     * POST /api/users/me/add-role  { role: 'donor'|'recipient' }
     *
     * Multi-role opt-in. A primary donor can add a recipient role on the same
     * account (and vice-versa). Staff roles are excluded — separation of duties.
     */
    public function addRole(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'role' => ['required', Rule::in(['donor', 'recipient'])],
        ]);
        $newRole = $data['role'];

        if (!in_array($user->role, ['donor', 'recipient'], true)) {
            return response()->json(['message' => 'Multi-role opt-in is only available for donor and recipient accounts.'], 403);
        }
        if ($user->role === $newRole) {
            return response()->json(['message' => "You are already a {$newRole}."], 422);
        }
        if ($user->secondary_role) {
            return response()->json(['message' => 'You already hold both donor and recipient roles.'], 422);
        }

        if ($newRole === 'donor') {
            DonorProfile::firstOrCreate(['user_id' => $user->id]);
        } else {
            RecipientProfile::firstOrCreate(['user_id' => $user->id]);
        }
        ClinicalProfile::firstOrCreate(['user_id' => $user->id]);
        $user->update(['secondary_role' => $newRole]);
        try { $user->assignRole($newRole); } catch (\Throwable $e) { /* ignore */ }

        ActivityLogger::logActivity(
            type: 'role_added',
            title: ucfirst($newRole).' role added',
            description: $user->name.' added a '.$newRole.' role to their account',
            extra: ['user_id' => $user->id, 'actor_id' => $user->id]
        );
        ActivityLogger::logAction($user->id, 'role_added', 'Added '.$newRole.' role', ['new_role' => $newRole]);

        return response()->json([
            'message' => "The {$newRole} role has been added to your account. Please complete the registration wizard for your new role.",
            'user'    => app(AuthController::class)->userResource($user->fresh()->load(['hospitalProfile', 'donorProfile', 'recipientProfile', 'clinicalProfile', 'documents'])),
        ]);
    }

    /** POST /api/users/me/restore — restore self-deleted account during recovery window */
    public function restoreSelf(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user->is_deleted) {
            return response()->json(['message' => 'Account is not deleted.'], 422);
        }
        if ($user->recovery_deadline && $user->recovery_deadline->isPast()) {
            return response()->json(['message' => 'Recovery window expired.'], 410);
        }
        if (!AccountStatus::selfDeleted($user)) {
            return response()->json(['message' => 'This account was deleted by an administrator. Please submit an appeal.'], 403);
        }
        AccountStatus::liftDeletion($user);
        ActivityLogger::logAction($user->id, 'account_restored', 'User restored their deleted account');
        return response()->json(['message' => 'Account restored.', 'user' => app(AuthController::class)->userResource($user)]);
    }

    /** POST /api/users/restore-self-public — restore a self-deleted account from the login
     *  screen. A deleted user has no auth token, so this endpoint re-verifies the user's
     *  email + password instead, then restores the account (if within the recovery window)
     *  and signs them straight back in. */
    public function restoreSelfPublic(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();
        if (!$user || !$user->password || !\Illuminate\Support\Facades\Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'Incorrect email or password.'], 401);
        }
        if (!$user->is_deleted) {
            return response()->json(['message' => 'This account is not marked for deletion.'], 422);
        }
        // Only the user's OWN self-deletion can be reversed here. Admin deletions go
        // through the appeal flow (a different admin must review).
        if (!AccountStatus::selfDeleted($user)) {
            return response()->json(['message' => 'This account was deleted by an administrator and cannot be self-restored. Please submit an appeal.'], 403);
        }
        if ($user->recovery_deadline && $user->recovery_deadline->isPast()) {
            return response()->json(['message' => 'The 30-day recovery window has expired. This account can no longer be restored.'], 410);
        }

        AccountStatus::liftDeletion($user);
        ActivityLogger::logAction($user->id, 'account_restored', 'User restored their self-deleted account from login');

        // Same steps as any other sign-in: a ban still blocks, and an account
        // with two-factor on still needs its emailed code.
        if ($blocked = AccountStatus::blocked($user)) return $blocked;
        if ($user->two_factor_enabled) {
            return response()->json(['message' => 'Account restored. Enter the code we emailed you to sign in.']
                + \App\Http\Controllers\Auth\TwoFactorController::issueLoginChallenge($user));
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message'    => 'Account restored. Welcome back!',
            'token'      => $token,
            'token_type' => 'Bearer',
            'user'       => app(AuthController::class)->userResource(
                $user->fresh()->load(['hospitalProfile', 'donorProfile', 'recipientProfile', 'clinicalProfile'])
            ),
        ]);
    }

    /** POST /api/users/me/delete — self-delete with 30-day recovery */
    public function deleteSelf(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000', MeaningfulText::freeText()],
            'confirmation' => ['required', 'in:DELETE'],
        ]);
        $user = $request->user();
        if ($user->isSuperAdmin()) {
            return response()->json(['message' => 'The super admin account cannot be deleted; the network would have no supervisor.'], 403);
        }
        $user->update([
            'is_deleted' => true,
            'status' => 'deleted',
            'recovery_deadline' => now()->addDays(30),
            'deletion_details' => [
                'previous_status' => AccountStatus::underlying($user),
                'reason' => $data['reason'],
                'is_self_delete' => true,
                'deletion_date' => now()->toIso8601String(),
                'recovery_deadline' => now()->addDays(30)->toIso8601String(),
            ],
        ]);
        $user->tokens()->delete(); // signed out everywhere
        ActivityLogger::logAction($user->id, 'user_self_deleted', $data['reason']);
        return response()->json(['message' => 'Account marked for deletion. You have 30 days to restore.']);
    }

    /** POST /api/me/password-change */
    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', new StrongPassword],
        ]);
        $user = $request->user();
        $user->update(['password' => $data['password']]);
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();
        ActivityLogger::logAction($user->id, 'password_changed', 'Password changed by user');
        return response()->json(['message' => 'Password changed. Other sessions logged out.']);
    }

    /**
     * Centralized authorization for admin-style actions (ban/unban/delete/restore) on a target user.
     * Returns null if allowed, or an error message string if denied.
     *
     * Rules:
     *   - You cannot act on a super admin
     *   - You cannot act on yourself via these endpoints
     *   - super_admin can act on anyone
     *   - hospital can act on users tied to it (linked_hospital_id or preferred_hospital_id == self id),
     *     including its own linked admins
     *   - admin can act on non-admin users tied to its hospital (donors/recipients/employees) but NOT
     *     on other admins (peer rule). Only super_admin or the owning hospital may act on admins.
     */
    /**
     * The text rule for a profile field, but only when the request changes it.
     *
     * Profile forms send every field back on save. Some stored values predate the
     * text rules (seeded demo names such as "Donor D001"), and refusing those
     * would block an unrelated edit such as a new phone number. A value that is
     * new or changed is always checked.
     *
     * @return array<int, \Illuminate\Contracts\Validation\ValidationRule>
     */
    private function ifChanged(Request $request, string $key, ?string $current, \Illuminate\Contracts\Validation\ValidationRule $rule): array
    {
        if (!$request->has($key)) return [];
        $incoming = $request->input($key);
        if (is_string($incoming) && trim($incoming) === trim((string) $current)) return [];
        return [$rule];
    }

    /**
     * Who may read a full user record (identity numbers, documents, clinical
     * data). Mirrors the scoping of index(): yourself, network-wide oversight
     * roles, or staff of the hospital the person belongs to.
     */
    private function canView(User $actor, User $target): bool
    {
        if ($actor->id === $target->id) return true;

        $isPatient = in_array($target->role, ['donor', 'recipient'], true);

        // Supervision works from aggregates: the super admin reads hospital and
        // staff records, never an identifiable patient record.
        if ($actor->isSuperAdmin()) return !$isPatient;

        if ($isPatient) return \App\Support\CaseScope::denyRead($actor, $target) === null;

        $hospitalId = \App\Support\CaseScope::hospitalIdFor($actor);
        if ($hospitalId === null) return false;

        return (int) $target->id === $hospitalId
            || (int) $target->linked_hospital_id === $hospitalId
            || (int) $target->preferred_hospital_id === $hospitalId;
    }

    private function checkUserActionPermission(User $actor, User $target, string $action): ?string
    {
        $verb = $action; // for nicer error messages
        if ($target->isSuperAdmin()) {
            return "Cannot {$verb} super admin.";
        }
        if ($actor->id === $target->id) {
            return "You cannot {$verb} your own account.";
        }
        if ($actor->role === 'super_admin') return null;

        if ($actor->role === 'hospital') {
            $belongsToThisHospital =
                (int) $target->linked_hospital_id === (int) $actor->id ||
                (int) $target->preferred_hospital_id === (int) $actor->id;
            return $belongsToThisHospital
                ? null
                : "You can only {$verb} users tied to your hospital.";
        }

        if ($actor->role === 'admin') {
            if ($target->role === 'admin') {
                return "Admins cannot {$verb} other admins. Only the super admin or the owning hospital can do that.";
            }

            // An admin with no hospital has no scope to act within, so it may not
            // act on users at all. This used to be `if ($actor->linked_hospital_id)`,
            // which SKIPPED the scope check for unlinked admins and so made them
            // strictly more powerful than hospital-linked ones — the opposite of
            // the intent everywhere else in the system.
            if (empty($actor->linked_hospital_id)) {
                return "Your account is not linked to a hospital, so it cannot {$verb} other users.";
            }

            $targetHospital = $target->linked_hospital_id ?? $target->preferred_hospital_id;

            // A user attached to no hospital is in nobody's scope. The previous
            // `if ($targetHospital && ...)` fell through to "allowed" here, which
            // let any hospital admin ban or delete every unaffiliated account in
            // the system — including patients who had not yet chosen a hospital.
            if (empty($targetHospital)) {
                return "That user is not attached to your hospital, so you cannot {$verb} them.";
            }

            if ((int) $targetHospital !== (int) $actor->linked_hospital_id) {
                return "You can only {$verb} users at your assigned hospital.";
            }

            return null;
        }

        return "You are not authorized to {$verb} users.";
    }
}

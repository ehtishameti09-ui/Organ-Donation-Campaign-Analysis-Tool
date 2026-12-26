<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\AuthController;
use App\Models\HospitalProfile;
use App\Models\Notification;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;

class HospitalController extends Controller
{
    /** What userResource() reads; loaded up front so a list is a few queries, not six per hospital. */
    private const RESOURCE = ['hospitalProfile', 'donorProfile', 'recipientProfile', 'clinicalProfile', 'permissions', 'roles.permissions'];

    /** GET /api/hospitals/overview — ONE call returning all hospital lists (approved/pending/rejected) + admins.
     *  Replaces 5 parallel calls in UserManagement. Cached 30s; busted on hospital approve/reject. */
    public function overview(Request $request): JsonResponse
    {
        // The User Management page of the super admin and of admins. It carries
        // applicants' papers and administrators' addresses.
        $actor = $request->user();
        if (!in_array($actor->role, ['super_admin', 'admin'], true)) {
            return response()->json(['message' => 'Only administrators can see the hospital register.'], 403);
        }
        if ($actor->role === 'admin' && $actor->linked_hospital_id) {
            $own = User::with('hospitalProfile')->find($actor->linked_hospital_id);

            return response()->json([
                'approved' => $own ? [app(AuthController::class)->userResource($own)] : [],
                'pending'  => [], 'rejected' => [],
                'admins'   => User::where('role', 'admin')->where('status', 'approved')
                    ->where('linked_hospital_id', $actor->linked_hospital_id)->orderBy('name')
                    ->get(['id', 'name', 'email', 'linked_hospital_id', 'created_at']),
            ]);
        }

        $cacheKey = 'hospitals:overview:v1';
        $payload = Cache::remember($cacheKey, 30, function () {
            $auth = app(AuthController::class);

            // Eager-load documents so super admin can review uploaded files inline
            $approved = User::where('role', 'hospital')->where('status', 'approved')
                ->with([...self::RESOURCE, 'documents'])->orderBy('name')->limit(500)->get();
            $pending  = User::where('role', 'hospital')
                ->whereIn('status', ['pending', 'info_requested'])
                ->with([...self::RESOURCE, 'documents'])->orderByDesc('created_at')->limit(200)->get();
            $rejected = User::where('role', 'hospital')->where('status', 'rejected')
                ->with([...self::RESOURCE, 'documents'])->orderByDesc('created_at')->limit(200)->get();
            $admins   = User::where('role', 'admin')->where('status', 'approved')
                ->orderBy('name')->limit(500)
                ->get(['id', 'name', 'email', 'linked_hospital_id', 'created_at']);

            return [
                'approved' => $approved->map(fn ($h) => $auth->userResource($h)),
                'pending'  => $pending->map(fn ($h) => $auth->userResource($h)),
                'rejected' => $rejected->map(fn ($h) => $auth->userResource($h)),
                'admins'   => $admins,
            ];
        });

        return response()->json($payload);
    }

    /** GET /api/hospitals — list all approved hospitals (used for selection dropdowns) */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $oversees = $actor->role === 'super_admin' || ($actor->role === 'admin' && !$actor->linked_hospital_id);
        // Everyone else gets the approved list only, with the details a hospital
        // would put on its own front door.
        $status = $oversees ? $request->query('status', 'approved') : 'approved';
        $hospitals = User::where('role', 'hospital')
            ->where('status', $status)
            ->with(self::RESOURCE)
            ->orderBy('name')
            ->get();
        $auth = app(AuthController::class);

        return response()->json([
            'hospitals' => $hospitals->map(fn ($h) => $oversees ? $auth->userResource($h) : [
                'id' => $h->id, 'name' => $h->name, 'role' => 'hospital', 'status' => $h->status,
                'email' => $h->email, 'phone' => $h->phone, 'uniqueId' => $h->unique_id,
                'hospitalName' => $h->hospitalProfile?->hospital_name,
                'hospitalAddress' => $h->hospitalProfile?->hospital_address,
                'registrationNumber' => $h->hospitalProfile?->registration_number,
                'city' => $h->hospitalProfile?->city,
            ]),
        ]);
    }

    /** GET /api/hospitals/pending — list pending + info_requested + rejected hospitals for admin review */
    public function pending(Request $request): JsonResponse
    {
        $actor = $request->user();
        if ($actor->role !== 'super_admin' && !($actor->role === 'admin' && !$actor->linked_hospital_id)) {
            return response()->json(['message' => 'Only the super admin can see hospital applications.'], 403);
        }

        $statusFilter = $request->query('status'); // optional: 'pending','info_requested','rejected'

        $query = User::where('role', 'hospital')
            ->with(self::RESOURCE);

        if ($statusFilter) {
            $query->where('status', $statusFilter);
        } else {
            $query->whereIn('status', ['pending', 'info_requested', 'rejected']);
        }

        $hospitals = $query->orderBy('created_at', 'desc')->get();

        return response()->json([
            'hospitals' => $hospitals->map(fn ($h) => app(AuthController::class)->userResource($h)),
        ]);
    }

    /** POST /api/hospitals/{hospital}/approve */
    /**
     * Deciding whether a hospital may join the network is a regulator function.
     *
     * A hospital-linked admin approving or rejecting another hospital is a plain
     * conflict of interest: those hospitals compete for the same organs, and the
     * rest of this system goes out of its way to prevent exactly that kind of
     * bias (super admins are barred from the allocation engine for the same
     * reason). Super admins and general, unlinked admins may decide; admins
     * attached to a hospital may not.
     */
    private function assertMayDecideOnHospitals(Request $request, User $hospital): ?JsonResponse
    {
        $actor = $request->user();

        // Reject and request-info did not look at whose account it was, so any
        // user at all - the super admin included - could be set to "rejected".
        if ($hospital->role !== 'hospital') {
            return response()->json(['message' => 'Not a hospital user.'], 422);
        }
        if ($hospital->banned || $hospital->is_deleted) {
            return response()->json(['message' => 'This account is banned or deleted. Lift that first.'], 422);
        }

        if ($actor->role === 'admin' && !empty($actor->linked_hospital_id)) {
            return response()->json([
                'message' => 'Admins attached to a hospital cannot approve or reject other hospitals. Only the super admin or an unaffiliated admin can decide hospital registrations.',
            ], 403);
        }

        return null;
    }

    public function approve(Request $request, User $hospital): JsonResponse
    {
        if ($denied = $this->assertMayDecideOnHospitals($request, $hospital)) return $denied;

        // Google sign-ups arrive before their licence details do.
        if (!$hospital->hospitalProfile?->license_number) {
            return response()->json(['message' => 'This hospital has not sent its registration and licence numbers yet.'], 422);
        }

        $data = $request->validate(['feedback' => ['nullable', 'string', 'max:1000', MeaningfulText::freeText()]]);

        $hospital->update(['status' => 'approved']);
        Cache::forget('hospitals:overview:v1');
        HospitalProfile::where('user_id', $hospital->id)->update([
            'admin_feedback' => $data['feedback'] ?? null,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'rejection_reason' => null,
            'admin_message' => null,
        ]);

        Notification::create([
            'user_id' => $hospital->id, 'type' => 'info',
            'title' => 'Hospital approved',
            'message' => 'Your hospital registration has been approved. You can now manage donors and recipients.',
            'data' => $data,
        ]);
        ActivityLogger::logActivity('hospital_approved', 'Hospital approved', $hospital->name.' was approved', [
            'user_id' => $hospital->id, 'actor_id' => $request->user()->id,
        ]);
        ActivityLogger::logAction($hospital->id, 'hospital_approved', 'Hospital approved by super admin', $data, $request->user()->id);

        return response()->json(['message' => 'Hospital approved.', 'hospital' => app(AuthController::class)->userResource($hospital->fresh()->load('hospitalProfile'))]);
    }

    /** POST /api/hospitals/{hospital}/reject */
    public function reject(Request $request, User $hospital): JsonResponse
    {
        if ($denied = $this->assertMayDecideOnHospitals($request, $hospital)) return $denied;

        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000', MeaningfulText::freeText()]]);
        $hospital->update(['status' => 'rejected']);
        Cache::forget('hospitals:overview:v1');
        HospitalProfile::where('user_id', $hospital->id)->update([
            'rejection_reason' => $data['reason'],
            'rejected_by' => $request->user()->id,
            'rejected_at' => now(),
        ]);

        Notification::create([
            'user_id' => $hospital->id, 'type' => 'info',
            'title' => 'Hospital registration rejected',
            'message' => $data['reason'],
        ]);
        ActivityLogger::logActivity('hospital_rejected', 'Hospital rejected', $hospital->name.': '.$data['reason'], [
            'user_id' => $hospital->id, 'actor_id' => $request->user()->id,
        ]);
        ActivityLogger::logAction($hospital->id, 'hospital_rejected', $data['reason'], [], $request->user()->id);

        return response()->json(['message' => 'Hospital rejected.']);
    }

    /** POST /api/hospitals/{hospital}/request-info */
    public function requestInfo(Request $request, User $hospital): JsonResponse
    {
        if ($denied = $this->assertMayDecideOnHospitals($request, $hospital)) return $denied;

        $data = $request->validate(['message' => ['required', 'string', 'min:5', 'max:1000', MeaningfulText::freeText()]]);
        $hospital->update(['status' => 'info_requested']);
        Cache::forget('hospitals:overview:v1');
        HospitalProfile::where('user_id', $hospital->id)->update(['admin_message' => $data['message']]);

        Notification::create([
            'user_id' => $hospital->id, 'type' => 'info',
            'title' => 'Additional information requested',
            'message' => $data['message'],
        ]);
        ActivityLogger::logActivity('hospital_info_requested', 'Hospital info requested', $hospital->name, [
            'user_id' => $hospital->id, 'actor_id' => $request->user()->id,
        ]);

        return response()->json(['message' => 'Info request sent to hospital.']);
    }
}

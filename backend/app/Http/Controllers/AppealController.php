<?php

namespace App\Http\Controllers;

use App\Models\Appeal;
use App\Models\CaseAppeal;
use App\Models\Notification;
use App\Models\User;
use App\Support\AccountStatus;
use App\Support\CaseScope;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;

class AppealController extends Controller
{
    /** GET /api/appeals — list appeals (admin sees all, users see own) */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Appeal::query()->with('user:'.self::USER_FIELDS);
        if (!$user->isAdmin()) $query->where('user_id', $user->id);
        else $this->scopeToAdmin($query, $user);
        if ($status = $request->query('status')) $query->where('status', $status);
        return response()->json(['appeals' => $query->orderByDesc('created_at')->get()]);
    }

    /** What an appeal list shows about the person: never the whole record. */
    private const USER_FIELDS = 'id,name,email,role,status,unique_id,banned,ban_details,is_deleted,deletion_details,linked_hospital_id,preferred_hospital_id';

    /**
     * Super admin: every appeal. Hospital-linked admin: people of that hospital.
     * An admin with no hospital: people with no hospital. Listing used to show
     * every admin every hospital's appeals, with the full user record.
     */
    private function scopeToAdmin($query, User $admin): void
    {
        if ($admin->role === 'super_admin') return;

        $hospital = $admin->linked_hospital_id;
        $query->whereHas('user', fn ($q) => $hospital
            ? $q->where(fn ($w) => $w->where('linked_hospital_id', $hospital)->orWhere('preferred_hospital_id', $hospital))
            : $q->whereNull('linked_hospital_id')->whereNull('preferred_hospital_id'));
    }

    /** POST /api/appeals — the signed-in person appeals for themselves. */
    public function store(Request $request): JsonResponse
    {
        return $this->submit($request, $request->user());
    }

    /**
     * POST /api/appeals/public — a banned or deleted person cannot sign in, so
     * they appeal from the sign-in page. The token in the refused sign-in shows
     * who they are; a bare user id used to be enough, so anyone could file (and
     * use up) somebody else's appeal and read back the reason for their ban.
     */
    public function storePublic(Request $request): JsonResponse
    {
        $target = User::find(AccountStatus::userIdFromAppealToken((string) $request->input('appeal_token')));
        if (!$target) {
            return response()->json(['message' => 'Please try to sign in again, then submit your appeal.'], 403);
        }

        return $this->submit($request, $target);
    }

    private function submit(Request $request, User $target): JsonResponse
    {
        $data = $request->validate([
            'explanation'     => ['required', 'string', 'min:20', 'max:5000', MeaningfulText::freeText()],
            'evidence'        => ['nullable', 'array', 'max:20'],
            'original_action' => ['required', Rule::in(['ban', 'delete', 'case_rejection'])],
        ]);

        // Verify the user is in a state that warrants an appeal
        if ($data['original_action'] === 'ban' && !$target->banned) {
            return response()->json(['message' => 'This account is not currently banned.'], 422);
        }
        if ($data['original_action'] === 'delete' && !$target->is_deleted) {
            return response()->json(['message' => 'This account is not currently deleted.'], 422);
        }
        if ($data['original_action'] === 'case_rejection' && $target->status !== 'rejected') {
            return response()->json(['message' => 'Your case is not currently rejected.'], 422);
        }

        // Block duplicate pending appeals
        $existing = Appeal::where('user_id', $target->id)
            ->where('original_action', $data['original_action'])
            ->where('status', 'pending')
            ->exists();
        if ($existing) {
            return response()->json(['message' => 'You already have a pending appeal under review.'], 409);
        }

        // Source the original admin + reason from whichever details apply to this action
        if ($data['original_action'] === 'case_rejection') {
            $profile = $target->donorProfile ?? $target->recipientProfile;
            $sourceDetails = [
                'admin_id'        => $profile?->rejected_by,
                'reason'          => $profile?->rejection_reason,
                'detailed_reason' => $profile?->rejection_reason,
                'category'        => 'case_rejection',
            ];
        } elseif ($data['original_action'] === 'ban') {
            $sourceDetails = $target->ban_details ?? [];
        } else {
            $sourceDetails = $target->deletion_details ?? [];
        }

        $appeal = Appeal::create([
            'user_id'                => $target->id,
            'explanation'            => $data['explanation'],
            'evidence'               => $data['evidence'] ?? null,
            'original_action'        => $data['original_action'],
            'original_category'      => $sourceDetails['category'] ?? null,
            'original_reason'        => $sourceDetails['detailed_reason'] ?? $sourceDetails['reason'] ?? null,
            'original_admin_id'      => $sourceDetails['admin_id'] ?? null,
            'submitted_date'         => now(),
            'admin_response_deadline' => now()->addDays(7),
            'status'                 => 'pending',
        ]);

        ActivityLogger::logAction($target->id, 'appeal_submitted', 'User submitted '.$data['original_action'].' appeal', ['appeal_id' => $appeal->id]);

        // Route the notification to admins of the same hospital, EXCLUDING the admin who took
        // the original action (conflict of interest). Super admins are always notified as a
        // fallback so appeals never go unseen.
        $hospitalScope = $target->linked_hospital_id ?? $target->preferred_hospital_id;
        $reviewerQuery = User::whereIn('role', ['admin', 'super_admin'])->where('is_deleted', false);
        $reviewerQuery->where(function ($q) use ($hospitalScope) {
            $q->where('role', 'super_admin');
            if ($hospitalScope) {
                $q->orWhere(function ($q2) use ($hospitalScope) {
                    $q2->where('role', 'admin')->where('linked_hospital_id', $hospitalScope);
                });
            }
        });
        if (!empty($sourceDetails['admin_id'])) {
            $reviewerQuery->where('id', '!=', $sourceDetails['admin_id']);
        }
        $reviewerIds = $reviewerQuery->pluck('id');
        foreach ($reviewerIds as $adminId) {
            Notification::create([
                'user_id' => $adminId, 'type' => 'appeal_status',
                'title'   => 'New '.$data['original_action'].' appeal',
                'message' => $target->name.' has submitted an appeal for review.',
                'data'    => ['appeal_id' => $appeal->id, 'user_id' => $target->id, 'original_action' => $data['original_action']],
            ]);
        }

        return response()->json(['message' => 'Appeal submitted. Another administrator will review it within 7 days.', 'appeal' => $appeal], 201);
    }

    /** POST /api/appeals/{appeal}/review */
    public function review(Request $request, Appeal $appeal): JsonResponse
    {
        $admin = $request->user();
        $data = $request->validate([
            'decision' => ['required', Rule::in(['uphold', 'reverse', 'modify'])],
            'notes' => ['required', 'string', 'max:2000', MeaningfulText::freeText()],
        ]);

        if (!$admin->isAdmin()) {
            return response()->json(['message' => 'Only administrators can review appeals.'], 403);
        }
        if ($appeal->status !== 'pending') {
            return response()->json(['message' => 'This appeal has already been reviewed.'], 409);
        }
        if (!$appeal->user) {
            return response()->json(['message' => 'The account this appeal belongs to no longer exists.'], 404);
        }
        // Conflict-of-interest: cannot review your own ban/delete
        if ($appeal->original_admin_id && (int) $appeal->original_admin_id === (int) $admin->id) {
            return response()->json(['message' => 'Conflict of interest — another admin must review this appeal.'], 403);
        }
        // Hospital-scope: hospital-linked admins can only review appeals for users tied to
        // their own hospital. Super admins can review anything.
        if ($admin->role !== 'super_admin') {
            $targetHospital = $appeal->user->linked_hospital_id ?? $appeal->user->preferred_hospital_id;
            if ((int) $targetHospital !== (int) $admin->linked_hospital_id) {
                return response()->json(['message' => 'This appeal is for a user from another hospital.'], 403);
            }
        }

        $statusMap = ['uphold' => 'denied', 'reverse' => 'approved', 'modify' => 'modified'];
        $appeal->update([
            'status' => $statusMap[$data['decision']],
            'decision' => $data['decision'],
            'review_admin_id' => $admin->id,
            'review_notes' => $data['notes'],
            'review_date' => now(),
        ]);

        if ($data['decision'] === 'reverse') {
            // Lift the ban / restore deletion / reopen the rejected case
            $user = $appeal->user;
            if ($appeal->original_action === 'ban') {
                if ($user->banned) AccountStatus::liftBan($user);
            } elseif ($appeal->original_action === 'delete') {
                if ($user->is_deleted) AccountStatus::liftDeletion($user);
            } elseif ($user->status === 'rejected') {
                // case_rejection — reopen the case for a fresh review
                $user->update(['status' => 'submitted']);
                $resetFields = [
                    'verification_status' => 'submitted',
                    'case_status' => 'submitted',
                    'rejected_by' => null,
                    'rejection_reason' => null,
                    'rejected_at' => null,
                ];
                if ($user->donorProfile) $user->donorProfile()->update($resetFields);
                if ($user->recipientProfile) $user->recipientProfile()->update($resetFields);
            }
        }

        Notification::create([
            'user_id' => $appeal->user_id, 'type' => 'appeal_status',
            'title' => 'Appeal '.$statusMap[$data['decision']],
            'message' => $data['notes'],
        ]);
        ActivityLogger::logAction($appeal->user_id, 'appeal_reviewed', $data['notes'], ['decision' => $data['decision']], $admin->id);

        return response()->json(['message' => 'Appeal reviewed.', 'appeal' => $appeal->fresh()]);
    }

    // Hospital case appeals
    public function caseAppealsIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = CaseAppeal::query()->with('user:'.self::USER_FIELDS);
        $hospitalId = in_array($user->role, ['hospital', 'admin'], true) ? CaseScope::hospitalIdFor($user) : null;
        if ($hospitalId) $query->where('hospital_id', $hospitalId);
        elseif ($user->role !== 'super_admin') $query->where('user_id', $user->id);
        if ($status = $request->query('status')) $query->where('status', $status);
        return response()->json(['case_appeals' => $query->orderByDesc('created_at')->get()]);
    }

    public function submitCaseAppeal(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'hospital_id' => ['required', 'integer'],
            'appeal_text' => ['required', 'string', 'min:20', 'max:5000', MeaningfulText::freeText()],
        ]);
        if (!in_array($user->role, ['donor', 'recipient'], true) || $user->status !== 'rejected') {
            return response()->json(['message' => 'Your case is not currently rejected.'], 422);
        }
        if ((int) $data['hospital_id'] !== (int) $user->preferred_hospital_id) {
            return response()->json(['message' => 'You can only appeal to the hospital that reviewed your case.'], 422);
        }
        if (CaseAppeal::where('user_id', $user->id)->where('status', 'pending')->exists()) {
            return response()->json(['message' => 'You already have a pending appeal under review.'], 409);
        }
        $appeal = CaseAppeal::create([
            'user_id' => $user->id,
            'hospital_id' => $data['hospital_id'],
            'appeal_text' => $data['appeal_text'],
            'submitted_at' => now(),
            'status' => 'pending',
        ]);
        Notification::create([
            'user_id' => $data['hospital_id'], 'type' => 'info',
            'title' => 'New case appeal',
            'message' => $user->name.' has appealed your rejection.',
            'data' => ['case_appeal_id' => $appeal->id],
        ]);
        return response()->json(['message' => 'Case appeal submitted.', 'appeal' => $appeal], 201);
    }

    public function reviewCaseAppeal(Request $request, CaseAppeal $caseAppeal): JsonResponse
    {
        $user = $request->user();

        // Role-only check: any hospital could decide another hospital's appeals.
        $caseUser = $caseAppeal->user;
        if (!$caseUser || ($denied = CaseScope::denyReview($user, $caseUser))) {
            abort(403, $denied ?? 'Appeal subject not found.');
        }

        $data = $request->validate([
            'decision' => ['required', Rule::in(['reopened', 'rejected_final'])],
            'notes' => ['nullable', 'string', 'max:2000', MeaningfulText::freeText()],
        ]);

        if ($caseAppeal->status !== 'pending') {
            return response()->json(['message' => 'This appeal has already been reviewed.'], 409);
        }

        $caseAppeal->update([
            'status' => $data['decision'],
            'reviewed_by' => $user->id,
            'review_notes' => $data['notes'] ?? null,
            'reviewed_at' => now(),
        ]);

        if ($data['decision'] === 'reopened' && $caseUser->status === 'rejected') {
            $caseUser = $caseAppeal->user;
            $caseUser->update(['status' => 'submitted']);
            if ($caseUser->donorProfile) $caseUser->donorProfile()->update(['case_status' => 'submitted', 'verification_status' => 'submitted']);
            if ($caseUser->recipientProfile) $caseUser->recipientProfile()->update(['case_status' => 'submitted', 'verification_status' => 'submitted']);
        }
        Notification::create([
            'user_id' => $caseAppeal->user_id, 'type' => 'appeal_status',
            'title' => 'Case appeal '.$data['decision'],
            'message' => $data['notes'] ?? '',
        ]);
        return response()->json(['message' => 'Case appeal reviewed.']);
    }
}

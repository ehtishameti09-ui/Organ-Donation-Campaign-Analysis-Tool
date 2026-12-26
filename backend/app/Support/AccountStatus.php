<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Crypt;

/**
 * Bans, deletions and what an account goes back to afterwards.
 *
 * `users.status` is also the review state that decides who may join the
 * network and enter the allocation pool. Lifting a ban or restoring a deletion
 * used to set it to `approved` outright, so a hospital still waiting for review
 * could delete its own account, restore it, and come back approved. The status
 * from before the ban or deletion is now kept with its details and given back.
 */
class AccountStatus
{
    private const OVERLAYS = ['banned', 'deleted', 'warned'];

    /** The review status under any ban, warning or deletion. */
    public static function underlying(User $user): string
    {
        if ($user->status && !in_array($user->status, self::OVERLAYS, true)) return $user->status;

        foreach ([$user->ban_details, $user->deletion_details] as $details) {
            $previous = $details['previous_status'] ?? null;
            if ($previous && !in_array($previous, self::OVERLAYS, true)) return $previous;
        }

        return self::derive($user);
    }

    /** For accounts banned or deleted before the previous status was recorded. */
    private static function derive(User $user): string
    {
        if ($user->role === 'hospital') {
            $p = $user->hospitalProfile;
            if (!$p) return 'pending';
            if ($p->rejected_at && (!$p->approved_at || $p->rejected_at->gt($p->approved_at))) return 'rejected';
            // No recorded approval: the safe answer is to have it looked at.
            return $p->approved_at ? 'approved' : 'pending';
        }

        if (in_array($user->role, ['donor', 'recipient'], true)) {
            $p = $user->role === 'donor' ? $user->donorProfile : $user->recipientProfile;
            $case = $p?->case_status;
            if (in_array($case, ['approved', 'active'], true)) return 'approved';
            // The column starts out as "submitted", before anything has been.
            if ($case === 'rejected') return 'rejected';
            return $user->registration_complete ? 'submitted' : 'registered';
        }

        return 'approved';
    }

    /** Approved, and not banned or deleted since. */
    public static function inGoodStanding(User $user): bool
    {
        return !$user->banned && !$user->is_deleted && self::underlying($user) === 'approved';
    }

    public static function liftBan(User $user): void
    {
        $status = self::underlying($user);
        $user->update([
            'banned' => false,
            'status' => $user->is_deleted ? 'deleted' : $status,
            'ban_details' => null,
            // Keep the answer when a deletion is still in place.
            'deletion_details' => $user->is_deleted
                ? array_merge($user->deletion_details ?? [], ['previous_status' => $status])
                : $user->deletion_details,
        ]);
        DataCache::bump();
    }

    public static function liftDeletion(User $user): void
    {
        $status = self::underlying($user);
        $user->update([
            'is_deleted' => false,
            'status' => $user->banned ? 'banned' : $status,
            'deletion_details' => null,
            'recovery_deadline' => null,
            'ban_details' => $user->banned
                ? array_merge($user->ban_details ?? [], ['previous_status' => $status])
                : $user->ban_details,
        ]);
        DataCache::bump();
    }

    /** Lift a temporary ban whose time is up. */
    public static function expireBan(User $user): void
    {
        $d = $user->ban_details ?? [];
        if (!$user->banned || ($d['ban_type'] ?? null) !== 'temporary' || empty($d['expiry_date'])) return;
        if (now()->lessThanOrEqualTo(\Carbon\Carbon::parse($d['expiry_date']))) return;

        self::liftBan($user);
        \App\Services\ActivityLogger::logAction($user->id, 'ban_expired', 'Temporary ban expired and auto-lifted');
        $user->refresh();
    }

    /**
     * The answer to a sign-in by a banned, deleted or locked account, or null
     * when it may sign in. Call only after the person has proved who they are:
     * the payload explains the decision and carries the token that lets them
     * appeal it.
     */
    public static function blocked(User $user): ?JsonResponse
    {
        self::expireBan($user);

        $who = [
            'user_id'          => $user->id,
            'user_name'        => $user->name,
            'user_email'       => $user->email,
            'user_hospital_id' => $user->linked_hospital_id ?? $user->preferred_hospital_id,
            'appeal_token'     => self::appealToken($user),
        ];

        if ($user->banned) {
            $d = $user->ban_details ?? [];
            $adminId = $d['admin_id'] ?? null;

            return response()->json([
                'message'     => 'Your account has been banned.',
                'banned'      => true,
                'ban_details' => self::camelize($d) + [
                    'banningAdminId'   => $adminId,
                    'banningAdminName' => $adminId ? User::find($adminId)?->name : null,
                ],
            ] + $who, 403);
        }

        if ($user->is_deleted) {
            $d = $user->deletion_details ?? [];
            $adminId = $d['admin_id'] ?? null;
            $self = self::selfDeleted($user);
            $recoverable = (bool) $user->recovery_deadline?->isFuture();

            return response()->json([
                'message'           => $recoverable ? 'Account marked for deletion. You can recover it.' : 'Account permanently deleted.',
                'deleted'           => true,
                'recovery_deadline' => $user->recovery_deadline,
                'deletion_details'  => [
                    'reason'            => $d['reason'] ?? null,
                    'category'          => $d['category'] ?? null,
                    'isSelfDelete'      => $self,
                    'deletingAdminId'   => $adminId,
                    'deletingAdminName' => (!$self && $adminId) ? User::find($adminId)?->name : null,
                    'deletionDate'      => $d['deletion_date'] ?? null,
                    'recoveryDeadline'  => optional($user->recovery_deadline)->toIso8601String(),
                ],
            ] + $who, 403);
        }

        if ($user->locked_until && $user->locked_until->isFuture()) {
            return response()->json(['message' => 'Account locked until '.$user->locked_until->toDateTimeString()], 423);
        }

        return null;
    }

    public static function selfDeleted(User $user): bool
    {
        $d = $user->deletion_details ?? [];

        return !empty($d['is_self_delete']) || ($d['admin_id'] ?? null) === $user->id;
    }

    /**
     * Proof, for the public appeal form, that the sender has just signed in to
     * this account. Without it anyone could file an appeal in anybody's name.
     */
    public static function appealToken(User $user): string
    {
        return Crypt::encryptString(json_encode(['p' => 'appeal', 'uid' => $user->id, 'iat' => now()->timestamp]));
    }

    public static function userIdFromAppealToken(?string $token): ?int
    {
        try {
            $d = json_decode(Crypt::decryptString((string) $token), true);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($d) || ($d['p'] ?? null) !== 'appeal' || ($d['iat'] ?? 0) < now()->subDay()->timestamp) return null;

        return (int) $d['uid'];
    }

    private static function camelize(array $arr): array
    {
        $out = [];
        foreach ($arr as $k => $v) {
            $out[lcfirst(str_replace('_', '', ucwords((string) $k, '_')))] = is_array($v) ? self::camelize($v) : $v;
        }

        return $out;
    }
}

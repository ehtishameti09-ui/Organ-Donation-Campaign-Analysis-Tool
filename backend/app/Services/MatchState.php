<?php

namespace App\Services;

use App\Models\AllocationDecision;
use App\Models\CaseApproval;
use App\Models\Organ;
use App\Models\TransplantFollowUp;
use App\Models\User;

/**
 * What is already spoken for: patients who have an organ, or one on its way,
 * and donors' organs that are already promised.
 *
 * Matching read only the approved lists, so a patient kept being offered organs
 * after their transplant, and two hospitals could promise the same patient two.
 */
class MatchState
{
    /** Stages in which a match came to nothing. */
    private const FAILED = ['declined', 'rejected'];

    /**
     * Recipients who must not be offered another organ.
     *
     * @return array<int, true> keyed by user id
     */
    public static function busyRecipients(?array $only = null, ?int $exceptApprovalId = null): array
    {
        $busy = [];

        $cases = CaseApproval::whereNotIn('stage', self::FAILED)
            ->whereNotNull('recipient_user_id')
            ->when($only, fn ($q) => $q->whereIn('recipient_user_id', $only))
            ->when($exceptApprovalId, fn ($q) => $q->whereKeyNot($exceptApprovalId))
            ->get(['id', 'recipient_user_id', 'stage']);
        $byCase = Organ::whereIn('case_approval_id', $cases->pluck('id'))->pluck('status', 'case_approval_id');

        foreach ($cases as $c) {
            // Once an organ is registered its own state decides. One that was
            // discarded puts the patient back on the list; one that was
            // transplanted is judged below, with its follow-ups.
            $status = $byCase[$c->id] ?? null;
            if ($status === null || !in_array($status, Organ::TERMINAL, true)) $busy[(int) $c->recipient_user_id] = true;
        }

        $done = Organ::where('status', 'transplanted')->whereNotNull('recipient_user_id')
            ->when($only, fn ($q) => $q->whereIn('recipient_user_id', $only))
            ->with('recipient.recipientProfile:id,user_id,organ_needed')
            ->get(['id', 'recipient_user_id', 'organ_type']);
        $failed = TransplantFollowUp::whereIn('organ_id', $done->pluck('id'))
            ->where('graft_status', 'failed')->pluck('organ_id')->flip();

        foreach ($done as $o) {
            $needs = strtolower((string) $o->recipient?->recipientProfile?->organ_needed);
            if ($needs === strtolower((string) $o->organ_type) && !isset($failed[$o->id])) $busy[(int) $o->recipient_user_id] = true;
        }

        return $busy;
    }

    /**
     * This hospital's past matches, by donor and organ.
     *
     * @return array{settled: array<int, array<string, int>>, refused: array<int, array<string, array<int, true>>>}
     */
    public static function donorMatches(int $hospitalId, ?int $donorId = null): array
    {
        $rows = AllocationDecision::query()
            ->join('allocation_runs', 'allocation_runs.id', '=', 'allocation_decisions.allocation_run_id')
            ->leftJoin('case_approvals', 'case_approvals.allocation_decision_id', '=', 'allocation_decisions.id')
            ->where('allocation_decisions.hospital_id', $hospitalId)
            ->when($donorId, fn ($q) => $q->where('allocation_runs.donor_user_id', $donorId))
            ->get([
                'allocation_runs.donor_user_id as donor', 'allocation_runs.organ as run_organ',
                'allocation_decisions.selected_recipient_id as recipient',
                'allocation_decisions.was_rejected as refused', 'allocation_decisions.status as state',
                'case_approvals.stage as stage',
            ]);

        $settled = $refused = [];
        foreach ($rows as $r) {
            $organ = strtolower((string) $r->run_organ);
            if ($r->refused || in_array($r->stage, self::FAILED, true)) {
                $refused[(int) $r->donor][$organ][(int) $r->recipient] = true;
            } elseif ($r->state === 'confirmed') {
                $settled[(int) $r->donor][$organ] = ($settled[(int) $r->donor][$organ] ?? 0) + 1;
            }
        }

        return ['settled' => $settled, 'refused' => $refused];
    }

    /** A living donor gives once; a deceased donor can give each organ, and two of a pair. */
    public static function organIsTaken(array $settled, string $organ, ?string $donationType, bool $pairs = true): bool
    {
        if (!$settled) return false;
        if ($donationType !== 'deceased') return true;

        $limit = $pairs && in_array($organ, ['kidney', 'cornea'], true) ? 2 : 1;

        return ($settled[$organ] ?? 0) >= $limit;
    }

    /** Why this donor cannot be matched for this organ, or null. */
    public static function donorProblem(?User $donor, string $organ): ?string
    {
        if (!$donor || $donor->role !== 'donor') return 'That person is not a donor.';
        if ($donor->status !== 'approved' || $donor->banned || $donor->is_deleted) return 'This donor is not approved, so their organs cannot be allocated.';
        if ($donor->donorProfile?->withdrawn_at) return 'This donor has withdrawn from the register.';
        if (!$donor->donorProfile?->blood_type) return 'This donor has no blood type on record, so compatibility cannot be checked.';
        if (!in_array($organ, array_map('strtolower', (array) $donor->donorProfile->pledged_organs), true)) return "This donor has not pledged a {$organ}.";

        return null;
    }

    public static function recipientProblem(?User $recipient): ?string
    {
        if (!$recipient || $recipient->role !== 'recipient' || $recipient->status !== 'approved' || $recipient->banned || $recipient->is_deleted) {
            return 'This recipient is no longer on the approved waiting list.';
        }

        return null;
    }
}

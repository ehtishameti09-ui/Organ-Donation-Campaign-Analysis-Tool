<?php

namespace App\Services;

use App\Models\CaseApproval;
use App\Models\Organ;
use App\Models\SurgeryBooking;
use App\Models\TransplantFollowUp;
use App\Models\TransplantFollowUpAppointment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A patient's match, told to the patient.
 *
 * The dashboard card, the case history and the PDF all read this, so they
 * cannot disagree. Two rules hold throughout:
 *
 *  - Nothing is said before the board's final approval. A match that is still
 *    being checked may come to nothing, and the patient would be hoping for it.
 *  - Nothing points at the donor: no name, no code, and no donor hospital.
 */
class MatchJourney
{
    /** How long "that match did not go ahead" stays on the dashboard. */
    public const FELL_THROUGH_DAYS = 14;

    /** Stages in which the patient can say whether they are coming. */
    public const ANSWERABLE = ['approved', 'surgery'];

    /**
     * Where the patient's match stands now, or null when they are simply waiting.
     *
     * stage: approved | surgery | in_surgery | transplanted | fell_through
     */
    public static function current(User $patient): ?array
    {
        $case = self::cases($patient)->first();
        // Transplants can also be recorded without an approval case (older and
        // imported records).
        $loose = Organ::where('recipient_user_id', $patient->id)->where('status', 'transplanted')
            ->latest('transplanted_at')->first();

        if (!$case || ($loose && !$case->organRecord && $loose->transplanted_at?->gt(self::decidedAt($case)))) {
            return $loose ? self::transplanted($patient, $loose, $loose->transplanted_at, null) : null;
        }

        if ($case->stage !== 'approved') {
            return self::fellThrough($case, self::decidedAt($case));
        }

        $organ = $case->organRecord;
        $booking = self::booking($case);

        if ($organ?->status === 'transplanted' || $booking?->status === 'completed') {
            // Surgery can be marked complete before its booked end; never show a future date.
            return self::transplanted($patient, $organ, $organ?->transplanted_at ?? $booking->scheduled_end->min($booking->updated_at), $case);
        }
        if ($organ?->isTerminal()) {
            return self::fellThrough($case, $organ->discarded_at ?? $organ->updated_at);
        }

        return self::base($case) + [
            'stage'         => match ($booking?->status) { 'scheduled' => 'surgery', 'in_progress' => 'in_surgery', default => 'approved' },
            'approvedAt'    => self::iso($case->approved_at),
            'surgery'       => $booking ? self::surgery($case, $booking) : null,
            'response'      => $case->patient_response,
            'respondedAt'   => self::iso($case->patient_responded_at),
        ];
    }

    /**
     * Match steps for the case history: [when, title, tone, detail].
     *
     * @return array<int, array{0: mixed, 1: string, 2: string, 3: ?string}>
     */
    public static function events(User $patient): array
    {
        $events = [];
        $seenOrgans = [];

        foreach (self::cases($patient)->reverse() as $case) {
            $organ = self::organName($case->organ);

            if ($case->stage !== 'approved' && !$case->isReleased()) {
                $events[] = [self::decidedAt($case), "A possible {$organ} match did not go ahead", 'info', 'You are still on the waiting list.'];
                continue;
            }

            $events[] = [$case->approved_at, "Your {$organ} match was approved", 'done', null];
            foreach ($case->calls->sortBy('id') as $call) {
                $events[] = $call->outcome === 'answered'
                    ? [$call->created_at, 'Your hospital spoke to you by phone', 'done', null]
                    : [$call->created_at, 'Your hospital tried to call you', 'action', null];
            }
            if ($case->patient_responded_at) {
                $events[] = $case->patient_response === 'ready'
                    ? [$case->patient_responded_at, 'You told your hospital you are ready', 'done', null]
                    : [$case->patient_responded_at, 'You told your hospital you cannot come', 'action', $case->patientReasonLabel()];
            }
            foreach ($case->bookings->sortBy('id') as $b) {
                $events[] = [$b->created_at, 'Surgery scheduled', 'done', 'For '.$b->scheduled_start->format('l, j F Y \a\t H:i')];
                if ($b->status === 'cancelled') {
                    $events[] = [$b->updated_at, 'Surgery date cancelled', 'action', null];
                }
            }

            if ($case->isReleased()) {
                $events[] = [self::decidedAt($case), "Your {$organ} match did not go ahead", 'negative', 'You are still on the waiting list.'];
            }

            $record = $case->organRecord;
            if ($record) {
                $seenOrgans[] = $record->id;
                if ($record->isTerminal() && $record->status !== 'transplanted') {
                    $events[] = [$record->discarded_at ?? $record->updated_at, "Your {$organ} match did not go ahead", 'negative', 'You are still on the waiting list.'];
                }
            }
        }

        foreach (Organ::where('recipient_user_id', $patient->id)->where('status', 'transplanted')->get() as $o) {
            $events[] = [$o->transplanted_at, ucfirst(self::organName($o->organ_type)).' transplant recorded', 'done', null];
        }

        return $events;
    }

    /** The approved case the patient may answer for, or null. */
    public static function answerable(User $patient): ?CaseApproval
    {
        $now = self::current($patient);

        return $now && in_array($now['stage'], self::ANSWERABLE, true) ? CaseApproval::find($now['caseId']) : null;
    }

    // ---- helpers ------------------------------------------------------------

    /** Closed cases only, newest decision first. Open ones are never mentioned. */
    private static function cases(User $patient): Collection
    {
        return CaseApproval::where('recipient_user_id', $patient->id)
            ->whereIn('stage', CaseApproval::TERMINAL)
            ->with(['organRecord', 'bookings', 'calls'])
            ->get()
            ->sortByDesc(fn (CaseApproval $c) => [self::decidedAt($c)->timestamp, $c->id])
            ->values();
    }

    private static function decidedAt(CaseApproval $case): Carbon
    {
        return Carbon::parse(match ($case->stage) {
            'approved' => $case->approved_at,
            'rejected' => $case->rejected_at,
            default    => $case->offer_responded_at,
        } ?? $case->updated_at);
    }

    /** The surgery that counts: the patient's own hospital first, then the newest. */
    private static function booking(CaseApproval $case): ?SurgeryBooking
    {
        return $case->bookings->where('status', '!=', 'cancelled')
            ->sortByDesc(fn ($b) => [(int) $b->hospital_id === $case->patientHospitalId() ? 1 : 0, $b->id])
            ->first();
    }

    private static function base(CaseApproval $case): array
    {
        return ['caseId' => $case->id, 'organ' => $case->organ];
    }

    private static function surgery(CaseApproval $case, SurgeryBooking $b): array
    {
        return [
            'start' => self::iso($b->scheduled_start),
            // A booking made by the other centre would name the donor's hospital,
            // so the patient is told to ask their own.
            'place' => (int) $b->hospital_id === $case->patientHospitalId()
                ? (User::with('hospitalProfile')->find($b->hospital_id)?->hospitalProfile?->hospital_name ?? User::whereKey($b->hospital_id)->value('name'))
                : null,
        ];
    }

    private static function fellThrough(CaseApproval $case, $at): ?array
    {
        $at = Carbon::parse($at);
        if ($at->lt(now()->subDays(self::FELL_THROUGH_DAYS))) return null;

        return self::base($case) + ['stage' => 'fell_through', 'endedAt' => self::iso($at)];
    }

    private static function transplanted(User $patient, ?Organ $organ, $at, ?CaseApproval $case): ?array
    {
        $type = strtolower((string) ($organ?->organ_type ?? $case?->organ));

        // Waiting again: the new organ failed, or they are listed for another one.
        $needs = strtolower((string) $patient->recipientProfile?->organ_needed);
        if ($needs !== '' && $needs !== $type) return null;
        if ($organ && TransplantFollowUp::where('organ_id', $organ->id)->where('graft_status', 'failed')->exists()) return null;

        $next = $organ ? TransplantFollowUpAppointment::where('organ_id', $organ->id)->where('status', 'scheduled')
            ->where('scheduled_at', '>=', now())->orderBy('scheduled_at')->first() : null;

        return [
            'caseId'         => $case?->id,
            'organ'          => $type,
            'stage'          => 'transplanted',
            'approvedAt'     => self::iso($case?->approved_at),
            'transplantedAt' => self::iso($at),
            'nextFollowUp'   => $next ? ['at' => self::iso($next->scheduled_at), 'place' => $next->location] : null,
        ];
    }

    private static function organName(?string $organ): string
    {
        return $organ ? strtolower($organ) : 'organ';
    }

    private static function iso($at): ?string
    {
        return $at ? Carbon::parse($at)->toIso8601String() : null;
    }
}

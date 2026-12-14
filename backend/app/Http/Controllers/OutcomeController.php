<?php

namespace App\Http\Controllers;

use App\Mail\OutcomeAppointmentNoticeMail;
use App\Models\Notification;
use App\Models\Organ;
use App\Models\TransplantFollowUpAppointment;
use App\Models\TransplantFollowUpAppointmentNotice;
use App\Models\TransplantFollowUp;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\OutcomeAnalytics;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;

/**
 * Module 10 — Post-Transplant Outcome Analytics.
 *
 * 10.0 Follow-up recording (transplants(), record()) - the data everything
 *      else here is computed from. Without it there is nothing to analyse.
 * 10.1 Outcome correlation dashboard (dashboard()).
 * 10.2 Risk trend analysis (riskTrends()).
 * 10.3 De-identified survival export (exportCsv()).
 *
 * Access follows Modules 7-9: the transplant centre's own staff act on its
 * patients, the auditor reads its own hospital, and the super admin sees
 * network aggregates only - never a named patient.
 */
class OutcomeController extends Controller
{
    public function __construct(private OutcomeAnalytics $analytics) {}

    /**
     * Which transplant centre the caller may see. Null = the whole network
     * (super admin, aggregates only).
     */
    private function scope(Request $request, bool $forWrite): ?int
    {
        $u = $request->user();

        if ($u->role === 'super_admin') {
            if ($forWrite) abort(403, 'Super admins supervise the network; they do not record patient follow-ups.');
            return null;
        }

        if ($u->role === 'hospital') return (int) $u->id;

        if (in_array($u->role, ['admin', 'doctor', 'auditor'], true)) {
            if (empty($u->linked_hospital_id)) {
                abort(403, 'Your account is not linked to a hospital, so it has no transplant outcomes.');
            }
            if ($forWrite && $u->role === 'auditor') {
                abort(403, 'Auditors have read-only access.');
            }
            return (int) $u->linked_hospital_id;
        }

        abort(403, 'Outcome analytics access denied.');
    }

    private function denyIdentifiableToSupervisor(Request $request): void
    {
        if ($request->user()->role === 'super_admin') {
            abort(403, 'Super admins see network-level outcome figures only. Patient follow-ups belong to the transplant centre.');
        }
    }

    private function horizon(Request $request): string
    {
        $keys = TransplantFollowUp::milestoneKeys();
        $h = (string) $request->query('horizon', in_array('1y', $keys, true) ? '1y' : end($keys));
        if (!in_array($h, $keys, true)) abort(422, 'Unknown follow-up horizon.');
        return $h;
    }

    private function meta(): array
    {
        return [
            'milestones'    => collect(TransplantFollowUp::milestoneKeys())->map(fn ($k) => [
                'key' => $k, 'label' => config("outcomes.milestones.{$k}.label"), 'days' => TransplantFollowUp::milestoneDays($k),
            ])->values(),
            'complications' => collect(config('outcomes.complications'))->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values(),
            'min_sample_rate'        => (int) config('outcomes.min_sample_rate'),
            'min_sample_correlation' => (int) config('outcomes.min_sample_correlation'),
        ];
    }

    // ------------------------------------------------------- 10.0 follow-ups

    /**
     * GET /api/outcomes/transplants?filter=all|due|overdue
     *
     * The centre's transplants with each checkpoint's state, so the follow-up
     * clinic can see at a glance who is due.
     */
    public function transplants(Request $request): JsonResponse
    {
        $this->denyIdentifiableToSupervisor($request);
        $scope = $this->scope($request, false);
        $filter = $request->query('filter', 'all');

        $rows = $this->analytics->rowsFor($scope);
        $names = \App\Models\User::whereIn('id', array_filter(array_column($rows, 'recipient_user_id')))->pluck('name', 'id');
        $appointments = TransplantFollowUpAppointment::with('scheduler:id,name')
            ->whereIn('organ_id', array_column($rows, 'organ_id'))
            ->get()
            ->groupBy('organ_id');
        $latestNotices = TransplantFollowUpAppointmentNotice::whereIn(
            'appointment_id',
            $appointments->flatten()->pluck('id')
        )->orderByDesc('id')->get()->unique('appointment_id')->keyBy('appointment_id');

        $out = [];
        $counts = ['due' => 0, 'overdue' => 0, 'recorded' => 0];

        foreach (array_reverse($rows) as $r) {
            $milestones = $this->milestoneStates($r);
            foreach ($milestones as &$milestone) {
                $appointment = ($appointments[$r['organ_id']] ?? collect())
                    ->firstWhere('milestone', $milestone['key']);
                $notice = $appointment ? $latestNotices->get($appointment->id) : null;
                $milestone['appointment'] = $appointment ? [
                    'id'           => $appointment->id,
                    'scheduled_at' => $appointment->scheduled_at->toIso8601String(),
                    'timezone'     => $appointment->timezone,
                    'status'       => $appointment->status,
                    'location'     => $appointment->location,
                    'notes'        => $appointment->notes,
                    'scheduled_by' => optional($appointment->scheduler)->name,
                    'email_status' => $notice?->email_status,
                    'in_app_status'=> $notice?->in_app_status,
                ] : null;
            }
            unset($milestone);
            foreach ($milestones as $m) {
                if (isset($counts[$m['state']])) $counts[$m['state']]++;
            }

            $states = array_column($milestones, 'state');
            if ($filter === 'due' && !in_array('due', $states, true) && !in_array('overdue', $states, true)) continue;
            if ($filter === 'overdue' && !in_array('overdue', $states, true)) continue;

            $last = collect($r['follow_ups'])->sortBy(fn ($f) => TransplantFollowUp::milestoneIndex($f->milestone))->last();

            $out[] = [
                'organ_id'         => $r['organ_id'],
                'reference'        => $r['reference'],
                'organ_type'       => $r['organ_type'],
                'recipient'        => $r['recipient_user_id'] ? ['id' => $r['recipient_user_id'], 'name' => $names[$r['recipient_user_id']] ?? '—'] : null,
                'transplanted_at'  => $r['transplanted_at']->toIso8601String(),
                'ischemia_minutes' => $r['ischemia_minutes'],
                'ischemia_pct'     => round($r['ischemia_ratio'] * 100),
                'urgency'          => $r['urgency'],
                'milestones'       => $milestones,
                'latest'           => $last ? ['milestone' => $last->milestone, 'patient_status' => $last->patient_status, 'graft_status' => $last->graft_status] : null,
            ];
        }

        return response()->json([
            'data'      => $out,
            'counts'    => $counts,
            'meta'      => $this->meta(),
            'read_only' => $request->user()->role === 'auditor',
        ]);
    }

    /**
     * POST /api/outcomes/transplants/{organId}/appointments
     *
     * Create or reschedule the centre's visit for one checkpoint. A checkpoint
     * can have at most one active appointment, so repeated submissions safely
     * update the existing booking instead of creating duplicates.
     */
    public function scheduleAppointment(Request $request, int $organId): JsonResponse
    {
        $scope = $this->scope($request, true);
        $data = $request->validate([
            'milestone'   => ['required', Rule::in(TransplantFollowUp::milestoneKeys())],
            'scheduled_at'=> 'required|date',
            'timezone'    => ['nullable', 'timezone'],
            'location'    => ['nullable', 'string', 'max:180', MeaningfulText::freeText()],
            'notes'       => ['nullable', 'string', 'max:1000', MeaningfulText::freeText()],
        ]);
        $timezone = $data['timezone'] ?? config('app.timezone', 'UTC');
        $scheduledAt = Carbon::parse($data['scheduled_at'], $timezone)->utc();
        if (!$scheduledAt->isFuture()) {
            return response()->json(['message' => 'Choose an appointment time in the future.'], 422);
        }

        $organ = Organ::with('approval:id,recipient_hospital_id')->findOrFail($organId);
        if ($organ->status !== 'transplanted' || !$organ->transplanted_at) {
            return response()->json(['message' => 'Appointments can only be scheduled for a completed transplant.'], 422);
        }
        if (OutcomeAnalytics::centreFor($organ) !== $scope) {
            return response()->json(['message' => 'Only the transplant centre can schedule this follow-up.'], 403);
        }

        $milestone = $data['milestone'];
        $existingFollowUps = TransplantFollowUp::where('organ_id', $organ->id)->get();
        if ($existingFollowUps->contains('milestone', $milestone)) {
            return response()->json(['message' => 'This follow-up has already been assessed.'], 422);
        }
        $milestoneIndex = TransplantFollowUp::milestoneIndex($milestone);
        foreach ($existingFollowUps as $followUp) {
            if ($followUp->patient_status === 'deceased'
                && TransplantFollowUp::milestoneIndex($followUp->milestone) < $milestoneIndex) {
                return response()->json(['message' => 'No appointment is needed after a previously recorded death.'], 422);
            }
        }

        $result = DB::transaction(function () use ($data, $milestone, $organ, $request, $scope, $scheduledAt, $timezone) {
            $appointment = TransplantFollowUpAppointment::where('organ_id', $organ->id)
                ->where('milestone', $milestone)
                ->lockForUpdate()
                ->first();
            $created = !$appointment;
            $wasCancelled = $appointment?->status === 'cancelled';
            $location = $data['location'] ?? null;
            $notes = $data['notes'] ?? null;
            $changed = $created || $wasCancelled
                || $appointment->getRawOriginal('scheduled_at') !== $scheduledAt->format('Y-m-d H:i:s')
                || $appointment->timezone !== $timezone
                || $appointment->location !== $location
                || $appointment->notes !== $notes;

            if (!$changed) {
                return ['appointment' => $appointment, 'created' => false, 'changed' => false, 'event' => null, 'notice' => null];
            }

            $appointment ??= new TransplantFollowUpAppointment();
            $appointment->fill([
                'organ_id' => $organ->id,
                'hospital_id' => $scope,
                'milestone' => $milestone,
                'scheduled_at' => $scheduledAt,
                'timezone' => $timezone,
                'status' => 'scheduled',
                'location' => $location,
                'notes' => $notes,
                'scheduled_by' => $request->user()->id,
                'cancelled_at' => null,
                'cancelled_by' => null,
            ]);
            $appointment->save();

            $event = ($created || $wasCancelled) ? 'booked' : 'rescheduled';
            $notice = $this->createAppointmentNotice($appointment, $organ, $event);

            return compact('appointment', 'created', 'changed', 'event', 'notice');
        });

        if ($result['changed']) {
            $appointment = $result['appointment'];
            ActivityLogger::logActivity(
                'outcome_appointment_'.$result['event'],
                'Follow-up appointment '.$result['event'],
                "{$milestone} follow-up appointment for organ {$organ->reference}",
                ['actor_id' => $request->user()->id, 'scope_hospital_id' => $scope]
            );
            $this->dispatchAppointmentEmail($result['notice']);
        }

        return response()->json([
            'data' => [
                'id' => $result['appointment']->id,
                'milestone' => $result['appointment']->milestone,
                'scheduled_at' => $result['appointment']->scheduled_at->toIso8601String(),
                'timezone' => $result['appointment']->timezone,
                'status' => $result['appointment']->status,
                'location' => $result['appointment']->location,
                'notes' => $result['appointment']->notes,
                'email_status' => $result['notice']['notice']->email_status ?? null,
            ],
            'created' => $result['created'],
            'changed' => $result['changed'],
            'event' => $result['event'],
        ], $result['created'] ? 201 : 200);
    }

    /**
     * POST /api/outcomes/transplants/{organId}/appointments/{milestone}/cancel
     */
    public function cancelAppointment(Request $request, int $organId, string $milestone): JsonResponse
    {
        $scope = $this->scope($request, true);
        if (!in_array($milestone, TransplantFollowUp::milestoneKeys(), true)) {
            return response()->json(['message' => 'Unknown follow-up checkpoint.'], 422);
        }

        $organ = Organ::with('approval:id,recipient_hospital_id')->findOrFail($organId);
        if ($organ->status !== 'transplanted' || OutcomeAnalytics::centreFor($organ) !== $scope) {
            return response()->json(['message' => 'Only the transplant centre can cancel this appointment.'], 403);
        }
        if (TransplantFollowUp::where('organ_id', $organ->id)->where('milestone', $milestone)->exists()) {
            return response()->json(['message' => 'This follow-up has already been assessed.'], 422);
        }

        $result = DB::transaction(function () use ($organ, $milestone, $request) {
            $appointment = TransplantFollowUpAppointment::where('organ_id', $organ->id)
                ->where('milestone', $milestone)
                ->lockForUpdate()
                ->firstOrFail();

            if ($appointment->status === 'cancelled') {
                return ['appointment' => $appointment, 'changed' => false, 'notice' => null];
            }
            if ($appointment->scheduled_at->isPast()) {
                abort(422, 'A past appointment cannot be cancelled from this screen.');
            }

            $appointment->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $request->user()->id,
            ]);
            $notice = $this->createAppointmentNotice($appointment, $organ, 'cancelled');

            return ['appointment' => $appointment, 'changed' => true, 'notice' => $notice];
        });

        if ($result['changed']) {
            ActivityLogger::logActivity(
                'outcome_appointment_cancelled',
                'Follow-up appointment cancelled',
                "{$milestone} follow-up appointment for organ {$organ->reference}",
                ['actor_id' => $request->user()->id, 'scope_hospital_id' => $scope]
            );
            $this->dispatchAppointmentEmail($result['notice']);
        }

        return response()->json([
            'data' => [
                'id' => $result['appointment']->id,
                'milestone' => $result['appointment']->milestone,
                'status' => $result['appointment']->status,
            ],
            'changed' => $result['changed'],
        ]);
    }

    /**
     * Persist the in-app notice and a separate email-delivery record in the same
     * transaction as the booking change. Email delivery itself runs after the
     * response so SMTP outages never turn a valid booking into a failed request.
     */
    private function createAppointmentNotice(
        TransplantFollowUpAppointment $appointment,
        Organ $organ,
        string $event
    ): array {
        $recipient = $organ->recipient_user_id
            ? User::with('recipientProfile')->find($organ->recipient_user_id)
            : null;
        $hospital = User::with('hospitalProfile')->find(OutcomeAnalytics::centreFor($organ));
        $profile = $hospital?->hospitalProfile;
        $hospitalName = $profile?->hospital_name ?: ($hospital?->name ?: 'Transplant centre');
        $hospitalAddress = trim(implode(', ', array_filter([
            $profile?->hospital_address,
            $profile?->city,
        ]))) ?: 'Please contact the hospital to confirm its address.';
        $hospitalPhone = $hospital?->phone;
        $milestoneLabel = config("outcomes.milestones.{$appointment->milestone}.label", $appointment->milestone);
        $dateTime = $appointment->scheduled_at
            ->copy()
            ->timezone($appointment->timezone ?: 'UTC');
        $clinicLocation = $appointment->location
            ?: "Please contact {$hospitalName} to confirm the clinic or room.";
        $eventLabel = match ($event) {
            'rescheduled' => 'rescheduled',
            'cancelled' => 'cancelled',
            default => 'booked',
        };
        $details = [
            'subject' => ucfirst($eventLabel).' follow-up appointment | ODCAT',
            'heading' => 'Your follow-up appointment has been '.$eventLabel,
            'intro' => match ($event) {
                'rescheduled' => 'Your care team has updated your follow-up appointment. Here are the current details.',
                'cancelled' => 'Your care team has cancelled this follow-up appointment. Contact the hospital if you need help arranging another visit.',
                default => 'Your care team has arranged a follow-up appointment. Please keep these details for your visit.',
            },
            'patient_name' => $recipient?->recipientProfile?->patient_name ?: ($recipient?->name ?: 'patient'),
            'milestone' => $milestoneLabel,
            'date_time' => $dateTime->format('D, j M Y \a\t g:i A'),
            'timezone' => $appointment->timezone ?: 'UTC',
            'clinic_location' => $clinicLocation,
            'hospital_name' => $hospitalName,
            'hospital_address' => $hospitalAddress,
            'hospital_phone' => $hospitalPhone,
            'account_url' => rtrim((string) config('app.frontend_url'), '/'),
        ];

        $notification = null;
        $inAppStatus = 'skipped_no_recipient';
        $emailStatus = 'skipped_no_recipient';
        if ($recipient && $recipient->hasRole('recipient')) {
            $message = "Your {$milestoneLabel} follow-up appointment has been {$eventLabel} for {$details['date_time']} ({$details['timezone']}). "
                ."Appointment clinic or location: {$clinicLocation}. "
                ."Hospital where you received treatment: {$hospitalName} — {$hospitalAddress}"
                .($hospitalPhone ? " Phone: {$hospitalPhone}." : '');
            $appEnabled = $recipient->notification_prefs['appNotifications']
                ?? $recipient->app_notifications
                ?? true;
            if ($appEnabled) {
                $notification = Notification::create([
                    'user_id' => $recipient->id,
                    'type' => 'outcome_appointment_'.$event,
                    'title' => $details['heading'],
                    'message' => $message,
                    'data' => [
                        'appointment_id' => $appointment->id,
                        'event' => $event,
                        'milestone' => $appointment->milestone,
                        'scheduled_at' => $appointment->scheduled_at->toIso8601String(),
                        'timezone' => $appointment->timezone,
                        'clinic_location' => $appointment->location,
                        'hospital_name' => $hospitalName,
                        'hospital_address' => $hospitalAddress,
                    ],
                    'is_persistent' => true,
                ]);
                $inAppStatus = 'sent';
            } else {
                $inAppStatus = 'skipped_preference';
            }

            $emailEnabled = $recipient->notification_prefs['emailNotifications']
                ?? $recipient->email_notifications
                ?? true;
            if (!$emailEnabled) {
                $emailStatus = 'skipped_preference';
            } elseif (!$recipient->email_verified_at) {
                $emailStatus = 'skipped_unverified';
            } elseif (!$recipient->email) {
                $emailStatus = 'skipped_missing_email';
            } else {
                $emailStatus = 'pending';
            }
        }

        $notice = TransplantFollowUpAppointmentNotice::create([
            'appointment_id' => $appointment->id,
            'notification_id' => $notification?->id,
            'event' => $event,
            'in_app_status' => $inAppStatus,
            'email_status' => $emailStatus,
        ]);

        return [
            'notice' => $notice,
            'recipient_email' => $emailStatus === 'pending' ? $recipient->email : null,
            'details' => $details,
        ];
    }

    private function dispatchAppointmentEmail(?array $delivery): void
    {
        if (!$delivery || $delivery['notice']->email_status !== 'pending') return;

        $noticeId = $delivery['notice']->id;
        $recipientEmail = $delivery['recipient_email'];
        $details = $delivery['details'];

        dispatch(function () use ($noticeId, $recipientEmail, $details) {
            $notice = TransplantFollowUpAppointmentNotice::find($noticeId);
            if (!$notice || $notice->email_status !== 'pending') return;

            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $notice->update(['email_attempts' => $attempt]);
                try {
                    Mail::to($recipientEmail)->send(new OutcomeAppointmentNoticeMail($details));
                } catch (\Throwable $e) {
                    if ($attempt < 3) {
                        usleep(250000 * $attempt);
                        continue;
                    }

                    $notice->update([
                        'email_status' => 'failed',
                        'email_error' => get_class($e),
                    ]);
                    Log::warning('Follow-up appointment email delivery failed after retries', [
                        'appointment_notice_id' => $noticeId,
                        'exception' => get_class($e),
                    ]);
                    return;
                }

                try {
                    $notice->update([
                        'email_status' => 'sent',
                        'email_sent_at' => now(),
                        'email_error' => null,
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Follow-up appointment email sent but delivery status could not be updated', [
                        'appointment_notice_id' => $noticeId,
                        'exception' => get_class($e),
                    ]);
                }
                return;
            }
        })->afterResponse();
    }

    /** Each checkpoint's state for one transplant: recorded / due / overdue / upcoming / closed. */
    private function milestoneStates(array $r): array
    {
        $early   = (int) config('outcomes.early_window_days', 14);
        $overdue = (int) config('outcomes.overdue_after_days', 30);
        $diedAt  = null;

        foreach ($r['follow_ups'] as $k => $f) {
            if ($f->patient_status === 'deceased') {
                $i = TransplantFollowUp::milestoneIndex($k);
                $diedAt = $diedAt === null ? $i : min($diedAt, $i);
            }
        }

        $out = [];
        foreach (TransplantFollowUp::milestoneKeys() as $i => $k) {
            $due = $r['transplanted_at']->copy()->addDays(TransplantFollowUp::milestoneDays($k))->startOfDay();
            $f = $r['follow_ups'][$k] ?? null;

            if ($f)                                    $state = 'recorded';
            elseif ($diedAt !== null && $i > $diedAt)  $state = 'closed';     // no follow-up after death
            elseif (now()->lt($due->copy()->subDays($early))) $state = 'upcoming';
            elseif (now()->gt($due->copy()->addDays($overdue))) $state = 'overdue';
            else                                       $state = 'due';

            $out[] = [
                'key'       => $k,
                'label'     => config("outcomes.milestones.{$k}.label"),
                'due_on'    => $due->toDateString(),
                'state'     => $state,
                'follow_up' => $f ? $this->presentFollowUp($f) : null,
            ];
        }
        return $out;
    }

    private function presentFollowUp(TransplantFollowUp $f): array
    {
        return [
            'id'             => $f->id,
            'milestone'      => $f->milestone,
            'patient_status' => $f->patient_status,
            'graft_status'   => $f->graft_status,
            'complications'  => $f->complications ?? [],
            'cause_of_death' => $f->cause_of_death,
            'notes'          => $f->notes,
            'assessed_on'    => $f->assessed_on?->toDateString(),
            'recorded_by'    => optional($f->recorder)->name,
            'updated_at'     => $f->updated_at?->toIso8601String(),
        ];
    }

    /**
     * POST /api/outcomes/transplants/{organId}/follow-ups
     *
     * Records (or corrects) one checkpoint. The consistency rules below are the
     * reason this is not a plain insert: a record that says the patient died at
     * 6 months and was alive at 1 year would silently corrupt every survival
     * figure computed from it.
     */
    public function record(Request $request, int $organId): JsonResponse
    {
        $scope = $this->scope($request, true);

        $data = $request->validate([
            'milestone'       => ['required', Rule::in(TransplantFollowUp::milestoneKeys())],
            'patient_status'  => 'required|in:alive,deceased',
            'graft_status'    => 'required|in:functioning,failed',
            'complications'   => 'nullable|array',
            'complications.*' => ['string', Rule::in(array_keys(config('outcomes.complications')))],
            'cause_of_death'  => ['nullable', 'string', 'min:3', 'max:500', 'required_if:patient_status,deceased', MeaningfulText::label()],
            'notes'           => ['nullable', 'string', 'max:2000', MeaningfulText::freeText()],
            'assessed_on'     => 'required|date|before_or_equal:today',
        ], [
            'cause_of_death.required_if'   => 'Please record the cause of death.',
            'complications.*.in'           => 'Choose complications from the list provided.',
            'assessed_on.before_or_equal'  => 'The assessment date cannot be in the future.',
        ]);

        $organ = Organ::with('approval:id,recipient_hospital_id')->findOrFail($organId);

        if ($organ->status !== 'transplanted' || !$organ->transplanted_at) {
            return response()->json(['message' => 'Follow-ups can only be recorded for an organ that has been transplanted.'], 422);
        }
        if (OutcomeAnalytics::centreFor($organ) !== $scope) {
            return response()->json(['message' => 'Only the transplant centre that implanted this organ records its follow-ups.'], 403);
        }

        $m = $data['milestone'];
        $due = $organ->transplanted_at->copy()->addDays(TransplantFollowUp::milestoneDays($m))->startOfDay();
        $opens = $due->copy()->subDays((int) config('outcomes.early_window_days', 14));
        $label = config("outcomes.milestones.{$m}.label");

        if (now()->lt($opens)) {
            return response()->json(['message' => "The {$label} follow-up cannot be recorded before " . $opens->format('j M Y') . '.'], 422);
        }

        $assessed = Carbon::parse($data['assessed_on']);
        if ($assessed->lt($organ->transplanted_at->copy()->startOfDay())) {
            return response()->json([
                'message' => 'The assessment date cannot be before the transplant.',
                'errors'  => ['assessed_on' => ['The assessment date cannot be before the transplant.']],
            ], 422);
        }

        // Consistency with the other checkpoints of the same transplant.
        $idx = TransplantFollowUp::milestoneIndex($m);
        $others = TransplantFollowUp::where('organ_id', $organ->id)->where('milestone', '!=', $m)->get();

        foreach ($others as $o) {
            $oi = TransplantFollowUp::milestoneIndex($o->milestone);
            $ol = config("outcomes.milestones.{$o->milestone}.label");

            if ($oi < $idx && $o->patient_status === 'deceased') {
                return response()->json(['message' => "The patient is already recorded as deceased at the {$ol} follow-up, so no later follow-up can be recorded."], 422);
            }
            if ($oi > $idx && $data['patient_status'] === 'deceased' && $o->patient_status === 'alive') {
                return response()->json(['message' => "The {$ol} follow-up records the patient as alive, which contradicts a death at {$label}. Correct that record first."], 422);
            }
            if ($oi < $idx && $o->graft_status === 'failed' && $data['graft_status'] === 'functioning') {
                return response()->json(['message' => "The graft is recorded as failed at {$ol}. A failed graft does not recover; a re-transplant is recorded as a new organ."], 422);
            }
            if ($oi > $idx && $data['graft_status'] === 'failed' && $o->graft_status === 'functioning') {
                return response()->json(['message' => "The {$ol} follow-up records the graft as functioning, which contradicts a failure at {$label}. Correct that record first."], 422);
            }
        }

        $existing = TransplantFollowUp::where('organ_id', $organ->id)->where('milestone', $m)->first();

        $f = TransplantFollowUp::updateOrCreate(
            ['organ_id' => $organ->id, 'milestone' => $m],
            [
                'hospital_id'       => $scope,
                'recipient_user_id' => $organ->recipient_user_id,
                'patient_status'    => $data['patient_status'],
                'graft_status'      => $data['graft_status'],
                'complications'     => array_values(array_unique($data['complications'] ?? [])),
                'cause_of_death'    => $data['patient_status'] === 'deceased' ? $data['cause_of_death'] : null,
                'notes'             => $data['notes'] ?? null,
                'assessed_on'       => $assessed->toDateString(),
                'recorded_by'       => $request->user()->id,
            ]
        );

        ActivityLogger::logActivity(
            $existing ? 'outcome_corrected' : 'outcome_recorded',
            $existing ? 'Follow-up corrected' : 'Follow-up recorded',
            "{$label} follow-up for organ {$organ->reference}",
            ['actor_id' => $request->user()->id, 'scope_hospital_id' => $scope]
        );

        // Public figures (Module 12) and governance (Module 11) are cached.
        Cache::flush();

        return response()->json(['data' => $this->presentFollowUp($f->fresh('recorder'))], $existing ? 200 : 201);
    }

    // --------------------------------------------------------- 10.1 / 10.2

    /** GET /api/outcomes/dashboard?horizon=1y */
    public function dashboard(Request $request): JsonResponse
    {
        $scope = $this->scope($request, false);
        $h = $this->horizon($request);

        return response()->json($this->analytics->dashboard($scope, $h) + [
            'meta'     => $this->meta(),
            'network'  => $scope === null,
            // A hospital's own figures beside the network's, so "92%" has something to be read against.
            'baseline' => $scope === null ? null : $this->analytics->summary($this->analytics->rows(), $h),
        ]);
    }

    /** GET /api/outcomes/risk-trends?quarters=8 */
    public function riskTrends(Request $request): JsonResponse
    {
        $scope = $this->scope($request, false);
        $data = $request->validate(['quarters' => 'sometimes|integer|min:2|max:20']);

        return response()->json($this->analytics->riskTrends($scope, (int) ($data['quarters'] ?? 8)) + ['network' => $scope === null]);
    }

    // --------------------------------------------------------------- 10.3

    /**
     * GET /api/outcomes/export.csv
     *
     * De-identified by construction (see OutcomeAnalytics::exportRows), which is
     * why the super admin may download it even though it cannot see patients:
     * there are none in it.
     */
    public function exportCsv(Request $request): Response
    {
        $scope = $this->scope($request, false);
        $rows = $this->analytics->exportRows($scope);

        // Neutralise spreadsheet formula injection: a cell starting with = + @
        // is executed by Excel. Hospital names are user-supplied text.
        $cell = function ($v) {
            $s = (string) $v;
            if ($s !== '' && in_array($s[0], ['=', '+', '@'], true)) $s = "'" . $s;
            return '"' . str_replace('"', '""', $s) . '"';
        };

        $csv = '';
        foreach ($rows as $row) $csv .= implode(',', array_map($cell, $row)) . "\r\n";

        ActivityLogger::logActivity('outcome_export', 'Survival data exported',
            (count($rows) - 1) . ' de-identified transplant rows', ['actor_id' => $request->user()->id, 'scope_hospital_id' => $scope]);

        $name = 'transplant_survival_' . ($scope === null ? 'network' : "hospital_{$scope}") . '_' . now()->format('Y-m-d') . '.csv';

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
        ]);
    }
}

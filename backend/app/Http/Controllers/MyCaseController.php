<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\CaseApproval;
use App\Models\Document;
use App\Models\Notification;
use App\Models\PatientReport;
use App\Models\RecipientProfile;
use App\Models\User;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;
use App\Rules\ValidPhone;
use App\Services\ActivityLogger;
use App\Services\MatchJourney;
use App\Services\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Self-service actions a donor or recipient takes on their own case, and the
 * plain-language history of that case.
 *
 * Every route here acts on the signed-in user only; there is no user id in
 * the URL, so one person can never act on another's record.
 */
class MyCaseController extends Controller
{
    /** Organs and tissues a donor can pledge (matches src/utils/organs.js). */
    public const PLEDGEABLE = [
        'kidney', 'liver', 'heart', 'lung', 'pancreas', 'intestine',
        'cornea', 'bone marrow', 'heart valve', 'bone', 'skin', 'tendon', 'blood vessel',
    ];

    /** What a living person can give. Everything else is donated after death only. */
    public const LIVING_DONATABLE = ['kidney', 'liver', 'bone marrow'];

    /** Activity types that describe a step in someone's own case, with patient-facing wording. */
    private const CASE_EVENTS = [
        'donor_approved'         => ['Registration approved', 'done'],
        'recipient_approved'     => ['Case approved: you are on the waiting list', 'done'],
        'donor_rejected'         => ['Registration not approved', 'negative'],
        'recipient_rejected'     => ['Case not approved', 'negative'],
        'donor_request_infod'    => ['Hospital asked for more information', 'action'],
        'recipient_request_infod' => ['Hospital asked for more information', 'action'],
        'recipient_case_updated' => ['Your hospital updated your medical details', 'info'],
        'donor_decision_changed' => ['You changed your donation decision', 'info'],
        'donor_withdrew'         => ['You withdrew your registration', 'negative'],
        'donor_rejoined'         => ['You rejoined the donor register', 'done'],
        'donor_next_of_kin_updated' => ['You updated your next of kin', 'info'],
    ];

    public static function caseEventTypes(): array
    {
        return array_keys(self::CASE_EVENTS);
    }

    /** Who a donor can name as next of kin. */
    public const KIN_RELATIONSHIPS = ['Spouse', 'Parent', 'Son or daughter', 'Brother or sister', 'Other relative', 'Friend'];

    /** The recipient's "ready for the call" checklist. */
    public const READINESS_ITEMS = ['phone', 'bag', 'transport', 'medicines', 'stand_in'];

    /** When a patient closes an availability report: [what they are told, what the hospital is told]. */
    private const RESOLVED = [
        'admitted' => ['you are home', 'is out of hospital.'],
        'unwell'   => ['you are feeling better', 'is feeling better.'],
        'away'     => ['you are back', 'is back home.'],
    ];

    /** Changes a waiting patient tells their hospital about. */
    public const CHANGE_KINDS = [
        'admitted'  => 'Admitted to hospital',
        'unwell'    => 'Unwell (infection or fever)',
        'away'      => 'Travelling away from home',
        'medicines' => 'New or changed medicines',
        'other'     => 'Something else',
    ];

    /** PATCH /api/me/donor/decision — change what you pledge, the donation type, or family status. */
    public function updateDecision(Request $request): JsonResponse
    {
        $user = $this->donor($request);
        $profile = $user->donorProfile;

        $data = $request->validate([
            'pledged_organs'   => ['sometimes', 'array', 'min:1'],
            'pledged_organs.*' => ['string', Rule::in(self::PLEDGEABLE)],
            'donation_type'    => ['sometimes', Rule::in(['deceased', 'living', 'both'])],
            'family_informed'  => ['sometimes', 'boolean'],
        ], [
            'pledged_organs.min' => 'Choose at least one organ, or withdraw your registration instead.',
            'pledged_organs.*.in' => 'Please choose organs from the list.',
        ]);

        $organs = array_values(array_unique($data['pledged_organs'] ?? array_map('strtolower', $profile->pledged_organs ?? [])));
        $type = $data['donation_type'] ?? $profile->donation_type ?? 'deceased';

        if ($type === 'living') {
            $afterDeath = array_values(array_diff($organs, self::LIVING_DONATABLE));
            if ($afterDeath) {
                throw ValidationException::withMessages([
                    'donation_type' => [ucfirst(implode(', ', $afterDeath)).' can only be donated after death. Choose "Both" or remove '.(count($afterDeath) === 1 ? 'it' : 'them').'.'],
                ]);
            }
        }

        $changes = [];
        if (array_key_exists('pledged_organs', $data) && $organs !== array_map('strtolower', $profile->pledged_organs ?? [])) {
            $changes['pledged_organs'] = $organs;
        }
        if (array_key_exists('donation_type', $data) && $type !== $profile->donation_type) {
            $changes['donation_type'] = $type;
        }
        if (array_key_exists('family_informed', $data) && (bool) $data['family_informed'] !== (bool) $profile->family_informed) {
            $changes['family_informed'] = (bool) $data['family_informed'];
        }

        if (!$changes) {
            return response()->json(['message' => 'Nothing changed.', 'changed' => false]);
        }

        $profile->update($changes);

        $pledgeChanged = isset($changes['pledged_organs']) || isset($changes['donation_type']);
        if ($pledgeChanged) {
            ActivityLogger::logActivity('donor_decision_changed', 'Donor changed their decision', $user->name, [
                'user_id' => $user->id, 'actor_id' => $user->id, 'scope_hospital_id' => $user->preferred_hospital_id,
                'metadata' => ['organs' => $organs, 'donation_type' => $type],
            ]);
            $living = in_array($type, ['living', 'both'], true) ? ' This includes living donation, so please review it.' : '';
            $this->tellHospital($user, 'donor_decision_changed', 'A donor changed their pledge',
                "{$user->name} now pledges: ".implode(', ', $organs)." ({$type} donation).{$living}");
        }
        ActivityLogger::logAction($user->id, 'donor_decision_changed', null, $changes);

        return response()->json(['message' => $pledgeChanged ? 'Your decision has been updated.' : 'Thank you. Your record is updated.', 'changed' => true]);
    }

    /** POST /api/me/donor/withdraw — leave the donor register. Always allowed. */
    public function withdraw(Request $request): JsonResponse
    {
        $user = $this->donor($request);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500', MeaningfulText::freeText()],
        ]);

        if ($user->donorProfile->withdrawn_at) {
            return response()->json(['message' => 'Your registration is already withdrawn.']);
        }

        $user->donorProfile->update([
            'withdrawn_at' => now(),
            'withdrawal_reason' => isset($data['reason']) ? trim($data['reason']) : null,
        ]);
        \App\Support\DataCache::bump(); // off the matching list at once

        ActivityLogger::logActivity('donor_withdrew', 'Donor withdrew registration', $user->name, [
            'user_id' => $user->id, 'actor_id' => $user->id, 'scope_hospital_id' => $user->preferred_hospital_id,
        ]);
        ActivityLogger::logAction($user->id, 'donor_withdrew', $data['reason'] ?? null);
        $this->tellHospital($user, 'donor_withdrew', 'A donor withdrew their registration',
            "{$user->name} has withdrawn from the donor register and will not be offered for matching.");

        return response()->json(['message' => 'Your registration has been withdrawn. You can rejoin at any time.']);
    }

    /** POST /api/me/donor/rejoin — come back after withdrawing. */
    public function rejoin(Request $request): JsonResponse
    {
        $user = $this->donor($request);

        if (!$user->donorProfile->withdrawn_at) {
            return response()->json(['message' => 'Your registration is already active.']);
        }

        $user->donorProfile->update(['withdrawn_at' => null, 'withdrawal_reason' => null]);
        \App\Support\DataCache::bump();

        ActivityLogger::logActivity('donor_rejoined', 'Donor rejoined the register', $user->name, [
            'user_id' => $user->id, 'actor_id' => $user->id, 'scope_hospital_id' => $user->preferred_hospital_id,
        ]);
        ActivityLogger::logAction($user->id, 'donor_rejoined');
        $this->tellHospital($user, 'donor_rejoined', 'A donor rejoined the register',
            "{$user->name} has rejoined the donor register.");

        return response()->json(['message' => 'Welcome back. Your registration is active again.']);
    }

    /** POST /api/me/recipient/confirm-contact — "my phone and email are correct". */
    public function confirmContact(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->role !== 'recipient' || !$user->recipientProfile) {
            abort(403, 'Only patients on the waiting list confirm their contact details.');
        }
        $user->recipientProfile->update(['contact_confirmed_at' => now()]);
        ActivityLogger::logAction($user->id, 'contact_confirmed');

        return response()->json([
            'message' => 'Thank you. Your hospital can see that your contact details are up to date.',
            'confirmed_at' => $user->recipientProfile->contact_confirmed_at->toIso8601String(),
        ]);
    }

    /** PATCH /api/me/donor/next-of-kin — who the hospital speaks to at the time of donation. */
    public function updateNextOfKin(Request $request): JsonResponse
    {
        $user = $this->donor($request);
        $data = $request->validate([
            'name'         => ['required', 'string', 'max:120', new PersonName],
            'relationship' => ['required', Rule::in(self::KIN_RELATIONSHIPS)],
            'phone'        => ['required', 'string', 'max:30', new ValidPhone],
        ]);

        $user->donorProfile->update([
            'next_of_kin' => trim($data['name']),
            'next_of_kin_relationship' => $data['relationship'],
            'next_of_kin_phone' => trim($data['phone']),
        ]);
        // The timeline shows that it changed, never the person's number.
        ActivityLogger::logActivity('donor_next_of_kin_updated', 'Donor updated next of kin', $user->name, [
            'user_id' => $user->id, 'actor_id' => $user->id, 'scope_hospital_id' => $user->preferred_hospital_id,
        ]);
        ActivityLogger::logAction($user->id, 'donor_next_of_kin_updated');

        return response()->json(['message' => 'Your next of kin has been saved.']);
    }

    /** PATCH /api/me/recipient/readiness — tick items on the "ready for the call" list. */
    public function updateReadiness(Request $request): JsonResponse
    {
        $user = $this->recipient($request);
        $data = $request->validate([
            'items'   => ['required', 'array'],
            'items.*' => ['boolean'],
        ]);
        $unknown = array_diff(array_keys($data['items']), self::READINESS_ITEMS);
        if ($unknown) {
            throw ValidationException::withMessages(['items' => ['Unknown checklist item.']]);
        }

        // Ticks arrive one per click and can overlap; lock the row so one
        // quick tick never overwrites another.
        $list = DB::transaction(function () use ($user, $data) {
            $profile = RecipientProfile::whereKey($user->recipientProfile->id)->lockForUpdate()->first();
            $list = array_merge($profile->readiness_checklist ?? [], array_map('boolval', $data['items']));
            $profile->update(['readiness_checklist' => $list]);
            return $list;
        });

        return response()->json(['message' => 'Saved.', 'checklist' => $list]);
    }

    /** POST /api/me/recipient/report-change — "I'm in hospital", "I'm away", and so on. */
    public function reportChange(Request $request): JsonResponse
    {
        $user = $this->recipient($request);
        if (!$user->preferred_hospital_id) {
            abort(422, 'Choose your hospital first, by completing your registration.');
        }
        $data = $request->validate([
            'kind'  => ['required', Rule::in(array_keys(self::CHANGE_KINDS))],
            'from'  => ['nullable', 'date', 'after:-1 year', 'before:+1 year'],
            'until' => ['nullable', 'date', 'after_or_equal:from', 'before:+1 year'],
            'note'  => [Rule::requiredIf($request->input('kind') === 'other'), 'nullable', 'string', 'max:500', MeaningfulText::freeText()],
        ], [
            'note.required' => 'Please describe the change.',
            'until.after_or_equal' => 'The end date cannot be before the start date.',
        ]);

        $fmt = fn ($d) => Carbon::parse($d)->format('j M Y');
        $summary = self::CHANGE_KINDS[$data['kind']];
        if (!empty($data['from']) && !empty($data['until'])) {
            $summary .= ', '.$fmt($data['from']).' to '.$fmt($data['until']);
        } elseif (!empty($data['from'])) {
            $summary .= ', from '.$fmt($data['from']);
        } elseif (!empty($data['until'])) {
            $summary .= ', until '.$fmt($data['until']);
        }
        $summary .= '.';
        if (!empty($data['note'])) {
            $summary .= ' '.trim($data['note']);
        }

        $report = PatientReport::create([
            'patient_id'  => $user->id,
            'hospital_id' => $user->preferred_hospital_id,
            'kind'        => $data['kind'],
            'starts_on'   => $data['from'] ?? null,
            'ends_on'     => $data['until'] ?? null,
            'note'        => !empty($data['note']) ? trim($data['note']) : null,
            'summary'     => mb_substr($summary, 0, 700),
        ]);

        ActivityLogger::logActivity('recipient_reported_change', 'Patient reported a change', $user->name, [
            'user_id' => $user->id, 'actor_id' => $user->id, 'scope_hospital_id' => $user->preferred_hospital_id,
            'metadata' => ['report_id' => $report->id, 'kind' => $data['kind']],
        ]);
        ActivityLogger::logAction($user->id, 'recipient_reported_change', null, ['report_id' => $report->id, 'kind' => $data['kind']]);

        $this->tellHospital($user, 'patient_reported_change', 'A waiting patient reported a change',
            "{$this->patientLabel($user)}: {$summary}", ['report_id' => $report->id, 'patient_id' => $user->id]);

        return response()->json(['message' => 'Your hospital has been told.', 'summary' => $summary, 'report' => $report->toCard(false)]);
    }

    /**
     * POST /api/me/recipient/match-response — "I've seen this, I'm ready", or
     * "I can't come". The patient can change their answer until surgery starts;
     * saying they cannot come closes nothing, it tells staff to phone them.
     */
    public function matchResponse(Request $request): JsonResponse
    {
        $user = $this->recipient($request);
        $data = $request->validate([
            'response' => ['required', Rule::in(['ready', 'cannot_come'])],
            'reason'   => ['required_if:response,cannot_come', 'nullable', Rule::in(array_keys(CaseApproval::PATIENT_REASONS))],
            'note'     => ['required_if:reason,other', 'nullable', 'string', 'max:500', MeaningfulText::freeText()],
        ], [
            'reason.required_if' => 'Please say why you cannot come.',
            'note.required_if'   => 'Please describe the reason.',
        ]);

        $case = MatchJourney::answerable($user);
        if (!$case) {
            abort(422, 'There is no match waiting for your answer. Please refresh the page, or call your hospital.');
        }

        $ready = $data['response'] === 'ready';
        if ($ready && $case->patient_response === 'ready') {
            return response()->json(['message' => 'Your hospital already knows you are ready.', 'match' => MatchJourney::current($user)]);
        }

        $case->update([
            'patient_response'        => $data['response'],
            'patient_response_reason' => $ready ? null : $data['reason'],
            'patient_response_note'   => $ready || empty($data['note']) ? null : trim($data['note']),
            'patient_responded_at'    => now(),
        ]);

        $type = $ready ? 'patient_ready' : 'patient_cannot_come';
        ActivityLogger::logActivity($type, $ready ? 'Matched patient is ready' : 'Matched patient cannot come', $user->name, [
            'user_id' => $user->id, 'actor_id' => $user->id, 'scope_hospital_id' => $case->patientHospitalId(),
            'metadata' => ['approval_id' => $case->id],
        ]);
        ActivityLogger::logAction($user->id, $type, null, ['approval_id' => $case->id, 'reason' => $case->patient_response_reason]);

        $meta = ['approval_id' => $case->id, 'patient_id' => $user->id];
        $hospital = User::find($case->patientHospitalId());
        if ($ready) {
            Notifier::persistent($hospital?->id, $type, 'Your matched patient is ready',
                "{$this->patientLabel($user)} has seen their match and says they are ready (case #{$case->id}).", $meta);
        } else {
            $why = $case->patientReasonLabel().($case->patient_response_note ? ". {$case->patient_response_note}" : '');
            Notifier::persistent($hospital?->id, $type, 'URGENT: your matched patient cannot come',
                "{$this->patientLabel($user)} (case #{$case->id}): {$why}\n\nPlease phone them now and decide what to do about the organ.", $meta);
            // Email leaves the system, so it carries the case number and no health details.
            Notifier::email($hospital?->email, 'URGENT: your matched patient cannot come',
                "The patient on case #{$case->id} says they cannot come. Open the case on the Approval Board to see why, and phone them now.");
            if ($case->isCrossHospital()) {
                Notifier::persistent((int) $case->hospital_id, $type, 'The matched patient may not be able to come',
                    "The patient on case #{$case->id} has told their hospital they cannot come. Their hospital is contacting them; please speak to it before moving the organ.",
                    ['approval_id' => $case->id]);
            }
        }

        return response()->json([
            'message' => $ready ? 'Thank you. Your hospital knows you are ready.' : 'Your hospital has been told and will phone you. If you can, call them now.',
            'match'   => MatchJourney::current($user->fresh()),
        ]);
    }

    /** GET /api/me/recipient/reports — what you have told your hospital, and whether they have seen it. */
    public function myReports(Request $request): JsonResponse
    {
        $user = $this->recipient($request);
        $reports = PatientReport::where('patient_id', $user->id)->orderByDesc('created_at')->limit(10)->get();

        return response()->json(['data' => $reports->map(fn (PatientReport $r) => $r->toCard(false))->values()]);
    }

    /** POST /api/me/recipient/reports/{report}/resolve — "I'm back", "I'm home", "I'm better". */
    public function resolveReport(Request $request, PatientReport $report): JsonResponse
    {
        $user = $this->recipient($request);
        if ((int) $report->patient_id !== (int) $user->id) {
            abort(404);
        }
        if (!in_array($report->kind, PatientReport::AVAILABILITY_KINDS, true)) {
            abort(422, 'Only an absence or illness can be marked as over.');
        }
        if ($report->resolved_at) {
            return response()->json(['message' => 'Already updated.', 'report' => $report->toCard(false)]);
        }

        $report->update(['resolved_at' => now()]);
        [$patientSays, $hospitalSees] = self::RESOLVED[$report->kind];
        ActivityLogger::logActivity('recipient_report_resolved', 'Patient update closed', $user->name, [
            'user_id' => $user->id, 'actor_id' => $user->id, 'scope_hospital_id' => $report->hospital_id,
            'metadata' => ['report_id' => $report->id],
        ]);
        ActivityLogger::logAction($user->id, 'recipient_report_resolved', null, ['report_id' => $report->id]);
        if ($report->hospital_id) {
            Notification::create([
                'user_id' => $report->hospital_id, 'type' => 'patient_report_resolved',
                'title'   => 'A patient is available again',
                'message' => "{$this->patientLabel($user)} {$hospitalSees}",
                'data'    => ['report_id' => $report->id, 'patient_id' => $user->id],
            ]);
        }

        return response()->json(['message' => "Thank you. Your hospital knows {$patientSays}.", 'report' => $report->toCard(false)]);
    }

    /** GET /api/me/case-timeline — the steps of your own case, newest first. */
    public function timeline(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!in_array($user->role, ['donor', 'recipient'], true)) {
            return response()->json(['events' => [], 'match' => null]);
        }

        $profile = $user->role === 'donor' ? $user->donorProfile : $user->recipientProfile;
        $hospital = $user->preferred_hospital_id
            ? User::with('hospitalProfile')->find($user->preferred_hospital_id)
            : null;
        $hospitalName = $hospital?->hospitalProfile?->hospital_name ?? $hospital?->name ?? 'your hospital';

        $events = [];
        $add = function ($at, string $title, string $tone, ?string $detail = null) use (&$events) {
            if ($at) {
                $events[] = ['at' => Carbon::parse($at)->toIso8601String(), 'title' => $title, 'tone' => $tone, 'detail' => $detail];
            }
        };

        $add($user->created_at, 'Account created', 'done');
        $add($profile?->consent_date, 'Consent form signed', 'done');
        $add($profile?->submission_date, "Registration submitted to {$hospitalName}", 'done');
        $add($profile?->resubmission_date, 'More information sent to your hospital', 'done');

        // Uploads, one entry per day; and any document the hospital sent back.
        Document::where('user_id', $user->id)->orderBy('created_at')->get()
            ->groupBy(fn ($d) => $d->created_at->toDateString())
            ->each(fn ($docs) => $add($docs->first()->created_at,
                $docs->count() === 1 ? '1 document uploaded' : "{$docs->count()} documents uploaded", 'done'));
        Document::where('user_id', $user->id)->where('status', 'rejected')->whereNotNull('reviewed_at')->get()
            ->each(fn ($d) => $add($d->reviewed_at, 'A document needs replacing', 'action', $d->review_notes));

        // Decisions and changes recorded by the hospital or by you. Staff names are never shown.
        Activity::where('user_id', $user->id)->whereIn('type', array_keys(self::CASE_EVENTS))
            ->orderBy('created_at')->get()
            ->each(function ($a) use ($add) {
                [$title, $tone] = self::CASE_EVENTS[$a->type];
                $add($a->created_at, $title, $tone, $a->metadata['notes'] ?? null);
            });

        if ($user->role === 'recipient') {
            $add($profile?->contact_confirmed_at, 'You confirmed your contact details', 'info');

            // What you told your hospital, when they saw it, and when it ended.
            PatientReport::where('patient_id', $user->id)->orderBy('created_at')->get()
                ->each(function (PatientReport $r) use ($add) {
                    $add($r->created_at, 'You told your hospital about a change', 'info', $r->summary);
                    $add($r->acknowledged_at, 'Your hospital saw your update', 'done', $r->reply);
                    if ($r->resolved_at && isset(self::RESOLVED[$r->kind])) {
                        $add($r->resolved_at, 'You told your hospital '.self::RESOLVED[$r->kind][0], 'done');
                    }
                });
        }

        if ($user->role === 'recipient') {
            foreach (MatchJourney::events($user) as [$at, $title, $tone, $detail]) {
                $add($at, $title, $tone, $detail);
            }
        }

        // Newest first. Events are added in case order, so within the same second
        // the one added later (e.g. "approved" after "submitted") goes on top.
        $events = array_reverse($events);
        usort($events, fn ($a, $b) => strcmp($b['at'], $a['at']));

        return response()->json([
            'events' => array_slice($events, 0, 50),
            'match'  => $user->role === 'recipient' ? MatchJourney::current($user) : null,
        ]);
    }

    // ---- helpers ------------------------------------------------------------

    private function donor(Request $request): User
    {
        $user = $request->user();
        if ($user->role !== 'donor' || !$user->donorProfile) {
            abort(403, 'Only registered donors can do this.');
        }
        return $user;
    }

    private function recipient(Request $request): User
    {
        $user = $request->user();
        if ($user->role !== 'recipient' || !$user->recipientProfile) {
            abort(403, 'Only patients waiting for a transplant can do this.');
        }
        return $user;
    }

    private function tellHospital(User $user, string $type, string $title, string $message, ?array $data = null): void
    {
        if ($user->preferred_hospital_id) {
            Notification::create([
                'user_id' => $user->preferred_hospital_id, 'type' => $type, 'title' => $title, 'message' => $message,
                'data' => $data,
            ]);
        }
    }

    /** The patient's name as staff know them; a guardian account names the child. */
    private function patientLabel(User $user): string
    {
        $rp = $user->recipientProfile;
        return $rp?->account_type === 'guardian' && $rp?->patient_name
            ? "{$rp->patient_name} (guardian: {$user->name})"
            : $user->name;
    }
}

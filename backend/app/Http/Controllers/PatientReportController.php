<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\PatientReport;
use App\Models\User;
use App\Rules\MeaningfulText;
use App\Services\ActivityLogger;
use App\Support\CaseScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The hospital's side of patient reports ("I'm in hospital", "I'm away"):
 * see what patients have reported, mark each one as seen, and reply.
 */
class PatientReportController extends Controller
{
    /**
     * GET /api/patient-reports?status=unseen|all&patient_id=
     * Reports sent to the caller's hospital, newest first.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $hospitalId = CaseScope::hospitalIdFor($actor);

        $data = $request->validate([
            'status'     => ['sometimes', 'in:unseen,all'],
            'patient_id' => ['sometimes', 'integer'],
        ]);

        // Hospital staff see what was sent to their hospital. A super admin
        // has no hospital and may only look at one patient's history.
        $base = PatientReport::query();
        if ($hospitalId) {
            $base->where('hospital_id', $hospitalId);
        } elseif (empty($data['patient_id']) || $actor->role !== 'super_admin') {
            return response()->json(['message' => 'Your account is not linked to a hospital.'], 403);
        }

        if (!empty($data['patient_id'])) {
            $patient = User::find($data['patient_id']);
            if (!$patient || ($denied = CaseScope::denyRead($actor, $patient))) {
                return response()->json(['message' => $denied ?? 'Patient not found.'], 403);
            }
            $base->where('patient_id', $patient->id);
        }

        $q = (clone $base)->with('patient.recipientProfile');
        if (($data['status'] ?? 'all') === 'unseen') {
            $q->unseen();
        }

        $reports = $q->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get();

        return response()->json([
            'data'   => $reports->map(fn (PatientReport $r) => $r->toCard(true))->values(),
            'unseen' => (clone $base)->unseen()->count(),
        ]);
    }

    /** POST /api/patient-reports/{report}/acknowledge — "seen", with an optional reply. */
    public function acknowledge(Request $request, PatientReport $report): JsonResponse
    {
        $actor = $request->user();
        $patient = $report->patient;

        if (!$patient || ($denied = CaseScope::denyReview($actor, $patient))
            || (int) $report->hospital_id !== (int) CaseScope::hospitalIdFor($actor)) {
            return response()->json(['message' => $denied ?? 'This update was sent to a different hospital.'], 403);
        }

        $data = $request->validate([
            'reply' => ['nullable', 'string', 'max:500', MeaningfulText::freeText()],
        ]);

        if ($report->acknowledged_at) {
            return response()->json(['message' => 'Already marked as seen.', 'report' => $report->toCard(true)]);
        }

        $reply = isset($data['reply']) ? trim($data['reply']) : null;
        $report->update([
            'acknowledged_at' => now(),
            'acknowledged_by' => $actor->id,
            'reply'           => $reply ?: null,
        ]);

        $hospital = User::with('hospitalProfile')->find($report->hospital_id);
        $hospitalName = $hospital?->hospitalProfile?->hospital_name ?? $hospital?->name ?? 'Your hospital';
        Notification::create([
            'user_id' => $patient->id,
            'type'    => 'patient_report_seen',
            'title'   => 'Your hospital has seen your update',
            'message' => $reply ? "{$hospitalName}: {$reply}" : "{$hospitalName} has seen your update. Thank you for letting them know.",
            'data'    => ['report_id' => $report->id],
        ]);
        ActivityLogger::logActivity('patient_report_acknowledged', 'Patient update marked as seen', $patient->name, [
            'user_id' => $patient->id, 'actor_id' => $actor->id, 'scope_hospital_id' => $report->hospital_id,
            'metadata' => ['report_id' => $report->id],
        ]);
        ActivityLogger::logAction($patient->id, 'patient_report_acknowledged', $reply, ['report_id' => $report->id], $actor->id);

        return response()->json(['message' => 'Marked as seen. The patient has been told.', 'report' => $report->fresh()->toCard(true)]);
    }
}

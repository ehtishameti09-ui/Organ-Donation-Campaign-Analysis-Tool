<?php

namespace App\Http\Controllers;

use App\Models\GovernanceAlert;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\GovernanceMonitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;

/**
 * Module 11 — Governance alerts.
 *
 * Access:
 *  - super admin: every alert in the network, acknowledges any of them, and is
 *    the only role that changes thresholds. A hospital tuning the limits it is
 *    itself measured against would defeat the point of the limits.
 *  - hospital account and its linked admins: their own hospital's alerts, and
 *    acknowledge them.
 *  - linked auditor: their hospital's alerts, read-only.
 *  - everyone else (doctors, patients, unlinked staff): no access.
 * Thresholds are readable by everyone with access, so a hospital knows the
 * limits it is held to.
 */
class GovernanceController extends Controller
{
    public function __construct(private GovernanceMonitor $monitor) {}

    /** The hospital the caller may see, or null for the whole network. */
    private function scope(Request $request): ?int
    {
        $u = $request->user();
        if ($u->role === 'super_admin') return null;
        if ($u->role === 'hospital') return (int) $u->id;
        if (in_array($u->role, ['admin', 'auditor'], true)) {
            if (empty($u->linked_hospital_id)) {
                abort(403, 'Your account is not linked to a hospital, so it has no governance alerts.');
            }
            return (int) $u->linked_hospital_id;
        }
        abort(403, 'Governance alerts are available to hospital administration, auditors and the super admin.');
    }

    private function canAcknowledge(User $u): bool
    {
        return in_array($u->role, ['super_admin', 'hospital', 'admin'], true);
    }

    private function visible(?int $scope)
    {
        return GovernanceAlert::query()->when($scope !== null, fn ($q) => $q->where('hospital_id', $scope));
    }

    private function present(GovernanceAlert $a, array $names, array $defs): array
    {
        return [
            'id'                   => $a->id,
            'rule'                 => $a->rule,
            'rule_label'           => $defs[$a->rule]['label'] ?? $a->rule,
            'severity'             => $a->severity,
            'status'               => $a->status(),
            'hospital_id'          => $a->hospital_id,
            'hospital_name'        => $a->hospital_id ? ($names[$a->hospital_id] ?? "Hospital #{$a->hospital_id}") : 'Network',
            'subject_label'        => $a->subject_label,
            'title'                => $a->title,
            'message'              => $a->message,
            'value'                => $a->value,
            'threshold'            => $a->threshold,
            'unit'                 => $a->unit,
            'first_detected_at'    => $a->first_detected_at?->toIso8601String(),
            'last_detected_at'     => $a->last_detected_at?->toIso8601String(),
            'resolved_at'          => $a->resolved_at?->toIso8601String(),
            'resolved_reason'      => $a->resolved_reason,
            'acknowledged_at'      => $a->acknowledged_at?->toIso8601String(),
            'acknowledged_by'      => $a->acknowledger?->name,
            'acknowledgement_note' => $a->acknowledgement_note,
        ];
    }

    private function presentMany($alerts): array
    {
        $names = User::whereIn('id', $alerts->pluck('hospital_id')->filter()->unique())->pluck('name', 'id')->all();
        $defs = $this->monitor->definitions();
        return $alerts->map(fn ($a) => $this->present($a, $names, $defs))->values()->all();
    }

    /** The rules with their current settings, in display order. */
    private function rulesMeta(): array
    {
        $defs = $this->monitor->definitions();
        $settings = $this->monitor->settings();
        $out = [];
        foreach (GovernanceMonitor::RULES as $rule) {
            if (!isset($defs[$rule])) continue;
            $d = $defs[$rule];
            $params = [];
            foreach ($d['params'] as $name => $p) {
                $params[] = $p + ['key' => $name, 'value' => $settings[$rule][$name]];
            }
            $out[] = [
                'key'         => $rule,
                'label'       => $d['label'],
                'short'       => $d['short'] ?? $d['label'],
                'severity'    => $d['severity'],
                'source'      => $d['source'] ?? null,
                'description' => $d['description'] ?? null,
                'enabled'     => $settings[$rule]['enabled'],
                'params'      => $params,
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------- dashboard

    /**
     * GET /api/governance/dashboard
     *
     * The page polls this about once a minute. It re-evaluates when the last
     * evaluation is older than refresh_seconds, so it is never more than a
     * minute behind even if the scheduler is not running.
     */
    public function dashboard(Request $request): JsonResponse
    {
        $scope = $this->scope($request);
        $snapshot = $this->monitor->snapshot();

        $byRule = collect($snapshot['rules'])->keyBy('rule');
        $rules = array_map(function ($r) use ($byRule, $scope) {
            $entry = $byRule[$r['key']] ?? ['measurements' => [], 'error' => false];
            $ms = array_values(array_filter($entry['measurements'], fn ($m) => $scope === null || $m['hospital_id'] === $scope));
            // Breaching first, then the closest to the line.
            usort($ms, fn ($a, $b) => [$b['breached'], $b['enough']] <=> [$a['breached'], $a['enough']] ?: strcasecmp($a['subject_label'], $b['subject_label']));
            return $r + [
                'error'        => $entry['error'],
                'breaching'    => count(array_filter($ms, fn ($m) => $m['breached'])),
                'measurements' => array_map(fn ($m) => array_intersect_key($m, array_flip([
                    'hospital_id', 'subject_label', 'value', 'threshold', 'unit', 'enough', 'breached', 'summary',
                ])), $ms),
            ];
        }, $this->rulesMeta());

        $base = $this->visible($scope);
        $attention = (clone $base)->with('acknowledger:id,name')->unacknowledged()
            ->orderByRaw('resolved_at is not null')     // still-live first
            ->orderByRaw("case when severity = 'critical' then 0 else 1 end")
            ->orderByDesc('last_detected_at')
            ->limit(100)->get();
        $acknowledgedLive = (clone $base)->with('acknowledger:id,name')->withStatus('acknowledged')
            ->orderByDesc('last_detected_at')->limit(100)->get();

        return response()->json([
            'evaluated_at'    => $snapshot['evaluated_at'],
            'refresh_seconds' => (int) config('governance_alerts.refresh_seconds', 60),
            'network'         => $scope === null,
            'can_acknowledge' => $this->canAcknowledge($request->user()),
            'can_configure'   => $request->user()->role === 'super_admin',
            'note_min'        => (int) config('governance_alerts.acknowledge_note_min', 10),
            'counts'          => [
                'open'           => (clone $base)->withStatus('open')->count(),
                'open_critical'  => (clone $base)->withStatus('open')->where('severity', 'critical')->count(),
                'acknowledged'   => (clone $base)->withStatus('acknowledged')->count(),
                'cleared_unacknowledged' => (clone $base)->withStatus('cleared')->count(),
                'total'          => (clone $base)->count(),
            ],
            'attention'       => $this->presentMany($attention),
            'acknowledged'    => $this->presentMany($acknowledgedLive),
            'rules'           => $rules,
        ]);
    }

    /** GET /api/governance/alerts?status=&rule=&severity=&page= — the full record. */
    public function alerts(Request $request): JsonResponse
    {
        $scope = $this->scope($request);
        $data = $request->validate([
            'status'   => ['sometimes', Rule::in(['all', 'open', 'acknowledged', 'cleared', 'closed', 'unacknowledged', 'active'])],
            'rule'     => ['sometimes', Rule::in(array_merge(['all'], GovernanceMonitor::RULES))],
            'severity' => ['sometimes', Rule::in(['all', 'warning', 'critical'])],
            'per_page' => 'sometimes|integer|min:5|max:100',
        ]);

        $page = $this->visible($scope)->with('acknowledger:id,name')
            ->withStatus($data['status'] ?? 'all')
            ->when(($data['rule'] ?? 'all') !== 'all', fn ($q) => $q->where('rule', $data['rule']))
            ->when(($data['severity'] ?? 'all') !== 'all', fn ($q) => $q->where('severity', $data['severity']))
            ->orderByDesc('first_detected_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        return response()->json([
            'data' => $this->presentMany($page->getCollection()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
        ]);
    }

    /** POST /api/governance/alerts/{id}/acknowledge  { note } */
    public function acknowledge(Request $request, int $id): JsonResponse
    {
        $scope = $this->scope($request);
        $u = $request->user();
        if (!$this->canAcknowledge($u)) abort(403, 'Auditors have read-only access to governance alerts.');

        $alert = $this->visible($scope)->findOrFail($id);

        $min = (int) config('governance_alerts.acknowledge_note_min', 10);
        $data = $request->validate([
            'note' => ['required', 'string', "min:{$min}", 'max:2000', MeaningfulText::freeText()],
        ], [
            'note.min' => "Say what was done about this alert (at least {$min} characters).",
        ]);

        // Conditional update: two people acknowledging at once cannot both win,
        // and the first acknowledgement is never overwritten.
        $won = GovernanceAlert::where('id', $alert->id)->whereNull('acknowledged_at')->update([
            'acknowledged_by'      => $u->id,
            'acknowledged_at'      => now(),
            'acknowledgement_note' => trim($data['note']),
            'updated_at'           => now(),
        ]);
        if (!$won) {
            return response()->json(['message' => 'This alert has already been acknowledged.'], 409);
        }

        ActivityLogger::logActivity(
            'governance_alert_acknowledged',
            'Governance alert acknowledged',
            "{$alert->title} — " . trim($data['note']),
            ['actor_id' => $u->id, 'scope_hospital_id' => $alert->hospital_id, 'metadata' => ['alert_id' => $alert->id, 'rule' => $alert->rule]]
        );

        return response()->json(['data' => $this->presentMany(collect([$alert->fresh('acknowledger')]))[0]]);
    }

    // -------------------------------------------------------------- settings

    /** GET /api/governance/settings */
    public function settings(Request $request): JsonResponse
    {
        $this->scope($request);
        return response()->json([
            'rules'         => $this->rulesMeta(),
            'history'       => $this->monitor->settingsHistory(),
            'can_configure' => $request->user()->role === 'super_admin',
        ]);
    }

    /** PUT /api/governance/settings  { rules: { override_rate: { threshold_pct: 30, enabled: true }, ... } } */
    public function updateSettings(Request $request): JsonResponse
    {
        if ($request->user()->role !== 'super_admin') {
            abort(403, 'Only the super admin changes governance thresholds.');
        }
        $request->validate(['rules' => 'required|array']);

        $result = $this->monitor->updateSettings($request->input('rules'), $request->user());
        if ($result['errors']) {
            return response()->json(['message' => 'Some settings are out of range.', 'errors' => $result['errors']], 422);
        }

        // Apply the new limits straight away rather than at the next sweep.
        if ($result['changes']) $this->monitor->evaluate();

        return response()->json([
            'changed' => count($result['changes']),
            'rules'   => $this->rulesMeta(),
            'history' => $this->monitor->settingsHistory(),
        ]);
    }
}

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
 * Two kinds of rule (config/governance_alerts.php `scope`):
 *  - clinical rules ('hospital'): each hospital sets its own limits, for itself
 *    only, and acknowledges its own alerts. The super admin runs the website,
 *    not a hospital, so it can see these but neither changes nor acknowledges
 *    them.
 *  - the security rule ('network', failed sign-ins): the super admin sets one
 *    limit for the whole site and acknowledges those alerts.
 *
 * Access:
 *  - super admin: sees every alert; changes and acknowledges the security rule
 *    only; can view any hospital's clinical limits, read-only.
 *  - hospital account: its own alerts; changes its own clinical limits (with a
 *    written reason, within the network's hard limits); acknowledges its
 *    clinical alerts.
 *  - linked admin: its hospital's alerts; acknowledges the clinical ones; reads
 *    the limits but does not change them (the hospital account owns them).
 *  - linked auditor: its hospital's alerts and limits, read-only.
 *  - everyone else (doctors, patients, unlinked staff): no access.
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

    /** Roles that acknowledge some kind of alert (the per-alert check is canAcknowledgeAlert). */
    private function canAcknowledge(User $u): bool
    {
        return in_array($u->role, ['super_admin', 'hospital', 'admin'], true);
    }

    /**
     * Security alerts are the super admin's; clinical alerts belong to the
     * hospital they are about (its account and its linked admins).
     */
    private function canAcknowledgeAlert(User $u, GovernanceAlert $a): bool
    {
        if ($this->monitor->scopeOf($a->rule) === 'network') return $u->role === 'super_admin';
        if (!$a->hospital_id) return false;
        return ($u->role === 'hospital' && (int) $u->id === (int) $a->hospital_id)
            || ($u->role === 'admin' && (int) $u->linked_hospital_id === (int) $a->hospital_id);
    }

    private function acknowledgeDenial(User $u, GovernanceAlert $a): string
    {
        if ($u->role === 'auditor') return 'Auditors have read-only access to governance alerts.';
        if ($this->monitor->scopeOf($a->rule) === 'network') return 'Site security alerts are acknowledged by the super admin.';
        return 'Clinical alerts are acknowledged by the hospital they concern.';
    }

    /** Only the hospital account changes its own clinical limits; only the super admin changes the security rule. */
    private function canEdit(User $u, string $scope, ?int $hospitalId): bool
    {
        if ($scope === 'network') return $u->role === 'super_admin';
        return $u->role === 'hospital' && $hospitalId !== null && (int) $u->id === $hospitalId;
    }

    private function visible(?int $scope)
    {
        return GovernanceAlert::query()->when($scope !== null, fn ($q) => $q->where('hospital_id', $scope));
    }

    private function present(GovernanceAlert $a, array $names, array $defs, User $viewer): array
    {
        return [
            'id'                   => $a->id,
            'rule'                 => $a->rule,
            'rule_label'           => $defs[$a->rule]['label'] ?? $a->rule,
            'rule_scope'           => $defs[$a->rule]['scope'] ?? 'hospital',
            'can_acknowledge'      => $a->acknowledged_at === null && $this->canAcknowledgeAlert($viewer, $a),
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

    private function presentMany($alerts, User $viewer): array
    {
        $names = User::whereIn('id', $alerts->pluck('hospital_id')->filter()->unique())->pluck('name', 'id')->all();
        $defs = $this->monitor->definitions();
        return $alerts->map(fn ($a) => $this->present($a, $names, $defs, $viewer))->values()->all();
    }

    /**
     * The rules with the settings that apply to $hospitalId, in display order.
     * With $hospitalId null the clinical rules show the defaults (what a
     * hospital that has changed nothing is held to).
     */
    private function rulesMeta(?int $hospitalId, User $viewer): array
    {
        $defs = $this->monitor->definitions();
        $settings = $this->monitor->settings($hospitalId);
        $custom = $hospitalId !== null ? $this->monitor->customised($hospitalId) : [];
        $off = $viewer->role === 'super_admin' && $hospitalId === null ? $this->monitor->switchedOff() : [];

        $out = [];
        foreach (GovernanceMonitor::RULES as $rule) {
            if (!isset($defs[$rule])) continue;
            $d = $defs[$rule];
            $isHospital = $d['scope'] === 'hospital';
            $params = [];
            foreach ($d['params'] as $name => $p) {
                $params[] = $p + [
                    'key'        => $name,
                    'value'      => $settings[$rule][$name],
                    'customised' => $isHospital && in_array("{$rule}.{$name}", $custom, true),
                ];
            }
            $out[] = [
                'key'                => $rule,
                'label'              => $d['label'],
                'short'              => $d['short'] ?? $d['label'],
                'severity'           => $d['severity'],
                'source'             => $d['source'] ?? null,
                'description'        => $d['description'] ?? null,
                'scope'              => $d['scope'],
                'can_disable'        => $d['can_disable'],
                'editable'           => $this->canEdit($viewer, $d['scope'], $hospitalId),
                // True when these are the defaults rather than a hospital's own values.
                'showing_defaults'   => $isHospital && $hospitalId === null,
                'enabled'            => $settings[$rule]['enabled'],
                'switched_off_count' => count($off[$rule] ?? []),
                'params'             => $params,
            ];
        }
        return $out;
    }

    /**
     * Whose limits a settings request is about. Hospital staff: their own
     * hospital. Super admin: the hospital chosen with ?hospital_id=, or none
     * (the defaults and the network rule).
     */
    private function settingsTarget(Request $request): ?int
    {
        if ($request->user()->role !== 'super_admin') return $this->scope($request);

        $data = $request->validate(['hospital_id' => 'sometimes|nullable|integer']);
        if (empty($data['hospital_id'])) return null;
        if (!User::where('id', $data['hospital_id'])->where('role', 'hospital')->exists()) {
            abort(404, 'No such hospital.');
        }
        return (int) $data['hospital_id'];
    }

    private function settingsPayload(?int $hospitalId, User $viewer): array
    {
        $rules = $this->rulesMeta($hospitalId, $viewer);
        return [
            'hospital_id'     => $hospitalId,
            'hospital_name'   => $hospitalId ? User::whereKey($hospitalId)->value('name') : null,
            'rules'           => $rules,
            'can_configure'   => collect($rules)->contains('editable', true),
            'reason_min'      => (int) config('governance_alerts.change_reason_min', 10),
            // The hospital's own clinical limit changes, and the site security rule's.
            'history'         => $hospitalId !== null ? $this->monitor->settingsHistory($hospitalId) : [],
            'network_history' => $this->monitor->settingsHistory(null),
            'hospitals'       => $viewer->role === 'super_admin'
                ? User::where('role', 'hospital')->orderBy('name')->get(['id', 'name'])->map(fn ($h) => ['id' => $h->id, 'name' => $h->name])->all()
                : [],
        ];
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
        }, $this->rulesMeta($scope, $request->user()));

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
            'can_configure'   => in_array($request->user()->role, ['hospital', 'super_admin'], true),
            'note_min'        => (int) config('governance_alerts.acknowledge_note_min', 10),
            'counts'          => [
                'open'           => (clone $base)->withStatus('open')->count(),
                'open_critical'  => (clone $base)->withStatus('open')->where('severity', 'critical')->count(),
                'acknowledged'   => (clone $base)->withStatus('acknowledged')->count(),
                'cleared_unacknowledged' => (clone $base)->withStatus('cleared')->count(),
                'total'          => (clone $base)->count(),
            ],
            'attention'       => $this->presentMany($attention, $request->user()),
            'acknowledged'    => $this->presentMany($acknowledgedLive, $request->user()),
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
            'data' => $this->presentMany($page->getCollection(), $request->user()),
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
        if (!$this->canAcknowledgeAlert($u, $alert)) abort(403, $this->acknowledgeDenial($u, $alert));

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

        return response()->json(['data' => $this->presentMany(collect([$alert->fresh('acknowledger')]), $u)[0]]);
    }

    // -------------------------------------------------------------- settings

    /** GET /api/governance/settings[?hospital_id=] (hospital_id: super admin only) */
    public function settings(Request $request): JsonResponse
    {
        return response()->json($this->settingsPayload($this->settingsTarget($request), $request->user()));
    }

    /**
     * PUT /api/governance/settings
     *   { rules: { override_rate: { threshold_pct: 30, enabled: true }, ... }, reason: "..." }
     *
     * A hospital account changes its own clinical limits; the super admin
     * changes the network security rule. Nobody else changes anything.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $u = $request->user();
        $hospitalId = match ($u->role) {
            'hospital'    => (int) $u->id,
            'super_admin' => null,
            default       => abort(403, 'Only the hospital account changes its own limits.'),
        };

        $min = (int) config('governance_alerts.change_reason_min', 10);
        $data = $request->validate([
            'rules'  => 'required|array',
            'reason' => ['required', 'string', "min:{$min}", 'max:500', MeaningfulText::freeText()],
        ], [
            'reason.required' => 'Say why these limits are being changed.',
            'reason.min'      => "Say why these limits are being changed (at least {$min} characters).",
        ]);

        $result = $this->monitor->updateSettings($request->input('rules'), $u, $hospitalId, $data['reason']);
        if ($result['errors']) {
            return response()->json(['message' => 'Some settings were not accepted.', 'errors' => $result['errors']], 422);
        }

        // Apply the new limits straight away rather than at the next sweep.
        if ($result['changes']) $this->monitor->evaluate();

        return response()->json(['changed' => count($result['changes'])] + $this->settingsPayload($hospitalId, $u));
    }
}

<?php

namespace App\Services;

use App\Models\ActionLog;
use App\Models\Activity;
use App\Models\AllocationDecision;
use App\Models\CaseApproval;
use App\Models\GovernanceAlert;
use App\Models\GovernanceSetting;
use App\Models\TransplantFollowUp;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Module 11 — Governance alerts.
 *
 * evaluate() measures every enabled rule across the whole network, then brings
 * governance_alerts into line with what it found:
 *   - a breach with no live alert       -> a new alert (and a notification);
 *   - a breach with a live alert        -> that alert's figures are refreshed;
 *   - a live alert whose breach is gone -> resolved, with the reason recorded.
 * Acknowledgement is separate and is never undone by evaluation.
 *
 * It always measures the whole network and stores the result as one cached
 * snapshot; each caller filters it to what they may see. That way the scheduled
 * sweep, the super admin and every hospital share one evaluation.
 *
 * Each hospital is measured against its OWN limits for the clinical rules
 * (see config/governance_alerts.php `scope`), and against the network limits
 * for the security rule.
 */
class GovernanceMonitor
{
    public const SNAPSHOT_KEY = 'governance:snapshot';
    private const LOCK_KEY = 'governance:evaluating';

    /** Every rule, in evaluation and display order. */
    public const RULES = ['override_rate', 'survival_below_baseline', 'age_deviation', 'failed_logins', 'pending_approvals'];

    /** @var array<string,array<string,string>>|null stored values, keyed by hospital id ('' = network) then setting key */
    private ?array $stored = null;
    /** @var array<string,array> resolved settings per hospital ('' = network) */
    private array $resolved = [];
    /** @var array<int,string> */
    private array $names = [];

    public function __construct(private OutcomeAnalytics $outcomes) {}

    // =============================================================== settings

    /** Rule definitions from config, with the survival checkpoints taken from Module 10. */
    public function definitions(): array
    {
        $rules = config('governance_alerts.rules', []);

        // One source of truth for checkpoints: Module 10's milestone list.
        if (isset($rules['survival_below_baseline']['params']['horizon'])) {
            $options = [];
            foreach (TransplantFollowUp::milestoneKeys() as $k) $options[$k] = config("outcomes.milestones.{$k}.label", $k);
            $rules['survival_below_baseline']['params']['horizon']['options'] = $options;
        }

        foreach ($rules as &$r) {
            $r['scope'] = ($r['scope'] ?? 'hospital') === 'network' ? 'network' : 'hospital';
            $r['can_disable'] = (bool) ($r['can_disable'] ?? false);
        }
        return $rules;
    }

    /** 'hospital' (each hospital sets its own) or 'network' (the super admin sets one value). */
    public function scopeOf(string $rule): string
    {
        return $this->definitions()[$rule]['scope'] ?? 'hospital';
    }

    private function stored(): array
    {
        if ($this->stored !== null) return $this->stored;
        $out = [];
        foreach (GovernanceSetting::get(['hospital_id', 'key', 'value']) as $row) {
            $out[(string) ($row->hospital_id ?? '')][$row->key] = $row->value;
        }
        return $this->stored = $out;
    }

    private function forget(): void
    {
        $this->stored = null;
        $this->resolved = [];
    }

    /**
     * The settings that apply to one hospital: its own values for the clinical
     * rules (or the defaults where it has set none) and the network values for
     * the security rule. With $hospitalId null the clinical rules show the
     * defaults, which is what a hospital that has changed nothing is held to.
     *
     * @return array<string,array<string,mixed>> rule => ['enabled' => bool, param => value]
     */
    public function settings(?int $hospitalId = null): array
    {
        $cacheKey = (string) ($hospitalId ?? '');
        if (isset($this->resolved[$cacheKey])) return $this->resolved[$cacheKey];

        $all = $this->stored();
        $out = [];
        foreach ($this->definitions() as $rule => $def) {
            $own = $def['scope'] === 'network' ? ($all[''] ?? []) : ($hospitalId !== null ? ($all[(string) $hospitalId] ?? []) : []);
            // A rule that cannot be switched off is on, whatever an old row says.
            $out[$rule]['enabled'] = !$def['can_disable'] || !isset($own["{$rule}.enabled"]) || $own["{$rule}.enabled"] === '1';
            foreach ($def['params'] as $name => $p) {
                $value = $this->cast($p, $own["{$rule}.{$name}"] ?? $p['default']);
                // A stored value that a later config change has put outside the
                // hard limits falls back to the default rather than breaking
                // evaluation or quietly keeping a looser limit.
                $out[$rule][$name] = $this->invalid($p, $value) === null ? $value : $this->cast($p, $p['default']);
            }
        }
        return $this->resolved[$cacheKey] = $out;
    }

    /** Setting keys ("rule.name") this hospital has set for itself. */
    public function customised(int $hospitalId): array
    {
        $own = $this->stored()[(string) $hospitalId] ?? [];
        return array_keys($own);
    }

    /** Hospitals that have switched a rule off: rule => [hospital ids]. */
    public function switchedOff(): array
    {
        $out = [];
        foreach ($this->stored() as $hid => $values) {
            if ($hid === '') continue;
            foreach ($values as $key => $v) {
                [$rule, $name] = explode('.', $key, 2) + [1 => ''];
                if ($name === 'enabled' && $v === '0' && ($this->definitions()[$rule]['can_disable'] ?? false)) $out[$rule][] = (int) $hid;
            }
        }
        return $out;
    }

    private function cast(array $p, $raw)
    {
        if ($p['type'] === 'select') return (string) $raw;
        return ($p['integer'] ?? false) ? (int) $raw : (float) $raw;
    }

    /** Null when $value is acceptable for param $p, otherwise the reason. */
    private function invalid(array $p, $value): ?string
    {
        if ($p['type'] === 'select') {
            return is_string($value) && array_key_exists($value, $p['options']) ? null
                : 'must be one of: ' . implode(', ', array_values($p['options']));
        }
        if (!is_numeric($value)) return 'must be a number';
        if (($p['integer'] ?? false) && (float) $value != (int) $value) return 'must be a whole number';
        if ($value < $p['min'] || $value > $p['max']) return "must be between {$p['min']} and {$p['max']} (the network's hard limits)";
        return null;
    }

    /**
     * Validate and apply a settings change.
     *
     * $hospitalId set: a hospital changing its own clinical limits; only
     * hospital-scoped rules are accepted and only that hospital is affected.
     * $hospitalId null: the super admin changing the network security rule;
     * only network-scoped rules are accepted.
     *
     * @param array $input ['override_rate' => ['enabled' => true, 'threshold_pct' => 30], ...]
     * @return array{errors: array<string,array<string>>, changes: array}
     */
    public function updateSettings(array $input, User $by, ?int $hospitalId, string $reason): array
    {
        $defs = $this->definitions();
        $current = $this->settings($hospitalId);
        $wantScope = $hospitalId === null ? 'network' : 'hospital';
        $errors = [];
        $changes = [];

        foreach ($input as $rule => $values) {
            if (!isset($defs[$rule]) || !is_array($values)) { $errors["rules.{$rule}"][] = 'Unknown rule.'; continue; }
            if ($defs[$rule]['scope'] !== $wantScope) {
                $errors["rules.{$rule}"][] = $defs[$rule]['scope'] === 'network'
                    ? 'This is a site security rule; only the super admin sets it.'
                    : 'This is a clinical rule; each hospital sets it for itself.';
                continue;
            }
            foreach ($values as $name => $value) {
                $field = "rules.{$rule}.{$name}";
                if ($name === 'enabled') {
                    if (!is_bool($value) && !in_array($value, [0, 1, '0', '1'], true)) { $errors[$field][] = 'Must be true or false.'; continue; }
                    $value = (bool) $value;
                    if (!$value && !$defs[$rule]['can_disable']) {
                        $errors[$field][] = "{$defs[$rule]['label']} cannot be switched off.";
                        continue;
                    }
                } elseif (isset($defs[$rule]['params'][$name])) {
                    $p = $defs[$rule]['params'][$name];
                    if ($why = $this->invalid($p, $value)) { $errors[$field][] = ucfirst($p['label']) . " {$why}."; continue; }
                    $value = $this->cast($p, $value);
                } else {
                    $errors[$field][] = 'Unknown setting.'; continue;
                }
                if ($value !== $current[$rule][$name]) {
                    $changes[] = ['rule' => $rule, 'name' => $name, 'old' => $current[$rule][$name], 'new' => $value];
                }
            }
        }

        if ($errors || !$changes) return ['errors' => $errors, 'changes' => []];

        $reason = trim($reason);
        $where = $hospitalId === null ? 'network' : $this->hospitalName($hospitalId);
        foreach ($changes as $c) {
            GovernanceSetting::updateOrCreate(
                ['hospital_id' => $hospitalId, 'key' => "{$c['rule']}.{$c['name']}"],
                ['value' => is_bool($c['new']) ? ($c['new'] ? '1' : '0') : (string) $c['new'], 'updated_by' => $by->id]
            );

            $label = $c['name'] === 'enabled' ? 'Switched on' : $defs[$c['rule']]['params'][$c['name']]['label'];
            $fmt = fn ($v) => is_bool($v) ? ($v ? 'on' : 'off') : (string) $v;
            ActivityLogger::logActivity(
                'governance_setting_changed',
                'Governance threshold changed',
                "{$defs[$c['rule']]['label']} ({$where}) — {$label}: {$fmt($c['old'])} → {$fmt($c['new'])}. Reason: {$reason}",
                [
                    'actor_id'          => $by->id,
                    'scope_hospital_id' => $hospitalId,
                    'metadata'          => $c + ['key' => "{$c['rule']}.{$c['name']}", 'hospital_id' => $hospitalId, 'reason' => $reason],
                ]
            );
        }

        $this->forget();
        Cache::forget(self::SNAPSHOT_KEY);

        return ['errors' => [], 'changes' => $changes];
    }

    /**
     * The last N threshold changes, from the immutable activity trail: one
     * hospital's own changes, or (null) the network security rule's.
     */
    public function settingsHistory(?int $hospitalId, int $limit = 30): array
    {
        return Activity::with('actor:id,name')
            ->where('type', 'governance_setting_changed')
            ->when($hospitalId === null, fn ($q) => $q->whereNull('scope_hospital_id'), fn ($q) => $q->where('scope_hospital_id', $hospitalId))
            ->orderByDesc('id')->limit($limit)->get()
            ->map(fn (Activity $a) => [
                'id'          => $a->id,
                'description' => $a->description,
                'reason'      => $a->metadata['reason'] ?? null,
                'changed_by'  => $a->actor?->name,
                'changed_at'  => $a->created_at?->toIso8601String(),
            ])->all();
    }

    // ============================================================= evaluation

    /**
     * The latest network-wide snapshot, re-evaluating first if it is older than
     * refresh_seconds. Concurrent callers do not evaluate twice: whoever holds
     * the lock evaluates, the rest use the previous snapshot (or wait for the
     * first one if there is none yet).
     */
    public function snapshot(): array
    {
        $cached = Cache::get(self::SNAPSHOT_KEY);
        $maxAge = (int) config('governance_alerts.refresh_seconds', 60);

        if ($cached && now()->timestamp - $cached['evaluated_at_unix'] < $maxAge) return $cached;

        $lock = Cache::lock(self::LOCK_KEY, 60);
        if ($lock->get()) {
            try { return $this->evaluate(); } finally { $lock->release(); }
        }
        if ($cached) return $cached;

        // Nothing to fall back on: wait for the evaluation in progress.
        try {
            $lock->block(15);
            try { return Cache::get(self::SNAPSHOT_KEY) ?? $this->evaluate(); } finally { $lock->release(); }
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $this->evaluate();
        }
    }

    /**
     * Measure every rule, reconcile the alert table, cache and return the snapshot.
     *
     * @param bool $immediateEmail  true from the console (see Notifier::email)
     */
    public function evaluate(bool $immediateEmail = false): array
    {
        $this->forget();
        $network = $this->settings(null);
        $off = $this->switchedOff();
        $defs = $this->definitions();
        $now = now();

        $rules = [];
        foreach (self::RULES as $rule) {
            if (!isset($defs[$rule])) continue;
            $isNetwork = $defs[$rule]['scope'] === 'network';
            $entry = [
                'rule'         => $rule,
                'scope'        => $defs[$rule]['scope'],
                // A hospital rule is on for the network as a whole; each
                // hospital that switched it off is skipped inside the measure.
                'enabled'      => $isNetwork ? $network[$rule]['enabled'] : true,
                'switched_off' => $isNetwork ? [] : ($off[$rule] ?? []),
                'error'        => false,
                'measurements' => [],
            ];
            if ($entry['enabled']) {
                try {
                    $entry['measurements'] = $this->{'measure' . str_replace('_', '', ucwords($rule, '_'))}();
                } catch (\Throwable $e) {
                    // One broken rule must not stop the others, and must not be
                    // read as "all clear" - its alerts are left exactly as they are.
                    Log::error('Governance rule failed', ['rule' => $rule, 'error' => $e->getMessage()]);
                    $entry['error'] = true;
                }
            }
            $rules[$rule] = $entry;
        }

        $created = $this->reconcile($rules, $now);
        $this->notify($created, $immediateEmail);

        $snapshot = [
            'evaluated_at'    => $now->toIso8601String(),
            'evaluated_at_unix' => $now->timestamp,
            'rules'           => array_values($rules),
        ];
        Cache::forever(self::SNAPSHOT_KEY, $snapshot);

        return $snapshot;
    }

    /** @return GovernanceAlert[] alerts newly opened by this evaluation */
    private function reconcile(array $rules, $now): array
    {
        $defs = $this->definitions();
        $breaching = [];
        $created = [];

        foreach ($rules as $rule => $entry) {
            foreach ($entry['measurements'] as $m) {
                if (!$m['breached']) continue;
                $key = "{$rule}|{$m['subject_key']}";
                $breaching[$key] = true;

                $fields = [
                    'title'            => $m['title'],
                    'message'          => $m['message'],
                    'value'            => $m['value'],
                    'threshold'        => $m['threshold'],
                    'unit'             => $m['unit'],
                    'data'             => $m['data'],
                    'subject_label'    => $m['subject_label'],
                    'last_detected_at' => $now,
                ];

                $alert = GovernanceAlert::where('active_key', $key)->first();
                if ($alert) {
                    $alert->update($fields);
                    continue;
                }

                try {
                    $created[] = GovernanceAlert::create($fields + [
                        'rule'              => $rule,
                        'severity'          => $defs[$rule]['severity'],
                        'hospital_id'       => $m['hospital_id'],
                        'subject_key'       => $m['subject_key'],
                        'active_key'        => $key,
                        'first_detected_at' => $now,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // A concurrent evaluation opened it first. Theirs stands.
                }
            }
        }

        // Resolve live alerts whose breach is gone. Rules that errored are skipped:
        // not being able to measure is not the same as being within limits.
        $measured = [];
        foreach ($rules as $rule => $entry) {
            foreach ($entry['measurements'] as $m) $measured["{$rule}|{$m['subject_key']}"] = $m;
        }

        GovernanceAlert::active()->get()->each(function (GovernanceAlert $a) use ($rules, $breaching, $measured, $now) {
            if (isset($breaching[$a->active_key])) return;
            $entry = $rules[$a->rule] ?? null;
            if ($entry && $entry['error']) return;

            $reason = match (true) {
                $entry === null                       => 'This rule no longer exists.',
                !$entry['enabled']                    => 'Rule switched off by the super admin.',
                in_array($a->hospital_id, $entry['switched_off'], true) => 'Rule switched off by the hospital.',
                isset($measured[$a->active_key])      => $measured[$a->active_key]['clear_reason'],
                default                               => $this->defaultClearReason($a->rule),
            };

            $a->update(['resolved_at' => $now, 'resolved_reason' => mb_substr($reason, 0, 255), 'active_key' => null]);
        });

        return $created;
    }

    private function defaultClearReason(string $rule): string
    {
        $s = $this->settings(null)[$rule] ?? [];
        return match ($rule) {
            'override_rate'           => 'No confirmed decisions left in the look-back window.',
            'age_deviation'           => 'No decisions with recorded ages left in the look-back window.',
            'survival_below_baseline' => 'Survival can no longer be measured for this centre.',
            'failed_logins'           => "No failed sign-in attempts for {$s['window_minutes']} minutes.",
            'pending_approvals'       => 'No approval cases are overdue any more.',
            default                   => 'Condition no longer holds.',
        };
    }

    /**
     * New alerts go to whoever has to act on them:
     *  - clinical (hospital-scoped) rules: the hospital account and its linked
     *    admins only. The super admin can see them but is not the one to act.
     *  - the security (network) rule: the super admins, plus the hospital the
     *    targeted account belongs to, so it knows its staff are being attacked.
     * In-app always; email as well for critical rules, since those are the ones
     * someone should hear about away from the screen.
     */
    private function notify(array $alerts, bool $immediateEmail): void
    {
        if (!$alerts) return;

        $supers = User::where('role', 'super_admin')->get(['id', 'email']);
        foreach ($alerts as $a) {
            $to = $this->scopeOf($a->rule) === 'network' ? $supers : collect();
            if ($a->hospital_id) {
                $to = $to->merge(User::where(fn ($q) => $q->where('id', $a->hospital_id)->where('role', 'hospital'))
                    ->orWhere(fn ($q) => $q->where('role', 'admin')->where('linked_hospital_id', $a->hospital_id))
                    ->get(['id', 'email']));
            }
            $title = ($a->severity === 'critical' ? 'Critical governance alert: ' : 'Governance alert: ') . $a->title;
            foreach ($to->unique('id') as $u) {
                Notifier::persistent($u->id, 'governance_alert', $title, $a->message, ['alert_id' => $a->id, 'rule' => $a->rule]);
                if ($a->severity === 'critical') Notifier::email($u->email, $title, $a->message . "\n\nOpen Governance Alerts in ODCAT to acknowledge it.", $immediateEmail);
            }
        }
    }

    // ================================================================= rules
    //
    // Each returns one measurement per subject it has data for, breaching or
    // not, so the dashboard can show where every hospital stands against the
    // limit - not only the ones already over it.

    private function measurement(array $m): array
    {
        return $m + ['enough' => true, 'clear_reason' => 'Back within the limit.'];
    }

    private function hospitalName(?int $id): string
    {
        if ($id === null) return 'Network';
        if (!isset($this->names[$id])) {
            $this->names += User::whereIn('id', [$id])->pluck('name', 'id')->all();
        }
        return $this->names[$id] ?? "Hospital #{$id}";
    }

    private function preloadNames(array $ids): void
    {
        $ids = array_values(array_diff(array_unique(array_filter($ids)), array_keys($this->names)));
        if ($ids) $this->names += User::whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    private static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    }

    /** The settings of one rule for one hospital. */
    private function ruleFor(string $rule, int $hospitalId): array
    {
        return $this->settings($hospitalId)[$rule];
    }

    /** The loosest value a param may take, for fetching enough data for every hospital. */
    private function bound(string $rule, string $param, string $which): float|int
    {
        return $this->definitions()[$rule]['params'][$param][$which];
    }

    private function measureOverrideRate(): array
    {
        $byHospital = AllocationDecision::query()
            ->where('status', 'confirmed')
            ->where('was_rejected', false)
            ->whereNotNull('hospital_id')
            ->where('created_at', '>=', now()->subDays($this->bound('override_rate', 'window_days', 'max')))
            ->get(['hospital_id', 'was_override', 'created_at'])
            ->groupBy('hospital_id');
        $this->preloadNames($byHospital->keys()->all());

        $out = [];
        foreach ($byHospital as $hid => $list) {
            $hid = (int) $hid;
            $s = $this->ruleFor('override_rate', $hid);
            if (!$s['enabled']) continue;

            $since = now()->subDays($s['window_days']);
            $inWindow = $list->filter(fn ($d) => $d->created_at >= $since);
            $total = $inWindow->count();
            if ($total === 0) continue;
            $over = $inWindow->filter(fn ($d) => (bool) $d->was_override)->count();

            $rate = round($over / $total * 100, 1);
            $enough = $total >= $s['min_decisions'];
            $name = $this->hospitalName($hid);
            $limit = self::fmt($s['threshold_pct']);

            $out[] = $this->measurement([
                'hospital_id'   => $hid,
                'subject_key'   => "hospital:{$hid}",
                'subject_label' => $name,
                'value'         => $rate,
                'threshold'     => (float) $s['threshold_pct'],
                'unit'          => '%',
                'enough'        => $enough,
                'breached'      => $enough && $rate > $s['threshold_pct'],
                'summary'       => "{$over} of {$total} decisions",
                'title'         => "{$name}: override rate {$rate}%",
                'message'       => "{$over} of {$total} confirmed allocation decisions at {$name} in the last {$s['window_days']} days ({$rate}%) did not go to the top-ranked candidate. The hospital's limit is {$limit}%.",
                'clear_reason'  => $enough
                    ? "Override rate is {$rate}%, back within the {$limit}% limit."
                    : "Only {$total} decisions in the window, fewer than the {$s['min_decisions']} needed to judge.",
                'data'          => ['overrides' => $over, 'total' => $total, 'window_days' => $s['window_days']],
            ]);
        }
        return $out;
    }

    /**
     * The baseline is network-wide (every other centre combined) and the same
     * for everyone; each hospital only chooses its checkpoint, how many known
     * outcomes it needs, and how far below the baseline it accepts.
     */
    private function measureSurvivalBelowBaseline(): array
    {
        $rows = $this->outcomes->rows();
        $centres = [];
        foreach ($rows as $r) $centres[(int) $r['centre_id']] = true;
        $this->preloadNames(array_keys($centres));

        $byHorizon = [];
        $at = function (string $h) use (&$byHorizon, $rows) {
            if (!isset($byHorizon[$h])) {
                $byHorizon[$h] = [];
                foreach ($rows as $r) $byHorizon[$h][(int) $r['centre_id']][] = $this->outcomes->outcomeAt($r, $h)['patient'];
            }
            return $byHorizon[$h];
        };

        $out = [];
        foreach (array_keys($centres) as $centre) {
            $s = $this->ruleFor('survival_below_baseline', $centre);
            if (!$s['enabled']) continue;
            $h = $s['horizon'];
            $byCentre = $at($h);
            $label = config("outcomes.milestones.{$h}.label", $h);

            $mine = $byCentre[$centre] ?? [];
            $others = [];
            foreach ($byCentre as $c => $o) if ($c !== $centre) array_push($others, ...$o);

            $own = OutcomeAnalytics::rate($mine);
            $base = OutcomeAnalytics::rate($others);
            $enough = $own['n'] >= $s['min_known'] && $base['n'] >= $s['min_known'];
            $gap = $enough ? round($base['rate'] - $own['rate'], 1) : null;
            $name = $this->hospitalName($centre);
            $margin = self::fmt($s['margin_pp']);

            $out[] = $this->measurement([
                'hospital_id'   => $centre,
                'subject_key'   => "hospital:{$centre}",
                'subject_label' => $name,
                'value'         => $own['rate'],
                // The line the centre must stay above.
                'threshold'     => $base['rate'] !== null ? round($base['rate'] - $s['margin_pp'], 1) : null,
                'unit'          => '%',
                'enough'        => $enough,
                'breached'      => $enough && $gap > $s['margin_pp'],
                'summary'       => "{$label} · {$own['n']} known · baseline " . ($base['rate'] ?? '—') . '%',
                'title'         => "{$name}: {$label} survival {$own['rate']}% vs baseline {$base['rate']}%",
                'message'       => "{$label} patient survival at {$name} is {$own['rate']}% ({$own['events']} of {$own['n']} known outcomes), "
                                 . "{$gap} percentage points below the {$base['rate']}% of all other centres combined ({$base['n']} known). The hospital's allowed margin is {$margin} points.",
                'clear_reason'  => $enough
                    ? "Survival is {$own['rate']}% against a {$base['rate']}% baseline, within the {$margin}-point margin."
                    : "Fewer than {$s['min_known']} known outcomes to compare.",
                'data'          => ['horizon' => $h, 'own' => $own, 'baseline' => $base, 'gap_pp' => $gap],
            ]);
        }
        return $out;
    }

    private function measureAgeDeviation(): array
    {
        $decisions = AllocationDecision::with('run:id,results')
            ->where('status', 'confirmed')
            ->where('was_rejected', false)
            ->whereNotNull('hospital_id')
            ->where('created_at', '>=', now()->subDays($this->bound('age_deviation', 'window_days', 'max')))
            ->get(['id', 'allocation_run_id', 'selected_recipient_id', 'hospital_id', 'created_at']);

        $by = [];
        foreach ($decisions as $d) {
            $s = $this->ruleFor('age_deviation', (int) $d->hospital_id);
            if (!$s['enabled'] || $d->created_at < now()->subDays($s['window_days'])) continue;

            $pool = $d->run?->results ?? [];
            $ages = [];
            $chosen = null;
            foreach ($pool as $c) {
                if (!isset($c['age']) || !is_numeric($c['age'])) continue;
                $ages[] = (float) $c['age'];
                if ((int) ($c['user_id'] ?? 0) === (int) $d->selected_recipient_id) $chosen = (float) $c['age'];
            }
            // Age at the time of the decision, from the pool snapshot - not today's
            // age, which would drift every year the record exists.
            if ($chosen === null || !$ages) continue;

            $by[$d->hospital_id]['chosen'][] = $chosen;
            $by[$d->hospital_id]['pool'][] = array_sum($ages) / count($ages);
        }
        $this->preloadNames(array_keys($by));

        $out = [];
        foreach ($by as $hid => $v) {
            $s = $this->ruleFor('age_deviation', (int) $hid);
            $n = count($v['chosen']);
            $chosen = round(array_sum($v['chosen']) / $n, 1);
            $pool = round(array_sum($v['pool']) / $n, 1);
            $diff = round($chosen - $pool, 1);
            $enough = $n >= $s['min_decisions'];
            $name = $this->hospitalName((int) $hid);
            $dir = $diff < 0 ? 'younger' : 'older';
            $abs = self::fmt(abs($diff));
            $limit = self::fmt($s['max_years']);

            $out[] = $this->measurement([
                'hospital_id'   => (int) $hid,
                'subject_key'   => "hospital:{$hid}",
                'subject_label' => $name,
                'value'         => $diff,
                'threshold'     => (float) $s['max_years'],
                'unit'          => 'years',
                'enough'        => $enough,
                'breached'      => $enough && abs($diff) > $s['max_years'],
                'summary'       => "chosen {$chosen} vs waitlist {$pool} · {$n} decisions",
                'title'         => "{$name}: recipients {$abs} years {$dir} than the waitlist",
                'message'       => "Across {$n} decisions at {$name} in the last {$s['window_days']} days, the chosen recipients averaged {$chosen} years old "
                                 . "against {$pool} for the waitlists those organs were offered to: {$abs} years {$dir}. The hospital's limit is {$limit} years either way.",
                'clear_reason'  => $enough
                    ? "Difference is {$abs} years, within the {$limit}-year limit."
                    : "Only {$n} decisions with recorded ages, fewer than the {$s['min_decisions']} needed to judge.",
                'data'          => ['chosen_mean' => $chosen, 'waitlist_mean' => $pool, 'decisions' => $n, 'window_days' => $s['window_days']],
            ]);
        }
        return $out;
    }

    /**
     * Failed sign-ins are bursts of events rather than a rate, so they work
     * slightly differently:
     *  - while an alert is live, any further attempt inside the window keeps it
     *    live and adds to its count; a full quiet window resolves it;
     *  - a new alert counts only attempts AFTER the previous alert's last one,
     *    so the tail of an old burst can never re-open it.
     */
    private function measureFailedLogins(): array
    {
        $s = $this->settings(null)['failed_logins'];
        $since = now()->subMinutes($s['window_minutes']);
        $recent = ActionLog::where('action_type', 'login_failed')
            ->where('created_at', '>=', $since)
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->get(['id', 'user_id', 'created_at'])
            ->groupBy('user_id');
        if ($recent->isEmpty()) return [];

        $users = User::whereIn('id', $recent->keys())->get(['id', 'name', 'email', 'role', 'linked_hospital_id', 'preferred_hospital_id'])->keyBy('id');

        $latest = GovernanceAlert::where('rule', 'failed_logins')
            ->whereIn('subject_key', $recent->keys()->map(fn ($id) => "user:{$id}"))
            ->orderByDesc('id')->get()->unique('subject_key')->keyBy('subject_key');

        $out = [];
        foreach ($recent as $userId => $attempts) {
            $u = $users[$userId] ?? null;
            if (!$u) continue;
            $key = "user:{$userId}";
            $prev = $latest[$key] ?? null;

            if ($prev && $prev->resolved_at === null) {
                $first = (int) ($prev->data['first_attempt_id'] ?? $attempts->first()->id);
                $count = ActionLog::where('action_type', 'login_failed')->where('user_id', $userId)->where('id', '>=', $first)->count();
                $breached = true;
            } else {
                $after = (int) ($prev->data['last_attempt_id'] ?? 0);
                $fresh = $attempts->filter(fn ($a) => $a->id > $after)->values();
                if ($fresh->isEmpty()) continue;
                $first = $fresh->first()->id;
                $count = $fresh->count();
                $breached = $count >= $s['attempts'];
            }

            $hospital = match ($u->role) {
                'hospital'    => (int) $u->id,
                'super_admin' => null,
                default       => $u->linked_hospital_id ?: ($u->preferred_hospital_id ?: null),
            };
            $label = "{$u->name} ({$u->email})";
            $firstAt = ActionLog::find($first)?->created_at;

            $out[] = $this->measurement([
                'hospital_id'   => $hospital !== null ? (int) $hospital : null,
                'subject_key'   => $key,
                'subject_label' => $label,
                'value'         => (float) $count,
                'threshold'     => (float) $s['attempts'],
                'unit'          => 'attempts',
                'breached'      => $breached,
                'summary'       => "{$count} failed in {$s['window_minutes']} min",
                'title'         => "{$count} failed sign-ins on {$u->name}",
                'message'       => "{$count} wrong-password attempts on the account {$label} since " . ($firstAt?->format('j M Y H:i') ?? 'recently')
                                 . ". The limit is {$s['attempts']} within {$s['window_minutes']} minutes.",
                'clear_reason'  => "No failed sign-in attempts for {$s['window_minutes']} minutes.",
                'data'          => [
                    'user_id'          => (int) $userId,
                    'first_attempt_id' => (int) $first,
                    'last_attempt_id'  => (int) $attempts->last()->id,
                    'window_minutes'   => $s['window_minutes'],
                ],
            ]);
        }
        return $out;
    }

    private function measurePendingApprovals(): array
    {
        $cases = CaseApproval::whereIn('stage', ['checklist', 'offer', 'doctor', 'admin'])
            ->where('allocated_at', '<=', now()->subHours($this->bound('pending_approvals', 'max_hours', 'min')))
            ->get(['id', 'stage', 'hospital_id', 'recipient_hospital_id', 'allocated_at']);

        $by = [];
        foreach ($cases as $c) {
            // Count it against whoever has to act next, by that hospital's own limit.
            $awaiting = (int) ($c->stage === 'offer' && $c->recipient_hospital_id ? $c->recipient_hospital_id : $c->hospital_id);
            if (!$awaiting) continue;
            $s = $this->ruleFor('pending_approvals', $awaiting);
            if (!$s['enabled'] || $c->allocated_at > now()->subHours($s['max_hours'])) continue;
            $by[$awaiting][] = $c;
        }
        $this->preloadNames(array_keys($by));

        $out = [];
        foreach ($by as $hid => $list) {
            $s = $this->ruleFor('pending_approvals', (int) $hid);
            $n = count($list);
            $oldest = collect($list)->min('allocated_at');
            $hours = (int) floor($oldest->diffInHours(now(), true));
            $stages = collect($list)->countBy('stage')->all();
            $name = $this->hospitalName((int) $hid);
            $stageText = collect($stages)->map(fn ($c, $st) => "{$c} at {$st}")->implode(', ');
            $age = $hours >= 48 ? floor($hours / 24) . ' days' : "{$hours} hours";

            $out[] = $this->measurement([
                'hospital_id'   => (int) $hid,
                'subject_key'   => "hospital:{$hid}",
                'subject_label' => $name,
                'value'         => (float) $n,
                'threshold'     => (float) $s['min_cases'],
                'unit'          => 'cases',
                'breached'      => $n >= $s['min_cases'],
                'summary'       => "oldest {$age}",
                'title'         => "{$name}: {$n} approval " . ($n === 1 ? 'case' : 'cases') . " waiting over {$s['max_hours']}h",
                'message'       => "{$n} approval " . ($n === 1 ? 'case is' : 'cases are') . " waiting on {$name} for more than {$s['max_hours']} hours ({$stageText}). The oldest has been open {$age}.",
                'clear_reason'  => "Fewer than {$s['min_cases']} cases are overdue.",
                'data'          => ['case_ids' => collect($list)->pluck('id')->all(), 'stages' => $stages, 'oldest_hours' => $hours, 'max_hours' => $s['max_hours']],
            ]);
        }
        return $out;
    }
}

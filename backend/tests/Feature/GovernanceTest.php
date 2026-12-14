<?php

namespace Tests\Feature;

use App\Models\ActionLog;
use App\Models\Activity;
use App\Models\AllocationDecision;
use App\Models\AllocationPolicy;
use App\Models\AllocationRun;
use App\Models\CaseApproval;
use App\Models\GovernanceAlert;
use App\Models\Notification;
use App\Models\Organ;
use App\Models\TransplantFollowUp;
use App\Models\User;
use App\Services\GovernanceMonitor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Module 11 — Governance alerts.
 *
 * What has to hold:
 *  - each rule fires on the condition it documents, and not below its minimum
 *    sample;
 *  - an alert is raised once, kept as a record, resolved when the condition
 *    clears, and never re-opened by the same evidence;
 *  - clinical limits belong to each hospital: only that hospital's account
 *    changes them, a change affects nobody else, it needs a written reason,
 *    it stays inside the network's hard limits, the critical rules cannot be
 *    switched off, and every change is audited and takes effect at once;
 *  - the security rule (failed sign-ins) is the super admin's alone;
 *  - each hospital sees and acknowledges only its own clinical alerts; the
 *    super admin sees them but does not acknowledge them.
 */
class GovernanceTest extends TestCase
{
    use RefreshDatabase;

    private ?AllocationPolicy $policy = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Mail::fake();
    }

    private function makeUser(string $role, array $attrs = []): User
    {
        $u = User::create(array_merge([
            'name'                  => ucfirst($role) . ' ' . fake()->unique()->randomNumber(5),
            'email'                 => $role . fake()->unique()->randomNumber(6) . '@test.local',
            'password'              => 'Password@123',
            'role'                  => $role,
            'status'                => 'approved',
            'email_verified_at'     => now(),
            'registration_complete' => true,
        ], $attrs));
        $u->syncRoles([$role]);
        return $u;
    }

    private function monitor(): GovernanceMonitor
    {
        return app(GovernanceMonitor::class);
    }

    private const REASON = 'Agreed at the transplant committee meeting this week.';

    /** Store settings the way the settings screen does, as $as (a hospital account, or the super admin). */
    private function set(User $as, array $rules): void
    {
        $this->actingAs($as, 'sanctum')->putJson('/api/governance/settings', ['rules' => $rules, 'reason' => self::REASON])->assertOk();
    }

    private function super(): User
    {
        return User::where('role', 'super_admin')->first() ?? $this->makeUser('super_admin');
    }

    /**
     * One confirmed decision. $pool is the eligible waitlist recorded with the
     * run: [user_id => age, ...]; the chosen recipient must be one of them.
     */
    private function decision(User $hospital, bool $override = false, array $pool = [], ?int $chosen = null, int $daysAgo = 1, bool $rejected = false): AllocationDecision
    {
        $this->policy ??= AllocationPolicy::create(['version' => 'gov-1', 'name' => 'Test', 'weights' => ['urgency' => 1], 'is_active' => true]);
        $donor = $this->makeUser('donor', ['preferred_hospital_id' => $hospital->id]);

        $results = [];
        foreach ($pool as $uid => $age) $results[] = ['user_id' => $uid, 'age' => $age];
        if ($chosen === null) {
            $chosen = $this->makeUser('recipient')->id;
        }

        $run = AllocationRun::create([
            'policy_id' => $this->policy->id, 'donor_user_id' => $donor->id, 'organ' => 'kidney',
            'weights_snapshot' => [], 'dataset_snapshot' => [], 'results' => $results, 'candidate_count' => count($results),
        ]);
        $d = AllocationDecision::create([
            'allocation_run_id' => $run->id, 'selected_recipient_id' => $chosen,
            'selected_rank' => $override ? 2 : 1, 'was_override' => $override, 'was_rejected' => $rejected,
            'override_reason' => $override || $rejected ? 'Clinical judgement recorded in the chart.' : null,
            'decided_by' => $hospital->id, 'hospital_id' => $hospital->id, 'status' => 'confirmed',
        ]);
        $d->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        return $d;
    }

    private function approvalCase(User $procuring, ?User $receiving, string $stage, int $hoursAgo): CaseApproval
    {
        $d = $this->decision($procuring);
        return CaseApproval::create([
            'allocation_decision_id' => $d->id,
            'hospital_id' => $procuring->id, 'recipient_hospital_id' => $receiving?->id,
            'donor_user_id' => null, 'recipient_user_id' => $d->selected_recipient_id,
            'organ' => 'kidney', 'stage' => $stage, 'requires_multi_user' => true,
            'checklist' => CaseApproval::freshChecklist(), 'allocated_at' => now()->subHours($hoursAgo),
        ]);
    }

    private function transplants(User $centre, int $alive, int $dead): void
    {
        for ($i = 0; $i < $alive + $dead; $i++) {
            $o = Organ::create([
                'hospital_id' => $centre->id, 'organ_type' => 'kidney', 'reference' => Organ::nextReference(),
                'status' => 'transplanted', 'recovered_at' => now()->subDays(400)->subHours(8),
                'transplanted_at' => now()->subDays(400), 'cold_ischemia_limit_minutes' => Organ::limitFor('kidney'),
            ]);
            $dies = $i >= $alive;
            TransplantFollowUp::create([
                'organ_id' => $o->id, 'hospital_id' => $centre->id, 'milestone' => '1y',
                'patient_status' => $dies ? 'deceased' : 'alive', 'graft_status' => $dies ? 'failed' : 'functioning',
                'complications' => [], 'cause_of_death' => $dies ? 'Sepsis' : null, 'assessed_on' => now()->subDays(30)->toDateString(),
            ]);
        }
    }

    private function failedLogin(User $u, int $minutesAgo = 0): ActionLog
    {
        $a = ActionLog::create(['user_id' => $u->id, 'action_type' => 'login_failed', 'reason' => 'Incorrect password']);
        $a->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
        return $a;
    }

    // ===================================================== override rate

    public function test_override_rate_above_threshold_raises_one_alert(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 4; $i++) $this->decision($h, override: true);
        for ($i = 0; $i < 6; $i++) $this->decision($h);     // 40% overrides

        $this->monitor()->evaluate();
        $this->monitor()->evaluate();   // re-evaluating must not duplicate

        $alerts = GovernanceAlert::where('rule', 'override_rate')->get();
        $this->assertCount(1, $alerts);
        $this->assertSame($h->id, $alerts[0]->hospital_id);
        $this->assertEquals(40.0, $alerts[0]->value);
        $this->assertSame('open', $alerts[0]->status());
    }

    public function test_override_rate_ignores_rejections_and_old_decisions(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) $this->decision($h);
        for ($i = 0; $i < 5; $i++) $this->decision($h, rejected: true);           // not a choice of someone else
        for ($i = 0; $i < 5; $i++) $this->decision($h, override: true, daysAgo: 200); // outside the 90-day window

        $this->monitor()->evaluate();

        $this->assertSame(0, GovernanceAlert::count());
    }

    public function test_no_override_alert_below_the_minimum_sample(): void
    {
        $h = $this->makeUser('hospital');
        $this->decision($h, override: true);
        $this->decision($h);    // 50%, but only 2 decisions

        $this->monitor()->evaluate();
        $this->assertSame(0, GovernanceAlert::count());

        // The hospital lowers its minimum: now it is judged.
        $this->set($h, ['override_rate' => ['min_decisions' => 2]]);
        $this->assertSame(1, GovernanceAlert::where('rule', 'override_rate')->count());
    }

    public function test_alert_resolves_when_threshold_is_raised_and_stays_on_record(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 3; $i++) $this->decision($h, override: true);
        for ($i = 0; $i < 7; $i++) $this->decision($h);     // 30%
        $this->monitor()->evaluate();
        $alert = GovernanceAlert::firstOrFail();

        $this->set($h, ['override_rate' => ['threshold_pct' => 35]]);

        $alert->refresh();
        $this->assertNotNull($alert->resolved_at);
        $this->assertNull($alert->active_key);
        $this->assertSame('cleared', $alert->status());   // cleared, but nobody has acknowledged it
        $this->assertStringContainsString('back within', $alert->resolved_reason);

        // And when it comes back, it is a NEW alert, not the old one reopened.
        $this->set($h, ['override_rate' => ['threshold_pct' => 20]]);
        $this->assertSame(2, GovernanceAlert::count());
        $this->assertSame(1, GovernanceAlert::active()->count());
    }

    public function test_disabling_a_rule_resolves_its_alerts(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) $this->decision($h, override: true);
        $this->monitor()->evaluate();
        $this->assertSame(1, GovernanceAlert::active()->count());

        $this->set($h, ['override_rate' => ['enabled' => false]]);

        $this->assertSame(0, GovernanceAlert::active()->count());
        $this->assertSame('Rule switched off by the hospital.', GovernanceAlert::first()->resolved_reason);
    }

    // ================================================== survival baseline

    public function test_survival_below_other_centres_is_flagged(): void
    {
        $poor = $this->makeUser('hospital');
        $good = $this->makeUser('hospital');
        $this->transplants($poor, alive: 7, dead: 5);    // 58.3%
        $this->transplants($good, alive: 19, dead: 1);   // 95%

        $this->monitor()->evaluate();

        $alerts = GovernanceAlert::where('rule', 'survival_below_baseline')->get();
        $this->assertCount(1, $alerts);
        $this->assertSame($poor->id, $alerts[0]->hospital_id);
        $this->assertSame('critical', $alerts[0]->severity);
        $this->assertSame(36.7, $alerts[0]->data['gap_pp']);
    }

    public function test_survival_needs_enough_known_outcomes_on_both_sides(): void
    {
        $poor = $this->makeUser('hospital');
        $good = $this->makeUser('hospital');
        $this->transplants($poor, alive: 2, dead: 3);    // only 5 known
        $this->transplants($good, alive: 20, dead: 0);

        $this->monitor()->evaluate();
        $this->assertSame(0, GovernanceAlert::count());
    }

    // ===================================================== age deviation

    public function test_age_deviation_compares_chosen_recipients_with_their_waitlists(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) {
            $young = $this->makeUser('recipient');
            // Waitlist averages 50; the hospital keeps choosing the 25-year-old.
            $pool = [$young->id => 25, 900001 + $i => 60, 900101 + $i => 65];
            $this->decision($h, pool: $pool, chosen: $young->id);
        }

        $this->monitor()->evaluate();

        $a = GovernanceAlert::where('rule', 'age_deviation')->firstOrFail();
        $this->assertEquals(-25.0, $a->value);
        $this->assertStringContainsString('younger', $a->title);
    }

    public function test_age_deviation_within_limit_raises_nothing(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) {
            $r = $this->makeUser('recipient');
            $this->decision($h, pool: [$r->id => 48, 900001 + $i => 52], chosen: $r->id);
        }
        $this->monitor()->evaluate();
        $this->assertSame(0, GovernanceAlert::count());
    }

    // ====================================================== failed logins

    public function test_failed_sign_ins_through_the_real_login_endpoint_raise_a_critical_alert(): void
    {
        $super = $this->super();
        $h = $this->makeUser('hospital');
        $staff = $this->makeUser('doctor', ['linked_hospital_id' => $h->id]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => $staff->email, 'password' => 'wrong-password'])->assertStatus(401);
        }
        $this->monitor()->evaluate();

        $a = GovernanceAlert::where('rule', 'failed_logins')->firstOrFail();
        $this->assertSame('critical', $a->severity);
        $this->assertSame($h->id, $a->hospital_id);    // the account's hospital sees it
        $this->assertEquals(5, $a->value);

        // The super admin, who handles attacks, is told; so is the hospital.
        $notified = Notification::where('type', 'governance_alert')->pluck('user_id')->all();
        $this->assertContains($super->id, $notified);
        $this->assertContains($h->id, $notified);
    }

    public function test_a_failed_login_burst_is_not_reopened_by_its_own_attempts(): void
    {
        $u = $this->makeUser('admin', ['linked_hospital_id' => $this->makeUser('hospital')->id]);
        for ($i = 0; $i < 4; $i++) $this->failedLogin($u, minutesAgo: 10);
        $this->monitor()->evaluate();
        $this->assertSame(0, GovernanceAlert::count());     // 4 < 5

        $this->failedLogin($u, minutesAgo: 8);
        $this->monitor()->evaluate();
        $this->assertSame(1, GovernanceAlert::active()->count());

        // A sixth attempt inside the window keeps the same alert live and counts it.
        $this->failedLogin($u, minutesAgo: 1);
        $this->monitor()->evaluate();
        $this->assertSame(1, GovernanceAlert::count());
        $this->assertEquals(6, GovernanceAlert::first()->value);

        // A full quiet window (15 minutes) resolves it...
        $this->travel(16)->minutes();
        $this->monitor()->evaluate();
        $this->assertSame(0, GovernanceAlert::active()->count());

        // ...and widening the window back over the same attempts does not reopen it.
        $this->set($this->super(), ['failed_logins' => ['window_minutes' => 120]]);
        $this->assertSame(1, GovernanceAlert::count());

        // A genuinely new burst does.
        for ($i = 0; $i < 5; $i++) $this->failedLogin($u);
        $this->monitor()->evaluate();
        $this->assertSame(2, GovernanceAlert::count());
    }

    // ================================================== pending approvals

    public function test_overdue_approvals_count_against_the_hospital_that_must_act(): void
    {
        $procuring = $this->makeUser('hospital');
        $receiving = $this->makeUser('hospital');
        $this->approvalCase($procuring, $receiving, 'offer', hoursAgo: 30);     // receiving must answer
        $this->approvalCase($procuring, $receiving, 'doctor', hoursAgo: 30);    // procuring must sign
        $this->approvalCase($procuring, $receiving, 'admin', hoursAgo: 2);      // not overdue
        $this->approvalCase($procuring, $receiving, 'approved', hoursAgo: 90);  // finished

        $this->monitor()->evaluate();

        $alerts = GovernanceAlert::where('rule', 'pending_approvals')->get()->keyBy('hospital_id');
        $this->assertCount(2, $alerts);
        $this->assertSame(['offer' => 1], $alerts[$receiving->id]->data['stages']);
        $this->assertSame(['doctor' => 1], $alerts[$procuring->id]->data['stages']);
    }

    // ========================================================= settings

    public function test_a_hospital_sets_its_own_limits_without_affecting_others(): void
    {
        $a = $this->makeUser('hospital');
        $b = $this->makeUser('hospital');
        foreach ([$a, $b] as $h) {          // both at 20% overrides, under the default 25%
            for ($i = 0; $i < 2; $i++) $this->decision($h, override: true);
            for ($i = 0; $i < 8; $i++) $this->decision($h);
        }
        // and both with a case open 6 hours, under the default 24h
        $this->approvalCase($a, null, 'doctor', hoursAgo: 6);
        $this->approvalCase($b, null, 'doctor', hoursAgo: 6);

        $this->set($a, ['override_rate' => ['threshold_pct' => 15], 'pending_approvals' => ['max_hours' => 4]]);

        $this->assertSame(15.0, $this->monitor()->settings($a->id)['override_rate']['threshold_pct']);
        $this->assertSame(25.0, $this->monitor()->settings($b->id)['override_rate']['threshold_pct']);

        // A stricter limit at A raises alerts at A only.
        $this->assertEqualsCanonicalizing(['override_rate', 'pending_approvals'], GovernanceAlert::where('hospital_id', $a->id)->pluck('rule')->all());
        $this->assertSame(0, GovernanceAlert::where('hospital_id', $b->id)->count());
        $this->assertEquals(15, GovernanceAlert::where('hospital_id', $a->id)->where('rule', 'override_rate')->value('threshold'));

        // B reads its own (default) limits, not A's.
        $this->actingAs($b, 'sanctum')->getJson('/api/governance/settings')
            ->assertOk()->assertJsonPath('rules.0.params.0.value', 25)->assertJsonPath('rules.0.params.0.customised', false)
            ->assertJsonPath('rules.0.editable', true);
    }

    public function test_only_the_hospital_account_changes_its_clinical_limits(): void
    {
        $h = $this->makeUser('hospital');
        $put = ['rules' => ['override_rate' => ['threshold_pct' => 20]], 'reason' => self::REASON];

        foreach (['admin', 'auditor', 'doctor'] as $role) {
            $this->actingAs($this->makeUser($role, ['linked_hospital_id' => $h->id]), 'sanctum')
                ->putJson('/api/governance/settings', $put)->assertStatus(403);
        }
        // The super admin runs the website, not a hospital.
        $this->actingAs($this->super(), 'sanctum')->putJson('/api/governance/settings', $put)
            ->assertStatus(422)->assertJsonValidationErrors(['rules.override_rate']);
        $this->assertSame(0, \App\Models\GovernanceSetting::count());

        // Linked staff and auditors read their hospital's limits, read-only.
        $this->set($h, ['override_rate' => ['threshold_pct' => 20]]);
        $this->actingAs($this->makeUser('auditor', ['linked_hospital_id' => $h->id]), 'sanctum')->getJson('/api/governance/settings')
            ->assertOk()->assertJsonPath('can_configure', false)
            ->assertJsonPath('rules.0.params.0.value', 20)->assertJsonPath('rules.0.editable', false);

        // The super admin can look at any hospital's limits, but only edit the security rule.
        $res = $this->actingAs($this->super(), 'sanctum')->getJson("/api/governance/settings?hospital_id={$h->id}")->assertOk();
        $rules = collect($res->json('rules'))->keyBy('key');
        $this->assertSame(20, $rules['override_rate']['params'][0]['value']);
        $this->assertTrue($rules['override_rate']['params'][0]['customised']);
        $this->assertFalse($rules['override_rate']['editable']);
        $this->assertTrue($rules['failed_logins']['editable']);
        $this->assertSame($h->id, $res->json('hospitals.0.id'));
        $this->actingAs($this->super(), 'sanctum')->getJson('/api/governance/settings?hospital_id=999999')->assertStatus(404);
    }

    public function test_the_super_admin_alone_sets_the_security_rule(): void
    {
        $h = $this->makeUser('hospital');
        $this->actingAs($h, 'sanctum')->putJson('/api/governance/settings', [
            'rules' => ['failed_logins' => ['attempts' => 3]], 'reason' => self::REASON,
        ])->assertStatus(422)->assertJsonValidationErrors(['rules.failed_logins']);

        $this->set($this->super(), ['failed_logins' => ['attempts' => 3]]);
        $this->assertSame(3, $this->monitor()->settings($h->id)['failed_logins']['attempts']);   // one value for every hospital
    }

    public function test_every_change_needs_a_meaningful_reason(): void
    {
        $h = $this->makeUser('hospital');
        foreach ([null, 'short', '1234567890123', 'aaaaaaaaaaaaaa'] as $reason) {
            $this->actingAs($h, 'sanctum')->putJson('/api/governance/settings', array_filter([
                'rules' => ['override_rate' => ['threshold_pct' => 20]], 'reason' => $reason,
            ], fn ($v) => $v !== null))->assertStatus(422)->assertJsonValidationErrors(['reason']);
        }
        $this->assertSame(0, \App\Models\GovernanceSetting::count());
    }

    public function test_hospitals_can_tighten_freely_but_only_loosen_to_the_hard_limits(): void
    {
        $h = $this->makeUser('hospital');
        $this->actingAs($h, 'sanctum')->putJson('/api/governance/settings', ['reason' => self::REASON, 'rules' => [
            'override_rate'           => ['threshold_pct' => 60],    // max 50
            'survival_below_baseline' => ['margin_pp' => 25, 'horizon' => '5y'],
            'pending_approvals'       => ['max_hours' => 100],       // max 72
            'age_deviation'           => ['max_years' => 2.5, 'min_decisions' => 51],
            'nonsense'                => ['x' => 1],
        ]])->assertStatus(422)->assertJsonValidationErrors([
            'rules.override_rate.threshold_pct', 'rules.survival_below_baseline.margin_pp',
            'rules.survival_below_baseline.horizon', 'rules.pending_approvals.max_hours',
            'rules.age_deviation.min_decisions', 'rules.nonsense',
        ]);
        // Nothing was half-applied.
        $this->assertSame(25.0, $this->monitor()->settings($h->id)['override_rate']['threshold_pct']);

        // Stricter than the default is always fine, and so is loosening up to the limit.
        $this->set($h, ['override_rate' => ['threshold_pct' => 50], 'survival_below_baseline' => ['margin_pp' => 2], 'pending_approvals' => ['max_hours' => 1]]);
        $this->assertSame(2.0, $this->monitor()->settings($h->id)['survival_below_baseline']['margin_pp']);
    }

    public function test_critical_rules_cannot_be_switched_off(): void
    {
        $h = $this->makeUser('hospital');
        $this->actingAs($h, 'sanctum')->putJson('/api/governance/settings', ['reason' => self::REASON, 'rules' => [
            'survival_below_baseline' => ['enabled' => false],
            'pending_approvals'       => ['enabled' => false],
        ]])->assertStatus(422)->assertJsonValidationErrors(['rules.survival_below_baseline.enabled', 'rules.pending_approvals.enabled']);

        $this->actingAs($this->super(), 'sanctum')->putJson('/api/governance/settings', ['reason' => self::REASON, 'rules' => [
            'failed_logins' => ['enabled' => false],
        ]])->assertStatus(422)->assertJsonValidationErrors(['rules.failed_logins.enabled']);

        // Even a row written behind the API's back does not switch them off.
        \App\Models\GovernanceSetting::create(['hospital_id' => $h->id, 'key' => 'survival_below_baseline.enabled', 'value' => '0']);
        $this->assertTrue($this->monitor()->settings($h->id)['survival_below_baseline']['enabled']);

        // The optional ones can be.
        $this->set($h, ['age_deviation' => ['enabled' => false]]);
        $this->assertFalse($this->monitor()->settings($h->id)['age_deviation']['enabled']);
    }

    public function test_a_hospital_switching_a_rule_off_does_not_switch_it_off_elsewhere(): void
    {
        $a = $this->makeUser('hospital');
        $b = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) { $this->decision($a, override: true); $this->decision($b, override: true); }

        $this->set($a, ['override_rate' => ['enabled' => false]]);

        $this->assertSame(0, GovernanceAlert::active()->where('hospital_id', $a->id)->count());
        $this->assertSame(1, GovernanceAlert::active()->where('hospital_id', $b->id)->count());

        // The super admin can see that it was switched off somewhere.
        $rules = collect($this->actingAs($this->super(), 'sanctum')->getJson('/api/governance/settings')->json('rules'))->keyBy('key');
        $this->assertSame(1, $rules['override_rate']['switched_off_count']);
    }

    public function test_every_threshold_change_is_audited_with_its_reason(): void
    {
        $a = $this->makeUser('hospital');
        $b = $this->makeUser('hospital');
        $this->actingAs($a, 'sanctum')->putJson('/api/governance/settings', ['reason' => self::REASON, 'rules' => [
            'override_rate' => ['threshold_pct' => 30, 'window_days' => 90],   // window unchanged
        ]])->assertOk()->assertJsonPath('changed', 1);

        $log = Activity::where('type', 'governance_setting_changed')->sole();
        $this->assertSame($a->id, $log->actor_id);
        $this->assertSame($a->id, $log->scope_hospital_id);
        $this->assertEquals(25, $log->metadata['old']);
        $this->assertEquals(30, $log->metadata['new']);
        $this->assertSame(self::REASON, $log->metadata['reason']);

        $this->actingAs($a, 'sanctum')->getJson('/api/governance/settings')
            ->assertJsonPath('history.0.changed_by', $a->name)
            ->assertJsonPath('history.0.reason', self::REASON);
        $this->actingAs($this->super(), 'sanctum')->getJson("/api/governance/settings?hospital_id={$a->id}")
            ->assertJsonCount(1, 'history');
        // Another hospital does not see A's changes.
        $this->actingAs($b, 'sanctum')->getJson('/api/governance/settings')->assertJsonCount(0, 'history');
    }

    // ===================================================== access + ack

    public function test_each_hospital_sees_only_its_own_alerts(): void
    {
        $a = $this->makeUser('hospital');
        $b = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) { $this->decision($a, override: true); $this->decision($b, override: true); }

        $this->actingAs($a, 'sanctum')->getJson('/api/governance/dashboard')
            ->assertOk()
            ->assertJsonPath('network', false)
            ->assertJsonCount(1, 'attention')
            ->assertJsonPath('attention.0.hospital_id', $a->id)
            ->assertJsonPath('rules.0.measurements.0.hospital_id', $a->id)
            ->assertJsonCount(1, 'rules.0.measurements');

        $this->actingAs($this->makeUser('super_admin'), 'sanctum')->getJson('/api/governance/dashboard')
            ->assertOk()->assertJsonPath('network', true)->assertJsonCount(2, 'attention');
    }

    public function test_doctors_and_unlinked_staff_have_no_access(): void
    {
        $h = $this->makeUser('hospital');
        $this->actingAs($this->makeUser('doctor', ['linked_hospital_id' => $h->id]), 'sanctum')
            ->getJson('/api/governance/dashboard')->assertStatus(403);
        $this->actingAs($this->makeUser('admin'), 'sanctum')
            ->getJson('/api/governance/dashboard')->assertStatus(403);
        $this->actingAs($this->makeUser('recipient'), 'sanctum')
            ->getJson('/api/governance/alerts')->assertStatus(403);
    }

    public function test_acknowledging_records_who_and_what_was_done(): void
    {
        $h = $this->makeUser('hospital');
        $linkedAdmin = $this->makeUser('admin', ['linked_hospital_id' => $h->id]);
        for ($i = 0; $i < 5; $i++) $this->decision($h, override: true);
        $this->monitor()->evaluate();
        $alert = GovernanceAlert::firstOrFail();

        $this->actingAs($linkedAdmin, 'sanctum')
            ->postJson("/api/governance/alerts/{$alert->id}/acknowledge", ['note' => 'ok'])
            ->assertStatus(422);    // a note has to say something

        $this->actingAs($linkedAdmin, 'sanctum')
            ->postJson("/api/governance/alerts/{$alert->id}/acknowledge", ['note' => 'Reviewed all five overrides with the transplant committee.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged')
            ->assertJsonPath('data.acknowledged_by', $linkedAdmin->name);

        // The first acknowledgement is never overwritten.
        $this->actingAs($h, 'sanctum')
            ->postJson("/api/governance/alerts/{$alert->id}/acknowledge", ['note' => 'A second opinion on the same alert.'])
            ->assertStatus(409);

        $this->assertSame(1, Activity::where('type', 'governance_alert_acknowledged')->count());

        // Acknowledged is not resolved: the condition still holds, so it stays live.
        $this->monitor()->evaluate();
        $this->assertSame('acknowledged', $alert->fresh()->status());
    }

    public function test_auditors_read_but_cannot_acknowledge_and_hospitals_cannot_touch_others(): void
    {
        $a = $this->makeUser('hospital');
        $b = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) $this->decision($a, override: true);
        $this->monitor()->evaluate();
        $alert = GovernanceAlert::firstOrFail();
        $note = ['note' => 'Looked into this and it is fine.'];

        $auditor = $this->makeUser('auditor', ['linked_hospital_id' => $a->id]);
        $this->actingAs($auditor, 'sanctum')->getJson('/api/governance/alerts')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($auditor, 'sanctum')->postJson("/api/governance/alerts/{$alert->id}/acknowledge", $note)->assertStatus(403);

        $this->actingAs($b, 'sanctum')->postJson("/api/governance/alerts/{$alert->id}/acknowledge", $note)->assertStatus(404);
        $this->assertNull($alert->fresh()->acknowledged_at);
    }

    public function test_clinical_alerts_are_the_hospitals_and_security_alerts_the_super_admins(): void
    {
        $super = $this->super();
        $h = $this->makeUser('hospital');
        $admin = $this->makeUser('admin', ['linked_hospital_id' => $h->id]);
        for ($i = 0; $i < 5; $i++) $this->decision($h, override: true);
        for ($i = 0; $i < 5; $i++) $this->failedLogin($admin);
        $this->monitor()->evaluate();
        $clinical = GovernanceAlert::where('rule', 'override_rate')->firstOrFail();
        $security = GovernanceAlert::where('rule', 'failed_logins')->firstOrFail();
        $note = ['note' => 'Looked into this and it is fine.'];

        // Each side sees the other's alert, but cannot acknowledge it.
        $this->actingAs($super, 'sanctum')->getJson('/api/governance/dashboard')->assertOk()->assertJsonCount(2, 'attention');
        $res = collect($this->actingAs($h, 'sanctum')->getJson('/api/governance/dashboard')->json('attention'))->keyBy('rule');
        $this->assertTrue($res['override_rate']['can_acknowledge']);
        $this->assertFalse($res['failed_logins']['can_acknowledge']);

        $this->actingAs($super, 'sanctum')->postJson("/api/governance/alerts/{$clinical->id}/acknowledge", $note)->assertStatus(403);
        $this->actingAs($h, 'sanctum')->postJson("/api/governance/alerts/{$security->id}/acknowledge", $note)->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson("/api/governance/alerts/{$security->id}/acknowledge", $note)->assertStatus(403);

        $this->actingAs($super, 'sanctum')->postJson("/api/governance/alerts/{$security->id}/acknowledge", $note)->assertOk();
        $this->actingAs($h, 'sanctum')->postJson("/api/governance/alerts/{$clinical->id}/acknowledge", $note)->assertOk();
    }

    public function test_history_filters_by_status(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) $this->decision($h, override: true);
        $this->monitor()->evaluate();
        $this->set($h, ['override_rate' => ['enabled' => false]]);

        $super = $this->super();
        $this->actingAs($super, 'sanctum')->getJson('/api/governance/alerts?status=cleared')->assertJsonCount(1, 'data');
        $this->actingAs($super, 'sanctum')->getJson('/api/governance/alerts?status=open')->assertJsonCount(0, 'data');
    }

    // ===================================================== notification

    public function test_a_new_clinical_alert_notifies_the_hospital_once(): void
    {
        $super = $this->makeUser('super_admin');
        $h = $this->makeUser('hospital');
        $admin = $this->makeUser('admin', ['linked_hospital_id' => $h->id]);
        $other = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) $this->decision($h, override: true);

        $this->monitor()->evaluate();
        $this->monitor()->evaluate();

        $notified = Notification::where('type', 'governance_alert')->pluck('user_id')->sort()->values()->all();
        // The hospital acts on it; the super admin is not the one to act, so is not paged.
        $this->assertSame(collect([$h->id, $admin->id])->sort()->values()->all(), $notified);
        $this->assertFalse(Notification::where('user_id', $super->id)->exists());
        $this->assertTrue((bool) Notification::where('type', 'governance_alert')->first()->is_persistent);
        $this->assertFalse(Notification::where('user_id', $other->id)->exists());
    }

    public function test_the_dashboard_reuses_a_fresh_evaluation(): void
    {
        $super = $this->makeUser('super_admin');
        $first = $this->actingAs($super, 'sanctum')->getJson('/api/governance/dashboard')->json('evaluated_at');

        $this->travel(20)->seconds();
        $this->assertSame($first, $this->getJson('/api/governance/dashboard')->json('evaluated_at'));

        $this->travel(61)->seconds();
        $this->assertNotSame($first, $this->getJson('/api/governance/dashboard')->json('evaluated_at'));
    }
}

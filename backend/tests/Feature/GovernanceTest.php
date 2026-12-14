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
 *  - thresholds are data an admin changes (super admin only), and every change
 *    is audited and takes effect at once;
 *  - each hospital sees and acknowledges only its own alerts.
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

    /** Store a setting the way the settings screen does. */
    private function set(array $rules): void
    {
        $super = User::where('role', 'super_admin')->first() ?? $this->makeUser('super_admin');
        $this->actingAs($super, 'sanctum')->putJson('/api/governance/settings', ['rules' => $rules])->assertOk();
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

        // The admin lowers the minimum: now it is judged.
        $this->set(['override_rate' => ['min_decisions' => 2]]);
        $this->assertSame(1, GovernanceAlert::where('rule', 'override_rate')->count());
    }

    public function test_alert_resolves_when_threshold_is_raised_and_stays_on_record(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 3; $i++) $this->decision($h, override: true);
        for ($i = 0; $i < 7; $i++) $this->decision($h);     // 30%
        $this->monitor()->evaluate();
        $alert = GovernanceAlert::firstOrFail();

        $this->set(['override_rate' => ['threshold_pct' => 35]]);

        $alert->refresh();
        $this->assertNotNull($alert->resolved_at);
        $this->assertNull($alert->active_key);
        $this->assertSame('cleared', $alert->status());   // cleared, but nobody has acknowledged it
        $this->assertStringContainsString('back within', $alert->resolved_reason);

        // And when it comes back, it is a NEW alert, not the old one reopened.
        $this->set(['override_rate' => ['threshold_pct' => 20]]);
        $this->assertSame(2, GovernanceAlert::count());
        $this->assertSame(1, GovernanceAlert::active()->count());
    }

    public function test_disabling_a_rule_resolves_its_alerts(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) $this->decision($h, override: true);
        $this->monitor()->evaluate();
        $this->assertSame(1, GovernanceAlert::active()->count());

        $this->set(['override_rate' => ['enabled' => false]]);

        $this->assertSame(0, GovernanceAlert::active()->count());
        $this->assertSame('Rule switched off by an administrator.', GovernanceAlert::first()->resolved_reason);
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
        $this->set(['failed_logins' => ['window_minutes' => 120]]);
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

    public function test_only_the_super_admin_changes_thresholds(): void
    {
        $h = $this->makeUser('hospital');
        $this->actingAs($h, 'sanctum')
            ->putJson('/api/governance/settings', ['rules' => ['override_rate' => ['threshold_pct' => 90]]])
            ->assertStatus(403);

        // But everyone with access can read the limits they are held to.
        $this->actingAs($h, 'sanctum')->getJson('/api/governance/settings')
            ->assertOk()->assertJsonPath('can_configure', false)->assertJsonPath('rules.0.key', 'override_rate');
    }

    public function test_settings_are_validated_against_their_bounds(): void
    {
        $super = $this->makeUser('super_admin');
        $this->actingAs($super, 'sanctum')->putJson('/api/governance/settings', ['rules' => [
            'override_rate'           => ['threshold_pct' => 150],
            'pending_approvals'       => ['max_hours' => 2.5],
            'survival_below_baseline' => ['horizon' => '5y'],
            'nonsense'                => ['x' => 1],
        ]])->assertStatus(422)->assertJsonValidationErrors([
            'rules.override_rate.threshold_pct', 'rules.pending_approvals.max_hours',
            'rules.survival_below_baseline.horizon', 'rules.nonsense',
        ]);

        // Nothing was half-applied.
        $this->assertSame(25.0, $this->monitor()->settings()['override_rate']['threshold_pct']);
    }

    public function test_every_threshold_change_is_audited(): void
    {
        $super = $this->makeUser('super_admin');
        $this->actingAs($super, 'sanctum')->putJson('/api/governance/settings', ['rules' => [
            'override_rate' => ['threshold_pct' => 30, 'window_days' => 90],   // window unchanged
        ]])->assertOk()->assertJsonPath('changed', 1);

        $log = Activity::where('type', 'governance_setting_changed')->sole();
        $this->assertSame($super->id, $log->actor_id);
        $this->assertEquals(25, $log->metadata['old']);
        $this->assertEquals(30, $log->metadata['new']);

        $this->actingAs($super, 'sanctum')->getJson('/api/governance/settings')
            ->assertJsonPath('history.0.changed_by', $super->name);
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
        $this->actingAs($this->makeUser('super_admin'), 'sanctum')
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

    public function test_history_filters_by_status(): void
    {
        $h = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) $this->decision($h, override: true);
        $this->monitor()->evaluate();
        $this->set(['override_rate' => ['enabled' => false]]);

        $super = User::where('role', 'super_admin')->first();
        $this->actingAs($super, 'sanctum')->getJson('/api/governance/alerts?status=cleared')->assertJsonCount(1, 'data');
        $this->actingAs($super, 'sanctum')->getJson('/api/governance/alerts?status=open')->assertJsonCount(0, 'data');
    }

    // ===================================================== notification

    public function test_a_new_alert_notifies_super_admin_and_the_hospital_once(): void
    {
        $super = $this->makeUser('super_admin');
        $h = $this->makeUser('hospital');
        $admin = $this->makeUser('admin', ['linked_hospital_id' => $h->id]);
        $other = $this->makeUser('hospital');
        for ($i = 0; $i < 5; $i++) $this->decision($h, override: true);

        $this->monitor()->evaluate();
        $this->monitor()->evaluate();

        $notified = Notification::where('type', 'governance_alert')->pluck('user_id')->sort()->values()->all();
        $this->assertSame(collect([$super->id, $h->id, $admin->id])->sort()->values()->all(), $notified);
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

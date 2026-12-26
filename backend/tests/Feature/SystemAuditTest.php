<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\AllocationDecision;
use App\Models\AllocationPolicy;
use App\Models\AllocationRun;
use App\Models\Appeal;
use App\Models\CaseApproval;
use App\Models\ClinicalProfile;
use App\Models\Document;
use App\Models\DonorProfile;
use App\Models\HospitalProfile;
use App\Models\Organ;
use App\Models\RecipientProfile;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\AccountStatus;
use App\Support\DataCache;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Holes and faults found in the full review of 26 December 2026. */
class SystemAuditTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Cache::flush();
    }

    private function user(string $role, array $attrs = []): User
    {
        $this->n++;
        $u = User::create($attrs + [
            'name' => 'Person '.chr(64 + $this->n), 'email' => "audit{$this->n}@test.local", 'password' => 'Password@123',
            'role' => $role, 'status' => 'approved', 'email_verified_at' => now(), 'registration_complete' => true,
        ]);
        $u->syncRoles([$role]);

        return $u;
    }

    private function hospital(array $attrs = []): User
    {
        $h = $this->user('hospital', $attrs);
        HospitalProfile::create([
            'user_id' => $h->id, 'hospital_name' => "Hospital {$h->id}", 'approved_at' => $h->status === 'approved' ? now() : null,
            'registration_number' => "PMDC-TST-{$h->id}", 'license_number' => "SHC-TST-{$h->id}",
        ]);

        return $h;
    }

    private function donor(User $hospital, array $profile = [], array $attrs = []): User
    {
        $d = $this->user('donor', $attrs + ['preferred_hospital_id' => $hospital->id]);
        DonorProfile::create($profile + [
            'user_id' => $d->id, 'blood_type' => 'O-', 'pledged_organs' => ['kidney', 'liver'], 'donation_type' => 'deceased',
            'verification_status' => 'approved', 'case_status' => 'approved', 'submission_date' => now(),
        ]);

        return $d;
    }

    private function recipient(User $hospital, float $urgency = 5, array $profile = []): User
    {
        $r = $this->user('recipient', ['preferred_hospital_id' => $hospital->id]);
        RecipientProfile::create($profile + [
            'user_id' => $r->id, 'blood_type' => 'A+', 'organ_needed' => 'kidney', 'urgency_score' => $urgency, 'survival_estimate' => '70',
            'verification_status' => 'approved', 'case_status' => 'approved', 'submission_date' => now(),
        ]);
        ClinicalProfile::create(['user_id' => $r->id, 'dob' => '1990-01-01', 'gender' => 'Male']);

        return $r;
    }

    private function policy(): void
    {
        AllocationPolicy::query()->update(['is_active' => false]);
        AllocationPolicy::create([
            'version' => 'T1', 'name' => 'Test policy', 'is_active' => true,
            'weights' => ['urgency' => 100, 'waiting' => 0, 'survival' => 0, 'age' => 0, 'distance' => 0],
        ]);
    }

    private function decide(User $as, User $donor, User $recipient, array $extra = [])
    {
        return $this->actingAs($as, 'sanctum')->postJson('/api/allocation/decisions', $extra + [
            'donor_user_id' => $donor->id, 'organ' => 'kidney', 'selected_recipient_id' => $recipient->id, 'selected_rank' => 1,
        ]);
    }

    // ------------------------------------------------------------- accounts

    public function test_deleting_and_restoring_an_account_does_not_approve_it(): void
    {
        $h = $this->hospital(['status' => 'pending']);
        $this->actingAs($h, 'sanctum')->postJson('/api/users/delete-self', [
            'reason' => 'Closing this account for now', 'confirmation' => 'DELETE',
        ])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/users/restore-self-public', ['email' => $h->email, 'password' => 'Password@123'])->assertOk();

        $this->assertSame('pending', $h->fresh()->status);
    }

    public function test_lifting_a_ban_gives_back_the_status_from_before(): void
    {
        $h = $this->hospital();
        $d = $this->donor($h, ['case_status' => 'submitted', 'verification_status' => 'submitted'], ['status' => 'submitted']);
        $ban = ['category' => 'OTHER', 'detailed_reason' => 'Repeated false information given', 'ban_type' => 'temporary', 'duration' => 5];

        $this->actingAs($h, 'sanctum')->postJson("/api/users/{$d->id}/ban", $ban)->assertOk();
        $this->assertTrue($d->fresh()->banned);
        $this->actingAs($h, 'sanctum')->postJson("/api/users/{$d->id}/unban")->assertOk();
        $this->assertSame('submitted', $d->fresh()->status);

        // A warning leaves a waiting patient on the list.
        $r = $this->recipient($h);
        $this->actingAs($h, 'sanctum')->postJson("/api/users/{$r->id}/ban", ['ban_type' => 'warning'] + $ban)->assertOk();
        $this->assertSame('approved', $r->fresh()->status);
        $this->assertFalse($r->fresh()->banned);
    }

    public function test_an_unapproved_hospital_cannot_use_the_clinical_modules(): void
    {
        $h = $this->hospital(['status' => 'pending']);
        foreach (['/api/organs', '/api/approvals', '/api/surgery/bookings', '/api/outcomes/dashboard', '/api/allocation/policies', '/api/governance/dashboard'] as $url) {
            $this->actingAs($h, 'sanctum')->getJson($url)->assertStatus(403);
        }
        $this->actingAs($h, 'sanctum')->postJson('/api/users/create-employee', [
            'name' => 'New Doctor', 'email' => 'nd@test.local', 'password' => 'Strong#Pass2026', 'role' => 'doctor',
        ])->assertStatus(403);
    }

    public function test_only_hospitals_can_be_rejected_as_hospitals(): void
    {
        $super = $this->user('super_admin');
        $other = $this->user('super_admin');
        $this->actingAs($super, 'sanctum')->postJson("/api/hospitals/{$other->id}/reject", ['reason' => 'Not a real hospital'])->assertStatus(422);
        $this->assertSame('approved', $other->fresh()->status);
    }

    public function test_a_hospital_can_edit_its_employee_and_move_them_between_staff_roles(): void
    {
        $h = $this->hospital();
        $doc = $this->user('doctor', ['linked_hospital_id' => $h->id]);
        $send = fn (array $d) => $this->actingAs($h, 'sanctum')->patchJson("/api/users/{$doc->id}", $d);

        // The form sends every field back, changed or not.
        $send(['department' => 'Cardiology', 'role' => 'doctor', 'linked_hospital_id' => $h->id])->assertOk();
        $this->assertSame('Cardiology', $doc->fresh()->department);
        $send(['role' => 'auditor'])->assertOk();
        $this->assertSame(['auditor'], $doc->fresh()->getRoleNames()->all());
        $send(['role' => 'admin'])->assertStatus(403);
        $send(['status' => 'pending'])->assertStatus(403);
    }

    public function test_a_google_hospitals_registration_numbers_are_saved_and_must_be_unique(): void
    {
        $taken = $this->hospital();
        $h = $this->user('hospital', ['status' => 'pending', 'registration_complete' => false]);
        $profile = ['hospital_name' => 'City Care Hospital', 'registration_number' => 'PMDC-NEW-2026-1', 'license_number' => 'SHC-NEW-2026-1',
            'contact_person' => 'Sara Khan', 'hospital_address' => 'Mall Road, Lahore', 'city' => 'Lahore'];

        $this->actingAs($h, 'sanctum')->patchJson("/api/users/{$h->id}", ['hospital_profile' => ['license_number' => $taken->hospitalProfile->license_number] + $profile])
            ->assertStatus(422);
        $this->actingAs($h, 'sanctum')->patchJson("/api/users/{$h->id}", ['hospital_profile' => $profile])->assertOk();

        $this->assertSame('SHC-NEW-2026-1', $h->fresh()->hospitalProfile->license_number);
        $this->assertTrue($h->fresh()->registration_complete);
        $this->assertSame('pending', $h->fresh()->status);
    }

    public function test_guessing_across_many_accounts_is_limited(): void
    {
        for ($i = 0; $i < 30; $i++) $this->postJson('/api/login', ['email' => "nobody{$i}@test.local", 'password' => 'x']);
        $this->postJson('/api/login', ['email' => 'another@test.local', 'password' => 'x'])->assertStatus(429);
    }

    public function test_loading_public_pages_does_not_use_up_the_sign_up_allowance(): void
    {
        for ($i = 0; $i < 12; $i++) $this->getJson('/api/stats/public')->assertOk();
        $this->postJson('/api/register', [])->assertStatus(422);
        $this->postJson('/api/appeals/public', [])->assertStatus(403);
    }

    public function test_recording_data_does_not_clear_sign_in_state(): void
    {
        Cache::put('2fa:login:abc', 'challenge', 600);
        $before = DataCache::key('x');
        DataCache::bump();
        $this->assertNotSame($before, DataCache::key('x'));
        $this->assertSame('challenge', Cache::get('2fa:login:abc'));
    }

    // -------------------------------------------------------------- privacy

    public function test_the_dashboard_shows_patients_nobody_elses_activity(): void
    {
        $h = $this->hospital();
        $d = $this->donor($h);
        $r = $this->recipient($h);
        ActivityLogger::logActivity('donor_registered', 'Donor registered', $d->email, ['user_id' => $d->id, 'actor_id' => $d->id]);

        $seen = $this->actingAs($r, 'sanctum')->getJson('/api/dashboard/summary')->assertOk();
        $this->assertStringNotContainsString($d->email, $seen->getContent());

        // Supervision sees hospitals and staff, not patients.
        $super = $this->user('super_admin');
        foreach (['/api/dashboard/summary', '/api/dashboard/metrics', '/api/activities'] as $url) {
            $this->assertStringNotContainsString($d->email, $this->actingAs($super, 'sanctum')->getJson($url)->assertOk()->getContent());
        }
    }

    public function test_the_hospital_register_is_for_administrators(): void
    {
        $applicant = $this->hospital(['status' => 'pending']);
        $h = $this->hospital();
        $d = $this->donor($h);

        $this->actingAs($d, 'sanctum')->getJson('/api/hospitals/overview')->assertStatus(403);
        $this->actingAs($d, 'sanctum')->getJson('/api/hospitals/pending')->assertStatus(403);
        $list = $this->actingAs($d, 'sanctum')->getJson('/api/hospitals?status=pending')->assertOk();
        $this->assertSame([$h->id], array_column($list->json('hospitals'), 'id'));
        $this->assertArrayNotHasKey('licenseNumber', $list->json('hospitals.0'));

        $this->actingAs($this->user('super_admin'), 'sanctum')->getJson('/api/hospitals/overview')->assertOk()
            ->assertJsonPath('pending.0.id', $applicant->id);
    }

    public function test_an_auditor_reads_only_its_own_hospitals_log(): void
    {
        [$a, $b] = [$this->hospital(), $this->hospital()];
        $auditor = $this->user('auditor', ['linked_hospital_id' => $a->id]);
        ActivityLogger::logAction($a->id, 'ours', 'x');
        ActivityLogger::logAction($b->id, 'theirs', 'x');

        $types = array_column($this->actingAs($auditor, 'sanctum')->getJson('/api/audit-logs')->assertOk()->json('logs'), 'action_type');
        $this->assertContains('ours', $types);
        $this->assertNotContains('theirs', $types);
        $this->actingAs($this->user('auditor'), 'sanctum')->getJson('/api/audit-logs')->assertStatus(403);
    }

    public function test_the_super_admin_reviews_hospital_papers_but_never_opens_a_patients(): void
    {
        $h = $this->hospital(['status' => 'pending']);
        $d = $this->donor($h);
        $doc = fn (User $u) => Document::create(['user_id' => $u->id, 'document_type' => 'cnic', 'original_name' => 'a.pdf',
            'file_path' => 'x/a.pdf', 'mime_type' => 'application/pdf', 'size' => 1, 'status' => 'pending']);
        [$hospitalDoc, $patientDoc] = [$doc($h), $doc($d)];
        $super = $this->user('super_admin');

        $this->actingAs($super, 'sanctum')->postJson("/api/documents/{$hospitalDoc->id}/review", ['status' => 'approved'])->assertOk();
        $this->actingAs($super, 'sanctum')->getJson("/api/documents/{$patientDoc->id}/download")->assertStatus(403);
        $this->actingAs($super, 'sanctum')->postJson("/api/documents/{$patientDoc->id}/review", ['status' => 'approved'])->assertStatus(403);
    }

    // -------------------------------------------------------------- appeals

    public function test_a_public_appeal_needs_the_token_from_a_refused_sign_in(): void
    {
        $h = $this->hospital();
        $d = $this->donor($h, [], ['status' => 'banned', 'banned' => true, 'ban_details' => ['ban_type' => 'permanent', 'previous_status' => 'approved']]);
        $body = ['user_id' => $d->id, 'original_action' => 'ban', 'explanation' => 'I believe this ban was made by mistake.'];

        $this->postJson('/api/appeals/public', $body)->assertStatus(403);
        $token = $this->postJson('/api/login', ['email' => $d->email, 'password' => 'Password@123'])->assertStatus(403)->json('appeal_token');
        $this->postJson('/api/appeals/public', $body + ['appeal_token' => $token])->assertStatus(201);

        // Another hospital's admin neither sees nor decides it; ours decides it once.
        $appeal = Appeal::first();
        $theirs = $this->user('admin', ['linked_hospital_id' => $this->hospital()->id]);
        $ours = $this->user('admin', ['linked_hospital_id' => $h->id]);
        $this->assertSame([], $this->actingAs($theirs, 'sanctum')->getJson('/api/appeals')->json('appeals'));
        $review = ['decision' => 'reverse', 'notes' => 'The report was mistaken'];
        $this->actingAs($theirs, 'sanctum')->postJson("/api/appeals/{$appeal->id}/review", $review)->assertStatus(403);
        $this->actingAs($ours, 'sanctum')->postJson("/api/appeals/{$appeal->id}/review", $review)->assertOk();
        $this->actingAs($ours, 'sanctum')->postJson("/api/appeals/{$appeal->id}/review", $review)->assertStatus(409);
        $this->assertSame('approved', $d->fresh()->status);
    }

    public function test_nobody_can_appeal_in_another_persons_name(): void
    {
        $h = $this->hospital();
        $victim = $this->donor($h, [], ['status' => 'banned', 'banned' => true]);
        $this->actingAs($this->donor($h), 'sanctum')->postJson('/api/appeals', [
            'user_id' => $victim->id, 'original_action' => 'ban', 'explanation' => 'I believe this ban was made by mistake.',
        ])->assertStatus(422);
        $this->assertNull(AccountStatus::userIdFromAppealToken('forged'));
    }

    // ------------------------------------------------------------- matching

    public function test_the_server_works_out_the_rank_so_an_override_cannot_be_hidden(): void
    {
        $this->policy();
        $h = $this->hospital();
        $donor = $this->donor($h);
        [$first, $second] = [$this->recipient($h, 9), $this->recipient($h, 4)];
        $wrongOrgan = $this->recipient($h, 10, ['organ_needed' => 'heart']);

        $this->decide($h, $donor, $wrongOrgan)->assertStatus(422);
        $this->decide($h, $donor, $second)->assertStatus(422)->assertJsonValidationErrors('override_reason');
        $this->decide($h, $donor, $second, ['override_reason' => 'The first patient is too unwell for surgery today.'])->assertStatus(201);

        $d = AllocationDecision::first();
        $this->assertTrue((bool) $d->was_override);
        $this->assertSame(2, (int) $d->selected_rank);
    }

    public function test_only_the_super_admin_sets_the_policy_every_hospital_ranks_with(): void
    {
        $this->policy();
        $h = $this->hospital();
        $admin = $this->user('admin', ['linked_hospital_id' => $h->id]);
        $new = ['version' => 'T2', 'name' => 'Waiting time first', 'activate' => true,
            'weights' => ['urgency' => 0, 'waiting' => 100, 'survival' => 0, 'age' => 0, 'distance' => 0]];
        $old = AllocationPolicy::where('is_active', true)->first();

        foreach ([$h, $admin] as $u) {
            $this->actingAs($u, 'sanctum')->postJson('/api/allocation/policies', $new)->assertStatus(403);
            $this->actingAs($u, 'sanctum')->patchJson("/api/allocation/policies/{$old->id}/activate")->assertStatus(403);
            $this->actingAs($u, 'sanctum')->getJson('/api/allocation/policies')->assertOk();
        }

        [$donor, $r] = [$this->donor($h), $this->recipient($h)];
        $run = $this->actingAs($h, 'sanctum')->postJson('/api/allocation/run', ['donor_user_id' => $donor->id, 'organ' => 'kidney'])->json('run_id');

        $super = $this->user('super_admin');
        $this->actingAs($super, 'sanctum')->postJson('/api/allocation/policies', $new)->assertStatus(201);
        $this->actingAs($super, 'sanctum')->postJson('/api/allocation/policies', $new)->assertStatus(422);
        $this->assertSame(['T2'], AllocationPolicy::where('is_active', true)->pluck('version')->all());
        $this->actingAs($super, 'sanctum')->getJson('/api/allocation/policies')->assertOk();
        $this->actingAs($super, 'sanctum')->postJson('/api/allocation/run', ['donor_user_id' => $donor->id, 'organ' => 'kidney'])->assertStatus(403);

        // A ranking made under the old policy is not used, and naming the old one does not bring it back.
        $this->decide($h, $donor, $r, ['allocation_run_id' => $run])->assertStatus(422);
        $again = $this->actingAs($h, 'sanctum')->postJson('/api/allocation/run', ['donor_user_id' => $donor->id, 'organ' => 'kidney', 'policy_id' => $old->id])->assertOk();
        $this->assertSame('T2', $again->json('policy.version'));
        $this->decide($h, $donor, $r, ['allocation_run_id' => $again->json('run_id')])->assertStatus(201);
    }

    public function test_approved_hospitals_are_told_when_the_policy_changes(): void
    {
        $this->policy();
        $old = AllocationPolicy::where('is_active', true)->first();
        $h = $this->hospital();
        $admin = $this->user('admin', ['linked_hospital_id' => $h->id]);
        $pending = $this->hospital(['status' => 'pending']);
        $banned = $this->hospital(['banned' => true]);
        $this->user('admin', ['linked_hospital_id' => $banned->id]);
        $this->donor($h);
        $super = $this->user('super_admin');
        $told = fn () => \App\Models\Notification::where('type', 'allocation_policy')->orderBy('user_id')->pluck('user_id')->all();
        $new = ['version' => 'T2', 'name' => 'Waiting time first',
            'weights' => ['urgency' => 0, 'waiting' => 100, 'survival' => 0, 'age' => 0, 'distance' => 0]];

        // Creating a version without using it, or activating the one in use, changes nothing for them.
        $id = $this->actingAs($super, 'sanctum')->postJson('/api/allocation/policies', $new)->assertStatus(201)->json('data.id');
        $this->actingAs($super, 'sanctum')->patchJson("/api/allocation/policies/{$old->id}/activate")->assertOk();
        $this->assertTrue($old->fresh()->is_active);
        $this->assertSame([], $told());

        $this->actingAs($super, 'sanctum')->patchJson("/api/allocation/policies/{$id}/activate")->assertOk();
        $this->assertSame([$h->id, $admin->id], $told());
        $this->assertStringContainsString('Waiting time first (version T2)', $this->actingAs($h, 'sanctum')->getJson('/api/notifications')->assertOk()->getContent());

        $this->actingAs($super, 'sanctum')->postJson('/api/allocation/policies', ['version' => 'T3', 'activate' => true] + $new)->assertStatus(201);
        $this->assertCount(4, $told());
    }

    public function test_an_organ_and_a_patient_are_each_matched_once(): void
    {
        $this->policy();
        $h = $this->hospital();
        $living = $this->donor($h, ['donation_type' => 'living']);
        $other = $this->donor($h);
        [$a, $b] = [$this->recipient($h, 9), $this->recipient($h, 8)];

        $this->decide($h, $living, $a)->assertStatus(201);
        $this->decide($h, $living, $b)->assertStatus(422);          // the living donor has given
        $this->decide($h, $other, $a)->assertStatus(422);           // the patient has a match
        $this->decide($h, $other, $b)->assertStatus(201);

        // The deceased donor's liver is still offered; the kidney they gave is not.
        $list = $this->actingAs($h, 'sanctum')->getJson('/api/allocation/pending-allocations')->assertOk()->json('data');
        $this->assertSame([$other->id], array_column(array_column($list, 'donor'), 'id'));
        $this->assertSame(['liver'], array_column($list[0]['organ_matches'], 'organ'));
    }

    public function test_a_rejected_match_moves_on_to_the_next_patient(): void
    {
        $this->policy();
        $h = $this->hospital();
        $donor = $this->donor($h, ['pledged_organs' => ['kidney']]);
        [$a, $b] = [$this->recipient($h, 9), $this->recipient($h, 8)];
        $top = fn () => $this->actingAs($h, 'sanctum')->getJson('/api/allocation/pending-allocations')->json('data.0.organ_matches.0.top_match.user_id');

        $this->assertSame($a->id, $top());
        $this->decide($h, $donor, $a, ['decision_type' => 'rejected', 'override_reason' => 'Positive crossmatch found in the laboratory.'])->assertStatus(201);
        $this->assertSame($b->id, $top());
    }

    public function test_a_transplanted_patient_leaves_the_pool(): void
    {
        $this->policy();
        $h = $this->hospital();
        $donor = $this->donor($h);
        $done = $this->recipient($h, 10);
        Organ::create(['recipient_user_id' => $done->id, 'hospital_id' => $h->id, 'organ_type' => 'kidney', 'reference' => 'ORG-T-1',
            'status' => 'transplanted', 'recovered_at' => now()->subDay(), 'transplanted_at' => now(), 'cold_ischemia_limit_minutes' => 1440]);
        $waiting = $this->recipient($h, 2);

        $run = $this->actingAs($h, 'sanctum')->postJson('/api/allocation/run', ['donor_user_id' => $donor->id, 'organ' => 'Kidney'])->assertOk();
        $this->assertSame([$waiting->id], array_column($run->json('data'), 'user_id'));
    }

    public function test_another_hospitals_patient_stays_unnamed_in_the_decision(): void
    {
        $this->policy();
        [$h, $other] = [$this->hospital(), $this->hospital()];
        $r = $this->recipient($other);
        $res = $this->decide($h, $this->donor($h), $r)->assertStatus(201);
        $list = $this->actingAs($h, 'sanctum')->getJson('/api/allocation/decisions')->assertOk();
        foreach ([$res, $list] as $x) {
            $this->assertStringNotContainsString($r->email, $x->getContent());
            $this->assertStringNotContainsString($r->name, $x->getContent());
        }
    }

    public function test_a_case_cannot_be_signed_after_the_donor_withdraws(): void
    {
        $this->policy();
        $h = $this->hospital();
        $donor = $this->donor($h);
        $this->decide($h, $donor, $this->recipient($h))->assertStatus(201);
        $case = CaseApproval::first();
        $case->update(['stage' => 'admin', 'requires_multi_user' => false,
            'checklist' => array_map(fn ($i) => ['checked' => true] + $i, $case->checklist)]);
        $donor->donorProfile->update(['withdrawn_at' => now()]);

        $this->actingAs($h, 'sanctum')->postJson("/api/approvals/{$case->id}/admin-confirm")->assertStatus(422);
        $donor->donorProfile->update(['withdrawn_at' => null]);
        $this->actingAs($h, 'sanctum')->postJson("/api/approvals/{$case->id}/admin-confirm")->assertOk();
        $this->actingAs($h, 'sanctum')->postJson("/api/approvals/{$case->id}/admin-confirm")->assertStatus(422);
    }

    public function test_an_unknown_blood_type_is_never_compatible(): void
    {
        $svc = new \App\Services\AllocationService();
        $r = ['user_id' => 1, 'organ_needed' => 'kidney', 'urgency_score' => 5, 'blood_type' => null];
        $this->assertSame([], $svc->rank(['blood_type' => 'O-', 'pledged_organs' => ['kidney']], [$r]));
        $this->assertSame([], $svc->rank(['blood_type' => null, 'pledged_organs' => ['kidney']], [['blood_type' => 'A+'] + $r]));
    }

    public function test_waiting_time_grows_while_a_patient_waits(): void
    {
        $r = $this->recipient($this->hospital(), 5, ['submission_date' => now()->subDays(40), 'days_on_waitlist' => 0]);
        $this->assertSame(40, $r->recipientProfile->days_on_waitlist);
    }

    // ------------------------------------------------------ patient records

    public function test_data_entry_adds_a_complete_record_without_losing_its_own_session(): void
    {
        $h = $this->hospital();
        $clerk = $this->user('data_entry', ['linked_hospital_id' => $h->id]);
        $res = $this->actingAs($clerk, 'sanctum')->postJson('/api/patient-records', [
            'role' => 'recipient', 'name' => 'Ali Hassan', 'blood_type' => 'B+', 'organ_needed' => 'Kidney',
            'diagnosis' => 'Chronic kidney disease', 'dob' => '1985-03-04', 'gender' => 'male', 'phone' => '0300-1234567',
        ])->assertStatus(201)->assertJsonMissingPath('token');

        $p = User::find($res->json('user.id'));
        $this->assertSame([$h->id, 'submitted', null], [(int) $p->preferred_hospital_id, $p->status, $p->password]);
        $this->assertSame(['B+', 'kidney'], [$p->recipientProfile->blood_type, $p->recipientProfile->organ_needed]);
        $this->assertSame('Male', $p->clinicalProfile->gender);

        $this->actingAs($clerk, 'sanctum')->patchJson("/api/patient-records/{$p->id}", ['address' => 'Lahore, Punjab', 'blood_type' => 'O+'])->assertOk();
        $this->assertSame('O+', $p->fresh()->recipientProfile->blood_type);

        // After approval the matching details are a doctor's to change.
        $p->update(['status' => 'approved']);
        $this->actingAs($clerk, 'sanctum')->patchJson("/api/patient-records/{$p->id}", ['blood_type' => 'A+'])->assertStatus(422);
        $this->actingAs($clerk, 'sanctum')->patchJson("/api/patient-records/{$p->id}", ['blood_type' => 'O+', 'address' => 'Multan, Punjab'])->assertOk();

        $outsider = $this->user('data_entry', ['linked_hospital_id' => $this->hospital()->id]);
        $this->actingAs($outsider, 'sanctum')->patchJson("/api/patient-records/{$p->id}", ['address' => 'Karachi, Sindh'])->assertStatus(403);
        $this->actingAs($this->user('auditor', ['linked_hospital_id' => $h->id]), 'sanctum')
            ->postJson('/api/patient-records', ['role' => 'donor', 'name' => 'Omar Khan'])->assertStatus(403);
    }

    public function test_registering_refuses_bad_organs_and_dates_instead_of_failing(): void
    {
        $h = $this->hospital();
        $d = $this->user('donor', ['status' => 'registered', 'registration_complete' => false]);
        $form = ['cnic' => '35202-1234567-1', 'dob' => '1990-05-05', 'gender' => 'Male', 'blood_type' => 'O+', 'phone' => '0300-1234567',
            'address' => 'Mall Road, Lahore', 'pledged_organs' => ['Kidney'], 'donation_type' => 'deceased', 'family_informed' => true, 'preferred_hospital_id' => $h->id];
        $send = fn (array $over = []) => $this->actingAs($d->fresh(), 'sanctum')->postJson('/api/donors/complete-registration', $over + $form);

        $send(['dob' => '5 May 1990'])->assertStatus(422);
        $send(['pledged_organs' => ['brain']])->assertStatus(422);
        $send(['donation_type' => 'living', 'pledged_organs' => ['heart']])->assertStatus(422);
        $send()->assertOk();
        $this->assertSame(['kidney'], $d->fresh()->donorProfile->pledged_organs);
        $d->update(['status' => 'approved']);
        $send()->assertStatus(422);
    }

    public function test_a_case_timeline_keeps_its_decisions(): void
    {
        $h = $this->hospital();
        $d = $this->donor($h);
        foreach (['donor_approved', 'user_updated'] as $type) {
            \DB::table('activities')->insert(['type' => $type, 'title' => $type, 'user_id' => $d->id, 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);
        }
        $this->artisan('activity:purge-daily')->assertSuccessful();
        $this->assertSame(['donor_approved'], Activity::where('user_id', $d->id)->pluck('type')->all());
    }
}

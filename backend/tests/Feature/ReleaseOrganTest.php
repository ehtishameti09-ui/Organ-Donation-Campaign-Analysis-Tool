<?php

namespace Tests\Feature;

use App\Models\AllocationDecision;
use App\Models\AllocationPolicy;
use App\Models\AllocationRun;
use App\Models\CaseApproval;
use App\Models\DonorProfile;
use App\Models\Notification;
use App\Models\Organ;
use App\Models\RecipientProfile;
use App\Models\SurgeryBooking;
use App\Models\SurgicalResource;
use App\Models\User;
use App\Services\MatchState;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An approved match can be given up when the patient says no, cannot be reached
 * or is not fit. The organ goes to the next patient, once, with its clock still
 * running, and the first patient goes back on the waiting list.
 */
class ReleaseOrganTest extends TestCase
{
    use RefreshDatabase;

    private User $donorHospital;
    private User $hospital;
    private User $donor;
    private User $patient;
    private User $next;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->donorHospital = $this->makeUser('hospital', ['name' => 'Donor Side Hospital']);
        $this->hospital = $this->makeUser('hospital', ['name' => 'Patient Side Hospital']);
        $this->donor = $this->makeUser('donor', ['name' => 'Secret Donor', 'preferred_hospital_id' => $this->donorHospital->id]);
        $this->patient = $this->makeUser('recipient', ['name' => 'Nadia Qureshi', 'phone' => '03001234567', 'preferred_hospital_id' => $this->hospital->id]);
        DonorProfile::create(['user_id' => $this->donor->id, 'blood_type' => 'O+', 'pledged_organs' => ['kidney'], 'donation_type' => 'deceased']);
        RecipientProfile::create(['user_id' => $this->patient->id, 'blood_type' => 'O+', 'organ_needed' => 'kidney', 'urgency_score' => 8]);
        $this->next = $this->makeUser('recipient', ['name' => 'Second Patient', 'preferred_hospital_id' => $this->hospital->id]);
        RecipientProfile::create(['user_id' => $this->next->id, 'blood_type' => 'O+', 'organ_needed' => 'kidney', 'urgency_score' => 6]);
    }

    private function makeUser(string $role, array $attrs = []): User
    {
        $u = User::create(array_merge([
            'name' => ucfirst($role).' '.fake()->unique()->randomNumber(5),
            'email' => $role.fake()->unique()->randomNumber(6).'@test.local',
            'password' => 'Password@123', 'role' => $role, 'status' => 'approved',
            'email_verified_at' => now(), 'registration_complete' => true,
        ], $attrs));
        $u->syncRoles([$role]);

        return $u;
    }

    private function makeCase(array $attrs = [], ?User $donorHospital = null): CaseApproval
    {
        $from = $donorHospital ?? $this->donorHospital;
        $policy = AllocationPolicy::firstOrCreate(['version' => 'test-1'], ['name' => 'Test policy', 'weights' => ['urgency' => 1], 'is_active' => true]);
        $run = AllocationRun::create([
            'policy_id' => $policy->id, 'donor_user_id' => $this->donor->id, 'organ' => 'kidney', 'weights_snapshot' => ['urgency' => 1],
            'dataset_snapshot' => [], 'results' => [['user_id' => $this->patient->id, 'rank' => 1], ['user_id' => $this->next->id, 'rank' => 2]], 'candidate_count' => 1, 'mode' => 'live',
        ]);
        $decision = AllocationDecision::create([
            'allocation_run_id' => $run->id, 'selected_recipient_id' => $this->patient->id, 'selected_rank' => 1,
            'was_override' => false, 'decided_by' => $from->id, 'hospital_id' => $from->id, 'status' => 'confirmed',
        ]);

        return CaseApproval::create(array_merge([
            'allocation_decision_id' => $decision->id, 'hospital_id' => $from->id, 'recipient_hospital_id' => $this->hospital->id,
            'donor_user_id' => $this->donor->id, 'recipient_user_id' => $this->patient->id, 'organ' => 'kidney',
            'stage' => 'approved', 'requires_multi_user' => true, 'checklist' => CaseApproval::freshChecklist(),
            'allocated_at' => now()->subHours(2), 'approved_at' => now()->subMinutes(5), 'offer_responded_at' => now()->subHour(),
        ], $attrs));
    }

    private function book(CaseApproval $case, User $at, array $attrs = []): SurgeryBooking
    {
        $res = fn ($type) => SurgicalResource::create(['hospital_id' => $at->id, 'type' => $type, 'name' => "Test {$type}", 'code' => strtoupper(substr($type, 0, 3)).fake()->unique()->randomNumber(4), 'is_active' => true])->id;

        return SurgeryBooking::create(array_merge([
            'hospital_id' => $at->id, 'case_approval_id' => $case->id, 'recipient_user_id' => $this->patient->id,
            'theatre_id' => $res('theatre'), 'surgeon_id' => $res('surgeon'),
            'scheduled_start' => now()->addDay(), 'scheduled_end' => now()->addDay()->addHours(4), 'status' => 'scheduled',
        ], $attrs));
    }

    private function organ(CaseApproval $case, array $attrs = []): Organ
    {
        return Organ::create(array_merge([
            'case_approval_id' => $case->id, 'donor_user_id' => $this->donor->id, 'recipient_user_id' => $this->patient->id,
            'hospital_id' => $case->hospital_id, 'organ_type' => 'kidney', 'reference' => Organ::nextReference(),
            'status' => 'allocated', 'recovered_at' => now(), 'cold_ischemia_limit_minutes' => 1440,
        ], $attrs));
    }

    private function release(User $as, CaseApproval $case, array $body)
    {
        return $this->actingAs($as->fresh())->postJson("/api/approvals/{$case->id}/release", $body);
    }

    public function test_releasing_passes_the_organ_on_and_frees_the_patient(): void
    {
        $case = $this->makeCase();
        $recovered = now()->subHours(3)->startOfSecond();
        $organ = $this->organ($case, ['recovered_at' => $recovered]);
        $booking = $this->book($case, $this->hospital);

        $this->release($this->hospital, $case, ['reason' => 'said_no', 'note' => 'Family asked us to stop'])
            ->assertOk()->assertJsonPath('data.released.by', 'Patient Side Hospital');

        $next = CaseApproval::where('reoffered_from_id', $case->id)->sole();
        $this->assertSame($this->next->id, (int) $next->recipient_user_id);
        $this->assertSame('checklist', $next->stage);
        $this->assertSame('cancelled', $booking->fresh()->status);

        $organ->refresh();
        $this->assertSame('available', $organ->status);
        $this->assertNull($organ->recipient_user_id);
        $this->assertNull($organ->case_approval_id);
        $this->assertTrue($organ->recovered_at->equalTo($recovered));

        $busy = MatchState::busyRecipients();
        $this->assertArrayNotHasKey($this->patient->id, $busy);
        $this->assertArrayHasKey($this->next->id, $busy);

        // The patient is told once, without the staff note or the reason.
        $told = Notification::where('user_id', $this->patient->id)->get();
        $this->assertCount(1, $told);
        $this->assertStringContainsString('still on the waiting list', $told[0]->message);
        $this->assertStringNotContainsString('Family asked', $told[0]->message);
        $this->assertTrue(Notification::where('user_id', $this->donorHospital->id)->where('type', 'organ_released')->exists());
        // The next patient hears nothing until their own case is approved.
        $this->assertFalse(Notification::where('user_id', $this->next->id)->exists());

        $mine = $this->actingAs($this->patient->fresh())->getJson('/api/me/case-timeline')->assertOk()->json();
        $this->assertSame('fell_through', $mine['match']['stage']);
        $this->assertStringContainsString('did not go ahead', json_encode($mine));
    }

    public function test_the_same_organ_joins_the_next_case_when_it_is_approved(): void
    {
        $case = $this->makeCase();
        $organ = $this->organ($case, ['recovered_at' => now()->subHours(3)]);
        $this->release($this->hospital, $case, ['reason' => 'unfit'])->assertOk();

        $next = CaseApproval::where('reoffered_from_id', $case->id)->sole();
        $next->update([
            'stage' => 'admin', 'requires_multi_user' => false, 'offer_responded_at' => now(),
            'checklist' => array_map(fn ($i) => ['checked' => true] + $i, $next->checklist),
        ]);
        $this->actingAs($this->donorHospital->fresh())->postJson("/api/approvals/{$next->id}/admin-confirm")->assertOk();

        $this->assertSame(1, Organ::count());
        $organ->refresh();
        $this->assertSame($next->id, (int) $organ->case_approval_id);
        $this->assertSame($this->next->id, (int) $organ->recipient_user_id);
        $this->assertSame('allocated', $organ->status);
    }

    public function test_unreachable_needs_a_recorded_unanswered_call(): void
    {
        $case = $this->makeCase();
        $this->release($this->hospital, $case, ['reason' => 'unreachable'])->assertStatus(422);
        $this->assertSame('approved', $case->fresh()->stage);

        $this->actingAs($this->hospital->fresh())->postJson("/api/approvals/{$case->id}/calls", ['outcome' => 'no_answer'])->assertOk();
        $this->release($this->hospital, $case, ['reason' => 'unreachable'])->assertOk();
    }

    public function test_the_organs_hospital_can_take_it_back_only_after_a_no_or_a_long_silence(): void
    {
        $case = $this->makeCase(['approved_at' => now()->subMinutes(40)]);
        foreach (['said_no', 'unreachable', 'unfit'] as $r) $this->release($this->donorHospital, $case, ['reason' => $r])->assertStatus(422);

        $case->update(['approved_at' => now()->subMinutes(61)]);
        $this->release($this->donorHospital, $case, ['reason' => 'unfit'])->assertStatus(422);
        $this->release($this->donorHospital, $case, ['reason' => 'unreachable', 'note' => 'should not be kept'])->assertOk()
            ->assertJsonPath('data.released.next_case_id', CaseApproval::where('reoffered_from_id', $case->id)->value('id'));
        $this->assertStringNotContainsString('should not be kept', $case->fresh()->rejection_reason);
        $this->assertTrue(Notification::where('user_id', $this->hospital->id)->where('type', 'organ_released')->exists());
    }

    public function test_the_organs_hospital_can_take_it_back_as_soon_as_the_patient_says_no(): void
    {
        $case = $this->makeCase(['patient_response' => 'cannot_come', 'patient_response_reason' => 'away', 'patient_responded_at' => now()]);
        $this->release($this->donorHospital, $case, ['reason' => 'said_no'])->assertOk();
    }

    public function test_the_note_stays_with_the_patients_hospital(): void
    {
        $case = $this->makeCase();
        $this->release($this->hospital, $case, ['reason' => 'unfit', 'note' => 'Chest infection found today'])->assertOk();

        $ours = $this->actingAs($this->hospital->fresh())->getJson("/api/approvals/{$case->id}")->assertOk();
        $this->assertStringContainsString('Chest infection', $ours->json('data.rejection_reason'));
        $this->assertNull($ours->json('data.released.next_case_id'));

        $theirs = $this->actingAs($this->donorHospital->fresh())->getJson("/api/approvals/{$case->id}")->assertOk();
        $this->assertStringNotContainsString('Chest infection', $theirs->getContent());
        $this->assertSame('the receiving hospital', $theirs->json('data.released.by'));
        $this->assertFalse(Notification::where('message', 'like', '%Chest infection%')->exists());
    }

    public function test_it_happens_once_and_never_after_surgery_starts(): void
    {
        $case = $this->makeCase();
        $this->release($this->hospital, $case, ['reason' => 'said_no'])->assertOk();
        $this->release($this->hospital, $case, ['reason' => 'said_no'])->assertStatus(422);
        $this->assertSame(1, CaseApproval::where('reoffered_from_id', $case->id)->count());

        $started = $this->makeCase();
        $this->book($started, $this->hospital, ['status' => 'in_progress']);
        $this->release($this->hospital, $started, ['reason' => 'said_no'])->assertStatus(422);
        $this->assertSame('approved', $started->fresh()->stage);
    }

    public function test_with_nobody_left_the_hospital_is_told_at_once(): void
    {
        $this->next->update(['banned' => true]);
        $case = $this->makeCase();
        $this->release($this->hospital, $case, ['reason' => 'said_no'])->assertOk();

        $this->assertSame(0, CaseApproval::where('reoffered_from_id', $case->id)->count());
        $this->assertTrue(Notification::where('user_id', $this->donorHospital->id)->where('title', 'like', 'URGENT%')->exists());
        // The donor can be matched again, but not with the same patient.
        $past = MatchState::donorMatches($this->donorHospital->id);
        $this->assertArrayNotHasKey($this->donor->id, $past['settled']);
        $this->assertTrue($past['refused'][$this->donor->id]['kidney'][$this->patient->id]);
    }

    public function test_an_organ_past_its_cold_limit_is_not_offered_on(): void
    {
        $case = $this->makeCase();
        $this->organ($case, ['recovered_at' => now()->subHours(30)]);
        $this->actingAs($this->hospital->fresh())->getJson("/api/approvals/{$case->id}")->assertOk()->assertJsonPath('data.patient_contact.release.too_late', true);
        $this->release($this->hospital, $case, ['reason' => 'said_no'])->assertOk();
        $this->assertSame(0, CaseApproval::where('reoffered_from_id', $case->id)->count());
        $this->assertTrue(Notification::where('user_id', $this->donorHospital->id)->where('message', 'like', '%already passed%')->exists());
    }

    public function test_only_staff_of_the_two_hospitals_can_release(): void
    {
        $case = $this->makeCase();
        $other = $this->makeUser('hospital');
        $auditor = $this->makeUser('auditor', ['linked_hospital_id' => $this->hospital->id]);
        foreach ([$other, $auditor, $this->makeUser('super_admin'), $this->patient, $this->donor] as $u) {
            $this->release($u, $case, ['reason' => 'said_no'])->assertForbidden();
        }
        $this->release($this->hospital, $case, ['reason' => 'other'])->assertStatus(422);
        $this->release($this->hospital, $case, ['reason' => 'nonsense'])->assertStatus(422);
        $this->assertSame('approved', $case->fresh()->stage);
    }

    public function test_the_board_counts_and_filters_released_cases_apart_from_rejected(): void
    {
        $this->makeCase(['stage' => 'rejected', 'approved_at' => null, 'rejected_at' => now(), 'rejection_reason' => 'Crossmatch was positive']);
        $case = $this->makeCase();
        $this->release($this->hospital, $case, ['reason' => 'said_no'])->assertOk();

        $this->actingAs($this->donorHospital->fresh());
        $all = $this->getJson('/api/approvals?limit=50')->assertOk();
        $this->assertSame(1, (int) $all->json('counts.released'));
        $this->assertSame(1, (int) $all->json('counts.rejected'));
        $this->getJson('/api/approvals?stage=released')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $case->id);
        $this->getJson('/api/approvals?stage=rejected')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.released', null);
        $this->assertSame(1, (int) $this->getJson('/api/approvals/metrics')->assertOk()->json('pipeline.released'));
    }

    public function test_a_same_hospital_match_can_be_released(): void
    {
        $case = $this->makeCase([], $this->hospital);
        $this->release($this->hospital, $case, ['reason' => 'said_no'])->assertOk()
            ->assertJsonPath('data.released.next_case_id', CaseApproval::where('reoffered_from_id', $case->id)->value('id'));
    }
}

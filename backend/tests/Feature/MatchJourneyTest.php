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
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Once a match is approved the patient sees it, answers it, and their hospital
 * knows whether they have been reached. Before approval, and about the donor,
 * the patient is told nothing.
 */
class MatchJourneyTest extends TestCase
{
    use RefreshDatabase;

    private User $donorHospital;
    private User $hospital;
    private User $donor;
    private User $patient;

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
            'dataset_snapshot' => [], 'results' => [], 'candidate_count' => 1, 'mode' => 'live',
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

    private function mine(): array
    {
        return $this->actingAs($this->patient->fresh())->getJson('/api/me/case-timeline')->assertOk()->json();
    }

    private function answer(array $body)
    {
        return $this->actingAs($this->patient->fresh())->postJson('/api/me/recipient/match-response', $body);
    }

    public function test_nothing_is_shown_before_final_approval(): void
    {
        foreach (['checklist', 'offer', 'doctor', 'admin'] as $stage) {
            $case = $this->makeCase(['stage' => $stage, 'approved_at' => null]);
            $mine = $this->mine();
            $this->assertNull($mine['match'], $stage);
            $this->assertStringNotContainsString('match', json_encode($mine['events']));
            $this->answer(['response' => 'ready'])->assertStatus(422);
            $case->delete();
        }
    }

    public function test_the_stage_follows_the_real_records_and_never_names_the_donor_side(): void
    {
        $case = $this->makeCase();
        $this->assertSame('approved', $this->mine()['match']['stage']);

        // Booked by the donor's hospital: the date is shown, the place is not.
        $other = $this->book($case, $this->donorHospital);
        $m = $this->mine();
        $this->assertSame('surgery', $m['match']['stage']);
        $this->assertNull($m['match']['surgery']['place']);
        foreach (['Secret Donor', 'Donor Side Hospital', $this->donor->unique_id ?: 'Secret'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($m));
        }
        $other->update(['status' => 'cancelled']);
        $this->assertSame('approved', $this->mine()['match']['stage']);

        $b = $this->book($case, $this->hospital);
        $this->assertSame('Patient Side Hospital', $this->mine()['match']['surgery']['place']);

        $organ = $this->organ($case);
        $b->update(['status' => 'in_progress']);
        $this->assertSame('in_surgery', $this->mine()['match']['stage']);
        $this->answer(['response' => 'ready'])->assertStatus(422);

        $organ->update(['status' => 'transplanted', 'transplanted_at' => now()]);
        $b->update(['status' => 'completed']);
        $m = $this->mine();
        $this->assertSame('transplanted', $m['match']['stage']);
        $this->assertContains('Kidney transplant recorded', array_column($m['events'], 'title'));
        $this->assertContains('Surgery date cancelled', array_column($m['events'], 'title'));
    }

    public function test_a_match_that_fails_says_so_for_a_while_then_returns_to_waiting(): void
    {
        $case = $this->makeCase(['stage' => 'declined', 'approved_at' => null, 'offer_notes' => 'Private clinical words']);
        $m = $this->mine();
        $this->assertSame('fell_through', $m['match']['stage']);
        $this->assertStringNotContainsString('Private clinical words', json_encode($m));

        $case->update(['offer_responded_at' => now()->subDays(20)]);
        $this->assertNull($this->mine()['match']);

        // A later match takes over from the failed one.
        $second = $this->makeCase();
        $this->assertSame('approved', $this->mine()['match']['stage']);

        $organ = $this->organ($second);
        $this->actingAs($this->donorHospital)->patchJson("/api/organs/{$organ->id}/status", ['status' => 'discarded', 'reason' => 'Damaged during transport'])->assertOk();
        $this->assertSame('fell_through', $this->mine()['match']['stage']);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->patient->id, 'type' => 'match_ended']);
    }

    public function test_an_imported_transplant_without_a_case_is_shown(): void
    {
        Organ::create([
            'recipient_user_id' => $this->patient->id, 'hospital_id' => $this->hospital->id, 'organ_type' => 'kidney', 'reference' => 'ORG-T-1',
            'status' => 'transplanted', 'transplanted_at' => now()->subYear(), 'recovered_at' => now()->subYear(), 'cold_ischemia_limit_minutes' => 1440,
        ]);
        $this->assertSame('transplanted', $this->mine()['match']['stage']);

        // Listed again for a different organ: they are waiting once more.
        $this->patient->recipientProfile->update(['organ_needed' => 'liver']);
        $this->assertNull($this->mine()['match']);
    }

    public function test_the_patient_answers_and_the_hospital_is_told(): void
    {
        $case = $this->makeCase();
        $this->answer(['response' => 'ready'])->assertOk()->assertJsonPath('match.response', 'ready');
        $this->answer(['response' => 'ready'])->assertOk();
        $this->assertSame(1, Notification::where('type', 'patient_ready')->count(), 'A second tap must not notify twice.');

        $this->answer(['response' => 'cannot_come'])->assertStatus(422);
        $this->answer(['response' => 'cannot_come', 'reason' => 'other'])->assertStatus(422);
        $this->answer(['response' => 'cannot_come', 'reason' => 'nonsense'])->assertStatus(422);
        $this->answer(['response' => 'cannot_come', 'reason' => 'unwell', 'note' => 'High fever since last night'])->assertOk();

        $own = Notification::where('user_id', $this->hospital->id)->where('type', 'patient_cannot_come')->sole();
        $this->assertStringContainsString('High fever', $own->message);
        $theirs = Notification::where('user_id', $this->donorHospital->id)->where('type', 'patient_cannot_come')->sole();
        $this->assertStringNotContainsString('fever', $theirs->message);
        $this->assertStringNotContainsString('Nadia', $theirs->message);

        // Saying no closes nothing; staff decide.
        $this->assertSame('approved', $case->fresh()->stage);
        $this->answer(['response' => 'ready'])->assertOk();
        $this->assertNull($case->fresh()->patient_response_note);
    }

    public function test_only_the_matched_patient_can_answer(): void
    {
        $case = $this->makeCase();
        $stranger = $this->makeUser('recipient', ['preferred_hospital_id' => $this->hospital->id]);
        RecipientProfile::create(['user_id' => $stranger->id, 'blood_type' => 'O+', 'organ_needed' => 'kidney']);
        $this->actingAs($stranger)->postJson('/api/me/recipient/match-response', ['response' => 'ready'])->assertStatus(422);
        $this->actingAs($this->donor)->postJson('/api/me/recipient/match-response', ['response' => 'ready'])->assertStatus(403);
        $this->actingAs($this->hospital)->postJson('/api/me/recipient/match-response', ['response' => 'ready'])->assertStatus(403);
        $this->assertNull($case->fresh()->patient_response);
    }

    public function test_staff_record_calls_and_only_the_patients_hospital_can(): void
    {
        $case = $this->makeCase();
        $url = "/api/approvals/{$case->id}/calls";
        $this->actingAs($this->donorHospital)->postJson($url, ['outcome' => 'answered'])->assertStatus(403);
        $this->actingAs($this->makeUser('auditor', ['linked_hospital_id' => $this->hospital->id]))->postJson($url, ['outcome' => 'answered'])->assertStatus(403);
        $this->actingAs($this->makeUser('hospital'))->postJson($url, ['outcome' => 'answered'])->assertStatus(403);
        $this->actingAs($this->hospital)->postJson($url, ['outcome' => 'maybe'])->assertStatus(422);
        $this->assertDatabaseCount('case_contact_calls', 0);

        $this->actingAs($this->hospital)->postJson($url, ['outcome' => 'no_answer'])->assertOk()
            ->assertJsonPath('data.patient_contact.reached', false)
            ->assertJsonPath('data.patient_contact.phone', '03001234567');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->patient->id, 'type' => 'missed_call']);

        $doctor = $this->makeUser('doctor', ['linked_hospital_id' => $this->hospital->id]);
        $this->actingAs($doctor)->postJson($url, ['outcome' => 'answered', 'note' => 'Coming by noon with her brother'])->assertOk()
            ->assertJsonPath('data.patient_contact.reached', true)
            ->assertJsonPath('data.patient_contact.calls.0.by', $doctor->name);

        // The patient sees that calls were made, never the staff note or name.
        $mine = json_encode($this->mine());
        $this->assertStringContainsString('Your hospital tried to call you', $mine);
        $this->assertStringNotContainsString('noon', $mine);
        $this->assertStringNotContainsString($doctor->name, $mine);

        // The other hospital sees that they were reached, not the details.
        $seen = $this->actingAs($this->donorHospital)->getJson("/api/approvals/{$case->id}")->assertOk()->json('data.patient_contact');
        $this->assertTrue($seen['reached']);
        foreach (['phone', 'calls', 'note', 'reason', 'ask_for'] as $k) $this->assertArrayNotHasKey($k, $seen);

        $this->organ($case, ['status' => 'transplanted', 'transplanted_at' => now()]);
        $this->actingAs($this->hospital)->postJson($url, ['outcome' => 'answered'])->assertStatus(422);
    }

    public function test_silence_alerts_the_patients_hospital_once(): void
    {
        $case = $this->makeCase();
        $alerts = fn () => Notification::where('type', 'patient_no_reply')->count();

        $this->artisan('matches:check-replies')->assertSuccessful();
        $this->assertSame(0, $alerts(), 'Still inside the time allowed.');

        $case->update(['approved_at' => now()->subMinutes(CaseApproval::patientReplyMinutes() + 1)]);
        $this->artisan('matches:check-replies --dry-run')->assertSuccessful();
        $this->assertSame(0, $alerts());
        $this->artisan('matches:check-replies')->assertSuccessful();
        $this->artisan('matches:check-replies')->assertSuccessful();
        $this->assertSame(1, $alerts());
        $this->assertSame($this->hospital->id, (int) Notification::where('type', 'patient_no_reply')->value('user_id'));
    }

    public function test_opening_the_board_raises_the_alert_without_the_scheduler_and_lists_the_patient(): void
    {
        $case = $this->makeCase(['approved_at' => now()->subHours(3)]);
        $list = fn (User $u) => $this->actingAs($u)->getJson('/api/approvals?stage=patient')->assertOk();

        $list($this->donorHospital)->assertJsonPath('patients_to_reach', 0)->assertJsonCount(0, 'data');
        $this->assertSame(0, Notification::where('type', 'patient_no_reply')->count());

        $list($this->hospital)->assertJsonPath('patients_to_reach', 1)->assertJsonPath('data.0.patient_contact.overdue', true);
        $this->assertSame(1, Notification::where('type', 'patient_no_reply')->count());

        $this->answer(['response' => 'ready'])->assertOk();
        $list($this->hospital)->assertJsonPath('patients_to_reach', 0);
        $this->answer(['response' => 'cannot_come', 'reason' => 'away'])->assertOk();
        $list($this->hospital)->assertJsonPath('patients_to_reach', 1)->assertJsonPath('data.0.id', $case->id);
    }

    public function test_an_answered_patient_or_a_logged_call_raises_no_alert(): void
    {
        $this->makeCase(['approved_at' => now()->subHours(3), 'patient_response' => 'ready', 'patient_responded_at' => now()]);
        $this->artisan('matches:check-replies')->assertSuccessful();
        CaseApproval::query()->delete();

        $case = $this->makeCase(['approved_at' => now()->subMinutes(10)]);
        $this->actingAs($this->hospital)->postJson("/api/approvals/{$case->id}/calls", ['outcome' => 'no_answer'])->assertOk();
        $case->update(['approved_at' => now()->subHours(3)]);
        $this->artisan('matches:check-replies')->assertSuccessful();
        $this->assertSame(0, Notification::where('type', 'patient_no_reply')->count());
    }

    public function test_a_same_hospital_match_works_from_the_donor_side(): void
    {
        $case = $this->makeCase([], $this->hospital);
        $this->actingAs($this->hospital)->postJson("/api/approvals/{$case->id}/calls", ['outcome' => 'answered'])->assertOk()
            ->assertJsonPath('data.patient_contact.reached', true);
    }

    public function test_cancelling_the_surgery_tells_the_patient(): void
    {
        $b = $this->book($this->makeCase(), $this->hospital);
        $this->actingAs($this->hospital)->patchJson("/api/surgery/bookings/{$b->id}", ['status' => 'cancelled', 'reason' => 'Surgeon is unavailable that day'])->assertOk();
        $n = Notification::where('user_id', $this->patient->id)->where('type', 'surgery_cancelled')->sole();
        $this->assertStringNotContainsString('unavailable', $n->message);
        $this->assertSame('approved', $this->mine()['match']['stage']);
    }

    public function test_a_surgery_completed_early_never_shows_a_future_date(): void
    {
        $this->book($this->makeCase(), $this->hospital, ['status' => 'completed']);
        $match = $this->mine()['match'];
        $this->assertSame('transplanted', $match['stage']);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($match['transplantedAt'])->lte(now()));
    }

    public function test_completing_the_surgery_tells_the_patient(): void
    {
        $case = $this->makeCase();
        $b = $this->book($case, $this->hospital, ['organ_id' => $this->organ($case)->id]);
        $this->actingAs($this->hospital)->patchJson("/api/surgery/bookings/{$b->id}", ['status' => 'completed'])->assertOk();
        $this->assertDatabaseHas('notifications', ['user_id' => $this->patient->id, 'type' => 'transplant_complete']);
        $this->assertSame('transplanted', $this->mine()['match']['stage']);
    }
}

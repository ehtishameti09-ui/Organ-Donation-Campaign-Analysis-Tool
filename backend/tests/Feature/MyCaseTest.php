<?php

namespace Tests\Feature;

use App\Models\DonorProfile;
use App\Models\HospitalProfile;
use App\Models\Notification;
use App\Models\RecipientProfile;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Donor and recipient self-service: a donor can change or withdraw their
 * decision at any time, a patient can confirm they are reachable, and both
 * see the history of their own case without the names of the staff involved.
 */
class MyCaseTest extends TestCase
{
    use RefreshDatabase;

    private User $hospital;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Cache::flush();
        $this->hospital = $this->makeUser('hospital', ['name' => 'Crescent Lahore Hospital', 'phone' => '+92 42 1234567']);
        HospitalProfile::create([
            'user_id' => $this->hospital->id, 'hospital_name' => 'Crescent Lahore Hospital',
            'registration_number' => 'HRN-T-1', 'license_number' => 'TPL-T-1', 'city' => 'Lahore',
            'hospital_address' => 'Jail Road, Lahore',
        ]);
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

    private function donor(array $profile = []): User
    {
        $u = $this->makeUser('donor', ['preferred_hospital_id' => $this->hospital->id]);
        $u->forceFill(['created_at' => now()->subMonths(3)])->save();
        DonorProfile::create(array_merge([
            'user_id' => $u->id, 'blood_type' => 'O+', 'pledged_organs' => ['kidney', 'liver'],
            'donation_type' => 'deceased', 'verification_status' => 'approved', 'case_status' => 'approved',
            'submission_date' => now()->subMonth(),
        ], $profile));
        return $u;
    }

    private function recipient(): User
    {
        $u = $this->makeUser('recipient', ['preferred_hospital_id' => $this->hospital->id]);
        RecipientProfile::create([
            'user_id' => $u->id, 'organ_needed' => 'kidney', 'blood_type' => 'O+',
            'verification_status' => 'approved', 'case_status' => 'approved', 'submission_date' => now()->subMonths(2),
        ]);
        return $u;
    }

    public function test_a_withdrawn_donor_leaves_matching_and_the_public_count_until_they_rejoin(): void
    {
        $donors = collect(range(1, 10))->map(fn () => $this->donor());
        $leaving = $donors->first();

        $this->assertSame(10, $this->getJson('/api/stats/public')->json('activeDonors'));
        $this->assertContains($leaving->id, $this->eligibleDonorIds());

        $this->actingAs($leaving)->postJson('/api/me/donor/withdraw', ['reason' => 'I need more time to think about it.'])
            ->assertOk();

        $this->assertNotNull($this->actingAs($leaving)->getJson('/api/me')->assertOk()->json('user.withdrawnAt'));
        $this->assertNotContains($leaving->id, $this->eligibleDonorIds(), 'never offered for matching');
        Cache::flush();
        $this->assertNull($this->getJson('/api/stats/public')->json('activeDonors'), '9 donors is under the publication threshold');
        $this->assertTrue(Notification::where('user_id', $this->hospital->id)->where('type', 'donor_withdrew')->exists());

        // Approval is kept: rejoining needs no new review.
        $this->actingAs($leaving)->postJson('/api/me/donor/rejoin')->assertOk();
        $this->assertContains($leaving->id, $this->eligibleDonorIds());
        $this->assertSame('approved', $leaving->fresh()->status);
    }

    public function test_a_donor_can_change_what_they_pledge_within_the_rules(): void
    {
        $donor = $this->donor();

        $this->actingAs($donor)->patchJson('/api/me/donor/decision', ['pledged_organs' => ['kidney', 'cornea'], 'donation_type' => 'both'])
            ->assertOk()->assertJson(['changed' => true]);
        $this->assertSame(['kidney', 'cornea'], $donor->donorProfile->fresh()->pledged_organs);
        $this->assertSame('both', $donor->donorProfile->fresh()->donation_type);
        $this->assertTrue(Notification::where('user_id', $this->hospital->id)->where('type', 'donor_decision_changed')->exists());

        // A heart cannot come from a living donor.
        $this->actingAs($donor)->patchJson('/api/me/donor/decision', ['pledged_organs' => ['kidney', 'heart'], 'donation_type' => 'living'])
            ->assertStatus(422)->assertJsonValidationErrors('donation_type');
        // Organs come from the list; an empty pledge is a withdrawal, not a change.
        $this->actingAs($donor)->patchJson('/api/me/donor/decision', ['pledged_organs' => ['spleen']])->assertStatus(422);
        $this->actingAs($donor)->patchJson('/api/me/donor/decision', ['pledged_organs' => []])->assertStatus(422);

        // Telling the family is recorded without bothering the hospital.
        $before = Notification::where('user_id', $this->hospital->id)->count();
        $this->actingAs($donor)->patchJson('/api/me/donor/decision', ['family_informed' => true])->assertOk();
        $this->assertTrue($donor->donorProfile->fresh()->family_informed);
        $this->assertSame($before, Notification::where('user_id', $this->hospital->id)->count());
    }

    public function test_each_action_is_only_for_its_own_account_type(): void
    {
        $recipient = $this->recipient();
        $donor = $this->donor();

        $this->postJson('/api/me/donor/withdraw')->assertStatus(401);
        $this->actingAs($recipient)->postJson('/api/me/donor/withdraw')->assertStatus(403);
        $this->actingAs($recipient)->patchJson('/api/me/donor/decision', ['family_informed' => true])->assertStatus(403);
        $this->actingAs($donor)->postJson('/api/me/recipient/confirm-contact')->assertStatus(403);
    }

    public function test_a_patient_confirms_they_can_be_reached_and_sees_their_hospital(): void
    {
        $patient = $this->recipient();

        $this->actingAs($patient)->postJson('/api/me/recipient/confirm-contact')->assertOk();
        $this->assertNotNull($patient->recipientProfile->fresh()->contact_confirmed_at);

        $me = $this->actingAs($patient)->getJson('/api/me')->assertOk()->json('user');
        $this->assertNotNull($me['contactConfirmedAt']);
        $this->assertSame('Crescent Lahore Hospital', $me['preferredHospital']['name']);
        $this->assertSame('Lahore', $me['preferredHospital']['city']);
        $this->assertSame('+92 42 1234567', $me['preferredHospital']['phone']);
    }

    public function test_the_case_timeline_shows_the_hospitals_note_but_not_who_wrote_it(): void
    {
        $reviewer = $this->makeUser('doctor', ['name' => 'Dr Zebedee Quill', 'linked_hospital_id' => $this->hospital->id]);
        $donor = $this->donor(['verification_status' => 'submitted', 'case_status' => 'submitted']);
        $donor->update(['status' => 'submitted']);

        $this->actingAs($reviewer)->postJson("/api/donors/{$donor->id}/verify", [
            'action' => 'request_info', 'notes' => 'Please upload a clearer copy of your blood group report.',
        ])->assertOk();
        $this->actingAs($donor)->patchJson('/api/me/donor/decision', ['pledged_organs' => ['kidney']])->assertOk();

        $res = $this->actingAs($donor)->getJson('/api/me/case-timeline')->assertOk();
        $titles = array_column($res->json('events'), 'title');

        $this->assertContains('Hospital asked for more information', $titles);
        $this->assertContains('You changed your donation decision', $titles);
        $this->assertContains('Registration submitted to Crescent Lahore Hospital', $titles);
        $this->assertSame('Account created', end($titles), 'oldest last');
        $this->assertStringContainsString('clearer copy of your blood group report', $res->getContent());
        $this->assertStringNotContainsString('Zebedee', $res->getContent());
        $this->assertStringNotContainsString($reviewer->email, $res->getContent());

        // Someone else's case never appears.
        $other = $this->donor();
        $this->assertNotContains('Hospital asked for more information',
            array_column($this->actingAs($other)->getJson('/api/me/case-timeline')->json('events'), 'title'));
    }

    public function test_a_donor_names_the_next_of_kin_the_hospital_will_call(): void
    {
        $donor = $this->donor();

        $this->actingAs($donor)->patchJson('/api/me/donor/next-of-kin', [
            'name' => 'Ayesha Malik', 'relationship' => 'Spouse', 'phone' => '0300-1234567',
        ])->assertOk();
        $me = $this->actingAs($donor)->getJson('/api/me')->json('user');
        $this->assertSame(['Ayesha Malik', 'Spouse', '0300-1234567'], [$me['nextOfKin'], $me['nextOfKinRelationship'], $me['nextOfKinPhone']]);

        // The history notes the change but never shows the number.
        $timeline = $this->actingAs($donor)->getJson('/api/me/case-timeline');
        $this->assertContains('You updated your next of kin', array_column($timeline->json('events'), 'title'));
        $this->assertStringNotContainsString('1234567', $timeline->getContent());

        $this->actingAs($donor)->patchJson('/api/me/donor/next-of-kin', ['name' => 'x', 'relationship' => 'Neighbour', 'phone' => '12'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'relationship', 'phone']);
        $this->actingAs($this->recipient())->patchJson('/api/me/donor/next-of-kin', [
            'name' => 'Ayesha Malik', 'relationship' => 'Spouse', 'phone' => '0300-1234567',
        ])->assertStatus(403);
    }

    public function test_a_patient_ticks_off_their_readiness_checklist(): void
    {
        $patient = $this->recipient();

        $this->actingAs($patient)->patchJson('/api/me/recipient/readiness', ['items' => ['bag' => true]])->assertOk();
        $this->actingAs($patient)->patchJson('/api/me/recipient/readiness', ['items' => ['transport' => true, 'bag' => false]])->assertOk();
        $this->assertSame(['bag' => false, 'transport' => true], $patient->recipientProfile->fresh()->readiness_checklist);
        $this->assertSame(['bag' => false, 'transport' => true], $this->actingAs($patient)->getJson('/api/me')->json('user.readinessChecklist'));

        $this->actingAs($patient)->patchJson('/api/me/recipient/readiness', ['items' => ['is_admin' => true]])->assertStatus(422);
        $this->actingAs($this->donor())->patchJson('/api/me/recipient/readiness', ['items' => ['bag' => true]])->assertStatus(403);
    }

    public function test_a_patient_tells_their_hospital_about_a_change(): void
    {
        $patient = $this->recipient();

        $this->actingAs($patient)->postJson('/api/me/recipient/report-change', [
            'kind' => 'away', 'from' => now()->addDays(3)->toDateString(), 'until' => now()->addDays(10)->toDateString(),
            'note' => 'Visiting family in Multan, reachable on my mobile.',
        ])->assertOk();

        $note = Notification::where('user_id', $this->hospital->id)->where('type', 'patient_reported_change')->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('Travelling away from home', $note->message);
        $this->assertStringContainsString('Multan', $note->message);
        $events = $this->actingAs($patient)->getJson('/api/me/case-timeline')->json('events');
        $this->assertSame('You told your hospital about a change', $events[0]['title']);

        // "Something else" needs a description; dates must make sense.
        $this->actingAs($patient)->postJson('/api/me/recipient/report-change', ['kind' => 'other'])
            ->assertStatus(422)->assertJsonValidationErrors('note');
        $this->actingAs($patient)->postJson('/api/me/recipient/report-change', [
            'kind' => 'away', 'from' => now()->addDays(5)->toDateString(), 'until' => now()->addDay()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('until');
        $this->actingAs($patient)->postJson('/api/me/recipient/report-change', ['kind' => 'holiday'])->assertStatus(422);
    }

    public function test_reporting_a_change_has_its_own_limit_separate_from_ordinary_api_use(): void
    {
        $patient = $this->recipient();

        // A dashboard visit makes many API calls; they must not use up the report allowance.
        foreach (range(1, 15) as $_) {
            $this->actingAs($patient)->getJson('/api/me')->assertOk();
        }
        foreach (range(1, 10) as $i) {
            $this->actingAs($patient)->postJson('/api/me/recipient/report-change', ['kind' => 'unwell'])->assertOk();
        }
        $this->actingAs($patient)->postJson('/api/me/recipient/report-change', ['kind' => 'unwell'])->assertStatus(429);
    }

    public function test_a_rejected_document_shows_the_hospitals_reason_to_its_owner(): void
    {
        $donor = $this->donor(['verification_status' => 'submitted', 'case_status' => 'submitted']);
        \App\Models\Document::create([
            'user_id' => $donor->id, 'document_type' => 'cnic_front', 'original_name' => 'cnic.jpg',
            'file_path' => 'documents/x/cnic.jpg', 'mime_type' => 'image/jpeg', 'size' => 1000,
            'status' => 'rejected', 'reviewed_at' => now(), 'review_notes' => 'The photo is blurred.',
        ]);
        $docs = $this->actingAs($donor)->getJson('/api/me')->json('user.uploadedDocuments');
        $this->assertSame('The photo is blurred.', $docs[0]['reviewNotes']);
    }

    public function test_the_general_profile_route_cannot_change_a_pledge_or_a_listed_organ(): void
    {
        // A donor's pledge goes through the decision endpoint, which applies the living-donor rule.
        $donor = $this->donor();
        $this->actingAs($donor)->patchJson("/api/users/{$donor->id}", ['pledgedOrgans' => ['heart'], 'donationType' => 'living'])
            ->assertStatus(422)->assertJsonValidationErrors('pledgedOrgans');
        $this->assertSame(['kidney', 'liver'], $donor->donorProfile->fresh()->pledged_organs);
        // Resending the same values with other preferences still saves.
        $this->actingAs($donor)->patchJson("/api/users/{$donor->id}", [
            'pledgedOrgans' => ['Kidney', 'Liver'], 'donationType' => 'deceased', 'contactPreference' => 'email',
        ])->assertOk();
        $this->assertSame('email', $donor->donorProfile->fresh()->contact_preference);
        $this->actingAs($donor)->patchJson("/api/users/{$donor->id}", ['contactPreference' => 'pigeon'])->assertStatus(422);

        // Allocation matches on organ_needed, so a listed patient cannot change it themselves.
        $patient = $this->recipient();
        $this->actingAs($patient)->patchJson("/api/users/{$patient->id}", ['organNeeded' => 'heart'])
            ->assertStatus(422)->assertJsonValidationErrors('organNeeded');
        $this->assertSame('kidney', $patient->recipientProfile->fresh()->organ_needed);
        $this->actingAs($patient)->patchJson("/api/users/{$patient->id}", ['organNeeded' => 'kidney', 'travelReady' => true])->assertOk();
        $this->assertTrue((bool) $patient->recipientProfile->fresh()->travel_ready);

        // Before the case is submitted, the patient may still correct it.
        $patient->update(['status' => 'registered']);
        $this->actingAs($patient)->patchJson("/api/users/{$patient->id}", ['organNeeded' => 'liver'])->assertOk();
    }

    private function eligibleDonorIds(): array
    {
        return collect($this->actingAs($this->hospital)->getJson('/api/allocation/eligible-donors')->assertOk()->json('data'))
            ->pluck('id')->all();
    }
}

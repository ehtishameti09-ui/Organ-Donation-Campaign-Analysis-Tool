<?php

namespace Tests\Feature;

use App\Models\DonorProfile;
use App\Models\HospitalProfile;
use App\Models\Notification;
use App\Models\PatientReport;
use App\Models\RecipientProfile;
use App\Models\User;
use Database\Seeders\AllocationPolicySeeder;
use Database\Seeders\BloodCompatibilitySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * A waiting patient tells their hospital about a change; the hospital sees it
 * where it works (inbox, recipient list, allocation), marks it as seen, and
 * can reply; the patient sees that it was read and closes it when it is over.
 */
class PatientReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $hospital;
    private User $otherHospital;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, BloodCompatibilitySeeder::class, AllocationPolicySeeder::class]);
        Cache::flush();
        $this->hospital = $this->hospital('Crescent Lahore Hospital', 'Lahore');
        $this->otherHospital = $this->hospital('Sehat Karachi Hospital', 'Karachi');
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

    private function hospital(string $name, string $city): User
    {
        $h = $this->makeUser('hospital', ['name' => $name]);
        HospitalProfile::create([
            'user_id' => $h->id, 'hospital_name' => $name, 'registration_number' => 'HRN-'.$h->id,
            'license_number' => 'TPL-'.$h->id, 'city' => $city, 'hospital_address' => "Main Road, {$city}",
            'latitude' => 31.5, 'longitude' => 74.3,
        ]);
        return $h;
    }

    private function patient(?User $hospital = null): User
    {
        $u = $this->makeUser('recipient', ['name' => 'Nadia Qureshi', 'preferred_hospital_id' => ($hospital ?? $this->hospital)->id]);
        RecipientProfile::create([
            'user_id' => $u->id, 'organ_needed' => 'kidney', 'blood_type' => 'O+', 'urgency_score' => 6,
            'verification_status' => 'approved', 'case_status' => 'approved', 'submission_date' => now()->subMonths(2),
        ]);
        return $u;
    }

    private function report(User $patient, array $body): int
    {
        return $this->actingAs($patient)->postJson('/api/me/recipient/report-change', $body)->assertOk()->json('report.id');
    }

    public function test_the_hospital_sees_the_report_marks_it_seen_and_replies(): void
    {
        $patient = $this->patient();
        $id = $this->report($patient, ['kind' => 'admitted', 'from' => now()->toDateString(), 'note' => 'At Services Hospital with a chest infection.']);

        $inbox = $this->actingAs($this->hospital)->getJson('/api/patient-reports?status=unseen')->assertOk();
        $this->assertSame(1, $inbox->json('unseen'));
        $this->assertSame('Nadia Qureshi', $inbox->json('data.0.patient.name'));
        $this->assertStringContainsString('chest infection', $inbox->json('data.0.summary'));
        $this->assertStringStartsWith('In hospital since', $inbox->json('data.0.flag'));

        // A doctor at the hospital acknowledges with a reply.
        $doctor = $this->makeUser('doctor', ['name' => 'Dr Zebedee Quill', 'linked_hospital_id' => $this->hospital->id]);
        $this->actingAs($doctor)->postJson("/api/patient-reports/{$id}/acknowledge", ['reply' => 'Thank you. We will call you on Monday to check on you.'])
            ->assertOk();
        $this->assertSame(0, $this->actingAs($this->hospital)->getJson('/api/patient-reports?status=unseen')->json('unseen'));
        // Marking again is harmless.
        $this->actingAs($this->hospital)->postJson("/api/patient-reports/{$id}/acknowledge")->assertOk()->assertJson(['message' => 'Already marked as seen.']);

        // The patient is told, sees the reply, and never the doctor's name.
        $this->assertTrue(Notification::where('user_id', $patient->id)->where('type', 'patient_report_seen')->where('message', 'like', '%call you on Monday%')->exists());
        $mine = $this->actingAs($patient)->getJson('/api/me/recipient/reports')->assertOk();
        $this->assertNotNull($mine->json('data.0.acknowledgedAt'));
        $this->assertSame('Thank you. We will call you on Monday to check on you.', $mine->json('data.0.reply'));
        $timeline = $this->actingAs($patient)->getJson('/api/me/case-timeline');
        $this->assertContains('Your hospital saw your update', array_column($timeline->json('events'), 'title'));
        $this->assertStringNotContainsString('Zebedee', $timeline->getContent().$mine->getContent());
    }

    public function test_only_the_patients_own_hospital_can_see_or_acknowledge(): void
    {
        $patient = $this->patient();
        $id = $this->report($patient, ['kind' => 'unwell']);

        $this->assertSame([], $this->actingAs($this->otherHospital)->getJson('/api/patient-reports')->assertOk()->json('data'));
        $this->actingAs($this->otherHospital)->postJson("/api/patient-reports/{$id}/acknowledge")->assertStatus(403);
        $this->actingAs($this->otherHospital)->getJson("/api/patient-reports?patient_id={$patient->id}")->assertStatus(403);
        $this->actingAs($patient)->postJson("/api/patient-reports/{$id}/acknowledge")->assertStatus(403);
        $this->actingAs($patient)->getJson('/api/patient-reports')->assertStatus(403);
        // Read-only staff can see the inbox but not mark it.
        $auditor = $this->makeUser('auditor', ['linked_hospital_id' => $this->hospital->id]);
        $this->actingAs($auditor)->getJson('/api/patient-reports')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($auditor)->postJson("/api/patient-reports/{$id}/acknowledge")->assertStatus(403);
        // A super admin can read one patient's history (case view), but has no inbox and cannot mark it.
        $super = $this->makeUser('super_admin');
        $this->actingAs($super)->getJson("/api/patient-reports?patient_id={$patient->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('unseen', 1);
        $this->actingAs($super)->getJson('/api/patient-reports')->assertStatus(403);
        $this->actingAs($super)->postJson("/api/patient-reports/{$id}/acknowledge")->assertStatus(403);
        $this->assertNull(PatientReport::find($id)->acknowledged_at);
    }

    public function test_availability_shows_in_the_recipient_list_and_the_allocation_ranking(): void
    {
        $away = $this->patient();
        $fine = $this->patient();
        $this->report($away, ['kind' => 'away', 'from' => now()->subDay()->toDateString(), 'until' => now()->addWeek()->toDateString()]);

        $list = collect($this->actingAs($this->hospital)->getJson('/api/recipients')->assertOk()->json('data'))->keyBy('id');
        $this->assertStringStartsWith('Away ', $list[$away->id]['availability']['flags'][0]['label']);
        $this->assertSame(1, $list[$away->id]['availability']['unseen']);
        $this->assertSame([], $list[$fine->id]['availability']['flags']);

        $donor = $this->makeUser('donor', ['preferred_hospital_id' => $this->hospital->id]);
        DonorProfile::create(['user_id' => $donor->id, 'blood_type' => 'O-', 'pledged_organs' => ['kidney'], 'donation_type' => 'deceased',
            'verification_status' => 'approved', 'case_status' => 'approved']);
        $ranked = collect($this->actingAs($this->hospital)->postJson('/api/allocation/run', ['donor_user_id' => $donor->id, 'organ' => 'kidney'])
            ->assertOk()->json('data'))->keyBy('user_id');
        $this->assertStringStartsWith('Away ', $ranked[$away->id]['availability_flags'][0]['label']);
        $this->assertSame([], $ranked[$fine->id]['availability_flags']);
        // Reported availability informs staff; it does not change the score.
        $this->assertEquals($ranked[$away->id]['final_score'], $ranked[$fine->id]['final_score']);
    }

    public function test_a_report_stops_showing_when_it_ends_or_the_patient_closes_it(): void
    {
        $patient = $this->patient();
        $ended = $this->report($patient, ['kind' => 'away', 'from' => now()->subDays(20)->toDateString(), 'until' => now()->subDays(2)->toDateString()]);
        $later = $this->report($patient, ['kind' => 'away', 'from' => now()->addDays(60)->toDateString(), 'until' => now()->addDays(70)->toDateString()]);
        $open = $this->report($patient, ['kind' => 'unwell']);
        $old = PatientReport::create(['patient_id' => $patient->id, 'hospital_id' => $this->hospital->id, 'kind' => 'unwell', 'summary' => 'Unwell.']);
        $old->forceFill(['created_at' => now()->subDays(PatientReport::UNDATED_DAYS + 1)])->save();

        $this->assertFalse(PatientReport::find($ended)->isCurrent(), 'already over');
        $this->assertFalse(PatientReport::find($later)->isCurrent(), 'too far ahead to matter yet');
        $this->assertFalse($old->fresh()->isCurrent(), 'open-ended reports lapse');
        $this->assertTrue(PatientReport::find($open)->isCurrent());
        $this->assertSame([$open], PatientReport::where('patient_id', $patient->id)->current()->pluck('id')->all(), 'query scope agrees');

        // "I'm feeling better" closes it and tells the hospital.
        $this->actingAs($patient)->postJson("/api/me/recipient/reports/{$open}/resolve")->assertOk();
        $this->assertFalse(PatientReport::find($open)->isCurrent());
        $this->assertTrue(Notification::where('user_id', $this->hospital->id)->where('type', 'patient_report_resolved')->exists());
        $this->assertContains('You told your hospital you are feeling better',
            array_column($this->actingAs($patient)->getJson('/api/me/case-timeline')->json('events'), 'title'));

        // Nobody else can close it, and a medicines update is not something that "ends".
        $other = $this->patient();
        $this->actingAs($other)->postJson("/api/me/recipient/reports/{$later}/resolve")->assertStatus(404);
        $meds = $this->report($patient, ['kind' => 'medicines']);
        $this->actingAs($patient)->postJson("/api/me/recipient/reports/{$meds}/resolve")->assertStatus(422);
    }
}

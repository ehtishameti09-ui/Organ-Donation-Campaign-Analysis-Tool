<?php

namespace Tests\Feature;

use App\Models\AllocationDecision;
use App\Models\AllocationPolicy;
use App\Models\AllocationRun;
use App\Models\CaseApproval;
use App\Models\HospitalProfile;
use App\Models\Notification;
use App\Models\Organ;
use App\Models\TransplantFollowUp;
use App\Models\TransplantFollowUpAppointment;
use App\Models\TransplantFollowUpAppointmentNotice;
use App\Models\User;
use App\Services\OutcomeAnalytics;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Module 10 — Post-Transplant Outcome Analytics.
 *
 * Three things are worth proving here:
 *  - the follow-up record cannot contradict itself (every survival figure is
 *    computed from it, so one impossible record corrupts them all);
 *  - only the transplant centre writes, and the super admin never sees a patient;
 *  - the survival definitions behave as documented, especially "unknown".
 */
class OutcomeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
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

    private function transplant(int $hospitalId, int $daysAgo = 400, ?int $recipientId = null): Organ
    {
        return Organ::create([
            'hospital_id'                 => $hospitalId,
            'recipient_user_id'           => $recipientId,
            'organ_type'                  => 'kidney',
            'reference'                   => Organ::nextReference(),
            'status'                      => 'transplanted',
            'recovered_at'                => now()->subDays($daysAgo)->subHours(10),
            'transplanted_at'             => now()->subDays($daysAgo),
            'cold_ischemia_limit_minutes' => Organ::limitFor('kidney'),
        ]);
    }

    private function followUp(Organ $o, string $m, string $patient = 'alive', string $graft = 'functioning'): TransplantFollowUp
    {
        return TransplantFollowUp::create([
            'organ_id' => $o->id, 'hospital_id' => $o->hospital_id, 'milestone' => $m,
            'patient_status' => $patient, 'graft_status' => $graft, 'complications' => [],
            'cause_of_death' => $patient === 'deceased' ? 'Sepsis' : null,
            'assessed_on' => now()->toDateString(),
        ]);
    }

    private function payload(string $m, string $patient = 'alive', string $graft = 'functioning', array $extra = []): array
    {
        return array_merge([
            'milestone' => $m, 'patient_status' => $patient, 'graft_status' => $graft,
            'assessed_on' => now()->toDateString(),
        ], $patient === 'deceased' ? ['cause_of_death' => 'Sepsis'] : [], $extra);
    }

    // ------------------------------------------------------------ recording

    public function test_the_transplant_centre_records_a_follow_up(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id);

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('30d', extra: ['complications' => ['infection']]))
            ->assertStatus(201)
            ->assertJsonPath('data.complications', ['infection']);
    }

    public function test_a_follow_up_cannot_be_recorded_before_its_window_opens(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id, daysAgo: 20);

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('1y'))
            ->assertStatus(422);
    }

    public function test_nothing_can_be_recorded_after_a_recorded_death(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id);
        $this->followUp($organ, '6m', 'deceased', 'failed');

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('1y'))
            ->assertStatus(422);
    }

    public function test_a_death_cannot_be_recorded_before_a_checkpoint_that_says_alive(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id);
        $this->followUp($organ, '1y', 'alive');

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('6m', 'deceased', 'failed'))
            ->assertStatus(422);
    }

    public function test_a_failed_graft_cannot_recover(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id);
        $this->followUp($organ, '30d', 'alive', 'failed');

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('6m', 'alive', 'functioning'))
            ->assertStatus(422);
    }

    public function test_a_death_requires_a_cause(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id);

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", [
                'milestone' => '30d', 'patient_status' => 'deceased', 'graft_status' => 'failed',
                'assessed_on' => now()->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cause_of_death');
    }

    public function test_an_organ_that_was_not_transplanted_has_no_follow_ups(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id);
        $organ->update(['status' => 'discarded', 'transplanted_at' => null]);

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('30d'))
            ->assertStatus(422);
    }

    // ---------------------------------------------------------------- scope

    public function test_on_a_cross_hospital_case_the_receiving_hospital_follows_up_not_the_procuring_one(): void
    {
        $procuring = $this->makeUser('hospital');
        $receiving = $this->makeUser('hospital');

        $donor = $this->makeUser('donor');
        $recipient = $this->makeUser('recipient');
        $policy = AllocationPolicy::create([
            'version' => 'outcome-1', 'name' => 'Test', 'weights' => ['urgency' => 1], 'is_active' => true,
        ]);
        $run = AllocationRun::create([
            'policy_id' => $policy->id, 'donor_user_id' => $donor->id, 'organ' => 'kidney',
            'weights_snapshot' => [], 'dataset_snapshot' => [], 'results' => [], 'candidate_count' => 0,
        ]);
        $decision = AllocationDecision::create([
            'allocation_run_id' => $run->id, 'selected_recipient_id' => $recipient->id,
            'selected_rank' => 1, 'decided_by' => $procuring->id, 'hospital_id' => $procuring->id,
            'status' => 'confirmed',
        ]);
        $case = CaseApproval::create([
            'allocation_decision_id' => $decision->id,
            'hospital_id' => $procuring->id, 'recipient_hospital_id' => $receiving->id,
            'donor_user_id' => $donor->id, 'recipient_user_id' => $recipient->id,
            'organ' => 'kidney', 'stage' => 'approved', 'requires_multi_user' => true,
            'checklist' => CaseApproval::freshChecklist(), 'allocated_at' => now()->subYear(),
        ]);
        $organ = $this->transplant($procuring->id);
        $organ->update(['case_approval_id' => $case->id]);

        $this->actingAs($procuring, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('30d'))
            ->assertStatus(403);

        $this->actingAs($receiving, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('30d'))
            ->assertStatus(201);

        $this->assertSame($receiving->id, TransplantFollowUp::first()->hospital_id);
    }

    public function test_a_hospital_cannot_record_for_another_hospitals_transplant(): void
    {
        $theirs = $this->makeUser('hospital');
        $mine = $this->makeUser('hospital');
        $organ = $this->transplant($theirs->id);

        $this->actingAs($mine, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('30d'))
            ->assertStatus(403);
    }

    public function test_a_linked_doctor_can_record_but_an_auditor_cannot(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id);
        $doctor = $this->makeUser('doctor', ['linked_hospital_id' => $hospital->id]);
        $auditor = $this->makeUser('auditor', ['linked_hospital_id' => $hospital->id]);

        $this->actingAs($auditor, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('30d'))
            ->assertStatus(403);

        $this->actingAs($doctor, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('30d'))
            ->assertStatus(201);
    }

    public function test_the_transplant_centre_can_book_a_follow_up_appointment(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id);
        $scheduledAt = now()->addDays(3)->setTime(10, 30)->toIso8601String();

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/appointments", [
                'milestone' => '30d',
                'scheduled_at' => $scheduledAt,
                'location' => 'Transplant clinic, Room 3',
                'notes' => 'Bring latest lab results',
            ])
            ->assertCreated()
            ->assertJsonPath('data.milestone', '30d')
            ->assertJsonPath('data.location', 'Transplant clinic, Room 3');

        $this->assertDatabaseHas('transplant_follow_up_appointments', [
            'organ_id' => $organ->id,
            'hospital_id' => $hospital->id,
            'milestone' => '30d',
            'location' => 'Transplant clinic, Room 3',
        ]);
    }

    public function test_booking_notifies_the_patient_and_sends_a_branded_email(): void
    {
        Mail::fake();
        $hospital = $this->makeUser('hospital', ['phone' => '+92 51 1234567']);
        HospitalProfile::create([
            'user_id' => $hospital->id,
            'hospital_name' => 'CMH Rawalpindi',
            'registration_number' => 'REG-'.$hospital->id,
            'license_number' => 'LIC-'.$hospital->id,
            'hospital_address' => 'The Mall, Rawalpindi',
        ]);
        $patient = $this->makeUser('recipient', ['name' => 'Patient Zafar']);
        $organ = $this->transplant($hospital->id, recipientId: $patient->id);

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/appointments", [
                'milestone' => '30d',
                'scheduled_at' => now()->addDays(5)->setTime(10, 30)->format('Y-m-d\TH:i'),
                'timezone' => 'Asia/Karachi',
                'location' => 'Transplant clinic, Room 3',
                'notes' => 'Private clinical note must not be emailed',
            ])
            ->assertCreated()
            ->assertJsonPath('event', 'booked');

        $notice = Notification::where('user_id', $patient->id)->firstOrFail();
        $this->assertTrue($notice->is_persistent);
        $this->assertStringContainsString('CMH Rawalpindi', $notice->message);
        $this->assertStringContainsString('The Mall, Rawalpindi', $notice->message);
        $this->assertStringContainsString('Transplant clinic, Room 3', $notice->message);
        $this->assertDatabaseHas('transplant_follow_up_appointment_notices', [
            'notification_id' => $notice->id,
            'event' => 'booked',
            'in_app_status' => 'sent',
        ]);

        Mail::assertSent(\App\Mail\OutcomeAppointmentNoticeMail::class, function ($mail) use ($patient) {
            $rendered = $mail->render();
            return $mail->hasTo($patient->email)
                && str_contains($rendered, 'CMH Rawalpindi')
                && str_contains($rendered, 'The Mall, Rawalpindi')
                && str_contains($rendered, 'Transplant clinic, Room 3')
                && !str_contains($rendered, 'Private clinical note must not be emailed');
        });
    }

    public function test_patient_notification_preferences_and_email_verification_are_respected(): void
    {
        Mail::fake();
        $hospital = $this->makeUser('hospital');
        $patient = $this->makeUser('recipient', [
            'email_verified_at' => null,
            'email_notifications' => false,
            'app_notifications' => false,
        ]);
        $organ = $this->transplant($hospital->id, recipientId: $patient->id);

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/appointments", [
                'milestone' => '30d',
                'scheduled_at' => now()->addDays(5)->setTime(10, 30)->format('Y-m-d\TH:i'),
                'timezone' => 'UTC',
            ])
            ->assertCreated();

        $this->assertDatabaseMissing('notifications', ['user_id' => $patient->id]);
        $this->assertDatabaseHas('transplant_follow_up_appointment_notices', [
            'appointment_id' => TransplantFollowUpAppointment::where('organ_id', $organ->id)->value('id'),
            'in_app_status' => 'skipped_preference',
            'email_status' => 'skipped_preference',
        ]);
        Mail::assertNothingSent();
    }

    public function test_rescheduling_and_cancellation_notify_once_and_keep_a_status_history(): void
    {
        Mail::fake();
        config(['app.timezone' => 'Asia/Karachi']);
        $hospital = $this->makeUser('hospital');
        $patient = $this->makeUser('recipient');
        $organ = $this->transplant($hospital->id, recipientId: $patient->id);
        $url = "/api/outcomes/transplants/{$organ->id}/appointments";
        $payload = [
            'milestone' => '30d',
            'scheduled_at' => now()->addDays(5)->setTime(10, 30)->format('Y-m-d\TH:i'),
            'timezone' => 'Asia/Karachi',
            'location' => 'Transplant clinic',
        ];

        $this->actingAs($hospital, 'sanctum')->postJson($url, $payload)->assertCreated();
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('changed', false);

        $payload['scheduled_at'] = now()->addDays(6)->setTime(10, 30)->format('Y-m-d\TH:i');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('event', 'rescheduled');
        $this->postJson("{$url}/30d/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(3, TransplantFollowUpAppointmentNotice::whereHas('appointment', fn ($query) => $query->where('organ_id', $organ->id))->count());
        $this->assertSame(3, Notification::where('user_id', $patient->id)->count());
    }

    public function test_only_the_linked_care_team_can_schedule_and_repeated_booking_reschedules(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital->id);
        $doctor = $this->makeUser('doctor', ['linked_hospital_id' => $hospital->id]);
        $auditor = $this->makeUser('auditor', ['linked_hospital_id' => $hospital->id]);

        $payload = [
            'milestone' => '30d',
            'scheduled_at' => now()->addDays(4)->toIso8601String(),
        ];

        $this->actingAs($auditor, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/appointments", $payload)
            ->assertStatus(403);

        $this->actingAs($doctor, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/appointments", $payload)
            ->assertCreated();

        $payload['scheduled_at'] = now()->addDays(5)->toIso8601String();
        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/appointments", $payload)
            ->assertOk()
            ->assertJsonPath('created', false);

        $this->assertSame(1, TransplantFollowUpAppointment::where('organ_id', $organ->id)->count());
    }

    public function test_the_super_admin_sees_aggregates_but_never_a_patient(): void
    {
        $hospital = $this->makeUser('hospital');
        $recipient = $this->makeUser('recipient', ['name' => 'Patient Zafar Identifiable']);
        $organ = $this->transplant($hospital->id, recipientId: $recipient->id);
        $this->followUp($organ, '30d');
        $admin = $this->makeUser('super_admin');

        $this->actingAs($admin, 'sanctum')->getJson('/api/outcomes/transplants')->assertStatus(403);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->payload('6m'))
            ->assertStatus(403);

        $this->actingAs($admin, 'sanctum')->getJson('/api/outcomes/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('summary.transplants', 1)
            ->assertJsonPath('hospitals.0.patient_survival.suppressed', true)
            ->assertJsonPath('hospitals.0.patient_survival.n', null)
            ->assertJsonPath('hospitals.1.is_network', true)
            ->assertJsonPath('hospitals.1.patient_survival.suppressed', false)
            ->assertDontSee('Zafar');
    }

    public function test_the_export_is_de_identified(): void
    {
        $hospital = $this->makeUser('hospital');
        $recipient = $this->makeUser('recipient', ['name' => 'Patient Zafar Identifiable']);
        $organ = $this->transplant($hospital->id, recipientId: $recipient->id);
        $this->followUp($organ, '30d');

        $csv = $this->actingAs($hospital, 'sanctum')->get('/api/outcomes/export.csv')
            ->assertStatus(200)->getContent();

        $this->assertStringNotContainsString('Zafar', $csv);
        $this->assertStringNotContainsString($organ->reference, $csv);
        $this->assertStringContainsString(OutcomeAnalytics::codeFor($organ->id), $csv);
    }

    // ---------------------------------------------------------- definitions

    public function test_survival_treats_missing_follow_ups_as_unknown_not_as_survived(): void
    {
        $h = $this->makeUser('hospital');

        $alive = $this->transplant($h->id);    $this->followUp($alive, '1y', 'alive');
        $dead = $this->transplant($h->id);     $this->followUp($dead, '6m', 'deceased', 'failed');
        $unknown = $this->transplant($h->id);  $this->followUp($unknown, '30d', 'alive');   // nothing at 1y

        $s = app(OutcomeAnalytics::class)->summary(app(OutcomeAnalytics::class)->rowsFor($h->id), '1y');

        // 2 known (one alive, one dead), the third excluded rather than assumed alive.
        $this->assertSame(2, $s['patient_survival']['n']);
        $this->assertSame(50.0, $s['patient_survival']['rate']);
    }

    public function test_graft_survival_counts_death_as_graft_loss(): void
    {
        $h = $this->makeUser('hospital');
        $o = $this->transplant($h->id);
        // Died with a functioning graft: patient lost, and the graft is lost with them.
        $this->followUp($o, '1y', 'deceased', 'functioning');

        $out = app(OutcomeAnalytics::class)->outcomeAt(app(OutcomeAnalytics::class)->rowsFor($h->id)[0], '1y');
        $this->assertFalse($out['patient']);
        $this->assertFalse($out['graft']);
    }

    public function test_a_hospital_sees_only_its_own_row_against_the_network(): void
    {
        $mine = $this->makeUser('hospital', ['name' => 'Mine General']);
        $theirs = $this->makeUser('hospital', ['name' => 'Theirs Teaching']);
        $this->followUp($this->transplant($mine->id), '30d');
        $this->followUp($this->transplant($theirs->id), '30d');

        $rows = $this->actingAs($mine, 'sanctum')->getJson('/api/outcomes/dashboard')
            ->assertStatus(200)->json('hospitals');

        $names = array_column($rows, 'hospital_name');
        $this->assertContains('Mine General', $names);
        $this->assertNotContains('Theirs Teaching', $names);
    }
}

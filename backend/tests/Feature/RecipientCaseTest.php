<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ClinicalProfile;
use App\Models\RecipientProfile;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Recipients page case editor. It used to post to the generic profile
 * update, which accepts none of these fields: the page said "updated" and
 * nothing was saved.
 */
class RecipientCaseTest extends TestCase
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
            'name' => 'Test ' . ucfirst($role), 'email' => $role . fake()->unique()->randomNumber(6) . '@test.local',
            'password' => 'Password@123', 'role' => $role, 'status' => 'approved',
            'email_verified_at' => now(), 'registration_complete' => true,
        ], $attrs));
        $u->syncRoles([$role]);
        return $u;
    }

    private function recipient(User $hospital, ?string $dob = null): User
    {
        $r = $this->makeUser('recipient', ['name' => 'Nadia Qureshi', 'preferred_hospital_id' => $hospital->id]);
        RecipientProfile::create(['user_id' => $r->id, 'organ_needed' => 'kidney', 'diagnosis' => 'ESRD',
                                  'urgency_score' => 5, 'comorbidity' => 3, 'blood_type' => 'O+']);
        ClinicalProfile::create(['user_id' => $r->id, 'age' => 40, 'dob' => $dob]);
        return $r;
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'organ_needed' => 'kidney', 'blood_type' => 'O+', 'diagnosis' => 'End-stage renal disease',
            'age' => 40, 'urgency_score' => 8.5, 'comorbidity' => 6,
            'lab_values' => 'Creatinine 6.2 mg/dL, eGFR 9', 'clinical_notes' => 'On dialysis three times a week.',
        ], $over);
    }

    public function test_the_hospital_saves_every_field_of_the_case(): void
    {
        $hospital = $this->makeUser('hospital');
        $r = $this->recipient($hospital);

        $this->actingAs($hospital, 'sanctum')
            ->patchJson("/api/recipients/{$r->id}/case", $this->payload())
            ->assertOk()
            ->assertJsonPath('user.labValues', 'Creatinine 6.2 mg/dL, eGFR 9')
            ->assertJsonPath('user.clinicalNotes', 'On dialysis three times a week.')
            ->assertJsonPath('user.comorbidityScore', 6);

        $p = $r->recipientProfile()->first();
        $this->assertSame('End-stage renal disease', $p->diagnosis);
        $this->assertEquals(8.5, $p->urgency_score);
        $this->assertEquals(6, $p->comorbidity);
        // 80 +5 (age 40) -12 (urgency 8.5) -8 (comorbidity 6) = 65
        $this->assertSame('65', (string) $p->survival_estimate);
        $this->assertNotNull($p->case_updated_at);
        $this->assertSame($hospital->id, $p->case_updated_by);

        $log = Activity::where('type', 'recipient_case_updated')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('urgency score: 5 → 8.5', $log->description);
    }

    public function test_another_hospital_cannot_edit_the_case(): void
    {
        $r = $this->recipient($this->makeUser('hospital'));

        $this->actingAs($this->makeUser('hospital'), 'sanctum')
            ->patchJson("/api/recipients/{$r->id}/case", $this->payload())
            ->assertStatus(403);
    }

    public function test_the_patient_cannot_edit_their_own_scores(): void
    {
        $r = $this->recipient($this->makeUser('hospital'));

        $this->actingAs($r, 'sanctum')
            ->patchJson("/api/recipients/{$r->id}/case", $this->payload(['urgency_score' => 10]))
            ->assertStatus(403);
    }

    public function test_typed_fields_must_be_words_and_choices_must_be_valid(): void
    {
        $hospital = $this->makeUser('hospital');
        $r = $this->recipient($hospital);

        $this->actingAs($hospital, 'sanctum')
            ->patchJson("/api/recipients/{$r->id}/case", $this->payload(['diagnosis' => '13212431241']))
            ->assertStatus(422)->assertJsonValidationErrors('diagnosis');

        $this->actingAs($hospital, 'sanctum')
            ->patchJson("/api/recipients/{$r->id}/case", $this->payload(['organ_needed' => 'spleen']))
            ->assertStatus(422)->assertJsonValidationErrors('organ_needed');

        $this->actingAs($hospital, 'sanctum')
            ->patchJson("/api/recipients/{$r->id}/case", $this->payload(['urgency_score' => 14]))
            ->assertStatus(422)->assertJsonValidationErrors('urgency_score');
    }

    public function test_age_follows_the_date_of_birth_on_file(): void
    {
        $hospital = $this->makeUser('hospital');
        $r = $this->recipient($hospital, now()->subYears(52)->subDays(10)->toDateString());

        $this->actingAs($hospital, 'sanctum')
            ->patchJson("/api/recipients/{$r->id}/case", $this->payload(['age' => 30]))
            ->assertStatus(422)->assertJsonValidationErrors('age');

        $this->actingAs($hospital, 'sanctum')
            ->patchJson("/api/recipients/{$r->id}/case", $this->payload(['age' => 52]))
            ->assertOk();
        $this->assertSame(52, $r->clinicalProfile()->first()->age);
    }

    public function test_the_editor_is_given_the_age_from_the_date_of_birth(): void
    {
        // Dataset patients have a date of birth but no stored age; the editor
        // showed an empty, required Age field and could not be saved.
        $hospital = $this->makeUser('hospital');
        $r = $this->recipient($hospital, now()->subYears(61)->subDays(3)->toDateString());
        $r->clinicalProfile()->update(['age' => null]);

        $row = collect($this->actingAs($hospital, 'sanctum')->getJson('/api/recipients')->assertOk()->json('data'))
            ->firstWhere('id', $r->id);
        $this->assertSame(61, $row['age']);
    }

    public function test_saving_without_changes_records_nothing(): void
    {
        $hospital = $this->makeUser('hospital');
        $r = $this->recipient($hospital);

        $same = ['organ_needed' => 'kidney', 'blood_type' => 'O+', 'diagnosis' => 'ESRD', 'age' => 40,
                 'urgency_score' => 5, 'comorbidity' => 3, 'lab_values' => null, 'clinical_notes' => null];
        // The survival estimate is filled in on the first save, so save once first.
        $this->actingAs($hospital, 'sanctum')->patchJson("/api/recipients/{$r->id}/case", $same)->assertOk();
        $logs = Activity::where('type', 'recipient_case_updated')->count();

        $this->actingAs($hospital, 'sanctum')
            ->patchJson("/api/recipients/{$r->id}/case", $same)
            ->assertOk()->assertJsonPath('changed', []);
        $this->assertSame($logs, Activity::where('type', 'recipient_case_updated')->count());
    }
}

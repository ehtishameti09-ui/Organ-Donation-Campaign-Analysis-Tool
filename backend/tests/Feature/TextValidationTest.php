<?php

namespace Tests\Feature;

use App\Models\Organ;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Free text is checked on the server, not only in the forms: the API can be
 * called directly. These cover the reported case (a number typed as the cause
 * of death) and a sample of the other endpoints that take typed text.
 */
class TextValidationTest extends TestCase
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
            'name'                  => 'Test ' . ucfirst($role),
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

    private function transplant(User $hospital): Organ
    {
        return Organ::create([
            'hospital_id' => $hospital->id, 'organ_type' => 'kidney', 'reference' => Organ::nextReference(),
            'status' => 'transplanted', 'recovered_at' => now()->subDays(60)->subHours(10),
            'transplanted_at' => now()->subDays(60), 'cold_ischemia_limit_minutes' => Organ::limitFor('kidney'),
        ]);
    }

    private function death(string $cause): array
    {
        return ['milestone' => '30d', 'patient_status' => 'deceased', 'graft_status' => 'failed',
                'assessed_on' => now()->toDateString(), 'cause_of_death' => $cause];
    }

    public function test_a_number_is_not_accepted_as_a_cause_of_death(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital);

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->death('13212431241'))
            ->assertStatus(422)
            ->assertJsonPath('errors.cause_of_death.0', 'The cause of death must be written in words, not only numbers.');

        $this->assertDatabaseCount('transplant_follow_ups', 0);
    }

    public function test_a_written_cause_of_death_is_accepted(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital);

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $this->death('Covid-19 pneumonia'))
            ->assertStatus(201);
    }

    public function test_clinical_notes_must_contain_words(): void
    {
        $hospital = $this->makeUser('hospital');
        $organ = $this->transplant($hospital);
        $payload = ['milestone' => '30d', 'patient_status' => 'alive', 'graft_status' => 'functioning',
                    'assessed_on' => now()->toDateString()];

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $payload + ['notes' => '0000000'])
            ->assertStatus(422)->assertJsonValidationErrors('notes');

        $this->actingAs($hospital, 'sanctum')
            ->postJson("/api/outcomes/transplants/{$organ->id}/follow-ups", $payload + ['notes' => 'BP 120/80, Cr 1.2, stable'])
            ->assertStatus(201);
    }

    public function test_registration_refuses_a_name_made_of_numbers(): void
    {
        $this->postJson('/api/register', [
            'name' => '13212431241', 'email' => 'someone@gmail.com',
            'password' => 'Password@123!', 'password_confirmation' => 'Password@123!',
            'role' => 'donor', 'phone' => '03001234567',
        ])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_a_profile_edit_checks_a_changed_name_but_not_an_unchanged_legacy_one(): void
    {
        // Seeded demo names such as "Donor D001" predate the rule.
        $donor = $this->makeUser('donor', ['name' => 'Donor D001']);

        $this->actingAs($donor, 'sanctum')
            ->patchJson("/api/users/{$donor->id}", ['name' => 'Donor D001', 'phone' => '03001234567'])
            ->assertOk();

        $this->actingAs($donor, 'sanctum')
            ->patchJson("/api/users/{$donor->id}", ['name' => '12345'])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $this->actingAs($donor, 'sanctum')
            ->patchJson("/api/users/{$donor->id}", ['name' => 'Ahmed Khan'])
            ->assertOk();
    }

    public function test_an_employee_department_must_be_words(): void
    {
        $hospital = $this->makeUser('hospital');

        $this->actingAs($hospital, 'sanctum')
            ->postJson('/api/users/create-employee', [
                'name' => 'Sana Malik', 'email' => 'sana.malik@gmail.com', 'password' => 'Password@123!',
                'role' => 'doctor', 'department' => '4444',
            ])
            ->assertStatus(422)->assertJsonValidationErrors('department');
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The donor and recipient lists, and user records, follow CaseScope.
 *
 * GET /api/donors and /api/recipients scoped only hospitals and linked admins,
 * so a donor account could page through all 4,500 patients on the live site
 * with identity numbers, phone numbers and addresses. Verified live before
 * the fix.
 */
class PatientListScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function makeUser(string $role, array $attrs = []): User
    {
        $user = User::create(array_merge([
            'name'                  => ucfirst($role) . ' ' . fake()->unique()->randomNumber(5),
            'email'                 => $role . fake()->unique()->randomNumber(6) . '@test.local',
            'password'              => 'Password@123',
            'role'                  => $role,
            'status'                => 'approved',
            'email_verified_at'     => now(),
            'registration_complete' => true,
        ], $attrs));
        $user->syncRoles([$role]);
        return $user;
    }

    private function ids(User $as, string $path): array
    {
        return collect($this->actingAs($as, 'sanctum')->getJson($path)->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_patients_cannot_list_other_patients(): void
    {
        $hospital  = $this->makeUser('hospital');
        $donor     = $this->makeUser('donor', ['preferred_hospital_id' => $hospital->id]);
        $this->makeUser('donor', ['preferred_hospital_id' => $hospital->id]);
        $this->makeUser('recipient', ['preferred_hospital_id' => $hospital->id]);

        $this->assertSame([], $this->ids($donor, '/api/donors'));
        $this->assertSame([], $this->ids($donor, '/api/recipients'));
    }

    public function test_hospital_staff_list_only_their_hospitals_patients(): void
    {
        $a = $this->makeUser('hospital');
        $b = $this->makeUser('hospital');
        $ownDonor   = $this->makeUser('donor', ['preferred_hospital_id' => $a->id]);
        $otherDonor = $this->makeUser('donor', ['preferred_hospital_id' => $b->id]);
        $ownRecipient = $this->makeUser('recipient', ['preferred_hospital_id' => $a->id]);
        $this->makeUser('recipient', ['preferred_hospital_id' => $b->id]);

        foreach (['hospital' => $a, 'auditor' => null, 'doctor' => null, 'data_entry' => null] as $role => $actor) {
            $actor ??= $this->makeUser($role, ['linked_hospital_id' => $a->id]);
            $this->assertSame([$ownDonor->id], $this->ids($actor, '/api/donors'), $role);
            $this->assertSame([$ownRecipient->id], $this->ids($actor, '/api/recipients'), $role);
        }
        $this->assertNotContains($otherDonor->id, $this->ids($a, '/api/donors'));
    }

    public function test_unlinked_admin_and_super_admin_get_no_patient_lists(): void
    {
        $hospital = $this->makeUser('hospital');
        $this->makeUser('donor', ['preferred_hospital_id' => $hospital->id]);

        foreach ([$this->makeUser('admin'), $this->makeUser('super_admin')] as $actor) {
            $this->assertSame([], $this->ids($actor, '/api/donors'));
        }
    }

    public function test_super_admin_reads_hospitals_but_not_patient_records(): void
    {
        $super    = $this->makeUser('super_admin');
        $hospital = $this->makeUser('hospital');
        $donor    = $this->makeUser('donor', ['preferred_hospital_id' => $hospital->id]);

        $this->actingAs($super, 'sanctum')->getJson("/api/users/{$hospital->id}")->assertOk();
        $this->actingAs($super, 'sanctum')->getJson("/api/users/{$donor->id}")->assertStatus(403);
        $this->assertNotContains($donor->id, $this->ids($super, '/api/users?role=donor'));
    }

    public function test_auditor_reads_only_its_own_hospitals_records(): void
    {
        $a = $this->makeUser('hospital');
        $b = $this->makeUser('hospital');
        $auditor = $this->makeUser('auditor', ['linked_hospital_id' => $a->id]);
        $own   = $this->makeUser('donor', ['preferred_hospital_id' => $a->id]);
        $other = $this->makeUser('donor', ['preferred_hospital_id' => $b->id]);

        $this->actingAs($auditor, 'sanctum')->getJson("/api/users/{$own->id}")->assertOk();
        $this->actingAs($auditor, 'sanctum')->getJson("/api/users/{$other->id}")->assertStatus(403);
    }

    public function test_a_patient_is_found_by_unique_id_even_when_none_was_stored(): void
    {
        $hospital = $this->makeUser('hospital');
        $stored   = $this->makeUser('donor', ['preferred_hospital_id' => $hospital->id, 'unique_id' => 'DON-2031-0001']);
        $early    = $this->makeUser('donor', ['preferred_hospital_id' => $hospital->id]);
        $foreign  = $this->makeUser('donor', ['preferred_hospital_id' => $this->makeUser('hospital')->id, 'unique_id' => 'DON-2031-0002']);
        $code     = sprintf('DON-2026-%04d', $early->id);

        $codes = collect($this->actingAs($hospital, 'sanctum')->getJson('/api/donors')->assertOk()->json('data'))->pluck('uniqueId', 'id');
        $this->assertSame('DON-2031-0001', $codes[$stored->id]);
        $this->assertSame($code, $codes[$early->id]);

        $this->assertSame([$stored->id], $this->ids($hospital, '/api/users?search=DON-2031'));
        $this->assertSame([$early->id], $this->ids($hospital, "/api/users?search={$code}"));
        $this->assertNotContains($foreign->id, $this->ids($hospital, '/api/users?search=DON-2031-0002'));
    }
}

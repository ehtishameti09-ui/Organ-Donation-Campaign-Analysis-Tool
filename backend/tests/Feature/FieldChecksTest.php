<?php

namespace Tests\Feature;

use App\Models\HospitalProfile;
use App\Models\User;
use App\Rules\HospitalNumber;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;
use App\Rules\ValidCnic;
use App\Rules\ValidPhone;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * What each kind of field accepts. The same list is checked against the form
 * code by tests/fields.mjs, so the two sides cannot drift apart.
 */
class FieldChecksTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, array $attrs = []): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $u = User::create($attrs + [
            'name' => 'Test Person', 'email' => $role.fake()->unique()->randomNumber(6).'@test.local', 'password' => 'Password@123',
            'role' => $role, 'status' => 'approved', 'email_verified_at' => now(), 'registration_complete' => true,
        ]);
        $u->syncRoles([$role]);

        return $u;
    }

    public function test_each_kind_of_field_accepts_and_refuses_the_right_values(): void
    {
        $rules = [
            'name' => new PersonName, 'phone' => new ValidPhone, 'cnic' => new ValidCnic, 'hospitalNumber' => new HospitalNumber,
            'label' => MeaningfulText::label(), 'text' => MeaningfulText::freeText(),
        ];
        $cases = json_decode(file_get_contents(base_path('../tests/field-cases.json')), true);
        $this->assertSame(array_keys($rules), array_keys($cases));

        foreach ($cases as $kind => $lists) {
            foreach ($lists['good'] as $v) $this->assertTrue(Validator::make(['f' => $v], ['f' => $rules[$kind]])->passes(), "{$kind} should accept: {$v}");
            foreach ($lists['bad'] as $v) $this->assertFalse(Validator::make(['f' => $v], ['f' => $rules[$kind]])->passes(), "{$kind} should refuse: {$v}");
        }
    }

    public function test_an_admin_request_refuses_letters_as_a_phone_and_numbers_as_a_job_title(): void
    {
        $h = $this->user('hospital');
        $ok = ['requested_admin_name' => 'Sara Malik', 'requested_admin_email' => 'sara.malik@gmail.com', 'requested_admin_designation' => 'Transplant Coordinator',
            'requested_admin_phone' => '0300-1234567', 'justification' => 'Our transplant unit has grown and needs a second administrator.'];
        $this->actingAs($h, 'sanctum');

        $this->postJson('/api/admin-requests', ['requested_admin_designation' => '45233212314234', 'requested_admin_phone' => 'dfsdgsdfgdfsg', 'requested_admin_email' => 'a@b'] + $ok)
            ->assertStatus(422)->assertJsonValidationErrors(['requested_admin_designation', 'requested_admin_phone', 'requested_admin_email']);
        $this->postJson('/api/admin-requests', $ok)->assertSuccessful();
    }

    public function test_a_new_employee_needs_a_real_phone_number(): void
    {
        $h = $this->user('hospital');
        $new = ['name' => 'Sana Malik', 'email' => 'sana.malik@gmail.com', 'password' => 'Str0ng!Passw0rd#', 'role' => 'doctor'];

        $this->actingAs($h, 'sanctum')->postJson('/api/users/create-employee', $new + ['phone' => 'call me'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->actingAs($h, 'sanctum')->postJson('/api/users/create-employee', $new + ['phone' => '0300-1234567'])->assertSuccessful();
    }

    public function test_hospital_numbers_follow_one_format_and_old_ones_can_still_be_saved(): void
    {
        $h = $this->user('hospital');
        HospitalProfile::create(['user_id' => $h->id, 'hospital_name' => 'Old Hospital', 'registration_number' => 'OLD-7', 'license_number' => 'OLD-8', 'approved_at' => now()]);
        $this->actingAs($h, 'sanctum');

        $this->patchJson("/api/users/{$h->id}", ['registrationNumber' => 'OLD-7', 'licenseNumber' => 'OLD-8', 'hospitalAddress' => 'Mall Road, Rawalpindi'])->assertOk();
        $this->patchJson("/api/users/{$h->id}", ['registrationNumber' => '12345678'])->assertStatus(422)->assertJsonValidationErrors('registrationNumber');
        $this->patchJson("/api/users/{$h->id}", ['registrationNumber' => 'PMDC-OLD-2026-7'])->assertOk();
    }
}

<?php

namespace Tests\Feature;

use App\Models\AdminRequest;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * A hospital asks for an admin account; the super admin decides. The request
 * carries enough about the person for the decision to mean something.
 */
class AdminRequestsTest extends TestCase
{
    use RefreshDatabase;

    private User $hospital;
    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Cache::flush();
        $this->hospital = $this->makeUser('hospital', ['name' => 'Shifa International Hospital', 'email' => 'info@shifa.com.pk']);
        $this->super = $this->makeUser('super_admin', ['email' => 'root@odcat.com']);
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

    private function body(array $overrides = []): array
    {
        return array_merge([
            'requested_admin_name'        => 'Sara Malik',
            'requested_admin_email'       => 'sara.malik@shifa.com.pk',
            'requested_admin_designation' => 'Transplant Coordinator',
            'requested_admin_phone'       => '0300-1234567',
            'justification'               => 'Our transplant unit has doubled and needs a second administrator for case review.',
        ], $overrides);
    }

    public function test_a_request_is_saved_with_the_person_details(): void
    {
        // Any valid email is accepted; it is stored in lower case.
        $this->actingAs($this->hospital)->postJson('/api/admin-requests', $this->body(['requested_admin_email' => 'Sara.Malik@Gmail.com']))
            ->assertCreated()
            ->assertJsonPath('data.requested_admin_email', 'sara.malik@gmail.com')
            ->assertJsonPath('data.requested_admin_designation', 'Transplant Coordinator')
            ->assertJsonPath('data.requested_admin_phone', '0300-1234567');

        // The same person cannot be requested twice while a request is active.
        $this->actingAs($this->hospital)->postJson('/api/admin-requests', $this->body(['requested_admin_email' => 'sara.malik@gmail.com']))
            ->assertStatus(422);
        $this->assertSame(1, AdminRequest::count());
    }

    public function test_job_title_phone_and_reason_are_required(): void
    {
        $this->actingAs($this->hospital)->postJson('/api/admin-requests', $this->body([
            'requested_admin_designation' => '', 'requested_admin_phone' => '12', 'justification' => 'need one',
        ]))->assertStatus(422)->assertJsonValidationErrors(['requested_admin_designation', 'requested_admin_phone', 'justification']);
    }

    public function test_the_super_admin_sees_what_they_need_to_decide(): void
    {
        // The hospital already has one active admin and one banned one.
        $this->makeUser('admin', ['linked_hospital_id' => $this->hospital->id]);
        $this->makeUser('admin', ['linked_hospital_id' => $this->hospital->id, 'banned' => true]);
        $this->actingAs($this->hospital)->postJson('/api/admin-requests', $this->body())->assertCreated();
        $this->actingAs($this->hospital)->postJson('/api/admin-requests', $this->body([
            'requested_admin_name' => 'Ali Raza', 'requested_admin_email' => 'ali.raza@gmail.com',
        ]))->assertCreated();

        $rows = collect($this->actingAs($this->super)->getJson('/api/admin-requests')->assertOk()->json('data'))->keyBy('requested_admin_email');
        $this->assertSame(1, $rows['sara.malik@shifa.com.pk']['hospital_admin_count']);
        $this->assertSame('0300-1234567', $rows['sara.malik@shifa.com.pk']['requested_admin_phone']);
        $this->assertSame('Transplant Coordinator', $rows['sara.malik@shifa.com.pk']['requested_admin_designation']);

        // A rejection needs a reason.
        $other = AdminRequest::where('requested_admin_email', 'ali.raza@gmail.com')->first();
        $this->actingAs($this->super)->postJson("/api/admin-requests/{$other->id}/reject", ['review_notes' => ''])
            ->assertStatus(422);
        $this->actingAs($this->super)->postJson("/api/admin-requests/{$other->id}/reject", ['review_notes' => 'The hospital already has enough admins for now.'])
            ->assertOk();
        $this->assertFalse(User::where('email', 'ali.raza@gmail.com')->exists());

        // The good one is approved and the admin is linked to the hospital.
        $good = AdminRequest::where('requested_admin_email', 'sara.malik@shifa.com.pk')->first();
        $this->actingAs($this->super)->postJson("/api/admin-requests/{$good->id}/approve", ['password' => 'Welcome@2026!'])
            ->assertOk();
        $this->assertSame($this->hospital->id, (int) User::where('email', 'sara.malik@shifa.com.pk')->value('linked_hospital_id'));
    }

    public function test_only_the_super_admin_decides(): void
    {
        $this->actingAs($this->hospital)->postJson('/api/admin-requests', $this->body())->assertCreated();
        $id = AdminRequest::first()->id;
        $this->actingAs($this->hospital)->postJson("/api/admin-requests/{$id}/approve", ['password' => 'Welcome@2026!'])->assertStatus(403);
        $admin = $this->makeUser('admin', ['linked_hospital_id' => $this->hospital->id]);
        $this->actingAs($admin)->postJson("/api/admin-requests/{$id}/approve", ['password' => 'Welcome@2026!'])->assertStatus(403);
        $this->assertSame('pending', AdminRequest::find($id)->status);
    }
}

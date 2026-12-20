<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Hardening checks: internal error text never reaches the client, security
 * headers are on every API response, the session-less account-restore endpoint
 * cannot be used to guess passwords, and sign-in tokens expire.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_server_errors_hide_internal_details_outside_debug(): void
    {
        config(['app.debug' => false]);
        Route::get('/api/_boom', fn () => throw new \RuntimeException('SQLSTATE[HY000] host db.internal secret'));

        $res = $this->getJson('/api/_boom')->assertStatus(500);
        $this->assertSame('Server error.', $res->json('message'));
        $this->assertStringNotContainsString('SQLSTATE', $res->getContent());
    }

    public function test_intentional_client_errors_keep_their_message(): void
    {
        config(['app.debug' => false]);
        Route::get('/api/_nope', fn () => abort(409, 'Already booked.'));

        $this->getJson('/api/_nope')->assertStatus(409)->assertJson(['message' => 'Already booked.']);
    }

    public function test_api_responses_carry_security_headers(): void
    {
        $res = $this->getJson('/api/health');
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $res->assertHeader('X-Frame-Options', 'DENY');
        $res->assertHeader('Content-Security-Policy');
        $res->assertHeaderMissing('X-Powered-By');
    }

    public function test_public_account_restore_is_rate_limited(): void
    {
        $payload = ['email' => 'nobody@test.local', 'password' => 'wrong-password'];
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotSame(429, $this->postJson('/api/users/restore-self-public', $payload)->status());
        }
        $this->postJson('/api/users/restore-self-public', $payload)->assertStatus(429);
    }

    public function test_sign_in_tokens_expire(): void
    {
        $this->assertSame(480, config('sanctum.expiration'));

        $user = User::create([
            'name' => 'Token Holder', 'email' => 'token@test.local', 'password' => 'Password@123',
            'role' => 'donor', 'status' => 'approved', 'email_verified_at' => now(), 'registration_complete' => true,
        ]);
        $token = $user->createToken('t');
        $token->accessToken->forceFill(['created_at' => now()->subHours(9)])->save();

        $this->withHeader('Authorization', 'Bearer '.$token->plainTextToken)
            ->getJson('/api/me')->assertStatus(401);
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use App\Mail\PasswordResetLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PasswordResetFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_returns_the_same_response_for_existing_and_unknown_accounts(): void
    {
        Mail::fake();
        $user = $this->account();

        $existing = $this->postJson('/api/forgot-password', ['identifier' => $user->username])->assertOk();
        $unknown = $this->postJson('/api/forgot-password', ['identifier' => 'unknown-account'])->assertOk();

        $this->assertSame($existing->json(), $unknown->json());
        $this->assertSame('If an active account matches that information, a password reset link will be sent.', $existing->json('message'));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        Mail::assertSent(PasswordResetLink::class, fn ($mail) => $mail->hasTo($user->email) && str_contains($mail->resetUrl, '/reset-password?token='));
    }

    public function test_forgot_password_throttles_requests_per_account(): void
    {
        Mail::fake();
        $user = $this->account();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/forgot-password', ['identifier' => $user->email])->assertOk();
        }

        $this->postJson('/api/forgot-password', ['identifier' => $user->username])->assertTooManyRequests();
    }

    public function test_forgot_password_throttles_requests_per_ip(): void
    {
        Mail::fake();
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $user = $this->account([
                'username' => 'tenant'.$attempt,
                'email' => 'tenant'.$attempt.'@example.test',
            ]);
            $this->postJson('/api/forgot-password', ['identifier' => $user->email])->assertOk();
        }

        $this->postJson('/api/forgot-password', ['identifier' => 'another-account'])->assertTooManyRequests();
    }

    public function test_new_forgot_password_request_replaces_the_previous_token(): void
    {
        Mail::fake();
        $user = $this->account();
        $this->token($user, 'previous-secret-token');
        $previousHash = $this->app['db']->table('password_reset_tokens')->where('email', $user->email)->value('token');

        $this->postJson('/api/forgot-password', ['identifier' => $user->email])->assertOk();

        $newHash = $this->app['db']->table('password_reset_tokens')->where('email', $user->email)->value('token');
        $this->assertNotSame($previousHash, $newHash);
        $this->assertFalse(Hash::check('previous-secret-token', $newHash));
    }

    public function test_deactivated_accounts_do_not_receive_reset_tokens_or_mail(): void
    {
        Mail::fake();
        $user = $this->account(['status' => 'deactivated']);

        $this->postJson('/api/forgot-password', ['identifier' => $user->email])->assertOk();

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        Mail::assertNothingOutgoing();
    }

    public function test_reset_token_is_hashed_expires_and_can_only_be_used_once(): void
    {
        $user = $this->account();
        $token = Str::random(64);
        $this->token($user, $token);

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email, 'token' => $token]);
        $this->postJson('/api/reset-password', $this->resetData($user, $token))->assertOk();
        $this->assertTrue(Hash::check('new-secure-password-456', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->postJson('/api/reset-password', $this->resetData($user, $token))
            ->assertUnprocessable()->assertJsonValidationErrors('token');
    }

    public function test_expired_reset_token_returns_a_clear_error(): void
    {
        $user = $this->account();
        $token = Str::random(64);
        $this->token($user, $token, now()->subMinutes(61));

        $this->postJson('/api/reset-password', $this->resetData($user, $token))
            ->assertUnprocessable()->assertJsonPath('errors.token.0', 'This password reset link is invalid or has expired. Request a new one.');
    }

    public function test_reset_enforces_password_length_and_confirmation(): void
    {
        $user = $this->account();
        $token = Str::random(64);
        $this->token($user, $token);

        $this->postJson('/api/reset-password', [
            'email' => $user->email, 'token' => $token,
            'password' => 'short', 'password_confirmation' => 'different',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->assertTrue(Hash::check('secure-password-123', $user->fresh()->password));
    }

    public function test_all_account_roles_can_reset_password(): void
    {
        foreach (['administrator', 'landlord', 'tenant'] as $role) {
            $user = $this->account([
                'role' => $role,
                'username' => $role,
                'email' => $role.'@example.test',
            ]);
            $token = Str::random(64);
            $this->token($user, $token);

            $this->postJson('/api/reset-password', $this->resetData($user, $token))->assertOk();
            $this->assertTrue(Hash::check('new-secure-password-456', $user->fresh()->password));
        }
    }

    public function test_reset_revokes_remember_token_and_database_sessions_and_clears_forced_change(): void
    {
        $user = $this->account(['must_change_password' => true, 'remember_token' => Str::random(60)]);
        $oldRememberToken = $user->remember_token;
        $this->app['db']->table('sessions')->insert([
            'id' => 'other-device-session', 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => 'test', 'last_activity' => now()->timestamp,
        ]);
        $token = Str::random(64);
        $this->token($user, $token);

        $this->postJson('/api/reset-password', $this->resetData($user, $token))->assertOk();

        $this->assertNotSame($oldRememberToken, $user->fresh()->remember_token);
        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'account.password_reset', 'record_id' => (string) $user->id]);
    }

    private function account(array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => 'Test Tenant',
            'username' => 'testtenant',
            'email' => 'testtenant@example.test',
            'password' => 'secure-password-123',
            'role' => 'tenant',
            'status' => 'active',
        ], $overrides));
    }

    private function token(User $user, string $token, $createdAt = null): void
    {
        $this->app['db']->table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => Hash::make($token), 'created_at' => $createdAt ?? now()]
        );
    }

    private function resetData(User $user, string $token): array
    {
        return [
            'email' => $user->email,
            'token' => $token,
            'password' => 'new-secure-password-456',
            'password_confirmation' => 'new-secure-password-456',
        ];
    }
}

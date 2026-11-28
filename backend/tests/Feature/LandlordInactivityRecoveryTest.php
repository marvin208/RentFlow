<?php

namespace Tests\Feature;

use App\Mail\LandlordReactivationLink;
use App\Models\ActivityLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LandlordInactivityRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_request_is_generic_and_only_sends_to_inactivity_deactivated_landlords(): void
    {
        Mail::fake();
        $eligible = $this->landlord('eligible-owner', [
            'status' => 'deactivated',
            'landlord_deactivated_for_inactivity' => true,
        ]);
        $manual = $this->landlord('manual-owner', ['status' => 'deactivated']);

        $eligibleResponse = $this->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => $eligible->username])->assertOk();
        $unknownResponse = $this->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => 'unknown-owner'])->assertOk();
        $manualResponse = $this->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => $manual->email])->assertOk();

        $this->assertSame($eligibleResponse->json(), $unknownResponse->json());
        $this->assertSame($eligibleResponse->json(), $manualResponse->json());
        $this->assertDatabaseHas('landlord_recovery_tokens', ['user_id' => $eligible->id]);
        $this->assertDatabaseMissing('landlord_recovery_tokens', ['user_id' => $manual->id]);
        Mail::assertSentTimes(LandlordReactivationLink::class, 1);
    }

    public function test_recovery_token_is_hashed_single_use_and_reactivates_the_account(): void
    {
        Mail::fake();
        $landlord = $this->landlord('recover-owner', [
            'status' => 'deactivated',
            'landlord_deactivated_for_inactivity' => true,
            'landlord_inactivity_warning_at' => now()->subDays(31),
            'landlord_inactivity_deactivate_at' => now()->subDay(),
        ]);
        $this->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => $landlord->email])->assertOk();

        $plainToken = '';
        Mail::assertSent(LandlordReactivationLink::class, function (LandlordReactivationLink $mail) use (&$plainToken, $landlord) {
            parse_str((string) parse_url($mail->reactivationUrl, PHP_URL_QUERY), $query);
            $plainToken = $query['token'] ?? '';

            return $mail->hasTo($landlord->email) && $mail->expiresInHours === 24;
        });
        $storedHash = DB::table('landlord_recovery_tokens')->where('user_id', $landlord->id)->value('token_hash');
        $this->assertNotSame('', $plainToken);
        $this->assertNotSame($plainToken, $storedHash);
        $this->assertTrue(Hash::check($plainToken, $storedHash));

        $this->postJson('/api/landlord-inactivity/recover', ['email' => $landlord->email, 'token' => $plainToken])
            ->assertOk()->assertJsonPath('message', 'Your account has been reactivated. You can now sign in.');
        $this->assertSame('active', $landlord->fresh()->status);
        $this->assertFalse($landlord->fresh()->landlord_deactivated_for_inactivity);
        $this->assertNull($landlord->fresh()->landlord_inactivity_warning_at);
        $this->assertNotNull($landlord->fresh()->landlord_inactivity_recovered_at);
        $this->assertDatabaseMissing('landlord_recovery_tokens', ['user_id' => $landlord->id]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'landlord.inactivity_recovered',
            'actor_user_id' => $landlord->id,
            'record_id' => (string) $landlord->id,
        ]);

        $this->postJson('/api/landlord-inactivity/recover', ['email' => $landlord->email, 'token' => $plainToken])
            ->assertUnprocessable()->assertJsonValidationErrors('token');
    }

    public function test_expired_recovery_token_is_rejected(): void
    {
        Mail::fake();
        $landlord = $this->landlord('expired-owner', [
            'status' => 'deactivated',
            'landlord_deactivated_for_inactivity' => true,
        ]);
        $this->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => $landlord->email])->assertOk();
        DB::table('landlord_recovery_tokens')->where('user_id', $landlord->id)->update(['expires_at' => now()->subSecond()]);

        $plainToken = '';
        Mail::assertSent(LandlordReactivationLink::class, function (LandlordReactivationLink $mail) use (&$plainToken) {
            parse_str((string) parse_url($mail->reactivationUrl, PHP_URL_QUERY), $query);
            $plainToken = $query['token'] ?? '';
            return $plainToken !== '';
        });
        $this->postJson('/api/landlord-inactivity/recover', ['email' => $landlord->email, 'token' => $plainToken])
            ->assertUnprocessable()
            ->assertJsonPath('errors.token.0', 'This reactivation link is invalid, expired, or no longer available. Request a new one.');
        $this->assertSame('deactivated', $landlord->fresh()->status);
    }

    public function test_recovery_requests_are_throttled_per_account(): void
    {
        Mail::fake();
        RateLimiter::clear('landlord-recovery:account:'.hash('sha256', 'throttle-owner@example.test'));
        $landlord = $this->landlord('throttle-owner', ['email' => 'throttle-owner@example.test', 'status' => 'deactivated', 'landlord_deactivated_for_inactivity' => true]);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => $landlord->email])->assertOk();
        }

        $this->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => $landlord->username])->assertTooManyRequests();
    }

    public function test_recovery_requests_are_throttled_per_ip(): void
    {
        RateLimiter::clear('landlord-recovery:ip:'.hash('sha256', '192.0.2.10'));
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
                ->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => 'unknown-ip-'.$attempt])
                ->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => 'another-unknown'])
            ->assertTooManyRequests();
    }

    public function test_manually_deactivated_landlord_cannot_self_recover_or_see_the_reactivation_link_reason(): void
    {
        Mail::fake();
        $landlord = $this->landlord('manual-login-owner', ['status' => 'deactivated']);

        $this->postJson('/api/landlord-inactivity/recovery-request', ['identifier' => $landlord->email])->assertOk();
        $this->postJson('/api/auth/login', ['identifier' => $landlord->email, 'password' => 'secure-password-123'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.identifier.0', 'Incorrect username or password.');
        $this->assertDatabaseMissing('landlord_recovery_tokens', ['user_id' => $landlord->id]);
        Mail::assertNothingOutgoing();
    }

    public function test_administrator_reactivation_revokes_outstanding_recovery_tokens_and_manual_deactivation_stays_ineligible(): void
    {
        Mail::fake();
        $admin = $this->account('administrator', 'token-revoke-admin');
        $landlord = $this->landlord('token-revoke-owner', [
            'status' => 'deactivated',
            'landlord_deactivated_for_inactivity' => true,
        ]);
        $oldToken = 'previous-inactivity-recovery-token';
        DB::table('landlord_recovery_tokens')->insert([
            'user_id' => $landlord->id,
            'token_hash' => Hash::make($oldToken),
            'expires_at' => now()->addHours(24),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)->patchJson('/api/admin/users/'.$landlord->id.'/status', ['status' => 'active'])->assertOk();
        $this->assertDatabaseMissing('landlord_recovery_tokens', ['user_id' => $landlord->id]);
        $this->actingAs($admin)->patchJson('/api/admin/users/'.$landlord->id.'/status', ['status' => 'deactivated'])->assertOk();
        $this->assertFalse($landlord->fresh()->landlord_deactivated_for_inactivity);
        $this->postJson('/api/landlord-inactivity/recover', ['email' => $landlord->email, 'token' => $oldToken])
            ->assertUnprocessable()->assertJsonValidationErrors('token');
        Mail::assertNothingOutgoing();
    }

    public function test_admin_can_extend_grace_and_reactivate_while_other_roles_are_forbidden(): void
    {
        $admin = $this->account('administrator', 'inactivity-admin');
        $landlord = $this->landlord('admin-action-owner', [
            'status' => 'inactive_warning',
            'landlord_inactivity_warning_at' => now()->subDays(2),
            'landlord_inactivity_deactivate_at' => now()->addDays(3),
            'landlord_inactivity_warning_sent_at' => now()->subDays(2),
        ]);
        $oldDate = $landlord->landlord_inactivity_deactivate_at->toDateTimeString();

        $this->actingAs($admin)->postJson('/api/admin/landlord-inactivity/'.$landlord->id.'/extend', ['days' => 6])->assertOk();
        $this->assertTrue($landlord->fresh()->landlord_inactivity_deactivate_at->greaterThan(CarbonImmutable::parse($oldDate)->addDays(5)));
        $this->actingAs($admin)->postJson('/api/admin/landlord-inactivity/'.$landlord->id.'/reactivate')->assertOk();
        $this->assertSame('active', $landlord->fresh()->status);
        $this->assertDatabaseHas('activity_logs', ['actor_user_id' => $admin->id, 'action' => 'admin.landlord_inactivity_grace_extended']);
        $this->assertDatabaseHas('activity_logs', ['actor_user_id' => $admin->id, 'action' => 'admin.landlord_inactivity_reactivated']);

        foreach (['landlord', 'tenant'] as $role) {
            $user = $this->account($role, 'forbidden-'.$role);
            $this->actingAs($user)->postJson('/api/admin/landlord-inactivity/'.$landlord->id.'/extend', ['days' => 6])->assertForbidden();
            $this->actingAs($user)->postJson('/api/admin/landlord-inactivity/'.$landlord->id.'/reactivate')->assertForbidden();
        }
    }

    public function test_admin_inactive_landlord_view_includes_stages_but_excludes_manual_deactivation(): void
    {
        $admin = $this->account('administrator', 'inactivity-list-admin');
        $warning = $this->landlord('listed-warning', [
            'status' => 'inactive_warning',
            'landlord_inactivity_warning_at' => now()->startOfDay(),
            'landlord_inactivity_deactivate_at' => now()->addDays(30),
        ]);
        $deactivated = $this->landlord('listed-deactivated', [
            'status' => 'deactivated',
            'landlord_deactivated_for_inactivity' => true,
            'landlord_inactivity_warning_at' => now()->subDays(31),
            'landlord_inactivity_deactivate_at' => now()->subDay(),
        ]);
        $this->landlord('listed-manual', ['status' => 'deactivated']);
        $this->landlord('listed-recovered', [
            'landlord_inactivity_recovered_at' => now(),
        ]);

        $response = $this->actingAs($admin)->getJson('/api/admin/users?role=landlord&status=inactivity')->assertOk();
        $this->assertSame(3, $response->json('total'));
        $this->assertContains($warning->id, array_column($response->json('data'), 'id'));
        $this->assertContains($deactivated->id, array_column($response->json('data'), 'id'));
        $this->assertSame('warned', collect($response->json('data'))->firstWhere('id', $warning->id)['inactivity_status']);
        $this->assertSame('deactivated', collect($response->json('data'))->firstWhere('id', $deactivated->id)['inactivity_status']);
        $this->assertSame('recovered', collect($response->json('data'))->firstWhere('inactivity_status', 'recovered')['inactivity_status']);
    }

    public function test_landlord_deactivation_preserves_tenant_rental_data_and_dashboard_discloses_inactive_status(): void
    {
        config(['app.landlord_inactivity_deactivation_enabled' => true]);
        Mail::fake();
        $landlord = $this->landlord('tenant-owner', [
            'status' => 'inactive_warning',
            'landlord_inactivity_warning_at' => now()->subDays(31),
            'landlord_inactivity_deactivate_at' => now()->subDay(),
            'landlord_inactivity_warning_sent_at' => now()->subDays(31),
        ]);
        $tenant = $this->account('tenant', 'intact-tenant');
        $room = \App\Models\Room::create([
            'landlord_id' => $landlord->id,
            'room_number' => 'INTACT-1',
            'room_type' => 'single',
            'monthly_rent' => 8000,
            'status' => 'occupied',
        ]);
        $rental = \App\Models\Rental::create([
            'landlord_id' => $landlord->id,
            'room_id' => $room->id,
            'tenant_user_id' => $tenant->id,
            'tenant_full_name' => $tenant->name,
            'tenant_gender' => 'Female',
            'tenant_contact_number' => '09170000000',
            'tenant_address' => 'Manila',
            'emergency_contact_name' => 'Contact',
            'emergency_contact_number' => '09171111111',
            'monthly_rent' => 8000,
            'advance_required' => 0,
            'security_deposit_required' => 0,
            'rent_due_day' => 1,
            'planned_move_in_date' => '2026-01-01',
            'actual_move_in_date' => '2026-01-01',
            'status' => 'active',
            'created_by' => $landlord->id,
        ]);
        $before = [$rental->tenant_user_id, $rental->status, $tenant->email, $tenant->status];

        $this->artisan('rentflow:landlords:update-inactivity')->assertExitCode(0);

        $this->assertSame('deactivated', $landlord->fresh()->status);
        $this->assertSame($before, [
            $rental->fresh()->tenant_user_id,
            $rental->fresh()->status,
            $tenant->fresh()->email,
            $tenant->fresh()->status,
        ]);
        $this->actingAs($tenant)->getJson('/api/tenant/dashboard')->assertOk()
            ->assertJsonPath('rentals.0.landlord.status', 'deactivated')
            ->assertJsonMissingPath('rentals.0.payments');
    }

    private function landlord(string $username, array $overrides = []): User
    {
        return $this->account('landlord', $username, $overrides);
    }

    private function account(string $role, string $username, array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => $username,
            'username' => $username,
            'email' => $username.'@example.test',
            'password' => 'secure-password-123',
            'role' => $role,
            'status' => 'active',
        ], $overrides));
    }
}

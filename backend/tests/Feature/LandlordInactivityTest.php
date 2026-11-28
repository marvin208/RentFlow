<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LandlordInactivity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LandlordInactivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_date_is_used_until_first_successful_login_and_dates_have_exact_boundaries(): void
    {
        $landlord = $this->landlord('new-owner');
        $landlord->created_at = CarbonImmutable::parse('2026-01-01 10:00:00', 'Asia/Manila');
        $landlord->save();
        $service = app(LandlordInactivity::class);

        $this->assertSame('active', $service->evaluate($landlord, CarbonImmutable::parse('2026-12-31', 'Asia/Manila'))['status']);
        $this->assertSame('inactive_warning', $service->evaluate($landlord, CarbonImmutable::parse('2027-01-01', 'Asia/Manila'))['status']);
        $this->assertSame('inactive_warning', $service->evaluate($landlord, CarbonImmutable::parse('2027-01-30', 'Asia/Manila'))['status']);
        $this->assertSame('deactivated', $service->evaluate($landlord, CarbonImmutable::parse('2027-01-31', 'Asia/Manila'))['status']);
    }

    public function test_daily_status_job_warns_once_and_never_reactivates_a_deactivated_account(): void
    {
        config(['app.landlord_inactivity_deactivation_enabled' => true]);
        Mail::fake();
        Notification::fake();
        $landlord = $this->landlord('warning-owner');
        $landlord->created_at = CarbonImmutable::parse('2026-01-01', 'Asia/Manila');
        $landlord->save();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 09:00:00', 'Asia/Manila'));

        $this->artisan('rentflow:landlords:update-inactivity')->assertExitCode(0);
        $landlord->refresh();
        $this->assertSame('inactive_warning', $landlord->status);
        Notification::assertSentToTimes($landlord, \App\Notifications\RentFlowNotification::class, 1);
        Mail::assertSentTimes(\App\Mail\LandlordInactivityWarning::class, 1);
        Mail::assertSent(\App\Mail\LandlordInactivityWarning::class, fn ($mail) => $mail->warningDate === '01/01/2027' && $mail->deactivationDate === '01/31/2027');
        $this->assertSame('2027-01-31', $landlord->fresh()->landlord_inactivity_deactivate_at->toDateString());

        $this->artisan('rentflow:landlords:update-inactivity')->assertExitCode(0);
        Notification::assertSentToTimes($landlord, \App\Notifications\RentFlowNotification::class, 1);
        Mail::assertSentTimes(\App\Mail\LandlordInactivityWarning::class, 1);

        $this->travelTo(CarbonImmutable::parse('2027-01-31 09:00:00', 'Asia/Manila'));
        $this->artisan('rentflow:landlords:update-inactivity')->assertExitCode(0);
        $this->assertSame('deactivated', $landlord->fresh()->status);
        $this->assertTrue($landlord->fresh()->landlord_deactivated_for_inactivity);
        $this->assertDatabaseHas('activity_logs', ['action' => 'landlord.inactivity_deactivated', 'record_id' => (string) $landlord->id]);
        $landlord->forceFill(['last_login_at' => now()->subDay()])->save();
        $this->artisan('rentflow:landlords:update-inactivity')->assertExitCode(0);
        $this->assertSame('deactivated', $landlord->fresh()->status);
    }

    public function test_job_keeps_accounts_in_warning_until_reactivation_is_available(): void
    {
        config(['app.landlord_inactivity_deactivation_enabled' => false]);
        $landlord = $this->landlord('locked-out-owner');
        $landlord->created_at = CarbonImmutable::parse('2025-01-01', 'Asia/Manila');
        $landlord->save();
        $this->travelTo(CarbonImmutable::parse('2026-02-01 09:00:00', 'Asia/Manila'));

        $this->artisan('rentflow:landlords:update-inactivity')->assertExitCode(0);
        $this->assertSame('inactive_warning', $landlord->fresh()->status);
    }

    public function test_successful_warning_login_resets_inactivity_but_failed_login_does_not(): void
    {
        $landlord = $this->landlord('returning-owner', 'inactive_warning');
        $landlord->last_login_at = now()->subYear();
        $landlord->save();
        $oldLogin = $landlord->last_login_at->toDateTimeString();

        $this->postJson('/api/auth/login', ['identifier' => $landlord->username, 'password' => 'wrong-password'])->assertUnprocessable();
        $this->assertSame($oldLogin, $landlord->fresh()->last_login_at->toDateTimeString());

        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', ['identifier' => $landlord->username, 'password' => 'secure-password-123'])->assertOk();
        $this->assertSame('active', $landlord->fresh()->status);
        $this->assertTrue($landlord->fresh()->last_login_at->greaterThan(now()->subMinute()));
        $this->assertNull($landlord->fresh()->landlord_inactivity_warning_at);
        $this->assertNotNull($landlord->fresh()->last_activity_at);
    }

    public function test_any_authenticated_landlord_action_cancels_the_warning_and_grace_period(): void
    {
        $landlord = $this->landlord('active-owner', 'inactive_warning');
        $landlord->forceFill([
            'landlord_inactivity_warning_at' => now()->subDays(3),
            'landlord_inactivity_deactivate_at' => now()->addDays(27),
            'landlord_inactivity_warning_sent_at' => now()->subDays(3),
        ])->save();

        $this->actingAs($landlord)->getJson('/api/auth/me')->assertOk();

        $this->assertSame('active', $landlord->fresh()->status);
        $this->assertNull($landlord->fresh()->landlord_inactivity_warning_at);
        $this->assertNull($landlord->fresh()->landlord_inactivity_deactivate_at);
        $this->assertNotNull($landlord->fresh()->landlord_inactivity_recovered_at);
    }

    public function test_warning_is_sent_again_only_after_a_new_inactivity_period_begins(): void
    {
        config(['app.landlord_inactivity_deactivation_enabled' => false]);
        Mail::fake();
        Notification::fake();
        $landlord = $this->landlord('second-warning-owner');
        $landlord->created_at = CarbonImmutable::parse('2026-01-01', 'Asia/Manila');
        $landlord->save();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 09:00:00', 'Asia/Manila'));
        $this->artisan('rentflow:landlords:update-inactivity')->assertExitCode(0);
        Mail::assertSentTimes(\App\Mail\LandlordInactivityWarning::class, 1);

        $this->actingAs($landlord->fresh())->getJson('/api/auth/me')->assertOk();
        $landlord->refresh()->forceFill([
            'last_activity_at' => CarbonImmutable::parse('2026-01-01', 'Asia/Manila'),
        ])->save();
        $this->travelTo(CarbonImmutable::parse('2027-01-02 09:00:00', 'Asia/Manila'));
        $this->artisan('rentflow:landlords:update-inactivity')->assertExitCode(0);

        Mail::assertSentTimes(\App\Mail\LandlordInactivityWarning::class, 2);
    }

    public function test_administrator_simulation_is_read_only_and_role_protected(): void
    {
        $admin = $this->createUser('administrator', 'test-admin');
        $landlord = $this->landlord('simulated-owner');
        $landlord->created_at = CarbonImmutable::parse('2026-01-01', 'Asia/Manila');
        $landlord->save();
        $before = [$landlord->status, $landlord->last_login_at?->toDateTimeString(), $landlord->created_at->toDateTimeString()];

        $this->actingAs($admin)->getJson('/api/admin/landlord-inactivity/simulate?landlord_id='.$landlord->id.'&test_date=2027-01-02')
            ->assertOk()->assertJsonPath('simulated_status', 'inactive_warning');
        $fresh = $landlord->fresh();
        $this->assertSame($before, [$fresh->status, $fresh->last_login_at?->toDateTimeString(), $fresh->created_at->toDateTimeString()]);
        $this->actingAs($landlord)->getJson('/api/admin/landlord-inactivity/simulate')->assertForbidden();
    }

    public function test_test_mode_simulates_each_stage_without_changing_the_account(): void
    {
        $admin = $this->createUser('administrator', 'stage-admin');
        $landlord = $this->landlord('stage-owner');
        $landlord->forceFill(['created_at' => CarbonImmutable::parse('2026-01-01', 'Asia/Manila')])->save();
        $before = [$landlord->status, $landlord->last_activity_at?->toDateTimeString(), $landlord->landlord_inactivity_warning_at];
        $expected = [
            'warning' => ['warned', 'inactive_warning'],
            'grace' => ['grace_period', 'inactive_warning'],
            'deactivation' => ['deactivated', 'deactivated'],
            'recovery' => ['recovered', 'active'],
        ];

        foreach ($expected as $stage => [$stageLabel, $status]) {
            $this->actingAs($admin)->getJson('/api/admin/landlord-inactivity/simulate?landlord_id='.$landlord->id.'&stage='.$stage)
                ->assertOk()->assertJsonPath('simulated', true)
                ->assertJsonPath('simulated_stage', $stageLabel)
                ->assertJsonPath('simulated_status', $status);
        }

        $fresh = $landlord->fresh();
        $this->assertSame($before, [$fresh->status, $fresh->last_activity_at?->toDateTimeString(), $fresh->landlord_inactivity_warning_at]);
    }

    private function landlord(string $username, string $status = 'active'): User
    {
        return $this->createUser('landlord', $username, $status);
    }

    private function createUser(string $role, string $username, string $status = 'active'): User
    {
        return User::create(['name' => $username, 'username' => $username, 'email' => $username.'@gmail.com', 'password' => 'secure-password-123', 'role' => $role, 'status' => $status]);
    }
}

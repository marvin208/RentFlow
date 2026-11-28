<?php

namespace Tests\Feature;

use App\Models\Rental;
use App\Models\Payment;
use App\Models\RentCharge;
use App\Models\Room;
use App\Models\User;
use App\Notifications\RentFlowNotification;
use App\Services\RentFlowSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class RentFlowScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_monthly_charge_generation_preserves_day_31_and_is_idempotent(): void
    {
        $this->travelTo(now()->parse('2025-02-27 09:00:00'));
        [$owner, $rental] = $this->activeRental('2025-01-31', 31);
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2025-01', 'due_date' => '2025-01-31', 'amount' => 9000, 'status' => 'unpaid']);

        Artisan::call('rentflow:schedule:run');
        Artisan::call('rentflow:schedule:run');

        $this->assertDatabaseHas('rent_charges', ['rental_id' => $rental->id, 'billing_month' => '2025-02', 'due_date' => '2025-02-28 00:00:00', 'amount' => '9000.00']);
        $this->assertSame(1, RentCharge::where('rental_id', $rental->id)->where('billing_month', '2025-02')->count());
    }

    public function test_monthly_charge_generation_never_creates_a_charge_due_before_move_in(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-30', 25);

        Artisan::call('rentflow:schedule:run', ['--date' => '2026-12-26']);

        $this->assertDatabaseMissing('rent_charges', ['rental_id' => $rental->id, 'billing_month' => '2026-11']);
        $this->assertDatabaseHas('rent_charges', ['rental_id' => $rental->id, 'billing_month' => '2026-12', 'due_date' => '2026-12-25 00:00:00']);
    }

    public function test_calendar_system_date_saves_and_synchronizes_eligible_reminders_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-01', 30);
        $tenant = $rental->tenant;
        $rental->update(['status' => 'move_in_pending', 'planned_move_in_date' => '2026-11-30', 'actual_move_in_date' => null]);
        $charge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-11', 'due_date' => '2026-11-30', 'amount' => 9000, 'status' => 'unpaid']);

        [$otherOwner, $otherRental] = $this->activeRental('2026-11-01', 30);
        RentCharge::create(['rental_id' => $otherRental->id, 'billing_month' => '2026-11', 'due_date' => '2026-12-15', 'amount' => 9000, 'status' => 'unpaid']);
        $chargesBefore = RentCharge::count();

        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-11-29'])
            ->assertOk()->assertJsonPath('date', '2026-11-29')->assertJsonPath('synced', 1);
        $this->assertSame(1, $tenant->notifications()->count());
        $moveReminder = $tenant->notifications()->where('data->reminder_kind', 'move_in')->firstOrFail();
        $this->assertSame('day_before', $moveReminder->data['reminder_stage']);
        $this->assertStringContainsString('tomorrow', $moveReminder->data['message']);
        $this->assertSame(0, $otherRental->tenant->notifications()->count());
        $this->assertSame($chargesBefore, RentCharge::count());
        $this->assertSame('unpaid', $charge->fresh()->status);
        $this->assertSame('2026-11-30', $rental->fresh()->planned_move_in_date->toDateString());

        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-11-29'])
            ->assertOk()->assertJsonPath('eligible', 1)->assertJsonPath('synced', 0)->assertJsonPath('already_active', 1);
        $this->assertSame(1, $tenant->notifications()->count());

        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-11-30'])
            ->assertOk()->assertJsonPath('synced', 1);
        $moveToday = $tenant->notifications()->where('data->reminder_kind', 'move_in')->where('data->reminder_stage', 'due_today')->firstOrFail();
        $this->assertStringContainsString('today', $moveToday->data['message']);
        $this->assertSame(2, $tenant->notifications()->count());
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-11-30'])
            ->assertOk()->assertJsonPath('eligible', 1)->assertJsonPath('synced', 0)->assertJsonPath('already_active', 1);
        $this->assertSame(2, $tenant->notifications()->count());
        $this->assertSame(0, $otherOwner->notifications()->count());
        $this->assertDatabaseCount('test_reminder_previews', 0);
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonCount(2, 'notifications.data');
        $this->actingAs($otherRental->tenant)->getJson('/api/notifications')->assertOk()->assertJsonCount(0, 'notifications.data');
    }

    public function test_future_calendar_date_generates_real_charge_notifies_tenant_and_reset_removes_only_test_charge(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 10:00:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-01', 25);
        $tenant = $rental->tenant;
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-11', 'due_date' => '2026-11-25', 'amount' => 9000, 'status' => 'unpaid']);
        $this->assertDatabaseMissing('rent_charges', ['rental_id' => $rental->id, 'billing_month' => '2026-12']);

        $response = $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-26'])
            ->assertOk()->assertJsonPath('generated', 1)->assertJsonPath('notified', 1)
            ->assertJsonPath('message', 'Generated 1 rent charges. 1 tenants notified.');
        $charge = RentCharge::where('rental_id', $rental->id)->where('billing_month', '2026-12')->firstOrFail();
        $this->assertSame('2026-12-25', $charge->due_date->toDateString());
        $this->assertSame('unpaid', $charge->status);
        $this->assertTrue((bool) $charge->generated_by_date_test);
        $reminder = $tenant->notifications()->where('data->rent_charge_id', $charge->id)->firstOrFail();
        $this->assertSame('overdue', $reminder->data['reminder_stage']);
        $this->assertSame('/tenant/payments', $reminder->data['url']);
        $tenantNotifications = $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()
            ->assertJsonFragment(['id' => $reminder->id])
            ->assertJsonCount(2, 'active_reminders');
        $decemberReminder = collect($tenantNotifications->json('active_reminders'))->firstWhere('data.rent_charge_id', $charge->id);
        $this->assertSame('overdue', $decemberReminder['data']['reminder_stage']);
        $this->assertSame('/tenant/payments', $decemberReminder['data']['url']);

        $paidTestCharge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2027-01', 'due_date' => '2027-01-25', 'amount' => 9000, 'status' => 'paid', 'generated_by_date_test' => true]);
        $normalCharge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2027-02', 'due_date' => '2027-02-25', 'amount' => 9000, 'status' => 'unpaid', 'generated_by_date_test' => null]);
        $paymentCharge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2027-03', 'due_date' => '2027-03-25', 'amount' => 9000, 'status' => 'unpaid', 'generated_by_date_test' => true]);
        Payment::create([
            'lease_id' => null, 'rental_id' => $rental->id, 'payer_user_id' => $tenant->id,
            'amount' => 100, 'method' => 'cash', 'payment_type' => 'rent', 'rent_charge_id' => $paymentCharge->id,
            'status' => 'pending_verification', 'paid_at' => now(),
        ]);

        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-26'])->assertOk()->assertJsonPath('generated', 0);
        $this->assertSame(1, $tenant->notifications()->where('data->rent_charge_id', $charge->id)->count());
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-11-26'])->assertOk();
        $this->assertDatabaseMissing('rent_charges', ['id' => $charge->id]);
        $this->assertNotEmpty($tenant->notifications()->whereKey($reminder->id)->firstOrFail()->data['superseded_at']);
        $this->assertDatabaseHas('rent_charges', ['id' => $paidTestCharge->id]);
        $this->assertDatabaseHas('rent_charges', ['id' => $normalCharge->id]);
        $this->assertDatabaseHas('rent_charges', ['id' => $paymentCharge->id]);
        $this->assertDatabaseHas('rent_charges', ['rental_id' => $rental->id, 'billing_month' => '2026-11', 'generated_by_date_test' => null]);
    }

    public function test_selected_date_skips_non_active_rentals_inactive_tenants_and_tenant_cannot_save_calendar_date(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'Asia/Manila'));
        [$owner, $inactiveTenantRental] = $this->activeRental('2026-11-01', 25);
        $inactiveTenant = $inactiveTenantRental->tenant;
        $inactiveTenant->update(['status' => 'inactive']);
        [$otherOwner, $inactiveRental] = $this->activeRental('2026-11-01', 25);
        $inactiveRental->update(['status' => 'ended']);

        $this->actingAs($inactiveRental->tenant)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-11-25'])->assertForbidden();
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-11-25'])->assertOk();
        $this->assertSame(0, $inactiveTenant->notifications()->count());
        $this->assertSame(0, $inactiveRental->tenant->notifications()->count());
        $this->assertDatabaseHas('rent_charges', ['rental_id' => $inactiveTenantRental->id, 'billing_month' => '2026-11']);
        $this->assertDatabaseMissing('rent_charges', ['rental_id' => $inactiveRental->id, 'billing_month' => '2026-11']);
    }

    public function test_calendar_hides_planned_move_in_date_after_move_in_is_completed(): void
    {
        [$owner, $rental] = $this->activeRental('2026-11-30', 30);
        $rental->update(['status' => 'move_in_pending', 'actual_move_in_date' => null]);
        $pendingSchedule = $this->actingAs($owner)->getJson('/api/landlord/calendar')->assertOk();
        $this->assertSame('2026-11-30', CarbonImmutable::parse($pendingSchedule->json('move_schedules.0.planned_move_in_date'))->setTimezone('Asia/Manila')->toDateString());

        $rental->update(['status' => 'active', 'actual_move_in_date' => '2026-11-22']);
        $this->actingAs($owner)->getJson('/api/landlord/calendar')->assertOk()->assertJsonPath('move_schedules.0.planned_move_in_date', null);
    }

    public function test_configured_reminder_lead_days_drive_scheduled_and_active_reminders(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-01', 20);
        app(RentFlowSettings::class)->save(['reminder_lead_days' => 2], $owner->id);
        $charge = RentCharge::create([
            'rental_id' => $rental->id,
            'billing_month' => '2026-11',
            'due_date' => '2026-11-20',
            'amount' => 9000,
            'status' => 'unpaid',
        ]);

        Artisan::call('rentflow:schedule:run', ['--date' => '2026-11-18']);
        $notification = $rental->tenant->notifications()->where('data->rent_charge_id', $charge->id)->firstOrFail();
        $this->assertSame('lead_time', $notification->data['reminder_stage']);
        $this->assertStringContainsString('in 2 day(s)', $notification->data['message']);

        $this->actingAs($rental->tenant)->getJson('/api/notifications')
            ->assertOk()->assertJsonPath('active_reminders.0.data.reminder_stage', 'lead_time')
            ->assertJsonPath('active_reminders.0.data.reminder_lead_days', 2);
    }

    public function test_calendar_generates_selected_month_bill_and_projects_the_following_due_date(): void
    {
        $this->travelTo(now()->parse('2026-11-22 10:00:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-30', 30);
        $rental->update(['actual_move_in_date' => '2026-11-22', 'tenant_full_name' => 'Reyn Gumahin']);
        $rental->tenant->update(['name' => 'Reyn Gumahin']);
        $rental->update(['monthly_rent' => 2000]);
        $rental->room->update(['room_number' => 'RM01']);
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-11', 'due_date' => '2026-11-30', 'amount' => 2000, 'status' => 'paid']);

        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-30'])->assertOk();
        $calendar = $this->actingAs($owner)->getJson('/api/landlord/calendar')->assertOk()->assertJsonPath('system_date', '2026-12-30');
        $calendar->assertJsonFragment(['billing_month' => '2026-12', 'amount' => '2000.00', 'status' => 'unpaid']);
        $december = collect($calendar->json('rent_charges'))->firstWhere('billing_month', '2026-12');
        $this->assertSame('2026-12-30', CarbonImmutable::parse($december['due_date'])->setTimezone('Asia/Manila')->toDateString());
        $this->assertSame('Reyn Gumahin', $december['rental']['tenant_full_name']);
        $this->assertSame('RM01', $december['rental']['room']['room_number']);
        $this->assertSame(2, RentCharge::where('rental_id', $rental->id)->count());
        $calendar->assertJsonFragment(['billing_month' => '2027-01', 'due_date' => '2027-01-30', 'status' => 'upcoming', 'projected' => true]);
    }

    public function test_calendar_keeps_distinct_unpaid_monthly_charges_once_each(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-30 10:00:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-30', 30);
        $rental->update(['actual_move_in_date' => '2026-11-30', 'tenant_full_name' => 'Reyn Gumahin']);
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-12', 'due_date' => '2026-12-30', 'amount' => 2000, 'status' => 'unpaid']);
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2027-01', 'due_date' => '2027-01-30', 'amount' => 2000, 'status' => 'unpaid']);

        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2027-01-30'])->assertOk();
        $charges = collect($this->actingAs($owner)->getJson('/api/landlord/calendar')->assertOk()->json('rent_charges'));
        $actualCharges = $charges->filter(fn ($charge) => ! ($charge['projected'] ?? false));
        $this->assertCount(3, $actualCharges);
        $this->assertSame(['2026-11', '2026-12', '2027-01'], $actualCharges->pluck('billing_month')->sort()->values()->all());
        $this->assertCount(1, $actualCharges->where('billing_month', '2026-12'));
        $this->assertCount(1, $actualCharges->where('billing_month', '2027-01'));
    }

    public function test_reyn_gumahin_system_date_updates_one_december_reminder_and_calendar_event(): void
    {
        $this->travelTo(now()->parse('2026-12-29 00:10:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-30', 30);
        $rental->update(['tenant_full_name' => 'Reyn Gumahin', 'monthly_rent' => 2000, 'actual_move_in_date' => '2026-11-30']);
        $rental->tenant->update(['name' => 'Reyn Gumahin']);
        $rental->room->update(['room_number' => 'RM01']);
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-11', 'due_date' => '2026-11-30', 'amount' => 2000, 'status' => 'paid']);
        $decemberCharge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-12', 'due_date' => '2026-12-30', 'amount' => 2000, 'status' => 'unpaid']);
        $rental->tenant->notify(new RentFlowNotification(
            'test.rent.due', '[TEST] Rent due today', '[SIMULATED TEST] Rent for 2026-12 (₱2,000.00) is due Dec 30, 2026.',
            '/tenant/payments', 'test-rent-'.$rental->id.'-2026-12-2026-12-30', true,
        ));
        $legacyNotificationId = $rental->tenant->notifications()->firstOrFail()->id;

        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-29'])
            ->assertOk()->assertJsonPath('date', '2026-12-29')->assertJsonPath('synced', 1);
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-29'])
            ->assertOk()->assertJsonPath('eligible', 1)->assertJsonPath('synced', 1);
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-13-40'])->assertUnprocessable();
        $this->actingAs($owner)->getJson('/api/landlord/calendar')->assertOk()->assertJsonPath('system_date', '2026-12-29');
        $this->assertSame('2026-12-30', $decemberCharge->due_date->toDateString());
        $this->assertSame(1, RentCharge::where('rental_id', $rental->id)->where('billing_month', '2026-12')->count());
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2027-01', 'due_date' => '2027-01-30', 'amount' => 2000, 'status' => 'unpaid']);
        $reminder = $rental->tenant->notifications()->where('data->rent_charge_id', $decemberCharge->id)->firstOrFail();
        $this->assertSame('day_before', $reminder->data['reminder_stage']);
        $this->assertStringContainsString('due tomorrow, December 30, 2026', $reminder->data['message']);
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-30'])->assertOk();
        $this->actingAs($rental->tenant)->getJson('/api/notifications')->assertOk()
            ->assertJsonCount(1, 'active_reminders')->assertJsonPath('active_reminders.0.data.title', 'Rent payment due today');
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-29'])->assertOk();
        $this->actingAs($rental->tenant)->getJson('/api/notifications')->assertOk()
            ->assertJsonCount(1, 'active_reminders')->assertJsonPath('active_reminders.0.data.title', 'Rent due tomorrow');

        $calendar = $this->actingAs($owner)->getJson('/api/landlord/calendar')->assertOk()->assertJsonCount(3, 'rent_charges');
        $this->assertSame('2026-12-29', $calendar->json('system_date'));

        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-30'])
            ->assertOk()->assertJsonPath('date', '2026-12-30')->assertJsonPath('synced', 1);
        $dueToday = $rental->tenant->notifications()->where('data->rent_charge_id', $decemberCharge->id)->firstOrFail();
        $this->assertSame('due_today', $dueToday->data['reminder_stage']);
        $this->assertStringContainsString('due today, December 30, 2026', $dueToday->data['message']);
        $this->assertSame($legacyNotificationId, $dueToday->id);
        $this->assertArrayNotHasKey('simulated', $dueToday->data);
        $this->assertSame(1, $rental->tenant->notifications()->count());

        $calendar = $this->actingAs($owner)->getJson('/api/landlord/calendar')->assertOk()->assertJsonPath('system_date', '2026-12-30');
        $this->assertCount(3, $calendar->json('rent_charges'));
        $calendarCharge = collect($calendar->json('rent_charges'))->firstWhere('id', $decemberCharge->id);
        $this->assertSame('2026-12-30', CarbonImmutable::parse($calendarCharge['due_date'])->setTimezone('Asia/Manila')->toDateString());
        $this->assertSame('unpaid', $calendarCharge['status']);
        $this->assertSame('Reyn Gumahin', $calendarCharge['rental']['tenant_full_name']);
        $this->assertSame('RM01', $calendarCharge['rental']['room']['room_number']);
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-31'])
            ->assertOk()->assertJsonPath('date', '2026-12-31')->assertJsonPath('synced', 1);
        $overdue = $rental->tenant->notifications()->where('data->rent_charge_id', $decemberCharge->id)->firstOrFail();
        $this->assertSame('overdue', $overdue->data['reminder_stage']);
        $this->assertStringContainsString('remains unpaid', $overdue->data['message']);
        $this->actingAs($owner)->putJson('/api/landlord/calendar/system-date', ['date' => '2026-12-30'])
            ->assertOk()->assertJsonPath('eligible', 1)->assertJsonPath('synced', 1);
        $this->assertSame(1, $rental->tenant->notifications()->count());
        $this->actingAs($rental->tenant)->getJson('/api/notifications')->assertOk()
            ->assertJsonCount(1, 'notifications.data')->assertJsonFragment(['id' => $legacyNotificationId])
            ->assertJsonCount(1, 'active_reminders')->assertJsonPath('active_reminders.0.data.title', 'Rent payment due today');
    }

    public function test_automatic_rent_reminders_follow_changed_due_dates_and_are_tenant_scoped(): void
    {
        $this->travelTo(now()->parse('2026-11-20 10:00:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-01', 22);
        $tenant = $rental->tenant;
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-11', 'due_date' => '2026-11-22', 'amount' => 9000, 'status' => 'unpaid']);
        $other = User::create(['name' => 'Other Tenant', 'username' => 'other-tenant-'.uniqid(), 'email' => null, 'password' => 'secret', 'role' => 'tenant', 'status' => 'active']);
        Artisan::call('rentflow:schedule:run');
        $this->assertSame(0, $tenant->notifications()->count());

        $this->travelTo(now()->parse('2026-11-21 00:10:00', 'Asia/Manila'));
        Artisan::call('rentflow:schedule:run');
        $old = $tenant->notifications()->firstOrFail();
        $this->assertSame('rent.reminder', $old->data['event']);
        $this->assertSame('day_before', $old->data['reminder_stage']);
        $this->assertSame('2026-11-22', $old->data['due_date']);
        $this->assertStringContainsString('due tomorrow', $old->data['message']);

        RentCharge::where('rental_id', $rental->id)->where('billing_month', '2026-11')->firstOrFail()->update(['due_date' => '2026-11-25']);
        $this->travelTo(now()->parse('2026-11-22 00:10:00', 'Asia/Manila'));
        Artisan::call('rentflow:schedule:run');
        $this->assertNotEmpty($tenant->notifications()->firstOrFail()->data['superseded_at']);

        $this->travelTo(now()->parse('2026-11-24 00:10:00', 'Asia/Manila'));
        Artisan::call('rentflow:schedule:run');
        Artisan::call('rentflow:schedule:run');
        $this->assertSame(1, $tenant->notifications()->count());
        $notification = $tenant->notifications()->firstOrFail();
        $this->assertSame('rent.reminder', $notification->data['event']);
        $this->assertSame('2026-11-25', $notification->data['due_date']);
        $this->assertSame('day_before', $notification->data['reminder_stage']);
        $this->assertStringContainsString('due tomorrow', $notification->data['message']);
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonPath('notifications.data.0.data.event', 'rent.reminder')->assertJsonPath('unread_count', 1);
        $this->actingAs($other)->getJson('/api/notifications')->assertOk()->assertJsonCount(0, 'notifications.data');
    }

    public function test_automatic_move_reminders_follow_changed_dates_and_skip_cancelled_events(): void
    {
        $this->travelTo(now()->parse('2026-11-28 00:10:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-01', 30);
        $tenant = $rental->tenant;
        $tenant->update(['name' => 'Reyn Gumahin']);
        $rental->update(['status' => 'move_in_pending', 'planned_move_in_date' => '2026-11-30', 'actual_move_in_date' => null]);
        $rental->room->update(['room_number' => 'RM01']);
        $cancelledTenant = User::create(['name' => 'Cancelled Tenant', 'username' => 'cancelled-'.uniqid(), 'email' => null, 'password' => 'secret', 'role' => 'tenant', 'status' => 'active']);
        $room2 = Room::create(['landlord_id' => $owner->id, 'room_number' => 'RM02', 'room_type' => 'single', 'monthly_rent' => 9000, 'status' => 'occupied']);
        $base = $rental->getAttributes();
        unset($base['id'], $base['created_at'], $base['updated_at']);
        Rental::create([...$base, 'room_id' => $room2->id, 'tenant_user_id' => $cancelledTenant->id, 'tenant_full_name' => $cancelledTenant->name, 'status' => 'cancelled', 'planned_move_in_date' => '2026-11-30', 'actual_move_in_date' => null]);

        $this->travelTo(now()->parse('2026-11-29 00:10:00', 'Asia/Manila'));
        Artisan::call('rentflow:schedule:run');
        $old = $tenant->notifications()->where('data->event', 'rental.move_in.reminder')->firstOrFail();
        $this->assertSame('2026-11-30', $old->data['scheduled_date']);
        $this->assertStringContainsString('tomorrow', $old->data['message']);

        $rental->update(['planned_move_in_date' => '2026-12-05']);
        $this->travelTo(now()->parse('2026-11-30 00:10:00', 'Asia/Manila'));
        Artisan::call('rentflow:schedule:run');
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertSame(0, $cancelledTenant->notifications()->count());

        $this->travelTo(now()->parse('2026-12-04 00:10:00', 'Asia/Manila'));
        Artisan::call('rentflow:schedule:run');
        Artisan::call('rentflow:schedule:run');
        $notification = $tenant->notifications()->firstOrFail();
        $this->assertSame(1, $tenant->notifications()->count());
        $this->assertSame('rental.move_in.reminder', $notification->data['event']);
        $this->assertSame('2026-12-05', $notification->data['scheduled_date']);
        $this->assertStringContainsString('tomorrow', $notification->data['message']);
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonPath('notifications.data.0.data.event', 'rental.move_in.reminder');

        $rental->update(['status' => 'cancelled']);
        $this->assertNotEmpty($tenant->notifications()->whereKey($notification->id)->firstOrFail()->data['superseded_at']);
        $rental->update(['status' => 'active', 'actual_move_in_date' => '2026-12-05', 'planned_move_out_date' => '2026-12-10']);
        $this->travelTo(now()->parse('2026-12-09 00:10:00', 'Asia/Manila'));
        Artisan::call('rentflow:schedule:run');
        $this->assertSame(1, $tenant->notifications()->where('data->event', 'rental.move_out.reminder')->count());
        $tenant->notifications()->where('data->event', 'rental.move_out.reminder')->firstOrFail()->markAsRead();

        $rental->update(['status' => 'ended', 'actual_move_out_date' => '2026-12-09']);
        $this->travelTo(now()->parse('2026-12-10 00:10:00', 'Asia/Manila'));
        Artisan::call('rentflow:schedule:run');
        $this->assertSame(1, $tenant->notifications()->where('data->event', 'rental.move_out.reminder')->count());
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonPath('unread_count', 0);

        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()->assertJsonPath('notifications.data.0.data.event', 'rental.move_out.reminder');
        $this->assertSame(0, $cancelledTenant->notifications()->count());
    }

    public function test_actual_schedule_notifies_unpaid_due_today_but_skips_paid_charges(): void
    {
        $this->travelTo(now()->parse('2026-11-22 09:00:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-01', 22);
        $tenant = $rental->tenant;
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-11', 'due_date' => '2026-11-22', 'amount' => 9000, 'status' => 'unpaid']);
        RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-10', 'due_date' => '2026-10-22', 'amount' => 9000, 'status' => 'paid']);

        Artisan::call('rentflow:schedule:run');
        Artisan::call('rentflow:schedule:run');
        $this->assertSame(1, $tenant->notifications()->where('data->event', 'rent.due')->count());
        $chargeId = RentCharge::where('rental_id', $rental->id)->where('billing_month', '2026-11')->value('id');
        $this->assertSame(1, $tenant->notifications()->where('data->reminder_key', 'rent-charge-'.$chargeId.'-active')->count());
        $notification = $tenant->notifications()->where('data->reminder_key', 'rent-charge-'.$chargeId.'-active')->firstOrFail();
        $this->assertSame('due_today', $notification->data['reminder_stage']);
        $this->assertStringContainsString('due today', $notification->data['message']);
    }

    public function test_partial_rent_payment_keeps_charge_reminder_active(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-21 10:00:00', 'Asia/Manila'));
        [$owner, $rental] = $this->activeRental('2026-11-01', 22);
        $tenant = $rental->tenant;
        $charge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => '2026-11', 'due_date' => '2026-11-22', 'amount' => 9000, 'status' => 'unpaid']);
        Artisan::call('rentflow:schedule:run');
        $reminder = $tenant->notifications()->where('data->rent_charge_id', $charge->id)->firstOrFail();

        Payment::create([
            'lease_id' => null, 'rental_id' => $rental->id, 'payer_user_id' => $tenant->id,
            'amount' => 3000, 'method' => 'cash', 'payment_type' => 'rent', 'rent_charge_id' => $charge->id,
            'status' => 'verified', 'paid_at' => now(), 'verified_by' => $owner->id, 'verified_at' => now(),
        ]);

        $this->assertSame('unpaid', $charge->fresh()->status);
        $this->assertEmpty($reminder->fresh()->data['resolved_at'] ?? null);
        $this->actingAs($tenant)->getJson('/api/notifications')->assertOk()
            ->assertJsonCount(1, 'active_reminders')->assertJsonPath('active_reminders.0.id', $reminder->id)
            ->assertJsonPath('active_reminders.0.balance', '6000.00');
    }

    private function activeRental(string $moveIn, int $dueDay): array
    {
        $owner = User::create(['name' => 'Owner', 'username' => 'owner-'.uniqid(), 'email' => null, 'password' => 'secret', 'role' => 'landlord', 'status' => 'active']);
        $tenant = User::create(['name' => 'Tenant', 'username' => 'tenant-'.uniqid(), 'email' => null, 'password' => 'secret', 'role' => 'tenant', 'status' => 'active']);
        $room = Room::create(['landlord_id' => $owner->id, 'room_number' => 'R'.uniqid(), 'room_type' => 'single', 'monthly_rent' => 9000, 'status' => 'occupied']);
        $rental = Rental::create(['landlord_id' => $owner->id, 'room_id' => $room->id, 'tenant_user_id' => $tenant->id, 'tenant_full_name' => 'Tenant', 'tenant_gender' => 'Female', 'tenant_contact_number' => '09170000000', 'tenant_address' => 'Manila', 'emergency_contact_name' => 'Contact', 'emergency_contact_number' => '09170000001', 'monthly_rent' => 9000, 'advance_required' => 0, 'security_deposit_required' => 0, 'rent_due_day' => $dueDay, 'planned_move_in_date' => $moveIn, 'actual_move_in_date' => $moveIn, 'status' => 'active', 'created_by' => $owner->id]);
        return [$owner, $rental];
    }
}

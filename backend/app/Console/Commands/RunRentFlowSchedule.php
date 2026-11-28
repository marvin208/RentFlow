<?php

namespace App\Console\Commands;

use App\Models\RentCharge;
use App\Models\Rental;
use App\Models\User;
use App\Notifications\RentFlowNotification;
use App\Services\RentFlowReminderLifecycle;
use App\Services\RentFlowSettings;
use App\Services\RentFlowSystemDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RunRentFlowSchedule extends Command
{
    protected $signature = 'rentflow:schedule:run {--date= : Process real in-app reminders for a selected Asia/Manila date} {--landlord= : Limit a selected-date run to one landlord}';
    protected $description = 'Generate monthly rent charges and send idempotent tenant reminders.';

    public function handle(RentFlowReminderLifecycle $reminderLifecycle, RentFlowSystemDate $systemDate, RentFlowSettings $settings): int
    {
        $today = CarbonImmutable::parse($this->option('date') ?: $systemDate->today()->toDateString(), 'Asia/Manila')->startOfDay();
        $selectedDateRun = $this->option('date') !== null;
        $reminderLeadDays = (int) $settings->get('reminder_lead_days');

        $generated = 0;
        $eligible = 0;
        $notified = 0;
        $alreadyPresent = 0;
        $resolved = 0;
        $notifiedTenants = [];

        $rentalsQuery = Rental::with(['tenant', 'rentCharges']);
        if ($this->option('landlord')) $rentalsQuery->where('landlord_id', (int) $this->option('landlord'));
        $rentalsQuery->chunkById(100, function ($rentals) use ($today, $selectedDateRun, $reminderLifecycle, $reminderLeadDays, &$generated, &$eligible, &$notified, &$alreadyPresent, &$resolved, &$notifiedTenants) {
            foreach ($rentals as $rental) {
                if ($selectedDateRun) {
                    $this->revertSelectedDateCharges($rental, $today, $reminderLifecycle);
                }
                if ($rental->status === 'active') {
                    $moveInDate = CarbonImmutable::parse($rental->actual_move_in_date ?: $rental->planned_move_in_date, 'Asia/Manila')->startOfDay();
                    $start = $moveInDate->startOfMonth();
                    for ($month = $start; $month->lessThanOrEqualTo($today); $month = $month->addMonthNoOverflow()) {
                        $billingMonth = $month->format('Y-m');
                        $due = $month->setDay(min((int) $rental->rent_due_day, $month->daysInMonth));
                        if ($due->lessThan($moveInDate)) continue;
                        $exists = RentCharge::where('rental_id', $rental->id)->where('billing_month', $billingMonth)->exists();
                        if (! $exists) {
                            $charge = RentCharge::create([
                                'rental_id' => $rental->id,
                                'billing_month' => $billingMonth,
                                'due_date' => $due->toDateString(),
                                'amount' => $rental->monthly_rent,
                                'status' => 'unpaid',
                                'generated_by_date_test' => $selectedDateRun && $today->greaterThan(CarbonImmutable::now('Asia/Manila')->startOfDay()),
                            ]);
                            $rental->setRelation('rentCharges', $rental->rentCharges->push($charge));
                            $generated++;
                        }
                    }
                }

                $tenant = $rental->tenant;
                $tenantEligible = $tenant && $tenant->role === 'tenant' && $tenant->status === 'active' && ! $tenant->deleted_at;
                $rentalEligible = in_array($rental->status, ['move_in_pending', 'active', 'move_out_pending'], true);

                foreach ($rental->rentCharges()->get() as $charge) {
                    $reminderLifecycle->syncRentCharge($charge);
                    $rentReminderEligible = $selectedDateRun ? $rental->status === 'active' : $rentalEligible;
                    if (! $rentReminderEligible || ! $tenantEligible || ! in_array($charge->status, ['unpaid', 'overdue'], true)) continue;

                    $due = CarbonImmutable::parse($charge->due_date, 'Asia/Manila')->startOfDay();
                    $leadStage = $reminderLeadDays > 0 && $today->equalTo($due->subDays($reminderLeadDays))
                        ? ($reminderLeadDays === 1 ? 'day_before' : 'lead_time')
                        : null;
                    $stage = $leadStage ?? ($today->equalTo($due) ? 'due_today' : ($today->greaterThan($due) ? 'overdue' : null));
                    if (! $stage) {
                        $this->suspendRentReminder($tenant, $charge);
                        continue;
                    }

                    $dueText = $due->format('F j, Y');
                    if (in_array($stage, ['day_before', 'lead_time'], true)) {
                        $when = $reminderLeadDays === 1 ? 'tomorrow' : 'in '.$reminderLeadDays.' day(s)';
                        $event = 'rent.reminder';
                        $title = 'Rent due '.$when;
                        $message = 'Your rent payment for '.$charge->billing_month.' (₱'.number_format((float) $charge->amount, 2).') is due '.$when.', '.$dueText.'.';
                    } elseif ($stage === 'due_today') {
                        $event = 'rent.due';
                        $title = 'Rent payment due today';
                        $message = 'Your rent payment for '.$charge->billing_month.' (₱'.number_format((float) $charge->amount, 2).') is due today, '.$dueText.'.';
                    } else {
                        $event = 'rent.overdue';
                        $title = 'Rent overdue';
                        $message = 'Your rent payment for '.$charge->billing_month.' remains unpaid after '.$dueText.'.';
                    }

                    $key = 'rent-charge-'.$charge->id.'-active';
                    $notification = new RentFlowNotification($event, $title, $message, '/tenant/payments', $key, false, [
                        'reminder_type' => 'rent_charge',
                        'reminder_stage' => $stage,
                        'reminder_lead_days' => $reminderLeadDays,
                        'rent_charge_id' => $charge->id,
                        'rental_id' => $rental->id,
                        'billing_month' => $charge->billing_month,
                        'due_date' => $due->toDateString(),
                        'processed_for_date' => $today->toDateString(),
                    ]);
                    $eligible++;
                    $result = $this->syncRentReminder($tenant, $rental, $charge, $notification);
                    if (in_array($result, ['created', 'updated'], true)) { $notified++; $notifiedTenants[$tenant->id] = true; }
                    elseif ($result === 'exists') $alreadyPresent++;
                    elseif ($result === 'resolved') $resolved++;
                }

                $reminderLifecycle->syncRental($rental);
                if (! $rentalEligible || ! $tenantEligible) continue;

                $moveDates = [
                    'move_in' => $rental->status === 'move_in_pending' && ! $rental->actual_move_in_date ? $rental->planned_move_in_date : null,
                    'move_out' => in_array($rental->status, ['active', 'move_out_pending'], true) && ! $rental->actual_move_out_date ? $rental->planned_move_out_date : null,
                ];
                foreach ($moveDates as $kind => $scheduledDate) {
                    if (! $scheduledDate) continue;
                    $scheduled = CarbonImmutable::parse($scheduledDate, 'Asia/Manila')->startOfDay();
                    $leadStage = $reminderLeadDays > 0 && $today->equalTo($scheduled->subDays($reminderLeadDays))
                        ? ($reminderLeadDays === 1 ? 'day_before' : 'lead_time')
                        : null;
                    $stage = $leadStage ?? ($today->equalTo($scheduled) ? 'due_today' : null);
                    if (! $stage) continue;

                    $label = $kind === 'move_in' ? 'Move-in' : 'Move-out';
                    $when = in_array($stage, ['day_before', 'lead_time'], true)
                        ? ($reminderLeadDays === 1 ? 'tomorrow' : 'in '.$reminderLeadDays.' day(s)')
                        : 'today';
                    $dateText = $scheduled->format('F j, Y');
                    $title = $label.' '.$when;
                    $message = $stage === 'day_before'
                        ? 'Your '.$kind.' is scheduled for tomorrow, '.$dateText.'.'
                        : 'Your '.$kind.' is scheduled for today, '.$dateText.'.';
                    $key = 'rental-'.$rental->id.'-'.$kind.'-'.$stage;
                    $legacyPrefix = 'rental-'.$rental->id.'-'.$kind.'-';
                    $notification = new RentFlowNotification('rental.'.$kind.'.reminder', $title, $message, '/tenant/rental', $key, false, [
                        'reminder_type' => 'move_schedule',
                        'reminder_kind' => $kind,
                        'reminder_stage' => $stage,
                        'reminder_lead_days' => $reminderLeadDays,
                        'rental_id' => $rental->id,
                        'scheduled_date' => $scheduled->toDateString(),
                        'processed_for_date' => $today->toDateString(),
                    ]);
                    $eligible++;
                    $result = $this->notifyOrRefreshStage($tenant, $key, $legacyPrefix, $stage, $notification, $scheduled->toDateString());
                    if (in_array($result, ['created', 'updated'], true)) { $notified++; $notifiedTenants[$tenant->id] = true; }
                    elseif ($result === 'exists') $alreadyPresent++;
                    elseif ($result === 'resolved') $resolved++;
                }
            }
        });

        $this->info("RentFlow schedule processed for {$today->toDateString()}: {$generated} valid rent charge(s) generated; {$eligible} eligible event(s), {$notified} tenant reminder(s) sent or updated, {$alreadyPresent} already active, {$resolved} already resolved; ".count($notifiedTenants).' distinct tenant(s) notified.');
        return self::SUCCESS;
    }

    private function revertSelectedDateCharges(Rental $rental, CarbonImmutable $date, RentFlowReminderLifecycle $reminderLifecycle): void
    {
        $charges = RentCharge::where('rental_id', $rental->id)
            ->where('generated_by_date_test', true)
            ->whereDate('due_date', '>', $date->toDateString())
            ->where('status', 'unpaid')
            ->get();
        foreach ($charges as $charge) {
            $hasPayments = DB::table('payments')->where('rent_charge_id', $charge->id)->exists();
            $hasAllocations = DB::table('advance_payment_allocations')->where('rent_charge_id', $charge->id)->exists();
            if ($hasPayments || $hasAllocations) continue;

            $reminderLifecycle->supersedeRentChargeForTestRevert($charge);
            $charge->delete();
        }
    }

    private function syncRentReminder(User $tenant, Rental $rental, RentCharge $charge, RentFlowNotification $notification): string
    {
        return DB::transaction(function () use ($tenant, $rental, $charge, $notification) {
            $lockedTenant = User::whereKey($tenant->id)->lockForUpdate()->first();
            if (! $lockedTenant || $lockedTenant->role !== 'tenant' || $lockedTenant->status !== 'active' || $lockedTenant->deleted_at) return 'ineligible';

            $records = $this->rentReminderRecords($lockedTenant, $charge)->lockForUpdate()->orderBy('created_at')->get();
            $data = $notification->toDatabase($lockedTenant);
            $primary = $records->first(function ($record) {
                $existing = json_decode((string) $record->data, true) ?: [];
                return empty($existing['resolved_at']);
            });
            if (! $primary && $records->isNotEmpty()) return 'resolved';

            if (! $primary) {
                $lockedTenant->notify($notification);
                return 'created';
            }

            DB::table('notifications')->where('id', $primary->id)->update([
                'data' => json_encode($data), 'updated_at' => now(),
            ]);
            foreach ($records->where('id', '!=', $primary->id) as $duplicate) {
                $duplicateData = json_decode((string) $duplicate->data, true) ?: [];
                if (! empty($duplicateData['resolved_at'])) continue;
                $duplicateData['superseded_at'] = now()->toIso8601String();
                $duplicateData['superseded_reason'] = 'reminder_stage_consolidated';
                DB::table('notifications')->where('id', $duplicate->id)->update([
                    'data' => json_encode($duplicateData), 'updated_at' => now(),
                ]);
            }
            return 'updated';
        });
    }

    private function suspendRentReminder(User $tenant, RentCharge $charge): void
    {
        $records = $this->rentReminderRecords($tenant, $charge)->get();
        foreach ($records as $record) {
            $data = json_decode((string) $record->data, true) ?: [];
            if (! empty($data['resolved_at']) || ! empty($data['superseded_at'])) continue;
            $data['superseded_at'] = now()->toIso8601String();
            $data['superseded_reason'] = 'outside_current_reminder_window';
            DB::table('notifications')->where('id', $record->id)->update(['data' => json_encode($data), 'updated_at' => now()]);
        }
    }

    private function rentReminderRecords(User $tenant, RentCharge $charge)
    {
        return DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $tenant->id)
            ->where(function ($query) use ($charge) {
                $query->where('data->rent_charge_id', $charge->id)
                    ->orWhere('data->reminder_key', 'like', 'rent-charge-'.$charge->id.'-%')
                    ->orWhere('data->reminder_key', 'like', 'test-rent-'.$charge->rental_id.'-'.$charge->billing_month.'-%');
            });
    }

    private function notifyOrRefreshStage(User $tenant, string $key, string $legacyPrefix, string $stage, RentFlowNotification $notification, string $eventDate): string
    {
        return DB::transaction(function () use ($tenant, $key, $legacyPrefix, $stage, $notification, $eventDate) {
            $lockedTenant = User::whereKey($tenant->id)->lockForUpdate()->first();
            if (! $lockedTenant || $lockedTenant->role !== 'tenant' || $lockedTenant->status !== 'active' || $lockedTenant->deleted_at) return 'ineligible';

            $record = DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $lockedTenant->id)
                ->where('data->reminder_key', $key)
                ->lockForUpdate()
                ->first();

            if (! $record) {
                $legacy = DB::table('notifications')
                    ->where('notifiable_type', User::class)
                    ->where('notifiable_id', $lockedTenant->id)
                    ->where('data->reminder_key', 'like', $legacyPrefix.'%')
                    ->where('data->event', $notification->toDatabase($lockedTenant)['event'])
                    ->orderByDesc('created_at')
                    ->get();
                $stageWord = $stage === 'day_before' ? 'tomorrow' : 'today';
                $record = $legacy->first(function ($candidate) use ($stageWord, $key) {
                    $data = json_decode((string) $candidate->data, true) ?: [];
                    return ($data['reminder_key'] ?? '') !== $key && str_contains(strtolower((string) ($data['message'] ?? '')), $stageWord);
                });
            }

            if (! $record) {
                $payload = $notification->toDatabase($lockedTenant);
                if (($payload['reminder_type'] ?? null) === 'rent_charge') {
                    $legacyEvent = $stage === 'day_before' ? 'test.rent.reminder' : 'test.rent.due';
                    $record = DB::table('notifications')
                        ->where('notifiable_type', User::class)
                        ->where('notifiable_id', $lockedTenant->id)
                        ->where('data->reminder_key', 'like', 'test-rent-'.$payload['rental_id'].'-'.$payload['billing_month'].'-%')
                        ->where('data->event', $legacyEvent)
                        ->orderByDesc('created_at')
                        ->lockForUpdate()
                        ->first();
                }
            }

            if ($record) {
                $existing = json_decode((string) $record->data, true) ?: [];
                if (! empty($existing['resolved_at'])) return 'resolved';
                if (($existing['due_date'] ?? $existing['scheduled_date'] ?? null) === $eventDate && empty($existing['superseded_at']) && ($existing['reminder_stage'] ?? $stage) === $stage) return 'exists';

                $recordData = $notification->toDatabase($lockedTenant);
                DB::table('notifications')->where('id', $record->id)->update([
                    'data' => json_encode($recordData),
                    'read_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                return 'updated';
            }

            $lockedTenant->notify($notification);
            return 'created';
        });
    }

}

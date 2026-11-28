<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\RentCharge;
use App\Models\User;
use App\Services\RentFlowSettings;
use App\Services\RentFlowSystemDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    private const REMINDER_EVENTS = ['rent.reminder', 'rent.due', 'rent.overdue', 'rental.move_in.reminder', 'rental.move_out.reminder'];

    public function index(Request $request, RentFlowSystemDate $systemDate, RentFlowSettings $settings)
    {
        $today = $systemDate->today();
        $reminderLeadDays = (int) $settings->get('reminder_lead_days');
        $userNotifications = $request->user()->notifications();
        $notifications = (clone $userNotifications)->latest()->paginate(30);
        $records = (clone $userNotifications)
            ->whereIn('data->event', self::REMINDER_EVENTS)
            ->whereNull('data->resolved_at')
            ->whereNull('data->superseded_at')
            ->latest()
            ->get();
        $activeByEvent = [];
        foreach ($records as $record) {
            $data = $record->data ?? [];
            if (in_array($data['event'] ?? null, ['rent.reminder', 'rent.due', 'rent.overdue'], true)) {
                $chargeId = (int) ($data['rent_charge_id'] ?? 0);
                if (! $chargeId) continue;
                $charge = RentCharge::whereKey($chargeId)
                    ->whereHas('rental', fn ($query) => $query->where('tenant_user_id', $request->user()->id))
                    ->whereIn('status', ['unpaid', 'overdue'])
                    ->first();
                if (! $charge) continue;
                $due = CarbonImmutable::parse($charge->due_date, 'Asia/Manila')->startOfDay();
                $leadStage = $reminderLeadDays > 0 && $today->equalTo($due->subDays($reminderLeadDays))
                    ? ($reminderLeadDays === 1 ? 'day_before' : 'lead_time')
                    : null;
                $stage = $leadStage ?? ($today->equalTo($due) ? 'due_today' : ($today->greaterThan($due) ? 'overdue' : null));
                if (! $stage) continue;
                $balance = $this->outstandingRentBalance($charge);
                if ($balance <= 0.009) continue;
                [$event, $title, $message] = $this->rentReminderCopy($charge, $due, $stage, $reminderLeadDays);
                $data = [...$data, 'event' => $event, 'title' => $title, 'message' => $message, 'reminder_stage' => $stage, 'reminder_lead_days' => $reminderLeadDays, 'due_date' => $due->toDateString(), 'processed_for_date' => $today->toDateString()];
                $item = ['id' => $record->id, 'data' => $data, 'read_at' => $record->read_at, 'created_at' => $record->created_at, 'balance' => number_format($balance, 2, '.', '')];
                $activeByEvent['rent-charge-'.$charge->id] ??= $item;
                continue;
            }

            if (str_starts_with((string) ($data['event'] ?? ''), 'rental.move_')) {
                $kind = $data['reminder_kind'] ?? (str_contains($data['event'], 'move_in') ? 'move_in' : 'move_out');
                $scheduledValue = $data['scheduled_date'] ?? null;
                if (! $scheduledValue) continue;
                $scheduled = CarbonImmutable::parse($scheduledValue, 'Asia/Manila')->startOfDay();
                $leadStage = $reminderLeadDays > 0 && $today->equalTo($scheduled->subDays($reminderLeadDays))
                    ? ($reminderLeadDays === 1 ? 'day_before' : 'lead_time')
                    : null;
                $stage = $leadStage ?? ($today->equalTo($scheduled) ? 'due_today' : null);
                if (! $stage) continue;
                $label = $kind === 'move_in' ? 'Move-in' : 'Move-out';
                $when = in_array($stage, ['day_before', 'lead_time'], true)
                    ? ($reminderLeadDays === 1 ? 'tomorrow' : 'in '.$reminderLeadDays.' day(s)')
                    : 'today';
                $data = [...$data, 'title' => $label.' '.$when, 'message' => 'Your '.$kind.' is scheduled for '.$when.', '.$scheduled->format('F j, Y').'.', 'reminder_stage' => $stage, 'reminder_lead_days' => $reminderLeadDays];
                $activeByEvent['rental-'.($data['rental_id'] ?? '').'-'.$kind] ??= ['id' => $record->id, 'data' => $data, 'read_at' => $record->read_at, 'created_at' => $record->created_at];
            }
        }
        $activeReminders = array_values($activeByEvent);
        $unreadCount = $request->user()->notifications()
            ->whereNull('read_at')
            ->whereNull('data->resolved_at')
            ->whereNull('data->superseded_at')
            ->count();

        return response()->json(['notifications' => $notifications, 'active_reminders' => $activeReminders, 'unread_count' => $unreadCount, 'system_date' => $today->toDateString()]);
    }

    public function markRead(Request $request, string $notification)
    {
        $record = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $record->markAsRead();
        return response()->json(['message' => 'Notification marked as read.']);
    }

    private function outstandingRentBalance(RentCharge $charge): float
    {
        $verified = Payment::where('rent_charge_id', $charge->id)->where('status', 'verified')->get();
        $paid = (float) $verified->where('payment_type', 'rent')->sum('amount');
        foreach ($verified->where('payment_type', 'initial_payment') as $payment) {
            $paid += (float) $payment->initialAllocations()->where('category', 'rent')->sum('amount');
        }
        $paid += (float) DB::table('advance_payment_allocations')->where('rent_charge_id', $charge->id)->sum('amount');
        return max(0, (float) $charge->amount - $paid);
    }

    private function rentReminderCopy(RentCharge $charge, CarbonImmutable $due, string $stage, int $reminderLeadDays): array
    {
        $date = $due->format('F j, Y');
        $amount = '₱'.number_format((float) $charge->amount, 2);
        if (in_array($stage, ['day_before', 'lead_time'], true)) {
            $when = $reminderLeadDays === 1 ? 'tomorrow' : 'in '.$reminderLeadDays.' day(s)';
            return ['rent.reminder', 'Rent due '.$when, "Your rent payment for {$charge->billing_month} ({$amount}) is due {$when}, {$date}."];
        }
        if ($stage === 'due_today') return ['rent.due', 'Rent payment due today', "Your rent payment for {$charge->billing_month} ({$amount}) is due today, {$date}."];
        return ['rent.overdue', 'Rent overdue', "Your rent payment for {$charge->billing_month} ({$amount}) was due {$date} and remains unpaid."];
    }
}

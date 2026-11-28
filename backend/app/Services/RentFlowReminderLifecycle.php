<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentCharge;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class RentFlowReminderLifecycle
{
    public function supersedeRentChargeForTestRevert(RentCharge $charge): void
    {
        $tenantId = $charge->rental?->tenant_user_id;
        if (! $tenantId) return;

        $this->supersede(
            $this->rentNotifications($tenantId, $charge->id),
            'selected_date_test_reverted',
            null,
            'This test rent charge was removed after the system date was reset. This reminder is no longer active.'
        );
    }

    public function syncRentCharge(RentCharge $charge): void
    {
        $tenantId = $charge->rental?->tenant_user_id;
        if (! $tenantId) return;

        $notifications = $this->rentNotifications($tenantId, $charge->id);
        if (in_array($charge->status, ['paid', 'paid_via_advance'], true)) {
            if ($this->isFullyAllocated($charge)) $this->resolve($notifications);
            return;
        }

        if ($charge->status === 'cancelled') {
            $this->supersede($notifications, 'cancelled', null, 'This rent charge was cancelled. This reminder is no longer active.');
            return;
        }

        $dueDate = $charge->due_date?->toDateString();
        if (! $dueDate) return;
        foreach ($notifications as $notification) {
            $data = $this->decode($notification->data);
            if (! empty($data['resolved_at'])) continue;
            $knownDate = $data['due_date'] ?? $this->legacyRentDate($data);
            if ($knownDate && $knownDate !== $dueDate) {
                $formatted = CarbonImmutable::parse($dueDate, 'Asia/Manila')->format('F j, Y');
                $this->markSuperseded($notification, 'due_date_changed', $dueDate, 'The rent due date changed to '.$formatted.'. A new reminder will appear according to the updated date.');
            }
        }
    }

    public function syncRental(Rental $rental): void
    {
        $tenantId = $rental->tenant_user_id;
        if (! $tenantId) return;

        $moveDates = [
            'move_in' => $rental->status === 'move_in_pending' && ! $rental->actual_move_in_date ? $rental->planned_move_in_date?->toDateString() : null,
            'move_out' => in_array($rental->status, ['active', 'move_out_pending'], true) && ! $rental->actual_move_out_date ? $rental->planned_move_out_date?->toDateString() : null,
        ];
        foreach ($moveDates as $kind => $currentDate) {
            $notifications = $this->moveNotifications($tenantId, $rental->id, $kind);
            if (! $currentDate) {
                $reason = in_array($rental->status, ['cancelled', 'ended'], true) || ($kind === 'move_in' && $rental->actual_move_in_date) || ($kind === 'move_out' && $rental->actual_move_out_date)
                    ? 'event_completed_or_cancelled'
                    : 'event_no_longer_scheduled';
                $this->supersede($notifications, $reason, null, 'This '.$kind.' event is no longer scheduled. This reminder is no longer active.');
                continue;
            }

            foreach ($notifications as $notification) {
                $data = $this->decode($notification->data);
                if (! empty($data['resolved_at'])) continue;
                $knownDate = $data['scheduled_date'] ?? $this->legacyMoveDate($data);
                if ($knownDate && $knownDate !== $currentDate) {
                    $formatted = CarbonImmutable::parse($currentDate, 'Asia/Manila')->format('F j, Y');
                    $this->markSuperseded($notification, 'event_date_changed', $currentDate, 'The scheduled '.$kind.' date changed to '.$formatted.'. A reminder for the updated date will appear on schedule.');
                }
            }
        }
    }

    private function rentNotifications(int $tenantId, int $chargeId)
    {
        return DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $tenantId)
            ->where(function ($query) use ($chargeId) {
                $query->where('data->rent_charge_id', $chargeId)
                    ->orWhere('data->reminder_key', 'like', 'rent-charge-'.$chargeId.'-%');
            })
            ->get();
    }

    private function moveNotifications(int $tenantId, int $rentalId, string $kind)
    {
        return DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $tenantId)
            ->where(function ($query) use ($rentalId, $kind) {
                $query->where('data->rental_id', $rentalId)
                    ->where('data->reminder_kind', $kind)
                    ->orWhere('data->reminder_key', 'like', 'rental-'.$rentalId.'-'.$kind.'-%');
            })
            ->get();
    }

    private function isFullyAllocated(RentCharge $charge): bool
    {
        if ($charge->status === 'paid_via_advance') {
            $allocated = (float) DB::table('advance_payment_allocations')->where('rent_charge_id', $charge->id)->sum('amount');
            return $allocated + 0.009 >= (float) $charge->amount;
        }

        if ($charge->status !== 'paid') return false;
        $payments = Payment::where('rent_charge_id', $charge->id)->where('status', 'verified')->get();
        foreach ($payments as $payment) {
            if ($payment->payment_type === 'rent' && (float) $payment->amount + 0.009 >= (float) $charge->amount) return true;
            if ($payment->payment_type === 'initial_payment') {
                $allocated = (float) $payment->initialAllocations()->where('category', 'rent')->sum('amount');
                if ($allocated + 0.009 >= (float) $charge->amount) return true;
            }
        }
        return false;
    }

    private function resolve($notifications): void
    {
        $now = CarbonImmutable::now('Asia/Manila')->toIso8601String();
        foreach ($notifications as $notification) {
            $data = $this->decode($notification->data);
            if (! empty($data['resolved_at'])) continue;
            $data['resolved_at'] = $now;
            $data['resolution_reason'] = 'rent_charge_fully_paid';
            unset($data['superseded_at'], $data['superseded_reason'], $data['current_due_date']);
            DB::table('notifications')->where('id', $notification->id)->update(['data' => json_encode($data), 'updated_at' => now()]);
        }
    }

    private function supersede($notifications, string $reason, ?string $currentDate, string $message): void
    {
        foreach ($notifications as $notification) $this->markSuperseded($notification, $reason, $currentDate, $message);
    }

    private function markSuperseded(object $notification, string $reason, ?string $currentDate, string $message): void
    {
        $data = $this->decode($notification->data);
        if (! empty($data['resolved_at'])) return;
        $data['superseded_at'] = CarbonImmutable::now('Asia/Manila')->toIso8601String();
        $data['superseded_reason'] = $reason;
        $data['message'] = $message;
        if (str_starts_with($reason, 'event_') || $reason === 'event_no_longer_scheduled') $data['current_scheduled_date'] = $currentDate;
        else $data['current_due_date'] = $currentDate;
        DB::table('notifications')->where('id', $notification->id)->update(['data' => json_encode($data), 'updated_at' => now()]);
    }

    private function legacyRentDate(array $data): ?string
    {
        $message = (string) ($data['message'] ?? '');
        if (preg_match('/due (\w+ \d{1,2}, \d{4})\./', $message, $matches)) {
            try { return CarbonImmutable::parse($matches[1], 'Asia/Manila')->toDateString(); } catch (\Throwable) { return null; }
        }
        return null;
    }

    private function legacyMoveDate(array $data): ?string
    {
        return preg_match('/\((\d{4}-\d{2}-\d{2})\)/', (string) ($data['message'] ?? ''), $matches) ? $matches[1] : null;
    }

    private function decode(mixed $value): array
    {
        if (is_array($value)) return $value;
        $decoded = json_decode((string) $value, true);
        return is_array($decoded) ? $decoded : [];
    }
}

<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Collection;

class TenantAdvanceDepositPaymentStatus
{
    public function forRentals(Collection $rentals, int $tenantId): array
    {
        $rentalIds = $rentals->pluck('id');
        if ($rentalIds->isEmpty()) return [];

        $payments = Payment::whereIn('rental_id', $rentalIds)
            ->where('payer_user_id', $tenantId)
            ->whereIn('status', ['pending_verification', 'rejected'])
            ->where(function ($query) {
                $query->whereIn('payment_type', ['advance', 'security_deposit'])
                    ->orWhereHas('initialAllocations', fn ($allocations) => $allocations->whereIn('category', ['advance', 'security_deposit']));
            })
            ->with('initialAllocations')
            ->latest('paid_at')
            ->latest('id')
            ->get();

        $result = [];
        foreach ($payments as $payment) {
            $amounts = [];
            if ($payment->payment_type === 'advance') $amounts['advance'] = (float) $payment->amount;
            elseif ($payment->payment_type === 'security_deposit') $amounts['security_deposit'] = (float) $payment->amount;
            else {
                foreach ($payment->initialAllocations as $allocation) {
                    if (in_array($allocation->category, ['advance', 'security_deposit'], true)) {
                        $amounts[$allocation->category] = (float) $allocation->amount;
                    }
                }
            }

            foreach ($amounts as $category => $amount) {
                $result[$payment->rental_id][$category][] = [
                    'payment_id' => $payment->id,
                    'status' => $payment->status,
                    'amount' => number_format($amount, 2, '.', ''),
                    'payment_amount' => number_format((float) $payment->amount, 2, '.', ''),
                    'paid_at' => $payment->paid_at,
                    'rejection_reason' => $payment->rejection_reason,
                ];
            }
        }

        return $result;
    }
}

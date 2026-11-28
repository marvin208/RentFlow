<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvancePayment;
use App\Models\AdvancePaymentAllocation;
use App\Models\AdvancePaymentTransaction;
use App\Models\AdvanceUsageRequest;
use App\Models\Payment;
use App\Models\PaymentCorrectionRequest;
use App\Models\PaymentSubmission;
use App\Models\RentCharge;
use App\Models\Rental;
use App\Models\SecurityDeposit;
use App\Models\SecurityDepositTransaction;
use App\Models\User;
use App\Notifications\RentFlowNotification;
use App\Services\AuditLogger;
use App\Services\RentFlowSystemDate;
use App\Services\TenantAdvanceDepositPaymentStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FinancialController extends Controller
{
    public function report(Request $request)
    {
        $data = $request->validate([
            'category' => ['nullable', Rule::in(['rent', 'advance', 'security_deposit', 'all'])],
            'status' => ['nullable', Rule::in(['pending_verification', 'verified', 'rejected', 'reversed'])],
            'rental_id' => ['nullable', 'integer'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'], 'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $term = trim($data['q'] ?? '');
        $category = $data['category'] ?? 'all';
        return Payment::query()->select('payments.*')->addSelect([
            'reference_reuse_count' => DB::table('payments as duplicate_payments')
                ->join('rentals as duplicate_rentals', 'duplicate_rentals.id', '=', 'duplicate_payments.rental_id')
                ->selectRaw('COUNT(*)')
                ->whereColumn('duplicate_payments.reference_number', 'payments.reference_number')
                ->where('duplicate_rentals.landlord_id', $request->user()->id)
                ->whereNotNull('duplicate_payments.reference_number'),
        ])->whereHas('rental', fn ($query) => $query->where('landlord_id', $request->user()->id))
            ->with(['rental.room:id,room_number,room_type', 'rental.tenant:id,name', 'payer:id,name', 'verifier:id,name', 'submission', 'initialAllocations'])
            ->when($category !== 'all', fn ($query) => $query->where(fn ($q) => $q->where('payment_type', $category)->orWhereHas('initialAllocations', fn ($a) => $a->where('category', $category))))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['rental_id'] ?? null, fn ($query, $rentalId) => $query->where('rental_id', $rentalId))
            ->when($data['from'] ?? null, fn ($query, $from) => $query->whereDate('paid_at', '>=', $from))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->whereDate('paid_at', '<=', $to))
            ->when($term !== '', function ($query) use ($term) {
                $prefix = mb_strtolower($term, 'UTF-8').'%';
                $query->whereHas('rental', fn ($rental) => $rental->whereRaw('LOWER(tenant_full_name) LIKE ?', [$prefix])->orWhereHas('tenant', fn ($tenant) => $tenant->whereRaw('LOWER(name) LIKE ?', [$prefix])));
            })
            ->latest('paid_at')->paginate($data['per_page'] ?? 25);
    }

    public function tenantPayments(Request $request)
    {
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'between:1,100']]);
        return Payment::where('payer_user_id', $request->user()->id)->with(['rental.room:id,room_number,room_type', 'rentCharge', 'submission', 'verifier:id,name', 'initialAllocations'])
            ->latest('paid_at')->paginate($data['per_page'] ?? 25);
    }

    public function tenantCharges(Request $request)
    {
        $rentals = Rental::where('tenant_user_id', $request->user()->id)->whereIn('status', ['move_in_pending', 'active'])->with(['room:id,room_number', 'rentCharges' => fn ($q) => $q->whereIn('status', ['unpaid', 'overdue'])->orderBy('due_date')])->get();
        return response()->json(['charges' => $rentals->flatMap(fn ($rental) => $rental->rentCharges->map(fn ($charge) => ['id' => $charge->id, 'rental_id' => $rental->id, 'room' => $rental->room?->room_number, 'billing_month' => $charge->billing_month, 'due_date' => $charge->due_date, 'amount' => $charge->amount, 'status' => $charge->status]))->values()]);
    }

    public function submit(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'payment_type' => ['required', Rule::in(['rent', 'advance', 'security_deposit'])],
            'rent_charge_id' => ['required_if:payment_type,rent', 'nullable', 'integer', 'exists:rent_charges,id'],
            'rental_id' => ['required_unless:payment_type,rent', 'nullable', 'integer', 'exists:rentals,id'],
            'method' => ['required', Rule::in(['gcash', 'bank_transfer'])], 'amount' => ['required', 'integer', 'min:1', 'max:9999999999'],
            'reference_number' => ['nullable', 'string', 'max:120'], 'paid_at' => ['required', 'date', 'before_or_equal:now'],
            'receipt' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);

        [$rental, $amount, $target] = $this->resolveTenantPaymentTarget($request, $data);
        if (abs((float) $data['amount'] - $amount) > 0.009) {
            throw ValidationException::withMessages(['amount' => ['This payment must cover the full required amount. Partial payments are not accepted.']]);
        }
        $payment = DB::transaction(function () use ($request, $data, $rental, $target, $audit) {
            $target = $this->lockPaymentTarget($data['payment_type'], $target);
            $this->assertNoPendingDuplicate($rental, $data, $target);
            $payment = Payment::create([
                'lease_id' => null, 'rental_id' => $rental->id, 'payment_type' => $data['payment_type'],
                'rent_charge_id' => $data['payment_type'] === 'rent' ? $target->id : null,
                'payer_user_id' => $request->user()->id, 'amount' => $data['amount'], 'method' => $data['method'],
                'reference_number' => $data['reference_number'] ?? null, 'status' => 'pending_verification',
                'paid_at' => $data['paid_at'],
            ]);
            $file = $data['receipt'];
            $path = $file->store('payment-submissions/'.$rental->landlord_id.'/'.$payment->id, 'local');
            PaymentSubmission::create([
                'payment_id' => $payment->id, 'submitted_by' => $request->user()->id,
                'reference_number' => $data['reference_number'] ?? null, 'receipt_path' => $path,
                'original_name' => $file->getClientOriginalName(), 'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(), 'submitted_at' => now(),
            ]);
            $audit->record($request->user()->id, 'payment.submitted', 'payment', $payment->id, null, ['type' => $payment->payment_type, 'amount' => $payment->amount], $request);
            return $payment->load('submission');
        });
        $rental->landlord?->notify(new RentFlowNotification('payment.pending', 'Payment awaiting review', $request->user()->name.' submitted a '.$payment->payment_type.' payment.', '/landlord/payment-report'));
        return response()->json(['payment' => $payment], 201);
    }

    public function submitBundle(Request $request, AuditLogger $audit)
    {
        $data = $this->validateBundleRequest($request, true);
        [$rental, $allocations, $charge] = $this->resolveBundle($request, $data['rental_id'], $data['categories'], $data['rent_charge_id'] ?? null, false);
        $expected = collect($allocations)->sum('amount');
        if ((int) $data['amount'] !== (int) $expected) throw ValidationException::withMessages(['amount' => ['The received amount must match the selected categories.']]);

        $allowPendingDuplicate = (bool) ($data['allow_pending_duplicate'] ?? false);
        $payment = DB::transaction(function () use ($request, $data, $rental, $allocations, $charge, $audit, $allowPendingDuplicate) {
            $lockedRental = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            [$lockedRental, $allocations, $charge] = $this->resolveBundle($request, $lockedRental->id, $data['categories'], $data['rent_charge_id'] ?? null, false);
            if ((int) $data['amount'] !== (int) collect($allocations)->sum('amount')) throw ValidationException::withMessages(['amount' => ['The received amount must match the selected categories.']]);
            $this->assertBundleNotPaid($lockedRental, $data['categories'], $charge, $allowPendingDuplicate);
            $payment = Payment::create(['lease_id' => null, 'rental_id' => $lockedRental->id, 'payment_type' => 'initial_payment', 'rent_charge_id' => $charge?->id, 'payer_user_id' => $request->user()->id, 'amount' => $data['amount'], 'method' => $data['method'], 'reference_number' => $data['reference_number'] ?? null, 'status' => 'pending_verification', 'paid_at' => $data['paid_at']]);
            foreach ($allocations as $allocation) $payment->initialAllocations()->create(['category' => $allocation['category'], 'amount' => $allocation['amount']]);
            $file = $data['receipt'];
            $path = $file->store('payment-submissions/'.$lockedRental->landlord_id.'/'.$payment->id, 'local');
            PaymentSubmission::create(['payment_id' => $payment->id, 'submitted_by' => $request->user()->id, 'reference_number' => $data['reference_number'] ?? null, 'receipt_path' => $path, 'original_name' => $file->getClientOriginalName(), 'mime_type' => $file->getMimeType(), 'size_bytes' => $file->getSize(), 'submitted_at' => now()]);
            $audit->record($request->user()->id, 'payment.submitted', 'payment', $payment->id, null, ['type' => 'initial_payment', 'allocations' => $allocations, 'amount' => $payment->amount], $request);
            return $payment->load(['submission', 'initialAllocations']);
        });
        $rental->landlord?->notify(new RentFlowNotification('payment.pending', 'Payment awaiting review', $request->user()->name.' submitted a payment.', '/landlord/payment-report'));
        return response()->json(['payment' => $payment], 201);
    }

    public function recordCashBundle(Request $request, AuditLogger $audit)
    {
        $data = $this->validateBundleRequest($request, false);
        [$rental, $allocations, $charge] = $this->resolveBundle($request, $data['rental_id'], $data['categories'], $data['rent_charge_id'] ?? null, true);
        if ((int) $data['amount'] !== (int) collect($allocations)->sum('amount')) throw ValidationException::withMessages(['amount' => ['The received amount must match the selected categories.']]);
        $payment = DB::transaction(function () use ($request, $data, $rental, $audit) {
            $lockedRental = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            [$lockedRental, $allocations, $charge] = $this->resolveBundle($request, $lockedRental->id, $data['categories'], $data['rent_charge_id'] ?? null, true);
            $expected = collect($allocations)->sum('amount');
            if ((int) $data['amount'] !== (int) $expected) throw ValidationException::withMessages(['amount' => ['The received amount must match the selected categories.']]);
            $this->assertBundleNotPaid($lockedRental, $data['categories'], $charge);
            $payment = Payment::create(['lease_id' => null, 'rental_id' => $lockedRental->id, 'payment_type' => 'initial_payment', 'rent_charge_id' => $charge?->id, 'payer_user_id' => $lockedRental->tenant_user_id, 'amount' => $data['amount'], 'method' => 'cash', 'status' => 'verified', 'paid_at' => $data['paid_at'], 'verified_by' => $request->user()->id, 'verified_at' => now()]);
            foreach ($allocations as $allocation) $payment->initialAllocations()->create(['category' => $allocation['category'], 'amount' => $allocation['amount']]);
            $this->settleInitialBundle($payment, $request->user());
            $audit->record($request->user()->id, 'payment.cash_recorded', 'payment', $payment->id, null, ['type' => 'initial_payment', 'allocations' => $allocations, 'amount' => $payment->amount], $request);
            return $payment->load(['rental.room', 'payer', 'initialAllocations']);
        });
        $rental->tenant?->notify(new RentFlowNotification('payment.cash_recorded', 'Cash payment recorded', 'Your landlord recorded a payment of ₱'.number_format((float) $payment->amount, 0).'.', '/tenant/payments'));
        return response()->json(['payment' => $payment], 201);
    }

    public function bundleQuote(Request $request)
    {
        $data = $request->validate(['rental_id' => ['required', 'integer']]);
        $rental = Rental::whereKey($data['rental_id'])->where('landlord_id', $request->user()->id)->whereIn('status', ['move_in_pending', 'active'])->firstOrFail();
        return response()->json([
            'rental_id' => $rental->id,
            'advance' => $this->advanceDue($rental->advancePayment),
            'security_deposit' => $this->depositDue($rental->securityDeposit),
            'rent_charges' => $rental->rentCharges()->whereIn('status', ['unpaid', 'overdue'])->orderBy('due_date')->get(['id', 'billing_month', 'due_date', 'amount', 'status']),
        ]);
    }

    public function recordCash(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'payment_type' => ['required', Rule::in(['rent', 'advance', 'security_deposit'])],
            'rent_charge_id' => ['required_if:payment_type,rent', 'nullable', 'integer', 'exists:rent_charges,id'],
            'rental_id' => ['required_unless:payment_type,rent', 'nullable', 'integer', 'exists:rentals,id'],
            'amount' => ['required', 'integer', 'min:1', 'max:9999999999'], 'paid_at' => ['required', 'date', 'before_or_equal:now'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        [$rental, $amount, $target] = $this->resolveLandlordPaymentTarget($request, $data);
        if (abs((float) $data['amount'] - $amount) > 0.009) {
            throw ValidationException::withMessages(['amount' => ['Cash must cover the full required amount. Partial payments are not accepted.']]);
        }
        $payment = DB::transaction(function () use ($request, $data, $rental, $target, $audit) {
            $target = $this->lockPaymentTarget($data['payment_type'], $target);
            $this->assertNoPendingDuplicate($rental, $data, $target);
            $payment = Payment::create([
                'lease_id' => null, 'rental_id' => $rental->id, 'payment_type' => $data['payment_type'],
                'rent_charge_id' => $data['payment_type'] === 'rent' ? $target->id : null,
                'payer_user_id' => $rental->tenant_user_id, 'amount' => $data['amount'], 'method' => 'cash',
                'reference_number' => null, 'status' => 'verified', 'paid_at' => $data['paid_at'],
                'verified_by' => $request->user()->id, 'verified_at' => now(),
            ]);
            $this->settleVerified($payment, $target, $request->user());
            $audit->record($request->user()->id, 'payment.cash_recorded', 'payment', $payment->id, null, ['type' => $payment->payment_type, 'amount' => $payment->amount], $request);
            return $payment->load(['rental.room', 'payer']);
        });
        $rental->tenant?->notify(new RentFlowNotification('payment.cash_recorded', 'Cash payment recorded', 'Your landlord recorded a cash payment of ₱'.number_format((float) $payment->amount, 2).'.', '/tenant/payments'));
        return response()->json(['payment' => $payment], 201);
    }

    public function decide(Request $request, Payment $payment, AuditLogger $audit)
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['verified', 'rejected'])], 'rejection_reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:2000']]);
        abort_unless($payment->rental()->where('landlord_id', $request->user()->id)->exists(), 404);
        DB::transaction(function () use ($request, $payment, $data, $audit) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'pending_verification', 409, 'This payment has already been reviewed.');
            $target = null;
            if ($locked->payment_type === 'initial_payment') {
                $this->assertInitialBundleStillPayable($locked);
            } elseif ($locked->payment_type === 'rent') {
                $target = RentCharge::whereKey($locked->rent_charge_id)->lockForUpdate()->firstOrFail();
                abort_unless($target->rental_id === $locked->rental_id && in_array($target->status, ['unpaid', 'overdue'], true) && abs((float) $target->amount - (float) $locked->amount) < 0.009, 409, 'This rent charge is no longer payable for that full amount.');
            } else {
                $rental = Rental::whereKey($locked->rental_id)->lockForUpdate()->firstOrFail();
                if ($locked->payment_type === 'advance') $target = $rental->advancePayment;
                if ($locked->payment_type === 'security_deposit') $target = $rental->securityDeposit;
                abort_unless($target, 409);
                $expected = $locked->payment_type === 'advance' ? $this->advanceDue($target) : $this->depositDue($target);
                abort_unless(abs($expected - (float) $locked->amount) < 0.009 && $expected > 0, 409, 'This payment is not the full remaining required amount.');
            }

            if ($data['decision'] === 'verified') {
                $locked->update(['status' => 'verified', 'verified_by' => $request->user()->id, 'verified_at' => now(), 'rejection_reason' => null]);
                if ($locked->payment_type === 'initial_payment') $this->settleInitialBundle($locked, $request->user());
                else $this->settleVerified($locked, $target, $request->user());
            } else {
                $locked->update(['status' => 'rejected', 'verified_by' => $request->user()->id, 'verified_at' => now(), 'rejection_reason' => $data['rejection_reason']]);
            }
            $audit->record($request->user()->id, 'payment.'.$data['decision'], 'payment', $locked->id, ['status' => 'pending_verification'], ['status' => $data['decision']], $request);
        });
        $payment->payer?->notify(new RentFlowNotification('payment.'.$data['decision'], 'Payment '.$data['decision'], $data['decision'] === 'rejected' ? ($data['rejection_reason'] ?? 'Please contact your landlord.') : 'Your payment was verified.', '/tenant/payments'));
        return response()->json(['payment' => $payment->fresh(['rental.room', 'submission', 'rentCharge'])]);
    }

    public function advanceOverview(Request $request)
    {
        $rentals = Rental::where('tenant_user_id', $request->user()->id)->with(['advancePayment.transactions', 'advancePayment.allocations', 'rentCharges'])->latest()->get();
        return response()->json(['advance' => $rentals->map(fn ($rental) => $this->advancePayload($rental->advancePayment, $rental))]);
    }

    public function requestAdvanceUse(Request $request, AuditLogger $audit, RentFlowSystemDate $systemDate)
    {
        $data = $request->validate(['rent_charge_id' => ['required', 'integer', 'exists:rent_charges,id']]);
        $charge = RentCharge::with('rental')->whereKey($data['rent_charge_id'])->firstOrFail();
        abort_unless($charge->rental->tenant_user_id === $request->user()->id && $charge->rental->status === 'active', 404);
        [$usage, $balance] = DB::transaction(function () use ($request, $charge, $systemDate) {
            $rental = Rental::whereKey($charge->rental_id)->lockForUpdate()->firstOrFail();
            abort_unless($rental->tenant_user_id === $request->user()->id && $rental->status === 'active', 404);
            $advance = AdvancePayment::where('rental_id', $rental->id)->lockForUpdate()->firstOrFail();
            $lockedCharge = RentCharge::whereKey($charge->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($lockedCharge->status, ['unpaid', 'overdue'], true) && $lockedCharge->due_date->format('Y-m') <= $systemDate->today()->format('Y-m'), 422, 'Only the current unpaid month or an overdue month can be selected.');
            $balance = $this->advanceBalance($advance);
            if ($balance <= 0 || abs($balance - (float) $lockedCharge->amount) > 0.009) {
                throw ValidationException::withMessages(['advance' => ['The entire available advance must exactly cover the eligible unpaid rent amount. Partial usage and excess allocation are not allowed.']]);
            }
            $pending = AdvanceUsageRequest::where('advance_payment_id', $advance->id)->where('rent_charge_id', $lockedCharge->id)->where('status', 'pending')->exists();
            abort_if($pending, 409, 'An advance usage request for this month is already pending.');
            $usage = AdvanceUsageRequest::create(['advance_payment_id' => $advance->id, 'rent_charge_id' => $lockedCharge->id, 'requested_by' => $request->user()->id, 'status' => 'pending']);
            return [$usage, $balance];
        });
        $charge->rental->landlord?->notify(new RentFlowNotification('advance.use_requested', 'Advance usage request', $request->user()->name.' requested to apply advance to rent.', '/landlord/payment-report'));
        $audit->record($request->user()->id, 'advance.usage_requested', 'advance_usage_request', $usage->id, null, ['rent_charge_id' => $charge->id, 'amount' => $balance], $request);
        return response()->json(['request' => $usage], 201);
    }

    public function decideAdvanceUse(Request $request, AdvanceUsageRequest $usage, AuditLogger $audit, RentFlowSystemDate $systemDate)
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approved', 'rejected'])], 'response' => ['nullable', 'string', 'max:2000']]);
        abort_unless($usage->advancePayment->rental()->where('landlord_id', $request->user()->id)->exists(), 404);
        DB::transaction(function () use ($request, $usage, $data, $audit, $systemDate) {
            $locked = AdvanceUsageRequest::whereKey($usage->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'pending', 409);
            if ($data['decision'] === 'approved') {
                $advance = AdvancePayment::whereKey($locked->advance_payment_id)->lockForUpdate()->firstOrFail();
                $charge = RentCharge::whereKey($locked->rent_charge_id)->lockForUpdate()->firstOrFail();
                abort_unless($charge->rental_id === $advance->rental_id && in_array($charge->status, ['unpaid', 'overdue'], true) && $charge->billing_month <= $systemDate->today()->format('Y-m'), 422);
                $balance = $this->advanceBalance($advance);
                abort_unless($balance > 0 && abs($balance - (float) $charge->amount) < 0.009, 422, 'The full available advance must exactly cover the selected unpaid rent amount.');
                AdvancePaymentAllocation::create(['advance_usage_request_id' => $locked->id, 'advance_payment_id' => $advance->id, 'rent_charge_id' => $charge->id, 'amount' => $balance, 'approved_by' => $request->user()->id]);
                $charge->update(['status' => 'paid_via_advance', 'settled_at' => now()]);
            }
            $locked->update(['status' => $data['decision'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'response' => $data['response'] ?? null]);
            $audit->record($request->user()->id, 'advance.usage_'.$data['decision'], 'advance_usage_request', $locked->id, ['status' => 'pending'], ['status' => $data['decision']], $request);
        });
        return response()->json(['request' => $usage->fresh(['rentCharge', 'reviewer'])]);
    }

    public function depositOverview(Request $request)
    {
        $rentals = Rental::where('tenant_user_id', $request->user()->id)->with(['securityDeposit.transactions', 'securityDeposit.deductions'])->latest()->get();
        return response()->json(['deposits' => $rentals->map(fn ($rental) => $this->depositPayload($rental->securityDeposit, $rental))]);
    }

    public function requestCorrection(Request $request, Payment $payment)
    {
        abort_unless($payment->payer_user_id === $request->user()->id && $payment->status === 'verified', 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $correction = PaymentCorrectionRequest::create(['payment_id' => $payment->id, 'requested_by' => $request->user()->id, 'reason' => $data['reason'], 'status' => 'pending']);
        return response()->json(['correction_request' => $correction], 201);
    }

    public function myRentals(Request $request, TenantAdvanceDepositPaymentStatus $paymentStatus)
    {
        $rentals = Rental::where('tenant_user_id', $request->user()->id)->with(['room:id,room_number,room_type', 'landlord:id,name', 'landlord.landlordProfile', 'additionalOccupants', 'advancePayment.transactions', 'advancePayment.allocations', 'securityDeposit.transactions'])->latest()->get();
        $statuses = $paymentStatus->forRentals($rentals, $request->user()->id);
        return $rentals->map(fn ($rental) => [...$rental->toArray(), ...$this->advanceDepositSummary($rental), 'advance_deposit_payment_status' => $statuses[$rental->id] ?? []]);
    }

    private function advanceDepositSummary(Rental $rental): array
    {
        $advanceReceived = (float) ($rental->advancePayment?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0);
        $advanceRefunded = (float) ($rental->advancePayment?->transactions->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount') ?? 0);
        $advanceAllocated = (float) ($rental->advancePayment?->allocations->sum('amount') ?? 0);
        $advanceBalance = max(0, $advanceReceived - $advanceRefunded - $advanceAllocated);
        $depositReceived = (float) ($rental->securityDeposit?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0);
        return [
            'advance_received' => number_format($advanceReceived, 2, '.', ''),
            'advance_due' => number_format(max(0, (float) $rental->advance_required - $advanceBalance), 2, '.', ''),
            'deposit_received' => number_format($depositReceived, 2, '.', ''),
            'deposit_due' => number_format(max(0, (float) $rental->security_deposit_required - $depositReceived), 2, '.', ''),
        ];
    }

    private function resolveTenantPaymentTarget(Request $request, array $data): array
    {
        if ($data['payment_type'] === 'rent') {
            $target = RentCharge::with('rental')->whereKey($data['rent_charge_id'])->firstOrFail();
            abort_unless($target->rental->tenant_user_id === $request->user()->id && in_array($target->rental->status, ['move_in_pending', 'active'], true), 404);
            abort_unless(in_array($target->status, ['unpaid', 'overdue'], true), 409);
            return [$target->rental, (float) $target->amount, $target];
        }
        $rental = Rental::whereKey($data['rental_id'])->where('tenant_user_id', $request->user()->id)->whereIn('status', ['move_in_pending', 'active'])->firstOrFail();
        if ($data['payment_type'] === 'advance') return [$rental, $this->advanceDue($rental->advancePayment), $rental->advancePayment];
        return [$rental, $this->depositDue($rental->securityDeposit), $rental->securityDeposit];
    }

    private function validateBundleRequest(Request $request, bool $withReceipt): array
    {
        return $request->validate([
            'categories' => ['required', 'array', 'min:1', 'max:3'],
            'categories.*' => ['required', 'distinct', Rule::in(['rent', 'advance', 'security_deposit'])],
            'rental_id' => ['required', 'integer', 'exists:rentals,id'],
            'rent_charge_id' => ['nullable', 'integer', 'exists:rent_charges,id'],
            'amount' => ['required', 'integer', 'min:1', 'max:9999999999'],
            'paid_at' => ['required', 'date', 'before_or_equal:now'],
            'method' => [$withReceipt ? 'required' : 'nullable', Rule::in(['gcash', 'bank_transfer'])],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'allow_pending_duplicate' => ['nullable', 'boolean'],
            'receipt' => [$withReceipt ? 'required' : 'nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);
    }

    private function resolveBundle(Request $request, int $rentalId, array $categories, ?int $chargeId, bool $landlord): array
    {
        $rentals = Rental::whereKey($rentalId)->whereIn('status', ['move_in_pending', 'active']);
        $landlord ? $rentals->where('landlord_id', $request->user()->id) : $rentals->where('tenant_user_id', $request->user()->id);
        $rental = $rentals->firstOrFail();
        $allocations = [];
        $charge = null;
        foreach ($categories as $category) {
            if ($category === 'rent') {
                if (! $chargeId) throw ValidationException::withMessages(['rent_charge_id' => ['Choose an unpaid rent charge for Monthly Bill.']]);
                $charge = RentCharge::whereKey($chargeId)->where('rental_id', $rental->id)->firstOrFail();
                abort_unless(in_array($charge->status, ['unpaid', 'overdue'], true), 409, 'This rent charge is no longer payable.');
                $amount = (float) $charge->amount;
            } elseif ($category === 'advance') {
                $target = $rental->advancePayment;
                $amount = $this->advanceDue($target);
            } else {
                $target = $rental->securityDeposit;
                $amount = $this->depositDue($target);
            }
            if ($amount <= 0 || floor($amount) !== $amount) throw ValidationException::withMessages(['categories' => ['Each selected category must have a whole-peso balance due.']]);
            $allocations[] = ['category' => $category, 'amount' => (int) $amount];
        }
        if (in_array('rent', $categories, true) && ! $chargeId) throw ValidationException::withMessages(['rent_charge_id' => ['Choose an unpaid rent charge for Monthly Bill.']]);
        return [$rental, $allocations, $charge];
    }

    private function assertBundleNotPaid(Rental $rental, array $categories, ?RentCharge $charge, bool $allowPendingDuplicate = false): void
    {
        foreach ($categories as $category) {
            $type = ['rent' => 'rent', 'advance' => 'advance', 'security_deposit' => 'security_deposit'][$category];
            $query = Payment::where('rental_id', $rental->id)
                ->where(fn ($q) => $q->where('payment_type', $type)->orWhereHas('initialAllocations', fn ($a) => $a->where('category', $category)));
            if ($category === 'rent') $query->where('rent_charge_id', $charge?->id);
            abort_if((clone $query)->where('status', 'verified')->exists(), 409, 'A verified payment already covers one of these categories.');
            $pendingDuplicateAllowed = $allowPendingDuplicate && in_array($category, ['advance', 'security_deposit'], true);
            abort_if(! $pendingDuplicateAllowed && (clone $query)->where('status', 'pending_verification')->exists(), 409, 'A payment for one of these categories is already awaiting verification.');
        }
    }

    private function assertInitialBundleStillPayable(Payment $payment): void
    {
        $rental = Rental::whereKey($payment->rental_id)->lockForUpdate()->firstOrFail();
        $allocations = $payment->initialAllocations()->lockForUpdate()->get();
        abort_if($allocations->isEmpty(), 409, 'This payment has no category allocations.');
        $sum = 0;
        foreach ($allocations as $allocation) {
            if ($allocation->category === 'rent') {
                $target = RentCharge::whereKey($payment->rent_charge_id)->where('rental_id', $rental->id)->lockForUpdate()->firstOrFail();
                abort_unless(in_array($target->status, ['unpaid', 'overdue'], true) && (int) $target->amount === (int) $allocation->amount, 409, 'This rent charge is no longer payable for that amount.');
            } elseif ($allocation->category === 'advance') {
                $target = AdvancePayment::where('rental_id', $rental->id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $this->advanceDue($target) === (int) $allocation->amount, 409, 'The advance amount due has changed.');
            } else {
                $target = SecurityDeposit::where('rental_id', $rental->id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $this->depositDue($target) === (int) $allocation->amount, 409, 'The deposit amount due has changed.');
            }
            $sum += (int) $allocation->amount;
        }
        abort_unless($sum === (int) $payment->amount, 409, 'Payment allocations do not match the received amount.');
    }

    private function settleInitialBundle(Payment $payment, User $actor): void
    {
        foreach ($payment->initialAllocations as $allocation) {
            if ($allocation->category === 'rent') {
                $charge = RentCharge::whereKey($payment->rent_charge_id)->lockForUpdate()->firstOrFail();
                $charge->update(['status' => 'paid', 'settled_at' => now()]);
            } elseif ($allocation->category === 'advance') {
                $advance = AdvancePayment::where('rental_id', $payment->rental_id)->lockForUpdate()->firstOrFail();
                AdvancePaymentTransaction::create(['advance_payment_id' => $advance->id, 'payment_id' => $payment->id, 'transaction_type' => 'received', 'amount' => $allocation->amount, 'status' => 'verified', 'recorded_by' => $actor->id]);
            } else {
                $deposit = SecurityDeposit::where('rental_id', $payment->rental_id)->lockForUpdate()->firstOrFail();
                SecurityDepositTransaction::create(['security_deposit_id' => $deposit->id, 'payment_id' => $payment->id, 'transaction_type' => 'received', 'amount' => $allocation->amount, 'status' => 'verified', 'recorded_by' => $actor->id]);
            }
        }
    }

    private function resolveLandlordPaymentTarget(Request $request, array $data): array
    {
        if ($data['payment_type'] === 'rent') {
            $target = RentCharge::with('rental')->whereKey($data['rent_charge_id'])->firstOrFail();
            abort_unless($target->rental->landlord_id === $request->user()->id, 404);
            abort_unless(in_array($target->status, ['unpaid', 'overdue'], true), 409);
            return [$target->rental, (float) $target->amount, $target];
        }
        $rental = Rental::whereKey($data['rental_id'])->where('landlord_id', $request->user()->id)->whereIn('status', ['move_in_pending', 'active'])->firstOrFail();
        if ($data['payment_type'] === 'advance') return [$rental, $this->advanceDue($rental->advancePayment), $rental->advancePayment];
        return [$rental, $this->depositDue($rental->securityDeposit), $rental->securityDeposit];
    }

    private function assertNoPendingDuplicate(Rental $rental, array $data, $target): void
    {
        $query = Payment::where('rental_id', $rental->id)->where('payment_type', $data['payment_type'])->whereIn('status', ['pending_verification', 'verified']);
        if ($data['payment_type'] === 'rent') $query->where('rent_charge_id', $target->id);
        abort_if($query->exists(), 409, 'A payment for this amount is already pending or verified.');
        if (in_array($data['payment_type'], ['advance', 'security_deposit'], true) && (float) $target->required_amount <= 0) {
            throw ValidationException::withMessages(['payment_type' => ['No payment is required for this category.']]);
        }
    }

    private function lockPaymentTarget(string $paymentType, $target)
    {
        $model = match ($paymentType) {
            'rent' => RentCharge::class,
            'advance' => AdvancePayment::class,
            'security_deposit' => SecurityDeposit::class,
        };
        return $model::whereKey($target->id)->lockForUpdate()->firstOrFail();
    }

    private function settleVerified(Payment $payment, $target, User $actor): void
    {
        if ($payment->payment_type === 'rent') {
            $target->update(['status' => 'paid', 'settled_at' => now()]);
        } elseif ($payment->payment_type === 'advance') {
            AdvancePaymentTransaction::create(['advance_payment_id' => $target->id, 'payment_id' => $payment->id, 'transaction_type' => 'received', 'amount' => $payment->amount, 'status' => 'verified', 'recorded_by' => $actor->id, 'notes' => $payment->method === 'cash' ? 'Cash received by landlord.' : null]);
        } elseif ($payment->payment_type === 'security_deposit') {
            SecurityDepositTransaction::create(['security_deposit_id' => $target->id, 'payment_id' => $payment->id, 'transaction_type' => 'received', 'amount' => $payment->amount, 'status' => 'verified', 'recorded_by' => $actor->id, 'notes' => $payment->method === 'cash' ? 'Cash received by landlord.' : null]);
        }
    }

    private function advanceDue(?AdvancePayment $advance): float
    {
        if (! $advance) return 0;
        return max(0, (float) $advance->required_amount - $this->advanceReceived($advance));
    }

    private function advanceReceived(AdvancePayment $advance): float
    {
        $received = (float) $advance->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount');
        $refunded = (float) $advance->transactions()->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount');
        $allocated = (float) $advance->allocations()->sum('amount');
        return max(0, $received - $refunded - $allocated);
    }

    private function advanceBalance(?AdvancePayment $advance): float { return $advance ? $this->advanceReceived($advance) : 0; }

    private function depositDue(?SecurityDeposit $deposit): float
    {
        if (! $deposit) return 0;
        $received = (float) $deposit->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount');
        return max(0, (float) $deposit->required_amount - $received);
    }

    private function advancePayload(?AdvancePayment $advance, Rental $rental): array
    {
        $received = $advance ? (float) $advance->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') : 0;
        $allocated = $advance ? (float) $advance->allocations()->sum('amount') : 0;
        $refunded = $advance ? (float) $advance->transactions()->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount') : 0;
        return ['rental_id' => $rental->id, 'required' => $advance?->required_amount ?? '0.00', 'received' => number_format($received, 2, '.', ''), 'allocated' => number_format($allocated, 2, '.', ''), 'available_balance' => number_format(max(0, $received - $allocated - $refunded), 2, '.', ''), 'refunded' => number_format($refunded, 2, '.', ''), 'transactions' => $advance?->transactions()->with('payment')->latest()->get() ?? []];
    }

    private function depositPayload(?SecurityDeposit $deposit, Rental $rental): array
    {
        $received = $deposit ? (float) $deposit->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') : 0;
        $deductions = $deposit ? (float) $deposit->deductions()->sum('amount') : 0;
        $refunds = $deposit ? (float) $deposit->transactions()->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount') : 0;
        return ['rental_id' => $rental->id, 'required' => $deposit?->required_amount ?? '0.00', 'received' => number_format($received, 2, '.', ''), 'deductions' => number_format($deductions, 2, '.', ''), 'refunded' => number_format($refunds, 2, '.', ''), 'refundable' => number_format(max(0, $received - $deductions - $refunds), 2, '.', ''), 'transactions' => $deposit?->transactions()->with('payment')->latest()->get() ?? [], 'deduction_records' => $deposit?->deductions()->latest()->get() ?? []];
    }
}

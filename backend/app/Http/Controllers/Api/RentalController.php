<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvancePayment;
use App\Models\AdvancePaymentAllocation;
use App\Models\AdvancePaymentTransaction;
use App\Models\AdvanceUsageRequest;
use App\Models\ArchiveRecord;
use App\Models\DepositDeduction;
use App\Models\MoveInOutRecord;
use App\Models\Payment;
use App\Models\RentalPaymentAllocation;
use App\Models\RentCharge;
use App\Models\Rental;
use App\Models\Room;
use App\Models\SecurityDeposit;
use App\Models\SecurityDepositTransaction;
use App\Models\TenantInvitation;
use App\Models\TenantRequirementSubmission;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RentFlowSettings;
use App\Services\RentFlowSystemDate;
use App\Services\RentalCancellationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RentalController extends Controller
{
    private const OCCUPYING = ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending'];

    public function index(Request $request)
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['invitation_pending', 'move_in_pending', 'active', 'move_out_pending', 'ended', 'cancelled'])], 'q' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'between:1,100']]);
        return Rental::where('landlord_id', $request->user()->id)->whereNull('archived_at')->with(['room:id,room_number,room_type,status', 'tenant:id,name,email,deleted_at', 'additionalOccupants', 'rentCharges', 'advancePayment.transactions', 'advancePayment.allocations', 'securityDeposit.transactions', 'invitations' => fn ($query) => $query->whereNull('used_at')->whereNull('revoked_at')->latest()])
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['q'] ?? null, fn ($query, $q) => $query->where('tenant_full_name', 'like', '%'.$q.'%'))
            ->latest()->paginate($data['per_page'] ?? 25)->through(function (Rental $rental) {
                $invite = $rental->invitations->first();
                $code = $invite?->code_encrypted ? Crypt::decryptString($invite->code_encrypted) : null;
                $payload = $rental->toArray();
                unset($payload['invitations']);
                $advanceReceived = (float) ($rental->advancePayment?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0);
                $advanceRefunded = (float) ($rental->advancePayment?->transactions->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount') ?? 0);
                $advanceAllocated = (float) ($rental->advancePayment?->allocations->sum('amount') ?? 0);
                $advanceBalance = max(0, $advanceReceived - $advanceRefunded - $advanceAllocated);
                $depositReceived = (float) ($rental->securityDeposit?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0);
                $payload['advance_received'] = number_format($advanceReceived, 2, '.', '');
                $payload['advance_due'] = number_format(max(0, (float) $rental->advance_required - $advanceBalance), 2, '.', '');
                $payload['deposit_received'] = number_format($depositReceived, 2, '.', '');
                $payload['deposit_due'] = number_format(max(0, (float) $rental->security_deposit_required - $depositReceived), 2, '.', '');
                return [...$payload, 'invitation_code' => $code];
            });
    }

    public function record(Request $request, Rental $rental, AuditLogger $audit)
    {
        $this->authorizeRental($request, $rental, true);
        $rental->load([
            'room:id,room_number,room_type',
            'additionalOccupants:id,rental_id,full_name,gender,contact_number,relationship',
            'tenant:id,username,email,status,created_at',
            'tenant.tenantProfile:user_id,emergency_contact_name,emergency_contact_number',
            'advancePayment.transactions', 'advancePayment.allocations', 'securityDeposit.transactions',
        ]);
        $invitation = $rental->invitations()->latest('id')->first();
        $requirements = TenantRequirementSubmission::query()
            ->whereHas('invitation', fn ($query) => $query->where('rental_id', $rental->id))
            ->latest('id')
            ->get(['id', 'tenant_invitation_id', 'requirements_snapshot', 'responses', 'status', 'review_note', 'created_at', 'reviewed_at']);
        $invitationStatus = ! $invitation ? 'revoked' : ($invitation->used_at ? 'used' : ($invitation->revoked_at ? 'revoked' : 'pending'));
        $invitationCode = $invitation && $invitation->code_encrypted && ! $invitation->used_at && ! $invitation->revoked_at
            ? Crypt::decryptString($invitation->code_encrypted)
            : null;

        $audit->record($request->user()->id, 'rental.record_viewed', 'rental', $rental->id, null, null, $request);

        return response()->json([
            'rental_id' => $rental->id,
            'registration_details' => [
                'full_name' => $rental->tenant_full_name,
                'gender' => $rental->tenant_gender,
                'contact_number' => $rental->tenant_contact_number,
                'email' => $rental->tenant_email,
                'address' => $rental->tenant_address,
            ],
            'emergency_contact' => [
                'name' => $rental->emergency_contact_name ?: $rental->tenant?->tenantProfile?->emergency_contact_name,
                'number' => $rental->emergency_contact_number ?: $rental->tenant?->tenantProfile?->emergency_contact_number,
            ],
            'additional_occupants' => $rental->additionalOccupants,
            'room' => [
                'number' => $rental->room?->room_number,
                'type' => $rental->room?->room_type,
            ],
            'rental' => [
                'status' => $rental->status,
                'monthly_rent' => $rental->monthly_rent,
                'advance' => $rental->advance_required,
                'deposit' => $rental->security_deposit_required,
                'advance_received' => $rental->advancePayment?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0,
                'deposit_received' => $rental->securityDeposit?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0,
                'advance_due' => max(0, (float) $rental->advance_required - max(0, (float) ($rental->advancePayment?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0) - (float) ($rental->advancePayment?->transactions->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount') ?? 0) - (float) ($rental->advancePayment?->allocations->sum('amount') ?? 0))),
                'deposit_due' => max(0, (float) $rental->security_deposit_required - (float) ($rental->securityDeposit?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0)),
                'due_day' => $rental->rent_due_day,
                'planned_move_in_date' => $rental->planned_move_in_date,
                'actual_move_in_date' => $rental->actual_move_in_date,
                'planned_move_out_date' => $rental->planned_move_out_date,
                'actual_move_out_date' => $rental->actual_move_out_date,
            ],
            'invitation' => [
                'status' => $invitationStatus,
                'used_at' => $invitation?->used_at,
                'revoked_at' => $invitation?->revoked_at,
                ...($invitationCode !== null ? ['code' => $invitationCode] : []),
            ],
            'account' => $rental->tenant ? [
                'username' => $rental->tenant->username,
                'email' => $rental->tenant->email,
                'registration_date' => $rental->tenant->created_at,
                'status' => $rental->tenant->status,
            ] : null,
            'requirements' => $requirements,
        ]);
    }

    public function store(Request $request, AuditLogger $audit, RentFlowSystemDate $systemDate, RentFlowSettings $settings)
    {
        $data = $request->validate([
            'room_id' => ['required', 'integer', 'exists:rooms,id'], 'tenant_full_name' => ['required', 'string', 'max:160'],
            'tenant_gender' => ['required', Rule::in(['Male', 'Female'])], 'tenant_contact_number' => ['required', 'string', 'regex:/^\d{11}$/'],
            'tenant_address' => ['required', 'string', 'max:5000'],
            'covered_bills' => ['required', 'array', 'min:1', 'max:2'], 'covered_bills.*' => ['required', Rule::in(['advance_deposit', 'regular_monthly']), 'distinct'],
            'advance_deposit_choice' => ['nullable', Rule::in(['pay_later', 'waived'])],
            'amount_received' => ['required', 'integer', 'min:1', 'max:9999999999'],
            'payment_method' => ['required', Rule::in(['cash', 'gcash', 'bank'])],
            'reference_number' => ['nullable', 'required_if:payment_method,gcash,bank', 'string', 'min:4', 'max:120', 'regex:/^[A-Za-z0-9-]+$/'],
            'planned_move_in_date' => ['required', 'date', 'after_or_equal:'.$systemDate->today()->toDateString()], 'planned_move_out_date' => ['nullable', 'date', 'after:planned_move_in_date'],
            'additional_occupants' => ['sometimes', 'array', 'max:1'],
            'additional_occupants.*.full_name' => ['required', 'string', 'max:160'],
            'additional_occupants.*.gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'additional_occupants.*.contact_number' => ['nullable', 'string', 'regex:/^\d{11}$/'],
            'additional_occupants.*.relationship' => ['nullable', 'string', 'max:60'],
        ]);

        [$rental, $code] = DB::transaction(function () use ($request, $data, $settings) {
            $room = Room::whereKey($data['room_id'])->lockForUpdate()->firstOrFail();
            abort_unless($room->landlord_id === $request->user()->id, 404);
            if ($room->status !== 'available' || $room->rentals()->whereIn('status', self::OCCUPYING)->exists()) {
                throw ValidationException::withMessages(['room_id' => ['This room is unavailable or already has a pending or active rental.']]);
            }
            $additional = $data['additional_occupants'] ?? [];
            $capacity = $room->room_type === 'single' ? 1 : 2;
            if (1 + count($additional) > $capacity) {
                throw ValidationException::withMessages(['additional_occupants' => ['The selected room does not have capacity for this many occupants.']]);
            }

            $rent = (int) $room->monthly_rent;
            $covered = $data['covered_bills'];
            $includeAdvanceDeposit = in_array('advance_deposit', $covered, true);
            $includeRegularMonthly = in_array('regular_monthly', $covered, true);
            if (! $includeAdvanceDeposit && ! in_array($data['advance_deposit_choice'] ?? null, ['pay_later', 'waived'], true)) {
                throw ValidationException::withMessages(['advance_deposit_choice' => ['Choose whether advance and deposit will be paid later or waived.']]);
            }
            $payAdvanceDepositLater = ! $includeAdvanceDeposit && ($data['advance_deposit_choice'] ?? null) === 'pay_later';
            $advanceRequired = $includeAdvanceDeposit || $payAdvanceDepositLater ? $rent : 0;
            $depositRequired = $includeAdvanceDeposit || $payAdvanceDepositLater ? $rent : 0;
            $expectedTotal = ($includeAdvanceDeposit ? $rent * 2 : 0) + ($includeRegularMonthly ? $rent : 0);
            if ((int) $data['amount_received'] !== $expectedTotal) {
                throw ValidationException::withMessages(['amount_received' => ['Amount received must equal the automatically calculated total of the selected covered bills (₱'.number_format($expectedTotal).').']]);
            }

            $moveIn = CarbonImmutable::parse($data['planned_move_in_date'], 'Asia/Manila');
            $rentDueDay = $settings->hasStored('default_rent_due_day')
                ? (int) $settings->get('default_rent_due_day')
                : $moveIn->day;
            $rental = Rental::create([
                'landlord_id' => $request->user()->id, 'room_id' => $room->id,
                'tenant_full_name' => $data['tenant_full_name'], 'tenant_gender' => $data['tenant_gender'],
                'tenant_contact_number' => $data['tenant_contact_number'],
                'tenant_address' => $data['tenant_address'], 'emergency_contact_name' => null,
                'emergency_contact_number' => null, 'monthly_rent' => $rent,
                'advance_required' => $advanceRequired, 'security_deposit_required' => $depositRequired,
                'rent_due_day' => $rentDueDay, 'planned_move_in_date' => $moveIn->toDateString(),
                'planned_move_out_date' => $data['planned_move_out_date'] ?? null, 'status' => 'invitation_pending',
                'created_by' => $request->user()->id,
            ]);
            foreach ($additional as $occupant) $rental->additionalOccupants()->create($occupant);

            $month = $moveIn->format('Y-m');
            $charge = RentCharge::create(['rental_id' => $rental->id, 'billing_month' => $month, 'due_date' => $moveIn->toDateString(), 'amount' => $rental->monthly_rent, 'status' => $includeRegularMonthly ? 'paid' : 'unpaid', 'settled_at' => $includeRegularMonthly ? now() : null]);
            $advance = AdvancePayment::create(['rental_id' => $rental->id, 'required_amount' => $rental->advance_required]);
            $deposit = SecurityDeposit::create(['rental_id' => $rental->id, 'required_amount' => $rental->security_deposit_required]);
            $method = $data['payment_method'] === 'bank' ? 'bank_transfer' : $data['payment_method'];
            $payment = Payment::create([
                'lease_id' => null, 'rental_id' => $rental->id, 'payment_type' => 'initial_payment',
                'rent_charge_id' => $includeRegularMonthly ? $charge->id : null, 'payer_user_id' => null,
                'amount' => $expectedTotal, 'method' => $method, 'reference_number' => $method === 'cash' ? null : $data['reference_number'],
                'status' => 'verified', 'paid_at' => now(), 'verified_by' => $request->user()->id, 'verified_at' => now(),
            ]);
            $categories = [];
            if ($includeAdvanceDeposit) {
                $categories[] = ['category' => 'advance', 'amount' => $rent];
                $categories[] = ['category' => 'security_deposit', 'amount' => $rent];
            }
            if ($includeRegularMonthly) $categories[] = ['category' => 'rent', 'amount' => $rent];
            if (array_sum(array_column($categories, 'amount')) !== $expectedTotal) {
                throw ValidationException::withMessages(['amount_received' => ['Payment allocation does not match the received amount.']]);
            }
            foreach ($categories as $allocation) $payment->initialAllocations()->create($allocation);
            if ($includeAdvanceDeposit) {
                $advance->transactions()->create([
                    'payment_id' => $payment->id, 'transaction_type' => 'received', 'amount' => $rent, 'method' => $method,
                    'reference_number' => $data['reference_number'] ?? null, 'status' => 'verified', 'recorded_by' => $request->user()->id,
                    'notes' => 'Initial payment recorded and confirmed by the landlord during rental setup.',
                ]);
                $deposit->transactions()->create([
                    'payment_id' => $payment->id, 'transaction_type' => 'received', 'amount' => $rent, 'method' => $method,
                    'reference_number' => $data['reference_number'] ?? null, 'status' => 'verified', 'recorded_by' => $request->user()->id,
                    'notes' => 'Initial payment recorded and confirmed by the landlord during rental setup.',
                ]);
            }

            $code = $this->issueCode($rental, $request->user()->id);
            return [$rental->load(['room', 'additionalOccupants']), $code];
        });

        $audit->record($request->user()->id, 'rental.created', 'rental', $rental->id, null, ['room_id' => $rental->room_id, 'status' => $rental->status, 'initial_amount_received' => (int) $data['amount_received']], $request);
        return response()->json(['rental' => $rental, 'invitation_code' => $code], 201);
    }

    public function setAdvanceDepositRequired(Request $request, Rental $rental, AuditLogger $audit)
    {
        abort_unless($rental->landlord_id === $request->user()->id, 403);
        $before = null;
        $advanceRequired = 0;
        $depositRequired = 0;
        DB::transaction(function () use ($request, $rental, $audit, &$before, &$advanceRequired, &$depositRequired) {
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->landlord_id === $request->user()->id, 403);
            $advance = AdvancePayment::where('rental_id', $locked->id)->lockForUpdate()->first();
            $deposit = SecurityDeposit::where('rental_id', $locked->id)->lockForUpdate()->first();
            $advanceReceived = $advance?->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0;
            $depositReceived = $deposit?->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0;
            abort_unless((float) $locked->advance_required <= 0 || (float) $advanceReceived < (float) $locked->advance_required || (float) $locked->security_deposit_required <= 0 || (float) $depositReceived < (float) $locked->security_deposit_required, 409, 'Advance and deposit are already fully received.');
            $before = ['advance_required' => $locked->advance_required, 'security_deposit_required' => $locked->security_deposit_required];
            $advanceRequired = max((float) $locked->monthly_rent, (float) $advanceReceived);
            $depositRequired = max((float) $locked->monthly_rent, (float) $depositReceived);
            $locked->update(['advance_required' => $advanceRequired, 'security_deposit_required' => $depositRequired]);
            if ($advance) $advance->update(['required_amount' => $advanceRequired]);
            else AdvancePayment::create(['rental_id' => $locked->id, 'required_amount' => $advanceRequired]);
            if ($deposit) $deposit->update(['required_amount' => $depositRequired]);
            else SecurityDeposit::create(['rental_id' => $locked->id, 'required_amount' => $depositRequired]);
            $audit->record($request->user()->id, 'rental.advance_deposit_required_set', 'rental', $locked->id, $before, ['advance_required' => $advanceRequired, 'security_deposit_required' => $depositRequired], $request);
        });
        return response()->json(['message' => 'Advance and deposit requirements were updated.', 'advance_required' => $advanceRequired, 'security_deposit_required' => $depositRequired]);
    }

    public function invitationStatus(Request $request, Rental $rental)
    {
        $this->authorizeRental($request, $rental);
        $invite = $rental->invitations()->latest()->first();
        return response()->json(['invitation' => $invite ? ['created_at' => $invite->created_at, 'used_at' => $invite->used_at, 'revoked_at' => $invite->revoked_at] : null]);
    }

    public function reissueInvitation(Request $request, Rental $rental, AuditLogger $audit)
    {
        $this->authorizeRental($request, $rental);
        $code = DB::transaction(function () use ($request, $rental) {
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->landlord_id === $request->user()->id, 404);
            abort_unless($locked->status === 'invitation_pending' && ! $locked->tenant_user_id, 409);
            $code = $this->issueCode($locked, $request->user()->id);
            return $code;
        });
        $audit->record($request->user()->id, 'tenant.invitation_reissued', 'rental', $rental->id, null, ['rental_id' => $rental->id], $request);
        return response()->json(['invitation_code' => $code]);
    }

    public function revokeInvitation(Request $request, Rental $rental, AuditLogger $audit, RentalCancellationService $cancellation)
    {
        $this->authorizeRental($request, $rental);
        DB::transaction(function () use ($request, $rental, $audit, $cancellation) {
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->landlord_id === $request->user()->id && $locked->status === 'invitation_pending' && ! $locked->tenant_user_id, 409);
            $locked->invitations()->whereNull('used_at')->whereNull('revoked_at')->firstOrFail();
            $result = $cancellation->cancelPending($locked, $request->user()->id);
            $audit->record($request->user()->id, 'tenant.invitation_revoked', 'rental', $locked->id, ['status' => 'invitation_pending'], ['status' => 'cancelled', ...$result], $request);
        });
        return response()->json(['message' => 'Unused invitation revoked and the preliminary rental cancelled with its move-out date recorded.']);
    }

    public function cancelPendingMoveIn(Request $request, Rental $rental, AuditLogger $audit, RentalCancellationService $cancellation)
    {
        $this->authorizeRental($request, $rental);
        DB::transaction(function () use ($request, $rental, $audit, $cancellation) {
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->landlord_id === $request->user()->id, 404);
            abort_unless($locked->status === 'move_in_pending', 409, 'Only a pending move-in can be cancelled.');

            // Registration is expected before move-in activation. Only an unactivated
            // pending move-in can be cancelled; its tenant and history remain linked.
            if ($locked->actual_move_in_date || $locked->moveRecords()->where('event_type', 'move_in')->exists()) {
                throw ValidationException::withMessages(['rental' => ['This move-in has already been activated. Complete move-out before changing this rental.']]);
            }

            $before = ['status' => $locked->status, 'tenant_user_id' => $locked->tenant_user_id, 'room_id' => $locked->room_id];
            $result = $cancellation->cancelPending($locked, $request->user()->id);
            $audit->record($request->user()->id, 'rental.pending_move_in_cancelled', 'rental', $locked->id, $before, ['status' => 'cancelled', ...$result], $request);
        });

        return response()->json(['message' => 'Pending move-in cancelled. Rental and financial history were preserved.']);
    }

    public function completeMoveIn(Request $request, Rental $rental, AuditLogger $audit, RentFlowSystemDate $systemDate)
    {
        $this->authorizeRental($request, $rental);
        DB::transaction(function () use ($request, $rental, $audit, $systemDate) {
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->landlord_id === $request->user()->id, 404);
            abort_unless($locked->status === 'move_in_pending' && $locked->tenant_user_id && ! $locked->actual_move_in_date, 409, 'Only an unactivated pending move-in can be completed.');
            abort_if($locked->moveRecords()->where('event_type', 'move_in')->exists(), 409, 'This move-in has already been recorded.');

            $room = Room::whereKey($locked->room_id)->lockForUpdate()->firstOrFail();
            abort_unless($room->landlord_id === $request->user()->id, 404);
            $tenant = User::whereKey($locked->tenant_user_id)->lockForUpdate()->firstOrFail();
            abort_unless($tenant->role === 'tenant' && $tenant->status === 'active' && ! $tenant->deleted_at, 409, 'The registered tenant account is not active.');
            $capacity = $room->room_type === 'single' ? 1 : 2;
            abort_if(1 + $locked->additionalOccupants()->count() > $capacity, 409, 'The room does not have enough capacity for this rental.');
            abort_if($room->status !== 'available' || $room->rentals()->whereIn('status', ['active', 'move_out_pending'])->where('id', '!=', $locked->id)->exists(), 409, 'The room is not available for move-in.');

            $payment = Payment::where('rental_id', $locked->id)->where('payment_type', 'initial_payment')->where('status', 'verified')->lockForUpdate()->first();
            $allocated = (float) $payment?->initialAllocations()->sum('amount');
            $depositReceived = (float) $locked->securityDeposit?->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount');
            if (! $payment || abs($allocated - (float) $payment->amount) >= 0.005 || ! $locked->securityDeposit || $depositReceived < (float) $locked->security_deposit_required) {
                throw ValidationException::withMessages(['rental' => ['Verify the required initial payment and security deposit before completing move-in.']]);
            }

            $today = $systemDate->today()->toDateString();
            $locked->update(['status' => 'active', 'actual_move_in_date' => $today]);
            $room->update(['status' => 'occupied']);
            MoveInOutRecord::create(['rental_id' => $locked->id, 'event_type' => 'move_in', 'recorded_by' => $request->user()->id, 'event_date' => $today, 'inspection_details' => []]);
            $audit->record($request->user()->id, 'rental.move_in_completed', 'rental', $locked->id, ['status' => 'move_in_pending'], ['status' => 'active', 'actual_move_in_date' => $today], $request);
        });
        return response()->json(['message' => 'Move-in was recorded. Rental and financial history remain available to authorized reports.']);
    }

    public function archive(Request $request, Rental $rental, AuditLogger $audit, RentalCancellationService $cancellation)
    {
        $this->authorizeRental($request, $rental);
        DB::transaction(function () use ($request, $rental, $audit, $cancellation) {
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->landlord_id === $request->user()->id, 404);
            abort_if($locked->archived_at, 409, 'This rental is already archived.');
            abort_if(in_array($locked->status, ['move_in_pending', 'active', 'move_out_pending'], true), 409, 'Complete move-out before archiving an active tenant rental.');
            $before = $locked->only(['status', 'tenant_user_id', 'room_id']);
            if ($locked->status === 'invitation_pending') {
                $cancellation->cancelPending($locked, $request->user()->id);
            }
            $locked->archived_at = now();
            $locked->save();
            ArchiveRecord::create(['owner_user_id' => $request->user()->id, 'archived_by' => $request->user()->id, 'record_type' => 'rental', 'record_id' => (string) $locked->id, 'status' => 'archived', 'snapshot' => $locked->toArray()]);
            $audit->record($request->user()->id, 'rental.archived', 'rental', $locked->id, $before, ['archived_at' => $locked->archived_at], $request);
        });
        return response()->json(['message' => 'Rental was archived. Financial and rental history remain preserved.']);
    }

    public function completeMoveOut(Request $request, Rental $rental, AuditLogger $audit, RentFlowSystemDate $systemDate)
    {
        $this->authorizeRental($request, $rental);
        $data = $request->validate([
            'inspection_details' => ['nullable', 'array'],
            'notes' => ['nullable', 'string', 'max:5000'], 'deductions' => ['sometimes', 'array', 'max:30'],
            'deductions.*.category' => ['required', 'string', 'max:80'], 'deductions.*.reason' => ['required', 'string', 'max:2000'],
            'deductions.*.amount' => ['required', 'integer', 'min:1', 'max:9999999999'],
        ]);
        $effectiveMoveOutDate = null;
        DB::transaction(function () use ($request, $rental, $data, $audit, $systemDate, &$effectiveMoveOutDate) {
            $locked = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            $room = Room::whereKey($locked->room_id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->landlord_id === $request->user()->id && in_array($locked->status, ['active', 'move_out_pending'], true), 409);
            $effectiveMoveOutDate = $systemDate->today()->toDateString();
            if ($locked->actual_move_in_date && $effectiveMoveOutDate < $locked->actual_move_in_date->toDateString()) {
                throw ValidationException::withMessages(['actual_move_out_date' => ['Move-out date cannot be earlier than the actual move-in date.']]);
            }
            $moveOutRecord = MoveInOutRecord::create(['rental_id' => $locked->id, 'recorded_by' => $request->user()->id, 'event_type' => 'move_out', 'event_date' => $effectiveMoveOutDate, 'inspection_details' => $data['inspection_details'] ?? [], 'notes' => $data['notes'] ?? null]);
            $advance = $locked->advancePayment;
            $advanceBalance = $this->advanceBalance($advance);
            $originalAdvanceAmount = $advance ? (float) $advance->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') : 0;
            $advanceUsedBeforeMoveOut = $advance ? (float) $advance->allocations()->sum('amount') : 0;
            $advanceRefundedBeforeMoveOut = $advance ? (float) $advance->transactions()->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount') : 0;
            $advanceBalanceBeforeMoveOut = $advanceBalance;
            $openCharges = $locked->rentCharges()->whereIn('status', ['unpaid', 'overdue'])->orderBy('due_date')->lockForUpdate()->get();
            foreach ($openCharges as $charge) {
                if ($advanceBalance <= 0) break;
                if ($advanceBalance + 0.009 < (float) $charge->amount) break;
                $apply = (float) $charge->amount;
                AdvancePaymentAllocation::create(['advance_usage_request_id' => null, 'settlement_record_id' => $moveOutRecord->id, 'advance_payment_id' => $advance->id, 'rent_charge_id' => $charge->id, 'amount' => $apply, 'approved_by' => $request->user()->id, 'created_at' => now()]);
                $advanceBalance -= $apply;
                $charge->update(['status' => 'paid_via_advance', 'settled_at' => now()]);
            }
            $advanceUsedForRent = $advanceBalanceBeforeMoveOut - $advanceBalance;

            $deposit = $locked->securityDeposit;
            if (! $deposit) throw ValidationException::withMessages(['security_deposit' => ['This rental has no security deposit record.']]);
            $depositReceived = (float) $deposit->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount');
            $deductions = $data['deductions'] ?? [];
            $deductionTotal = collect($deductions)->sum(fn ($item) => (float) $item['amount']);
            $existingDeductions = (float) $deposit->deductions()->sum('amount');
            $depositRefundedBeforeMoveOut = (float) $deposit->transactions()->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount');
            $advanceForDamages = min($advanceBalance, $deductionTotal);
            $depositDeductionTotal = $deductionTotal - $advanceForDamages;
            if ($depositDeductionTotal + $existingDeductions + $depositRefundedBeforeMoveOut > $depositReceived) {
                throw ValidationException::withMessages(['deductions' => ['The advance and security deposit are not enough to cover these deductions.']]);
            }
            if ($advanceForDamages > 0 && $advance) {
                AdvancePaymentAllocation::create([
                    'advance_usage_request_id' => null, 'settlement_record_id' => $moveOutRecord->id,
                    'advance_payment_id' => $advance->id, 'rent_charge_id' => null,
                    'amount' => $advanceForDamages, 'approved_by' => $request->user()->id, 'created_at' => now(),
                ]);
            }
            $advanceRemainingForDamages = $advanceForDamages;
            $deductionBreakdown = [];
            foreach ($deductions as $deduction) {
                $advancePart = min($advanceRemainingForDamages, (float) $deduction['amount']);
                $advanceRemainingForDamages -= $advancePart;
                $depositPart = (float) $deduction['amount'] - $advancePart;
                if ($depositPart > 0) $deposit->deductions()->create([...$deduction, 'amount' => $depositPart, 'recorded_by' => $request->user()->id]);
                $deductionBreakdown[] = [
                    'category' => $deduction['category'],
                    'reason' => $deduction['reason'],
                    'amount' => number_format((float) $deduction['amount'], 2, '.', ''),
                    'advance_used' => number_format($advancePart, 2, '.', ''),
                    'security_deposit_used' => number_format($depositPart, 2, '.', ''),
                ];
            }
            $refund = max(0, $depositReceived - $existingDeductions - $depositRefundedBeforeMoveOut - $depositDeductionTotal);
            $advanceBalance -= $advanceForDamages;
            if ($refund > 0) $deposit->transactions()->create(['transaction_type' => 'refund', 'amount' => $refund, 'status' => 'verified', 'recorded_by' => $request->user()->id, 'notes' => 'Move-out deposit settlement.']);
            if ($advanceBalance > 0) $advance->transactions()->create(['transaction_type' => 'refund', 'amount' => $advanceBalance, 'status' => 'verified', 'recorded_by' => $request->user()->id, 'notes' => 'Unused advance returned at move-out.']);

            $advanceUsedAtMoveOut = $advanceUsedForRent + $advanceForDamages;
            $advanceUsedTotal = $advanceUsedBeforeMoveOut + $advanceUsedAtMoveOut;
            $moveOutRecord->update(['inspection_details' => [...($data['inspection_details'] ?? []), 'financial_settlement' => [
                'original_advance_amount' => number_format($originalAdvanceAmount, 2, '.', ''),
                'original_security_deposit_amount' => number_format($depositReceived, 2, '.', ''),
                'advance_balance_before_move_out' => number_format($advanceBalanceBeforeMoveOut, 2, '.', ''),
                'advance_used_before_move_out' => number_format($advanceUsedBeforeMoveOut, 2, '.', ''),
                'advance_refunded_before_move_out' => number_format($advanceRefundedBeforeMoveOut, 2, '.', ''),
                'advance_used' => number_format($advanceUsedTotal, 2, '.', ''),
                'advance_used_at_move_out' => number_format($advanceUsedAtMoveOut, 2, '.', ''),
                'advance_used_for_rent' => number_format($advanceUsedForRent, 2, '.', ''),
                'advance_used_for_deductions' => number_format($advanceForDamages, 2, '.', ''),
                'total_liabilities' => number_format($deductionTotal, 2, '.', ''),
                'total_deductions' => number_format($deductionTotal, 2, '.', ''),
                'deduction_breakdown' => $deductionBreakdown,
                'advance_applied_to_liabilities' => number_format($advanceForDamages, 2, '.', ''),
                'security_deposit_applied_to_liabilities' => number_format($depositDeductionTotal, 2, '.', ''),
                'refundable_security_deposit' => number_format($refund, 2, '.', ''),
                'refundable_advance' => number_format($advanceBalance, 2, '.', ''),
                'remaining_refund' => number_format($refund + $advanceBalance, 2, '.', ''),
            ]]]);

            $locked->update(['status' => 'ended', 'actual_move_out_date' => $effectiveMoveOutDate]);
            $hasOtherOccupant = $room->rentals()->whereIn('status', self::OCCUPYING)->where('id', '!=', $locked->id)->exists();
            $room->update(['status' => $hasOtherOccupant ? 'occupied' : 'under_maintenance']);
            if ($locked->tenant_user_id) User::whereKey($locked->tenant_user_id)->update(['status' => 'deactivated']);
            $audit->record($request->user()->id, 'rental.move_out_completed', 'rental', $locked->id, ['status' => $rental->status], ['status' => 'ended', 'actual_move_out_date' => $effectiveMoveOutDate, 'advance_applied_to_liabilities' => $advanceForDamages, 'deposit_refund' => $refund, 'advance_refund' => $advanceBalance], $request);
        });
        return response()->json(['rental' => $rental->fresh(['room', 'tenant', 'rentCharges']), 'message' => 'Move-out was recorded. Rental and financial history remain available to authorized reports.']);
    }

    private function issueCode(Rental $rental, int $createdBy): string
    {
        $rental->invitations()->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        do {
            $code = Str::upper(Str::random(5));
        } while (TenantInvitation::where('code_hash', hash('sha256', $code))->exists());
        TenantInvitation::create(['rental_id' => $rental->id, 'created_by' => $createdBy, 'code_hash' => hash('sha256', $code), 'code_encrypted' => Crypt::encryptString($code)]);
        return $code;
    }

    private function advanceBalance(?AdvancePayment $advance): float
    {
        if (! $advance) return 0;
        $received = (float) $advance->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount');
        $refunded = (float) $advance->transactions()->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount');
        $allocated = (float) $advance->allocations()->sum('amount');
        return max(0, $received - $refunded - $allocated);
    }

    private function authorizeRental(Request $request, Rental $rental, bool $forbidden = false): void
    {
        abort_unless($rental->landlord_id === $request->user()->id, $forbidden ? 403 : 404);
    }
}

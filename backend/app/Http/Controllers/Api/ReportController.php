<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentCharge;
use App\Models\Room;
use App\Models\MoveInOutRecord;
use App\Services\RentFlowSystemDate;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function landlord(Request $request, RentFlowSystemDate $systemDate)
    {
        $filters = $request->validate(['type' => ['required', Rule::in(['tenant_record', 'all_payment_record', 'individual_record', 'tenants', 'rentals', 'occupancy', 'rent', 'advance', 'security_deposit', 'overdue', 'moves', 'move_out_settlements'])], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'], 'status' => ['nullable', 'string', 'max:32'], 'tenant' => ['nullable', 'string', 'max:100'], 'room' => ['nullable', 'string', 'max:100']]);
        $ownerId = $request->user()->id;
        $type = $filters['type'];
        if ($type === 'move_out_settlements') {
            $rows = MoveInOutRecord::query()->where('event_type', 'move_out')->whereNotNull('inspection_details->financial_settlement')
                ->whereHas('rental', fn ($query) => $query->where('landlord_id', $ownerId))
                ->with(['rental:id,landlord_id,tenant_user_id,tenant_full_name,room_id', 'rental.room:id,room_number,room_type', 'rental.tenant:id,name', 'rental.tenant.tenantProfile:user_id,full_name'])
                ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('event_date', '>=', $from))
                ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('event_date', '<=', $to))
                ->when($filters['tenant'] ?? null, fn ($query, $tenant) => $query->whereHas('rental', fn ($rentalQuery) => $rentalQuery
                    ->where('tenant_full_name', 'like', '%'.$tenant.'%')
                    ->orWhereHas('tenant', fn ($tenantQuery) => $tenantQuery
                        ->where('name', 'like', '%'.$tenant.'%')
                        ->orWhereHas('tenantProfile', fn ($profileQuery) => $profileQuery->where('full_name', 'like', '%'.$tenant.'%')))))
                ->when($filters['room'] ?? null, fn ($query, $room) => $query->whereHas('rental.room', fn ($roomQuery) => $roomQuery->where('room_number', 'like', '%'.$room.'%')))
                ->orderByDesc('event_date')->orderByDesc('id')->paginate(100)
                ->through(function (MoveInOutRecord $record) {
                    $rental = $record->rental;
                    $settlement = $record->inspection_details['financial_settlement'] ?? [];
                    return [
                        'id' => $record->id,
                        'rental_id' => $rental?->id,
                        'tenant_id' => $rental?->tenant_user_id,
                        'tenant_name' => $rental?->tenant?->tenantProfile?->full_name ?: ($rental?->tenant_full_name ?: $rental?->tenant?->name),
                        'room' => $rental?->room?->room_number,
                        'room_type' => $rental?->room?->room_type,
                        'move_out_date' => $record->event_date?->format('Y-m-d'),
                        'original_advance_amount' => $settlement['original_advance_amount'] ?? '0.00',
                        'original_security_deposit_amount' => $settlement['original_security_deposit_amount'] ?? '0.00',
                        'advance_used' => $settlement['advance_used'] ?? '0.00',
                        'total_deductions' => $settlement['total_deductions'] ?? '0.00',
                        'remaining_refund' => $settlement['remaining_refund'] ?? '0.00',
                        'deduction_breakdown' => $settlement['deduction_breakdown'] ?? [],
                    ];
                });
            return response()->json(['type' => $type, 'rows' => $rows]);
        }
        if (in_array($type, ['tenant_record', 'all_payment_record', 'individual_record'], true)) {
            $rows = Rental::query()->where('landlord_id', $ownerId)->whereNotNull('tenant_user_id')
                ->with(['room:id,room_number,room_type,monthly_rent', 'tenant:id,name,email,deleted_at', 'tenant.tenantProfile:user_id,full_name,address,contact_number,gender'])
                ->latest()->paginate(100)->through(function (Rental $rental) use ($type) {
                    $profile = $rental->tenant?->tenantProfile;
                    $moveOut = $rental->actual_move_out_date ?: $rental->moveRecords()->where('event_type', 'move_out')->latest('event_date')->value('event_date');
                    return ['id' => $rental->id, 'tenant_id' => $rental->tenant_user_id,
                        'full_name' => $profile?->full_name ?: ($rental->tenant?->name ?: $rental->tenant_full_name),
                        'address' => $profile?->address ?: $rental->tenant_address,
                        'contact_number' => $profile?->contact_number ?: $rental->tenant_contact_number,
                        'email' => $rental->tenant?->email ?: $rental->tenant_email,
                        'gender' => $profile?->gender ?: $rental->tenant_gender,
                        'room' => $rental->room?->room_number, 'room_type' => $rental->room?->room_type,
                        'room_amount' => $rental->room?->monthly_rent ?? $rental->monthly_rent,
                        'regular_monthly' => $rental->monthly_rent,
                        'move_in_date' => $rental->actual_move_in_date ?: $rental->planned_move_in_date,
                        'move_out_date' => $moveOut, 'status_label' => $moveOut ? 'Out' : 'Stay',
                    ];
                });
            return response()->json(['type' => $type, 'rows' => $rows]);
        }
        if ($type === 'occupancy') return response()->json(['type' => $type, 'rooms' => Room::where('landlord_id', $ownerId)->orderBy('room_number')->get(['id', 'room_number', 'room_type', 'monthly_rent', 'status'])]);
        if ($type === 'tenants' || $type === 'rentals' || $type === 'moves') {
            $rows = Rental::where('landlord_id', $ownerId)->with(['room:id,room_number,room_type', 'tenant:id,name'])->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDate('created_at', '>=', $from))->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDate('created_at', '<=', $to))->latest()->paginate(100);
            return response()->json(['type' => $type, 'rows' => $rows]);
        }
        if ($type === 'overdue') {
            $rows = RentCharge::whereHas('rental', fn ($q) => $q->where('landlord_id', $ownerId))->whereIn('status', ['unpaid', 'overdue'])->whereDate('due_date', '<', $systemDate->today()->toDateString())->with('rental:id,tenant_full_name,room_id')->with('rental.room:id,room_number')->orderBy('due_date')->paginate(100);
            return response()->json(['type' => $type, 'rows' => $rows]);
        }
        $rows = Payment::whereHas('rental', fn ($q) => $q->where('landlord_id', $ownerId))->where('payment_type', $type)->with(['rental.room:id,room_number', 'rental.tenant:id,name', 'payer:id,name'])->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDate('paid_at', '>=', $from))->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDate('paid_at', '<=', $to))->latest('paid_at')->paginate(100);
        return response()->json(['type' => $type, 'rows' => $rows]);
    }

}

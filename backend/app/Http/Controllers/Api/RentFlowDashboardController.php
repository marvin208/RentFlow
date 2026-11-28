<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\RentCharge;
use App\Models\Room;
use App\Models\TenantConcern;
use App\Models\User;
use App\Services\TenantAdvanceDepositPaymentStatus;
use Illuminate\Http\Request;

class RentFlowDashboardController extends Controller
{
    public function landlord(Request $request)
    {
        $owner = $request->user();
        $rentals = Rental::where('landlord_id', $owner->id);
        $rooms = Room::where('landlord_id', $owner->id);
        $charges = RentCharge::whereHas('rental', fn ($query) => $query->where('landlord_id', $owner->id));
        $profile = $owner->landlordProfile;
        $occupiedRoomIds = (clone $rentals)->whereIn('status', ['active', 'move_out_pending'])->select('room_id')->distinct();
        $reservedRoomIds = (clone $rentals)->whereIn('status', ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending'])->select('room_id')->distinct();
        $newConcerns = TenantConcern::where('landlord_id', $owner->id)
            ->where('status', 'pending')
            ->where(fn ($query) => $query->whereNull('landlord_response')->orWhere('landlord_response', ''))
            ->with(['tenant:id,name', 'rental.room:id,room_number'])
            ->latest()->get();
        return response()->json(['role_label' => $profile?->gender === 'Female' ? 'Landlady' : 'Landlord', 'new_concerns' => $newConcerns, 'system_announcements' => $this->activeSystemAnnouncements($owner), 'metrics' => [
            'total_rooms' => (clone $rooms)->where('status', '!=', 'archived')->count(),
            'available_rooms' => (clone $rooms)->where('status', 'available')->whereNotIn('id', $reservedRoomIds)->count(),
            'occupied_rooms' => (clone $rooms)->where('status', '!=', 'archived')->whereIn('id', $occupiedRoomIds)->count(),
            'total_tenants' => (clone $rentals)->whereIn('status', ['active', 'move_out_pending'])->whereNotNull('tenant_user_id')->whereHas('tenant', fn ($query) => $query->whereNull('deleted_at'))->distinct('tenant_user_id')->count('tenant_user_id'),
        ]]);
    }

    public function tenant(Request $request, TenantAdvanceDepositPaymentStatus $paymentStatus)
    {
        $tenantId = $request->user()->id;
        $rentals = Rental::where('tenant_user_id', $tenantId)->with(['room:id,room_number,room_type', 'landlord:id,name,status', 'landlord.landlordProfile', 'advancePayment.transactions', 'advancePayment.allocations', 'securityDeposit.transactions'])->latest()->get();
        $statuses = $paymentStatus->forRentals($rentals, $tenantId);
        $rentals = $rentals->map(function (Rental $rental) use ($statuses) {
                $advanceReceived = (float) ($rental->advancePayment?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0);
                $advanceRefunded = (float) ($rental->advancePayment?->transactions->where('transaction_type', 'refund')->where('status', 'verified')->sum('amount') ?? 0);
                $advanceAllocated = (float) ($rental->advancePayment?->allocations->sum('amount') ?? 0);
                $advanceBalance = max(0, $advanceReceived - $advanceRefunded - $advanceAllocated);
                $depositReceived = (float) ($rental->securityDeposit?->transactions->where('transaction_type', 'received')->where('status', 'verified')->sum('amount') ?? 0);
                return [...$rental->toArray(), 'advance_due' => number_format(max(0, (float) $rental->advance_required - $advanceBalance), 2, '.', ''), 'deposit_due' => number_format(max(0, (float) $rental->security_deposit_required - $depositReceived), 2, '.', ''), 'advance_deposit_payment_status' => $statuses[$rental->id] ?? []];
            });
        $rentalIds = $rentals->pluck('id');
        $charges = RentCharge::whereIn('rental_id', $rentalIds)->get();
        $outstanding = $charges->whereIn('status', ['unpaid', 'overdue'])->sum('amount');
        return response()->json(['system_announcements' => $this->activeSystemAnnouncements($request->user()), 'metrics' => [
            'outstanding_balance' => number_format((float) $outstanding, 2, '.', ''),
            'pending_payments' => Payment::where('payer_user_id', $tenantId)->where('status', 'pending_verification')->count(),
        ], 'rentals' => $rentals]);
    }

    private function activeSystemAnnouncements(User $user)
    {
        $now = now('Asia/Manila');

        return Announcement::query()
            ->whereHas('creator', fn ($query) => $query->where('role', 'administrator'))
            ->where('status', 'published')
            ->where(fn ($query) => $query->whereNull('publish_at')->orWhere('publish_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', $now))
            ->where(function ($query) use ($user) {
                $query->where('audience_type', 'all')
                    ->orWhere(fn ($audience) => $audience
                        ->where('audience_type', 'role')
                        ->where('target_role', $user->role));
            })
            ->orderByDesc('publish_at')
            ->orderByDesc('created_at')
            ->get(['id', 'title', 'body', 'publish_at', 'created_at'])
            ->map(fn (Announcement $announcement) => [
                'id' => $announcement->id,
                'title' => $announcement->title,
                'message' => $announcement->body,
                'published_at' => $announcement->publish_at ?? $announcement->created_at,
            ])
            ->values();
    }
}

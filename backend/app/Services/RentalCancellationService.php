<?php

namespace App\Services;

use App\Models\MoveInOutRecord;
use App\Models\Rental;
use App\Models\Room;
use Illuminate\Support\Facades\DB;

class RentalCancellationService
{
    public function __construct(private readonly RentFlowSystemDate $systemDate) {}

    /** Call inside the caller's transaction with the rental row locked. */
    public function cancelPending(Rental $rental, int $actorId): array
    {
        abort_unless(in_array($rental->status, ['invitation_pending', 'move_in_pending'], true), 409, 'Only a pending rental can be cancelled.');
        $date = $this->systemDate->today()->toDateString();
        $room = Room::whereKey($rental->room_id)->lockForUpdate()->firstOrFail();
        abort_unless($room->landlord_id === $rental->landlord_id, 409, 'The rental room is not owned by this landlord.');

        $rental->invitations()->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $rental->update(['status' => 'cancelled', 'actual_move_out_date' => $date]);
        MoveInOutRecord::firstOrCreate(
            ['rental_id' => $rental->id, 'event_type' => 'move_out'],
            ['recorded_by' => $actorId, 'event_date' => $date, 'inspection_details' => [], 'notes' => 'Pending rental cancelled. Rental and financial history were preserved.'],
        );

        $hasOtherOccupant = $room->rentals()->whereIn('status', ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending'])->where('id', '!=', $rental->id)->exists();
        if ($hasOtherOccupant) {
            if ($room->status !== 'occupied') $room->update(['status' => 'occupied']);
        } elseif ($room->status === 'occupied') {
            $room->update(['status' => 'available']);
        }

        return ['effective_move_out_date' => $date, 'room_status' => $room->fresh()->status];
    }
}

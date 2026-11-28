<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ArchiveRecord;
use App\Models\Room;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RoomController extends Controller
{
    private const OCCUPYING = ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending'];

    public function index(Request $request)
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', Rule::in(['available', 'occupied', 'under_maintenance'])],
            'room_type' => ['nullable', Rule::in(['single', 'double'])], 'sort' => ['nullable', Rule::in(['room_number', 'room_type', 'monthly_rent', 'status', 'created_at'])],
            'availability' => ['nullable', Rule::in(['available', 'unavailable'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])], 'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        return Room::query()->where('landlord_id', $request->user()->id)->where('status', '!=', 'archived')
            ->withExists(['rentals as has_occupying_rental' => fn ($query) => $query->whereIn('status', self::OCCUPYING)])
            ->when($data['q'] ?? null, fn ($query, $q) => $query->where(fn ($matches) => $matches->where('room_number', 'like', '%'.$q.'%')->orWhere('room_type', 'like', '%'.str_replace(' room', '', strtolower($q)).'%')->when(str_contains(strtolower($q), 'single'), fn ($search) => $search->orWhere('room_type', 'single'))->when(str_contains(strtolower($q), 'double'), fn ($search) => $search->orWhere('room_type', 'double'))->orWhere('status', 'like', '%'.str_replace(' ', '_', strtolower($q)).'%')->when((str_contains(strtolower($q), 'avail') && ! str_contains(strtolower($q), 'unavail')), fn ($search) => $search->orWhere(fn ($availability) => $availability->where('status', 'available')->whereDoesntHave('rentals', fn ($rentals) => $rentals->whereIn('status', self::OCCUPYING))))->when(str_contains(strtolower($q), 'unavail'), fn ($search) => $search->orWhere(fn ($availability) => $availability->where(fn ($status) => $status->where('status', '!=', 'available')->orWhereHas('rentals', fn ($rentals) => $rentals->whereIn('status', self::OCCUPYING)))))))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(($data['status'] ?? null) === 'available', fn ($query) => $query->whereDoesntHave('rentals', fn ($rentals) => $rentals->whereIn('status', self::OCCUPYING)))
            ->when(($data['availability'] ?? null) === 'available', fn ($query) => $query->where('status', 'available')->whereDoesntHave('rentals', fn ($rentals) => $rentals->whereIn('status', self::OCCUPYING)))
            ->when(($data['availability'] ?? null) === 'unavailable', fn ($query) => $query->where(fn ($q) => $q->where('status', '!=', 'available')->orWhereHas('rentals', fn ($rentals) => $rentals->whereIn('status', self::OCCUPYING))))
            ->when($data['room_type'] ?? null, fn ($query, $type) => $query->where('room_type', $type))
            ->orderBy($data['sort'] ?? 'room_number', $data['direction'] ?? 'asc')
            ->paginate($data['per_page'] ?? 25);
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'room_number' => ['required', 'string', 'max:60', Rule::unique('rooms', 'room_number')->where('landlord_id', $request->user()->id)],
            'room_type' => ['required', Rule::in(['single', 'double'])], 'monthly_rent' => ['required', 'integer', 'min:1', 'max:9999999999'],
        ]);
        $room = Room::create([...$data, 'landlord_id' => $request->user()->id, 'status' => 'available']);
        $audit->record($request->user()->id, 'room.created', 'room', $room->id, null, $room->only(['room_number', 'room_type', 'monthly_rent']), $request);
        return response()->json(['room' => $room], 201);
    }

    public function show(Request $request, Room $room)
    {
        $this->authorizeRoom($request, $room);
        return response()->json(['room' => $room->load(['rentals' => fn ($query) => $query->latest()->limit(10)])]);
    }

    public function update(Request $request, Room $room, AuditLogger $audit)
    {
        $this->authorizeRoom($request, $room);
        $data = $request->validate([
            'room_number' => ['sometimes', 'required', 'string', 'max:60', Rule::unique('rooms', 'room_number')->where('landlord_id', $request->user()->id)->ignore($room->id)],
            'room_type' => ['sometimes', 'required', Rule::in(['single', 'double'])], 'monthly_rent' => ['sometimes', 'required', 'integer', 'min:1', 'max:9999999999'],
        ]);

        if (isset($data['room_type'])) {
            $activeRentals = $room->rentals()->whereIn('status', self::OCCUPYING)->withCount('additionalOccupants')->get();
            foreach ($activeRentals as $rental) {
                $capacity = $data['room_type'] === 'single' ? 1 : 2;
                if ($rental->tenant_user_id && 1 + $rental->additional_occupants_count > $capacity) {
                    throw ValidationException::withMessages(['room_type' => ['The new room type cannot hold the occupants of an active rental.']]);
                }
            }
        }

        $updated = DB::transaction(function () use ($request, $room, $data, $audit) {
            $locked = Room::whereKey($room->id)->lockForUpdate()->firstOrFail();
            $this->authorizeRoom($request, $locked);
            abort_if($locked->status === 'archived', 409, 'Restore this room before editing it.');
            if ($locked->status === 'occupied' || $locked->rentals()->whereIn('status', self::OCCUPYING)->exists()) abort(409, 'Rooms with a pending or active tenant cannot be edited.');
            $before = $locked->only(array_keys($data));
            $locked->update($data);
            $audit->record($request->user()->id, 'room.updated', 'room', $locked->id, $before, $locked->only(array_keys($data)), $request);
            return $locked->fresh();
        });
        return response()->json(['room' => $updated]);
    }

    public function setStatus(Request $request, Room $room, AuditLogger $audit)
    {
        $this->authorizeRoom($request, $room);
        $data = $request->validate(['status' => ['required', Rule::in(['available', 'under_maintenance'])]]);
        DB::transaction(function () use ($request, $room, $data, $audit) {
            $locked = Room::whereKey($room->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'archived') abort(409, 'Restore this room before changing its status.');
            if ($locked->status === 'occupied' || $locked->rentals()->whereIn('status', self::OCCUPYING)->exists()) {
                throw ValidationException::withMessages(['status' => ['A room with a pending or active rental cannot be marked available or under maintenance.']]);
            }
            $before = $locked->status;
            $locked->update(['status' => $data['status']]);
            $audit->record($request->user()->id, 'room.status_changed', 'room', $locked->id, ['status' => $before], ['status' => $data['status']], $request);
        });
        return response()->json(['room' => $room->fresh()]);
    }

    public function archive(Request $request, Room $room, AuditLogger $audit)
    {
        $this->authorizeRoom($request, $room);
        DB::transaction(function () use ($request, $room, $audit) {
            $locked = Room::whereKey($room->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'archived') abort(409, 'This room is already archived.');
            if ($locked->status === 'occupied' || $locked->rentals()->whereIn('status', self::OCCUPYING)->exists()) {
                throw ValidationException::withMessages(['room' => ['Complete move-out before archiving a room with a pending or active rental.']]);
            }
            $previousStatus = $locked->status;
            $snapshot = $locked->toArray();
            $locked->update(['status' => 'archived', 'archived_at' => now()]);
            ArchiveRecord::create(['owner_user_id' => $request->user()->id, 'archived_by' => $request->user()->id, 'record_type' => 'room', 'record_id' => (string) $locked->id, 'status' => 'archived', 'snapshot' => [...$snapshot, 'previous_status' => $previousStatus]]);
            $audit->record($request->user()->id, 'room.archived', 'room', $locked->id, ['status' => $previousStatus], ['status' => 'archived'], $request);
        });
        return response()->json(['message' => 'Room archived.']);
    }

    public function restore(Request $request, Room $room, AuditLogger $audit)
    {
        $this->authorizeRoom($request, $room);
        DB::transaction(function () use ($request, $room, $audit) {
            $locked = Room::whereKey($room->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'archived', 409, 'Only archived rooms can be restored.');
            $occupyingRental = $locked->rentals()->whereIn('status', self::OCCUPYING)->exists();
            if ($locked->rentals()->whereIn('status', self::OCCUPYING)->count() > 1) {
                throw ValidationException::withMessages(['room' => ['This room has conflicting pending or active rentals and cannot be restored.']]);
            }
            $archive = ArchiveRecord::where('owner_user_id', $request->user()->id)->where('record_type', 'room')->where('record_id', (string) $locked->id)->where('status', 'archived')->latest('id')->first();
            $priorStatus = data_get($archive?->snapshot, 'previous_status');
            $nextStatus = $occupyingRental ? 'occupied' : (in_array($priorStatus, ['available', 'under_maintenance'], true) ? $priorStatus : 'available');
            $locked->update(['status' => $nextStatus, 'archived_at' => null]);
            $archive?->update(['status' => 'restored', 'restored_at' => now()]);
            $audit->record($request->user()->id, 'room.restored', 'room', $locked->id, ['status' => 'archived'], ['status' => $nextStatus], $request);
        });
        return response()->json(['room' => $room->fresh()]);
    }

    private function authorizeRoom(Request $request, Room $room): void
    {
        abort_unless($room->landlord_id === $request->user()->id, 404);
    }
}

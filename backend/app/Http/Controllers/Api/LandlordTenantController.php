<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ArchiveRecord;
use App\Models\Rental;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RentalCancellationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class LandlordTenantController extends Controller
{
    public function destroyAccount(Request $request, AuditLogger $audit, RentalCancellationService $cancellation)
    {
        $data = $request->validate(['confirmation' => ['required', 'in:DELETE'], 'password' => ['required', 'string']]);
        $landlord = $request->user();
        abort_unless($landlord->role === 'landlord' && ! $landlord->deleted_at && Hash::check($data['password'], $landlord->password), 403, 'Check your password and try again.');

        DB::transaction(function () use ($landlord, $audit, $request, $cancellation) {
            $locked = User::whereKey($landlord->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->role === 'landlord' && ! $locked->deleted_at, 403);
            if (Rental::where('landlord_id', $locked->id)->whereIn('status', ['move_in_pending', 'active', 'move_out_pending'])->exists()) {
                throw ValidationException::withMessages(['account' => ['Finish or transfer active rentals before deleting your account.']]);
            }
            Rental::where('landlord_id', $locked->id)->where('status', 'invitation_pending')->lockForUpdate()->get()->each(function (Rental $rental) use ($cancellation, $locked) {
                $cancellation->cancelPending($rental, $locked->id);
                $rental->update(['archived_at' => now()]);
            });
            $rentalIds = Rental::where('landlord_id', $locked->id)->pluck('id')->all();
            ArchiveRecord::create([
                'owner_user_id' => $locked->id, 'archived_by' => $locked->id,
                'record_type' => 'landlord_account', 'record_id' => (string) $locked->id, 'status' => 'archived',
                'snapshot' => ['user' => $locked->only(['id', 'name', 'username', 'email', 'status']), 'profile' => $locked->landlordProfile?->toArray(), 'rental_ids' => $rentalIds],
            ]);
            $before = ['status' => $locked->status];
            $locked->update(['status' => 'deactivated', 'deleted_at' => now('Asia/Manila')]);
            $audit->record($locked->id, 'landlord.account_deleted', 'user', $locked->id, $before, ['status' => 'deactivated', 'deleted_at' => $locked->deleted_at], $request);
        });

        return response()->json(['message' => 'Account deleted successfully.']);
    }

    public function destroy(Request $request, int $tenantId, AuditLogger $audit, RentalCancellationService $cancellation)
    {
        $landlordId = $request->user()->id;
        DB::transaction(function () use ($request, $tenantId, $landlordId, $audit, $cancellation) {
            // Use the tenant User ID supplied by the rental row. A stale list or
            // duplicate request should be a deliberate 404, not Laravel's
            // generic "No query results for model [App\\Models\\User]" error.
            $locked = User::query()->whereKey($tenantId)->where('role', 'tenant')->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if(! $locked, 404, 'Tenant account was not found or is already deleted.');
            abort_unless(Rental::where('tenant_user_id', $locked->id)->where('landlord_id', $landlordId)->exists(), 404);
            $rentals = Rental::where('tenant_user_id', $locked->id)->whereIn('status', ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending'])->lockForUpdate()->get();
            if ($rentals->contains(fn (Rental $rental) => $rental->landlord_id !== $request->user()->id)) {
                throw ValidationException::withMessages(['tenant' => ['This tenant has an active rental with another landlord. Contact the tenant before deleting this account.']]);
            }
            if ($rentals->contains(fn (Rental $rental) => $rental->status === 'move_in_pending')) {
                throw ValidationException::withMessages(['tenant' => ['Resolve the pending move-in before deleting this tenant.']]);
            }
            if ($rentals->contains(fn (Rental $rental) => in_array($rental->status, ['active', 'move_out_pending'], true))) {
                throw ValidationException::withMessages(['tenant' => ['This tenant must move out before the account can be deleted.']]);
            }
            foreach ($rentals->where('status', 'invitation_pending') as $rental) {
                $cancellation->cancelPending($rental, $landlordId);
            }

            ArchiveRecord::create([
                'owner_user_id' => $request->user()->id, 'archived_by' => $request->user()->id,
                'record_type' => 'tenant_account', 'record_id' => (string) $locked->id, 'status' => 'archived',
                'snapshot' => ['user' => $locked->only(['id', 'name', 'username', 'email', 'status']), 'profile' => $locked->tenantProfile?->toArray(), 'rental_ids' => $rentals->pluck('id')->all()],
            ]);

            $before = ['status' => $locked->status, 'deleted_at' => null];
            $locked->update(['status' => 'deactivated', 'deleted_at' => now('Asia/Manila')]);
            $audit->record($landlordId, 'tenant.account_deleted', 'user', $locked->id, $before, ['status' => 'deactivated', 'deleted_at' => $locked->deleted_at], $request);
        });

        return response()->json(['message' => 'Deleted successfully.']);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\ArchiveRecord;
use App\Models\Rental;
use App\Models\Room;
use App\Models\TenantConcern;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class TrashController extends Controller
{
    public function index(Request $request)
    {
        $ownerId = $request->user()->id;
        $announcements = Announcement::onlyTrashed()->where('created_by', $ownerId)->get()->map(fn (Announcement $item) => [
            'id' => (string) $item->id, 'type' => 'announcement', 'section' => 'Announcements',
            'name' => $item->title, 'deleted_at' => $item->deleted_at, 'can_permanently_delete' => true,
        ]);
        $concerns = TenantConcern::onlyTrashed()->where('landlord_id', $ownerId)->with(['tenant:id,name', 'rental.room:id,room_number'])->latest('deleted_at')->get()->map(fn (TenantConcern $item) => [
            'id' => (string) $item->id, 'type' => 'tenant_concern', 'section' => 'Tenant Concerns',
            'name' => $item->subject.' · '.($item->tenant?->name ?: 'Tenant').' · Room '.($item->rental?->room?->room_number ?: 'information missing'),
            'subject' => $item->subject, 'description' => $item->description, 'landlord_response' => $item->landlord_response,
            'tenant_name' => $item->tenant?->name ?: $item->rental?->tenant_full_name ?: 'Tenant',
            'room_number' => $item->rental?->room?->room_number, 'submitted_at' => $item->created_at,
            'deleted_at' => $item->deleted_at, 'can_permanently_delete' => false,
        ]);
        $archives = ArchiveRecord::query()->where('owner_user_id', $ownerId)->where('status', 'archived')
            ->whereIn('record_type', ['tenant_account', 'room', 'rental'])->latest('archived_at')->get();
        $records = $archives->map(function (ArchiveRecord $archive) use ($ownerId) {
            $id = $archive->record_id;
            if ($archive->record_type === 'tenant_account') {
                $tenant = User::whereKey($id)->where('role', 'tenant')->whereNotNull('deleted_at')->first();
                if (! $tenant) return null;
                return ['id' => (string) $id, 'type' => 'tenant', 'section' => 'Tenants',
                    'name' => data_get($archive->snapshot, 'profile.full_name') ?: data_get($archive->snapshot, 'user.name') ?: $tenant->name,
                    'deleted_at' => $archive->archived_at, 'can_permanently_delete' => true];
            }
            if ($archive->record_type === 'room') {
                $room = Room::whereKey($id)->where('landlord_id', $ownerId)->where('status', 'archived')->first();
                if (! $room) return null;
                return ['id' => (string) $id, 'type' => 'room', 'section' => 'Room Management',
                    'name' => 'Room '.$room->room_number, 'deleted_at' => $archive->archived_at,
                    'can_permanently_delete' => true];
            }
            $rental = Rental::whereKey($id)->where('landlord_id', $ownerId)->whereNotNull('archived_at')->with('room:id,room_number')->first();
            if (! $rental) return null;
            return ['id' => (string) $id, 'type' => 'rental', 'section' => 'Rental History',
                'name' => ($rental->tenant_full_name ?: 'Rental').' · Room '.($rental->room?->room_number ?: 'information missing'),
                'deleted_at' => $archive->archived_at, 'can_permanently_delete' => true];
        })->filter()->values();
        return response()->json(['data' => $announcements->concat($concerns)->concat($records)->sortByDesc('deleted_at')->values()]);
    }

    public function restore(Request $request, string $type, int $id, AuditLogger $audit)
    {
        if ($type === 'announcement') return $this->restoreAnnouncement($request, $id, $audit);
        if ($type === 'tenant_concern') return $this->restoreConcern($request, $id, $audit);
        $ownerId = $request->user()->id;
        return DB::transaction(function () use ($request, $type, $id, $ownerId, $audit) {
            $recordType = match ($type) { 'tenant' => 'tenant_account', 'room' => 'room', 'rental' => 'rental', default => abort(404) };
            $archive = ArchiveRecord::where('owner_user_id', $ownerId)->where('record_type', $recordType)->where('record_id', (string) $id)->where('status', 'archived')->lockForUpdate()->firstOrFail();
            if ($type === 'tenant') {
                $tenant = User::whereKey($id)->where('role', 'tenant')->whereNotNull('deleted_at')->lockForUpdate()->firstOrFail();
                if (Rental::where('tenant_user_id', $tenant->id)->whereIn('status', ['move_in_pending', 'active', 'move_out_pending'])->exists()) {
                    throw ValidationException::withMessages(['tenant' => ['Resolve the tenant’s current rental before restoring this account.']]);
                }
                $priorStatus = data_get($archive->snapshot, 'user.status', 'active');
                abort_unless(in_array($priorStatus, ['active', 'inactive', 'inactive_warning', 'deactivated'], true), 409);
                $tenant->update(['status' => $priorStatus, 'deleted_at' => null]);
                $archive->update(['status' => 'restored', 'restored_at' => now()]);
                $audit->record($ownerId, 'tenant.account_restored', 'user', $tenant->id, ['deleted_at' => true], ['deleted_at' => null, 'status' => $priorStatus], $request);
                return response()->json(['message' => 'Tenant record restored successfully.']);
            }
            if ($type === 'room') {
                $room = Room::whereKey($id)->where('landlord_id', $ownerId)->lockForUpdate()->firstOrFail();
                abort_unless($room->status === 'archived', 409);
                $occupied = $room->rentals()->whereIn('status', ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending']);
                if ($occupied->count() > 1) throw ValidationException::withMessages(['room' => ['This room has conflicting rentals and cannot be restored.']]);
                $prior = data_get($archive->snapshot, 'previous_status');
                $next = $occupied->exists() ? 'occupied' : (in_array($prior, ['available', 'under_maintenance'], true) ? $prior : 'available');
                $room->update(['status' => $next, 'archived_at' => null]);
                $archive->update(['status' => 'restored', 'restored_at' => now()]);
                $audit->record($ownerId, 'room.restored', 'room', $room->id, ['status' => 'archived'], ['status' => $next], $request);
                return response()->json(['room' => $room->fresh(), 'message' => 'Room restored successfully.']);
            }
            $rental = Rental::whereKey($id)->where('landlord_id', $ownerId)->lockForUpdate()->firstOrFail();
            abort_unless($rental->archived_at, 409);
            $rental->update(['archived_at' => null]);
            $archive->update(['status' => 'restored', 'restored_at' => now()]);
            $audit->record($ownerId, 'rental.restored', 'rental', $rental->id, ['archived_at' => true], ['archived_at' => null], $request);
            return response()->json(['rental' => $rental->fresh(), 'message' => 'Rental restored successfully.']);
        });
    }

    private function restoreConcern(Request $request, int $id, AuditLogger $audit)
    {
        $concern = DB::transaction(function () use ($request, $id, $audit) {
            $item = TenantConcern::onlyTrashed()->whereKey($id)->where('landlord_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            $item->restore();
            $audit->record($request->user()->id, 'tenant_concern.restored', 'tenant_concern', $item->id, ['deleted_at' => true], ['deleted_at' => null], $request);
            return $item->fresh(['tenant:id,name', 'rental.room:id,room_number']);
        });
        return response()->json(['concern' => $concern, 'message' => 'Concern restored successfully.']);
    }

    public function permanentlyDelete(Request $request, string $type, int $id, AuditLogger $audit)
    {
        if ($type === 'announcement') return $this->permanentlyDeleteAnnouncement($request, $id, $audit);
        abort_unless(in_array($type, ['tenant', 'room', 'rental'], true), 404, 'Unsupported Trash item.');
        DB::transaction(function () use ($request, $type, $id, $audit) {
            $recordType = $type === 'tenant' ? 'tenant_account' : 'room';
            $ownerId = $request->user()->id;
            $archive = ArchiveRecord::where('owner_user_id', $ownerId)->where('record_type', $recordType)->where('record_id', (string) $id)->where('status', 'archived')->lockForUpdate()->firstOrFail();
            if ($type === 'tenant') {
                $tenant = User::whereKey($id)->where('role', 'tenant')->whereNotNull('deleted_at')->lockForUpdate()->firstOrFail();
                $rentalIds = Rental::where('tenant_user_id', $tenant->id)->where('landlord_id', $ownerId)->lockForUpdate()->pluck('id');
                $this->deleteRentals($rentalIds);
                DB::table('tenant_concerns')->where('tenant_user_id', $tenant->id)->delete();
                DB::table('tenant_requirement_submissions')->where('tenant_user_id', $tenant->id)->delete();
                DB::table('announcement_recipients')->where('user_id', $tenant->id)->delete();
                DB::table('announcement_reads')->where('user_id', $tenant->id)->delete();
                DB::table('user_permissions')->where('user_id', $tenant->id)->delete();
                DB::table('tenant_profiles')->where('user_id', $tenant->id)->delete();
                DB::table('archive_records')->where('record_type', 'tenant_account')->where('record_id', (string) $tenant->id)->delete();
                DB::table('conversation_participants')->where('user_id', $tenant->id)->delete();
                DB::table('conversations')->where('created_by', $tenant->id)->update(['created_by' => $ownerId]);
                DB::table('tenant_invitations')->where('used_by', $tenant->id)->update(['used_by' => null]);
                DB::table('tenant_requirement_submissions')->where('tenant_user_id', $tenant->id)->update(['tenant_user_id' => null]);
                $audit->record($ownerId, 'tenant.account_permanently_deleted', 'user', $tenant->id, ['deleted_at' => $tenant->deleted_at], null, $request);
                $tenant->delete();
                $archive->delete();
                return;
            }
            if ($type === 'rental') {
                $rental = Rental::whereKey($id)->where('landlord_id', $ownerId)->whereNotNull('archived_at')->lockForUpdate()->firstOrFail();
                $this->deleteRentals(collect([$rental->id]));
                $archive->update(['status' => 'permanently_deleted', 'snapshot' => null, 'permanently_deleted_at' => now()]);
                $audit->record($ownerId, 'rental.permanently_deleted', 'rental', $id, ['archived_at' => $rental->archived_at], null, $request);
                return;
            }
            $room = Room::whereKey($id)->where('landlord_id', $ownerId)->lockForUpdate()->firstOrFail();
            if ($room->rentals()->exists()) throw ValidationException::withMessages(['room' => ['This room still has rental history. Permanently delete the related rental records first.']]);
            $snapshot = $room->only(['id', 'landlord_id', 'room_number', 'room_type', 'monthly_rent', 'status']);
            $room->delete();
            $archive->update(['status' => 'permanently_deleted', 'snapshot' => null, 'permanently_deleted_at' => now()]);
            $audit->record($ownerId, 'room.permanently_deleted', 'room', $id, $snapshot, null, $request);
        });
        return response()->json(['message' => ucfirst($type).' permanently deleted.']);
    }

    /** Remove the exclusively rental-owned graph in FK order; uploaded files are removed only after commit. */
    private function deleteRentals($rentalIds): void
    {
        $rentalIds = collect($rentalIds)->unique()->values();
        if ($rentalIds->isEmpty()) return;
        $chargeIds = DB::table('rent_charges')->whereIn('rental_id', $rentalIds)->pluck('id');
        $advanceIds = DB::table('advance_payments')->whereIn('rental_id', $rentalIds)->pluck('id');
        $depositIds = DB::table('security_deposits')->whereIn('rental_id', $rentalIds)->pluck('id');
        $paymentIds = DB::table('payments')->whereIn('rental_id', $rentalIds)->pluck('id');
        $invitationIds = DB::table('tenant_invitations')->whereIn('rental_id', $rentalIds)->pluck('id');
        $receiptPaths = DB::table('payment_submissions')->whereIn('payment_id', $paymentIds)->pluck('receipt_path')->all();
        $receiptPaths = array_merge($receiptPaths, DB::table('payment_proofs')->whereIn('payment_id', $paymentIds)->pluck('storage_path')->all());
        DB::table('tenant_requirement_submissions')->whereIn('tenant_invitation_id', $invitationIds)->delete();
        DB::table('tenant_invitations')->whereIn('id', $invitationIds)->delete();
        DB::table('tenant_concerns')->whereIn('rental_id', $rentalIds)->delete();
        DB::table('advance_payment_allocations')->whereIn('advance_payment_id', $advanceIds)->delete();
        DB::table('advance_usage_requests')->whereIn('advance_payment_id', $advanceIds)->delete();
        DB::table('advance_payment_transactions')->whereIn('advance_payment_id', $advanceIds)->delete();
        DB::table('security_deposit_transactions')->whereIn('security_deposit_id', $depositIds)->delete();
        DB::table('deposit_deductions')->whereIn('security_deposit_id', $depositIds)->delete();
        DB::table('payment_correction_requests')->whereIn('payment_id', $paymentIds)->delete();
        DB::table('payment_submissions')->whereIn('payment_id', $paymentIds)->delete();
        DB::table('payment_proofs')->whereIn('payment_id', $paymentIds)->delete();
        DB::table('rental_payment_allocations')->whereIn('payment_id', $paymentIds)->delete();
        DB::table('payment_allocations')->whereIn('payment_id', $paymentIds)->delete();
        DB::table('payments')->whereIn('id', $paymentIds)->delete();
        DB::table('advance_payment_allocations')->whereIn('rent_charge_id', $chargeIds)->delete();
        DB::table('advance_usage_requests')->whereIn('rent_charge_id', $chargeIds)->delete();
        DB::table('rent_charges')->whereIn('id', $chargeIds)->delete();
        DB::table('advance_payments')->whereIn('id', $advanceIds)->delete();
        DB::table('security_deposits')->whereIn('id', $depositIds)->delete();
        DB::table('move_in_out_records')->whereIn('rental_id', $rentalIds)->delete();
        DB::table('additional_occupants')->whereIn('rental_id', $rentalIds)->delete();
        DB::table('archive_records')->where('record_type', 'rental')->whereIn('record_id', $rentalIds->map(fn ($id) => (string) $id))->delete();
        Rental::whereIn('id', $rentalIds)->delete();
        DB::afterCommit(function () use ($receiptPaths) { foreach (array_unique(array_filter($receiptPaths)) as $path) Storage::disk(config('filesystems.default'))->delete($path); });
    }

    private function restoreAnnouncement(Request $request, int $id, AuditLogger $audit)
    {
        $announcement = DB::transaction(function () use ($request, $id, $audit) {
            $item = Announcement::onlyTrashed()->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($item->created_by === $request->user()->id, 404);
            $before = ['deleted_at' => $item->deleted_at];
            $item->restore();
            $audit->record($request->user()->id, 'announcement.restored', 'announcement', $item->id, $before, ['deleted_at' => null], $request);
            return $item->fresh();
        });
        return response()->json(['announcement' => $announcement, 'message' => 'Announcement restored successfully.']);
    }

    private function permanentlyDeleteAnnouncement(Request $request, int $id, AuditLogger $audit)
    {
        DB::transaction(function () use ($request, $id, $audit) {
            $item = Announcement::onlyTrashed()->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($item->created_by === $request->user()->id, 404);
            $snapshot = $item->only(['id', 'title', 'body', 'status', 'created_by', 'publish_at', 'deleted_at']);
            $audit->record($request->user()->id, 'announcement.permanently_deleted', 'announcement', $item->id, $snapshot, null, $request);
            $item->forceDelete();
        });
        return response()->json(['message' => 'Announcement permanently deleted.']);
    }
}

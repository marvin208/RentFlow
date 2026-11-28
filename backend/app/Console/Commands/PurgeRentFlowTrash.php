<?php

namespace App\Console\Commands;

use App\Models\Announcement;
use App\Models\ArchiveRecord;
use App\Models\Room;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PurgeRentFlowTrash extends Command
{
    protected $signature = 'rentflow:trash:purge';
    protected $description = 'Permanently remove eligible Trash items after their 30-day retention period.';

    public function handle(): int
    {
        $cutoff = Carbon::now('Asia/Manila')->subDays(30);
        $deleted = ['announcement' => 0, 'room' => 0, 'tenant' => 0];

        Announcement::onlyTrashed()->where('deleted_at', '<=', $cutoff)->orderBy('id')->chunkById(100, function ($items) use (&$deleted) {
            foreach ($items as $item) {
                app(AuditLogger::class)->record(null, 'announcement.retention_purged', 'announcement', $item->id, $item->only(['title', 'created_by', 'deleted_at']));
                $item->forceDelete();
                $deleted['announcement']++;
            }
        });

        ArchiveRecord::query()->where('status', 'archived')->whereIn('record_type', ['room', 'tenant_account'])
            ->where('archived_at', '<=', $cutoff)->orderBy('id')->chunkById(100, function ($archives) use (&$deleted) {
                foreach ($archives as $archive) {
                    if ($archive->record_type === 'tenant_account') {
                        $tenant = \App\Models\User::whereKey($archive->record_id)->where('role', 'tenant')->whereNotNull('deleted_at')->first();
                        if (! $tenant) continue;
                        app(AuditLogger::class)->record(null, 'tenant.account_retention_purged', 'user', $tenant->id, ['deleted_at' => $tenant->deleted_at, 'history_retained' => true]);
                        $archive->update(['status' => 'permanently_deleted', 'snapshot' => null, 'permanently_deleted_at' => now('Asia/Manila')]);
                        $deleted['tenant']++;
                        continue;
                    }
                    $room = Room::whereKey($archive->record_id)->where('landlord_id', $archive->owner_user_id)->first();
                    if (! $room || $room->rentals()->exists()) continue;
                    app(AuditLogger::class)->record(null, 'room.retention_purged', 'room', $room->id, $room->only(['room_number', 'room_type', 'monthly_rent']));
                    $room->delete();
                    $archive->update(['status' => 'permanently_deleted', 'snapshot' => null, 'permanently_deleted_at' => now('Asia/Manila')]);
                    $deleted['room']++;
                }
            });

        $this->info('RentFlow Trash cleanup finished: '.array_sum($deleted).' eligible item(s) permanently deleted ('.json_encode($deleted).').');
        return self::SUCCESS;
    }
}

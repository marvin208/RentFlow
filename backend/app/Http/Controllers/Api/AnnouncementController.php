<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Rental;
use App\Models\User;
use App\Notifications\RentFlowNotification;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AnnouncementController extends Controller
{
    public function adminIndex()
    {
        return $this->systemAnnouncementQuery()
            ->latest()
            ->paginate(25)
            ->through(fn (Announcement $announcement) => $this->systemPayload($announcement));
    }

    public function adminStore(Request $request, AuditLogger $audit)
    {
        $data = $this->validatedSystemAnnouncement($request);
        $announcement = DB::transaction(function () use ($request, $data, $audit) {
            $announcement = Announcement::create(['created_by' => $request->user()->id] + $this->systemFields($data));
            $audit->record(
                $request->user()->id,
                'system_announcement.created',
                'announcement',
                $announcement->id,
                null,
                $this->systemPayload($announcement),
                $request
            );
            return $announcement;
        });

        return response()->json(['announcement' => $this->systemPayload($announcement)], 201);
    }

    public function adminUpdate(Request $request, Announcement $announcement, AuditLogger $audit)
    {
        $announcement = $this->requireSystemAnnouncement($announcement);
        $data = $this->validatedSystemAnnouncement($request);
        $updated = DB::transaction(function () use ($request, $announcement, $data, $audit) {
            $locked = $this->systemAnnouncementQuery()->whereKey($announcement->id)->lockForUpdate()->firstOrFail();
            $before = $this->systemPayload($locked);
            $locked->update($this->systemFields($data));
            $audit->record(
                $request->user()->id,
                'system_announcement.updated',
                'announcement',
                $locked->id,
                $before,
                $this->systemPayload($locked->fresh()),
                $request
            );
            return $locked->fresh();
        });

        return response()->json(['announcement' => $this->systemPayload($updated)]);
    }

    public function adminArchive(Request $request, Announcement $announcement, AuditLogger $audit)
    {
        $announcement = $this->requireSystemAnnouncement($announcement);
        $archived = DB::transaction(function () use ($request, $announcement, $audit) {
            $locked = $this->systemAnnouncementQuery()->whereKey($announcement->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->status === 'archived', 409, 'Announcement is already archived.');
            $before = $this->systemPayload($locked);
            $locked->update(['status' => 'archived']);
            $audit->record(
                $request->user()->id,
                'system_announcement.archived',
                'announcement',
                $locked->id,
                $before,
                $this->systemPayload($locked->fresh()),
                $request
            );
            return $locked->fresh();
        });

        return response()->json(['announcement' => $this->systemPayload($archived)]);
    }

    public function adminDestroy(Request $request, Announcement $announcement, AuditLogger $audit)
    {
        $announcement = $this->requireSystemAnnouncement($announcement);
        DB::transaction(function () use ($request, $announcement, $audit) {
            $locked = $this->systemAnnouncementQuery()->whereKey($announcement->id)->lockForUpdate()->firstOrFail();
            $before = $this->systemPayload($locked);
            $audit->record(
                $request->user()->id,
                'system_announcement.deleted',
                'announcement',
                $locked->id,
                $before,
                null,
                $request
            );
            $locked->delete();
        });

        return response()->json(['message' => 'Announcement deleted.']);
    }

    public function landlordIndex(Request $request)
    {
        return Announcement::where('created_by', $request->user()->id)->withCount('recipients')->latest()->paginate(25);
    }

    public function landlordStore(Request $request, AuditLogger $audit)
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:180'], 'body' => ['required', 'string', 'max:20000'], 'status' => ['required', 'in:draft,published'], 'tenant_user_ids' => ['sometimes', 'array'], 'tenant_user_ids.*' => ['integer', 'distinct']]);
        $activeTenantIds = Rental::where('landlord_id', $request->user()->id)->where('status', 'active')->whereNotNull('tenant_user_id')->pluck('tenant_user_id')->unique();
        $targetIds = isset($data['tenant_user_ids']) ? collect($data['tenant_user_ids']) : $activeTenantIds;
        if ($targetIds->diff($activeTenantIds)->isNotEmpty()) abort(422, 'Selected tenant is not active under this landlord.');
        $announcement = DB::transaction(function () use ($request, $data, $targetIds) {
            $notice = Announcement::create(['created_by' => $request->user()->id, 'title' => $data['title'], 'body' => $data['body'], 'audience_type' => 'all', 'status' => $data['status'], 'publish_at' => $data['status'] === 'published' ? now() : null]);
            if ($notice->status === 'published') {
                foreach ($targetIds as $id) $notice->recipients()->create(['user_id' => $id]);
            }
            return $notice;
        });
        $audit->record($request->user()->id, 'announcement.created', 'announcement', $announcement->id, null, ['status' => $announcement->status, 'recipient_count' => $announcement->recipients()->count()], $request);
        if ($announcement->status === 'published') foreach ($targetIds as $id) User::find($id)?->notify(new RentFlowNotification('announcement.published', $announcement->title, 'A new landlord announcement is available.', '/tenant/announcements'));
        return response()->json(['announcement' => $announcement], 201);
    }

    public function archive(Request $request, Announcement $announcement, AuditLogger $audit)
    {
        abort_unless($announcement->created_by === $request->user()->id, 404);
        abort_if($announcement->status === 'archived', 409);
        $before = $announcement->status;
        $announcement->update(['status' => 'archived']);
        $audit->record($request->user()->id, 'announcement.archived', 'announcement', $announcement->id, ['status' => $before], ['status' => 'archived'], $request);
        return response()->json(['announcement' => $announcement]);
    }

    public function destroy(Request $request, Announcement $announcement, AuditLogger $audit)
    {
        abort_unless($announcement->created_by === $request->user()->id, 404);
        DB::transaction(function () use ($request, $announcement, $audit) {
            $locked = Announcement::whereKey($announcement->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->created_by === $request->user()->id, 404);
            $snapshot = $locked->only(['id', 'title', 'body', 'status', 'created_by', 'publish_at']);
            $audit->record($request->user()->id, 'announcement.deleted', 'announcement', $locked->id, $snapshot, null, $request);
            $locked->delete();
        });
        return response()->json(['message' => 'Deleted successfully.']);
    }

    public function publish(Request $request, Announcement $announcement, AuditLogger $audit)
    {
        abort_unless($announcement->created_by === $request->user()->id, 404);
        abort_unless($announcement->status === 'draft', 409, 'Only drafts can be published.');
        $data = $request->validate(['tenant_user_ids' => ['sometimes', 'array'], 'tenant_user_ids.*' => ['integer', 'distinct']]);
        $activeIds = Rental::where('landlord_id', $request->user()->id)->where('status', 'active')->whereNotNull('tenant_user_id')->pluck('tenant_user_id')->unique();
        $targetIds = isset($data['tenant_user_ids']) ? collect($data['tenant_user_ids']) : $activeIds;
        if ($targetIds->diff($activeIds)->isNotEmpty()) abort(422, 'Selected tenant is not active under this landlord.');
        DB::transaction(function () use ($announcement, $targetIds) {
            $announcement->update(['status' => 'published', 'publish_at' => now()]);
            foreach ($targetIds as $id) $announcement->recipients()->firstOrCreate(['user_id' => $id]);
        });
        foreach ($targetIds as $id) User::find($id)?->notify(new RentFlowNotification('announcement.published', $announcement->title, 'A new landlord announcement is available.', '/tenant/announcements'));
        $audit->record($request->user()->id, 'announcement.published', 'announcement', $announcement->id, ['status' => 'draft'], ['status' => 'published', 'recipient_count' => $targetIds->count()], $request);
        return response()->json(['announcement' => $announcement->fresh()]);
    }

    public function tenantIndex(Request $request)
    {
        return Announcement::query()->whereHas('recipients', fn ($q) => $q->where('user_id', $request->user()->id))
            ->with(['recipients' => fn ($q) => $q->where('user_id', $request->user()->id)])
            ->whereIn('status', ['published', 'archived'])->latest('publish_at')->paginate(25);
    }

    public function tenantRead(Request $request, Announcement $announcement)
    {
        abort_unless($announcement->recipients()->where('user_id', $request->user()->id)->exists(), 404);
        $announcement->recipients()->where('user_id', $request->user()->id)->update(['read_at' => now()]);
        return response()->json(['message' => 'Announcement marked as read.']);
    }

    private function systemAnnouncementQuery()
    {
        return Announcement::query()->whereHas('creator', fn ($query) => $query->where('role', 'administrator'));
    }

    private function requireSystemAnnouncement(Announcement $announcement): Announcement
    {
        abort_unless($announcement->creator?->role === 'administrator', 404);
        return $announcement;
    }

    private function validatedSystemAnnouncement(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'message' => ['required', 'string', 'max:20000'],
            'audience_type' => ['required', Rule::in(['all', 'role'])],
            'target_role' => ['nullable', Rule::in(['landlord', 'tenant'])],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        if ($data['audience_type'] === 'role' && empty($data['target_role'])) {
            throw ValidationException::withMessages(['target_role' => ['Select an audience role.']]);
        }
        if ($data['start_date'] && $data['end_date'] && $data['end_date'] < $data['start_date']) {
            throw ValidationException::withMessages(['end_date' => ['The end date must be on or after the start date.']]);
        }

        return $data;
    }

    private function systemFields(array $data): array
    {
        $timezone = 'Asia/Manila';
        return [
            'title' => $data['title'],
            'body' => $data['message'],
            'audience_type' => $data['audience_type'],
            'target_role' => $data['audience_type'] === 'role' ? ($data['target_role'] ?? null) : null,
            'publish_at' => ! empty($data['start_date']) ? Carbon::parse($data['start_date'], $timezone)->startOfDay() : null,
            'expires_at' => ! empty($data['end_date']) ? Carbon::parse($data['end_date'], $timezone)->endOfDay() : null,
            'status' => $data['status'] === 'active' ? 'published' : 'draft',
        ];
    }

    private function systemPayload(Announcement $announcement): array
    {
        return [
            'id' => $announcement->id,
            'title' => $announcement->title,
            'message' => $announcement->body,
            'audience_type' => $announcement->audience_type,
            'target_role' => $announcement->target_role,
            'start_date' => $announcement->publish_at?->timezone('Asia/Manila')->format('Y-m-d'),
            'end_date' => $announcement->expires_at?->timezone('Asia/Manila')->format('Y-m-d'),
            'status' => match ($announcement->status) {
                'published' => 'active',
                'archived' => 'archived',
                default => 'inactive',
            },
            'created_at' => $announcement->created_at,
            'updated_at' => $announcement->updated_at,
        ];
    }
}

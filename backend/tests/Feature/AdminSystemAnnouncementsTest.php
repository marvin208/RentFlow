<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminSystemAnnouncementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_create_edit_archive_and_delete_system_announcements(): void
    {
        $admin = $this->user('administrator');
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        $response = $this->actingAs($admin)->postJson('/api/admin/announcements', [
            'title' => 'Building maintenance',
            'message' => 'Water service will be interrupted.',
            'audience_type' => 'role',
            'target_role' => 'tenant',
            'start_date' => $today,
            'end_date' => $tomorrow,
            'status' => 'active',
        ])->assertCreated();
        $announcementId = $response->json('announcement.id');

        $this->assertDatabaseHas('announcements', [
            'id' => $announcementId,
            'created_by' => $admin->id,
            'title' => 'Building maintenance',
            'body' => 'Water service will be interrupted.',
            'audience_type' => 'role',
            'target_role' => 'tenant',
            'status' => 'published',
        ]);
        $this->actingAs($admin)->getJson('/api/admin/announcements')
            ->assertOk()->assertJsonPath('data.0.status', 'active')->assertJsonPath('data.0.end_date', $tomorrow);

        $this->actingAs($admin)->patchJson('/api/admin/announcements/'.$announcementId, [
            'title' => 'Updated building notice',
            'message' => 'The maintenance window changed.',
            'audience_type' => 'all',
            'target_role' => null,
            'start_date' => null,
            'end_date' => null,
            'status' => 'inactive',
        ])->assertOk()->assertJsonPath('announcement.status', 'inactive');
        $this->assertDatabaseHas('announcements', [
            'id' => $announcementId,
            'title' => 'Updated building notice',
            'body' => 'The maintenance window changed.',
            'status' => 'draft',
        ]);

        $this->actingAs($admin)->postJson('/api/admin/announcements/'.$announcementId.'/archive')
            ->assertOk()->assertJsonPath('announcement.status', 'archived');
        $this->actingAs($admin)->deleteJson('/api/admin/announcements/'.$announcementId)->assertOk();
        $this->assertSoftDeleted('announcements', ['id' => $announcementId]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'system_announcement.created', 'record_id' => (string) $announcementId]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'system_announcement.updated', 'record_id' => (string) $announcementId]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'system_announcement.archived', 'record_id' => (string) $announcementId]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'system_announcement.deleted', 'record_id' => (string) $announcementId]);
    }

    public function test_dashboard_system_announcements_filter_by_audience_and_manila_date_range(): void
    {
        $admin = $this->user('administrator');
        $landlord = $this->user('landlord');
        $tenant = $this->user('tenant');
        $today = now()->toDateString();

        $everyone = $this->systemAnnouncement($admin, 'Everyone', 'all');
        $landlordOnly = $this->systemAnnouncement($admin, 'Landlords', 'role', 'landlord', now()->startOfDay(), now()->addDay()->endOfDay());
        $tenantOnly = $this->systemAnnouncement($admin, 'Tenants', 'role', 'tenant');
        $future = $this->systemAnnouncement($admin, 'Future', 'role', 'landlord', now()->addDay()->startOfDay());
        $expired = $this->systemAnnouncement($admin, 'Expired', 'role', 'tenant', null, now()->subDay()->endOfDay());
        $inactive = $this->systemAnnouncement($admin, 'Inactive', 'all', null, null, null, 'draft');
        $legacy = Announcement::create([
            'created_by' => $landlord->id,
            'title' => 'Landlord notice',
            'body' => 'This remains a landlord-to-tenant announcement.',
            'audience_type' => 'all',
            'status' => 'published',
            'publish_at' => now(),
        ]);
        $legacy->recipients()->create(['user_id' => $tenant->id]);

        $landlordIds = $this->actingAs($landlord)->getJson('/api/landlord/dashboard')
            ->assertOk()->json('system_announcements.*.id');
        $tenantIds = $this->actingAs($tenant)->getJson('/api/tenant/dashboard')
            ->assertOk()->json('system_announcements.*.id');

        $this->assertEqualsCanonicalizing([$everyone->id, $landlordOnly->id], $landlordIds);
        $this->assertEqualsCanonicalizing([$everyone->id, $tenantOnly->id], $tenantIds);
        $this->assertNotContains($future->id, $landlordIds);
        $this->assertNotContains($expired->id, $tenantIds);
        $this->assertNotContains($inactive->id, $landlordIds);
        $this->actingAs($admin)->getJson('/api/admin/announcements')->assertOk()
            ->assertJsonMissing(['id' => $legacy->id]);
        $this->actingAs($admin)->patchJson('/api/admin/announcements/'.$legacy->id, [
            'title' => 'Changed by admin',
            'message' => 'This must be rejected.',
            'audience_type' => 'all',
            'status' => 'active',
        ])->assertNotFound();
        $this->actingAs($admin)->deleteJson('/api/admin/announcements/'.$legacy->id)->assertNotFound();
        $this->assertDatabaseHas('announcements', [
            'id' => $legacy->id,
            'title' => 'Landlord notice',
            'status' => 'published',
            'deleted_at' => null,
        ]);
        $this->actingAs($tenant)->getJson('/api/tenant/announcements')
            ->assertOk()->assertJsonPath('data.0.id', $legacy->id);
        $this->assertSame($today, now()->toDateString());
    }

    public function test_landlords_and_tenants_cannot_manage_system_announcements(): void
    {
        $admin = $this->user('administrator');
        $announcement = $this->systemAnnouncement($admin, 'Private admin notice', 'all');

        foreach (['landlord', 'tenant'] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->getJson('/api/admin/announcements')->assertForbidden();
            $this->actingAs($user)->postJson('/api/admin/announcements', [
                'title' => 'No access', 'message' => 'No access', 'audience_type' => 'all', 'status' => 'active',
            ])->assertForbidden();
            $this->actingAs($user)->patchJson('/api/admin/announcements/'.$announcement->id, [
                'title' => 'No access', 'message' => 'No access', 'audience_type' => 'all', 'status' => 'active',
            ])->assertForbidden();
            $this->actingAs($user)->postJson('/api/admin/announcements/'.$announcement->id.'/archive')->assertForbidden();
            $this->actingAs($user)->deleteJson('/api/admin/announcements/'.$announcement->id)->assertForbidden();
        }

        $permission = $this->actingAs($admin)->getJson('/api/admin/permissions')->assertOk()
            ->json('permissions');
        $globalPermission = collect($permission)->firstWhere('permission_name', 'announcements.publish.global');
        $this->assertSame(['administrator'], $globalPermission['default_roles']);
    }

    private function user(string $role): User
    {
        $suffix = uniqid();
        return User::create([
            'name' => ucfirst($role).' User',
            'username' => $role.$suffix,
            'email' => $role.$suffix.'@example.test',
            'password' => 'secure-password-123',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function systemAnnouncement(
        User $admin,
        string $title,
        string $audience,
        ?string $role = null,
        $startDate = null,
        $endDate = null,
        string $status = 'published',
    ): Announcement {
        return Announcement::create([
            'created_by' => $admin->id,
            'title' => $title,
            'body' => $title.' message',
            'audience_type' => $audience,
            'target_role' => $role,
            'publish_at' => $startDate,
            'expires_at' => $endDate,
            'status' => $status,
        ]);
    }
}

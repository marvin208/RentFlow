<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\TenantProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_user_directory_filters_paginates_and_exposes_only_safe_account_fields(): void
    {
        $admin = $this->account('administrator', 'directory-admin@example.test', 'directoryadmin');
        $tenant = $this->account('tenant', 'directory-tenant@example.test', 'directorytenant');
        TenantProfile::create([
            'user_id' => $tenant->id, 'full_name' => $tenant->name, 'gender' => 'Male',
            'contact_number' => '09171112222', 'address' => 'Tenant address',
            'emergency_contact_name' => 'Emergency', 'emergency_contact_number' => '09173334444',
        ]);
        $this->account('landlord', 'directory-landlord@example.test', 'directorylandlord');

        $response = $this->actingAs($admin)->getJson('/api/admin/users?q=directorytenant&role=tenant&status=active&per_page=1')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $tenant->id)
            ->assertJsonPath('data.0.role', 'tenant')->assertJsonPath('data.0.contact_number', '09171112222');
        $this->assertArrayNotHasKey('password', $response->json('data.0'));
        $this->assertArrayNotHasKey('remember_token', $response->json('data.0'));
        $details = $this->actingAs($admin)->getJson('/api/admin/users/'.$tenant->id)->assertOk()
            ->assertJsonPath('user.tenant_registration.account.username', $tenant->username);
        $this->assertArrayNotHasKey('password', $details->json('user'));
        $this->assertArrayNotHasKey('remember_token', $details->json('user'));
        $this->assertArrayNotHasKey('code_hash', $details->json('user.tenant_registration'));
        $this->assertArrayNotHasKey('payments', $details->json('user.tenant_registration'));

        $this->actingAs($admin)->getJson('/api/admin/users?role=landlord&status=deactivated')
            ->assertOk()->assertJsonPath('total', 0);
    }

    public function test_admin_can_edit_account_profile_but_cannot_change_role(): void
    {
        $admin = $this->account('administrator', 'edit-admin@example.test', 'editadmin');
        $tenant = $this->account('tenant', 'edit-tenant@example.test', 'edittenant');
        TenantProfile::create([
            'user_id' => $tenant->id, 'full_name' => $tenant->name, 'gender' => 'Female',
            'contact_number' => '09170000000', 'address' => 'Manila',
            'emergency_contact_name' => 'Contact', 'emergency_contact_number' => '09171112222',
        ]);

        $this->actingAs($admin)->patchJson('/api/admin/users/'.$tenant->id, [
            'name' => 'Updated Tenant', 'username' => 'updatedtenant',
            'email' => 'updated-tenant@gmail.com', 'contact_number' => '09174445555',
            'role' => 'administrator',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertSame('tenant', $tenant->fresh()->role);

        $this->actingAs($admin)->patchJson('/api/admin/users/'.$tenant->id, [
            'name' => 'Updated Tenant', 'username' => 'updatedtenant',
            'email' => 'updated-tenant@gmail.com', 'contact_number' => '09174445555',
        ])->assertOk()->assertJsonPath('user.name', 'Updated Tenant')
            ->assertJsonPath('user.role', 'tenant')
            ->assertJsonMissingPath('user.password');
        $this->assertDatabaseHas('tenant_profiles', ['user_id' => $tenant->id, 'full_name' => 'Updated Tenant', 'contact_number' => '09174445555']);
        $this->assertDatabaseHas('activity_logs', [
            'actor_user_id' => $admin->id, 'action' => 'admin.user_updated',
            'record_type' => 'user', 'record_id' => (string) $tenant->id,
        ]);
    }

    public function test_admin_password_reset_is_one_time_response_revokes_sessions_and_forces_password_change(): void
    {
        $admin = $this->account('administrator', 'reset-admin@example.test', 'resetadmin');
        $tenant = $this->account('tenant', 'reset-tenant@example.test', 'resettenant');
        DB::table('sessions')->insert([
            'id' => 'tenant-session-to-revoke', 'user_id' => $tenant->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => 'test-session', 'last_activity' => now()->timestamp,
        ]);

        $response = $this->actingAs($admin)->postJson('/api/admin/users/'.$tenant->id.'/password-reset')
            ->assertOk()->assertJsonPath('must_change_password', true);
        $temporaryPassword = $response->json('temporary_password');
        $this->assertIsString($temporaryPassword);
        $this->assertGreaterThanOrEqual(16, strlen($temporaryPassword));
        $this->assertTrue(Hash::check($temporaryPassword, $tenant->fresh()->password));
        $this->assertTrue($tenant->fresh()->must_change_password);
        $this->assertDatabaseMissing('sessions', ['id' => 'tenant-session-to-revoke']);

        $audit = ActivityLog::where('action', 'admin.user_password_reset')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $audit->actor_user_id);
        $this->assertSame((string) $tenant->id, $audit->record_id);
        $this->assertArrayNotHasKey('temporary_password', $audit->after_data ?? []);
        $this->assertArrayNotHasKey('password', $audit->after_data ?? []);

        $login = $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', [
            'identifier' => $tenant->username, 'password' => $temporaryPassword,
        ])->assertOk()->assertJsonPath('redirect', '/change-password')
            ->assertJsonPath('user.must_change_password', true);
        $this->assertNotSame($temporaryPassword, $tenant->fresh()->password);
        $this->getJson('/api/tenant/dashboard')->assertForbidden();

        $this->actingAs($tenant->fresh())->patchJson('/api/profile/password', [
            'current_password' => $temporaryPassword, 'password' => 'tenant-new-password-456',
            'password_confirmation' => 'tenant-new-password-456',
        ])->assertOk();
        $this->assertFalse($tenant->fresh()->must_change_password);
    }

    public function test_admin_cannot_reset_their_own_password_from_user_management(): void
    {
        $admin = $this->account('administrator', 'self-reset-admin@example.test', 'selfresetadmin');
        $passwordHash = $admin->password;
        $rememberToken = $admin->remember_token;

        $this->actingAs($admin)->postJson('/api/admin/users/'.$admin->id.'/password-reset')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user');

        $this->assertSame($passwordHash, $admin->fresh()->password);
        $this->assertSame($rememberToken, $admin->fresh()->remember_token);
        $this->assertFalse($admin->fresh()->must_change_password);
        $this->assertDatabaseMissing('activity_logs', [
            'action' => 'admin.user_password_reset',
            'record_type' => 'user',
            'record_id' => (string) $admin->id,
        ]);
    }

    public function test_admin_can_deactivate_and_reactivate_accounts_but_not_themselves(): void
    {
        $admin = $this->account('administrator', 'status-admin@example.test', 'statusadmin');
        $tenant = $this->account('tenant', 'status-tenant@example.test', 'statustenant');
        DB::table('sessions')->insert([
            'id' => 'deactivated-tenant-session', 'user_id' => $tenant->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => 'test-session', 'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($admin)->patchJson('/api/admin/users/'.$tenant->id.'/status', ['status' => 'deactivated'])
            ->assertOk()->assertJsonPath('user.status', 'deactivated');
        $this->assertDatabaseMissing('sessions', ['id' => 'deactivated-tenant-session']);
        $this->assertDatabaseHas('activity_logs', [
            'actor_user_id' => $admin->id, 'action' => 'admin.user_status_changed',
            'record_type' => 'user', 'record_id' => (string) $tenant->id,
        ]);
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', [
            'identifier' => $tenant->username, 'password' => 'secure-password-123',
        ])->assertUnprocessable();

        $this->actingAs($admin)->patchJson('/api/admin/users/'.$tenant->id.'/status', ['status' => 'active'])
            ->assertOk()->assertJsonPath('user.status', 'active');
        $this->actingAs($admin)->patchJson('/api/admin/users/'.$admin->id.'/status', ['status' => 'deactivated'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_role_permission_matrix_is_enforced_and_critical_admin_access_is_protected(): void
    {
        $admin = $this->account('administrator', 'privileges-admin@example.test', 'privilegesadmin');
        $landlord = $this->account('landlord', 'privileges-landlord@example.test', 'privilegeslandlord');
        $permissions = $this->actingAs($admin)->getJson('/api/admin/permissions')->assertOk()->json('permissions');
        $this->assertContains('administrator', $this->rolesFor($permissions, 'users.manage'));
        $this->assertContains('landlord', $this->rolesFor($permissions, 'landlord.rooms'));
        $this->assertNotContains('administrator', $this->rolesFor($permissions, 'payments.view.any'));

        $updated = array_map(function (array $permission): array {
            if ($permission['permission_name'] === 'landlord.rooms') {
                $permission['default_roles'] = [];
            }
            return $permission;
        }, $permissions);
        $this->actingAs($admin)->putJson('/api/admin/permissions', ['permissions' => $updated])->assertOk();
        $this->actingAs($landlord)->getJson('/api/landlord/rooms')->assertForbidden();
        DB::table('user_permissions')->insert([
            'user_id' => $landlord->id, 'permission_name' => 'landlord.rooms',
            'granted_by' => $admin->id, 'created_at' => now(),
        ]);
        $this->actingAs($landlord)->getJson('/api/landlord/rooms')->assertOk();

        $updated = array_map(function (array $permission): array {
            if ($permission['permission_name'] === 'users.manage') {
                $permission['default_roles'] = [];
            }
            return $permission;
        }, $permissions);
        $this->actingAs($admin)->putJson('/api/admin/permissions', ['permissions' => $updated])
            ->assertUnprocessable()->assertJsonValidationErrors('permissions');

        $updated = array_map(function (array $permission): array {
            if ($permission['permission_name'] === 'permissions.manage') {
                $permission['default_roles'] = [];
            }
            return $permission;
        }, $permissions);
        $this->actingAs($admin)->putJson('/api/admin/permissions', ['permissions' => $updated])
            ->assertUnprocessable()->assertJsonValidationErrors('permissions');

        $updated = array_map(function (array $permission): array {
            if ($permission['permission_name'] === 'payments.view.any') {
                $permission['default_roles'] = ['administrator'];
            }
            return $permission;
        }, $permissions);
        $this->actingAs($admin)->putJson('/api/admin/permissions', ['permissions' => $updated])
            ->assertUnprocessable()->assertJsonValidationErrors('permissions');

        $this->assertDatabaseHas('activity_logs', [
            'actor_user_id' => $admin->id, 'action' => 'admin.role_permissions_updated',
            'record_type' => 'permission_catalog',
        ]);
    }

    public function test_activity_log_filters_search_and_pagination_return_actor_identity(): void
    {
        $admin = $this->account('administrator', 'activity-admin@example.test', 'activityadmin');
        $landlord = $this->account('landlord', 'activity-landlord@example.test', 'activitylandlord');
        ActivityLog::create([
            'actor_user_id' => $landlord->id, 'action' => 'rental.updated', 'record_type' => 'rental',
            'record_id' => '42', 'before_data' => ['status' => 'active'], 'after_data' => ['status' => 'ended'],
            'ip_address' => '127.0.0.1', 'created_at' => now(),
        ]);
        ActivityLog::create([
            'actor_user_id' => $landlord->id, 'action' => 'rental.updated', 'record_type' => 'rental',
            'record_id' => '44', 'before_data' => ['status' => 'active'], 'after_data' => ['status' => 'ended'],
            'ip_address' => '127.0.0.1', 'created_at' => now()->subDay(),
        ]);
        ActivityLog::create([
            'actor_user_id' => $admin->id, 'action' => 'admin.user_updated', 'record_type' => 'user',
            'record_id' => '43', 'before_data' => null, 'after_data' => ['name' => 'Updated'],
            'ip_address' => '127.0.0.1', 'created_at' => now()->subDay(),
        ]);

        $this->actingAs($admin)->getJson('/api/admin/activities?user=activitylandlord&role=landlord&action=rental.updated&q=42&per_page=1')
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.actor.name', $landlord->name)
            ->assertJsonPath('data.0.actor.username', $landlord->username)
            ->assertJsonPath('data.0.actor.role', 'landlord')
            ->assertJsonPath('data.0.action', 'rental.updated');
        $this->actingAs($admin)->getJson('/api/admin/activities?user=activityadmin&role=administrator&action=admin.user_updated&q=43')
            ->assertOk()->assertJsonPath('data.0.actor.name', $admin->name)
            ->assertJsonPath('data.0.actor.username', $admin->username)
            ->assertJsonPath('data.0.actor.email', $admin->email)
            ->assertJsonPath('data.0.actor.role', 'administrator');
        $this->actingAs($admin)->getJson('/api/admin/activities?user=activitylandlord&role=landlord&action=rental.updated&per_page=1')
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('last_page', 2);
        $today = now()->toDateString();
        $this->actingAs($admin)->getJson('/api/admin/activities?from='.$today.'&to='.$today.'&action=rental.updated')
            ->assertOk()->assertJsonPath('total', 1);
    }

    public function test_only_administrators_can_manage_users_privileges_and_activity_logs(): void
    {
        $admin = $this->account('administrator', 'admin-access-admin@example.test', 'adminaccess');
        $landlord = $this->account('landlord', 'admin-access-landlord@example.test', 'landlordaccess');
        $tenant = $this->account('tenant', 'admin-access-tenant@example.test', 'tenantaccess');

        $this->actingAs($landlord)->getJson('/api/admin/users')->assertForbidden();
        $this->actingAs($tenant)->getJson('/api/admin/users')->assertForbidden();
        $this->actingAs($landlord)->getJson('/api/admin/permissions')->assertForbidden();
        $this->actingAs($tenant)->getJson('/api/admin/activities')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/admin/users')->assertOk();
    }

    private function account(string $role, string $email, string $username): User
    {
        return User::create([
            'name' => ucfirst($role), 'username' => $username, 'email' => $email,
            'password' => 'secure-password-123', 'role' => $role, 'status' => 'active',
        ]);
    }

    private function rolesFor(array $permissions, string $name): array
    {
        foreach ($permissions as $permission) {
            if ($permission['permission_name'] === $name) {
                return $permission['default_roles'];
            }
        }

        return [];
    }
}

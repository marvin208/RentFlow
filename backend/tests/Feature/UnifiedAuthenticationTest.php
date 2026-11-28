<?php

namespace Tests\Feature;

use App\Models\AdminProfile;
use App\Models\LandlordProfile;
use App\Models\Rental;
use App\Models\Room;
use App\Models\TenantInvitation;
use App\Models\TenantProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifiedAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unified_login_uses_username_or_email_and_redirects_from_database_role(): void
    {
        $admin = $this->account('administrator', 'admin@example.test', 'rootadmin');
        AdminProfile::create(['user_id' => $admin->id, 'full_name' => $admin->name]);
        $maleLandlord = $this->account('landlord', 'male@example.test', 'maleowner');
        LandlordProfile::create(['user_id' => $maleLandlord->id, 'full_name' => $maleLandlord->name, 'gender' => 'Male', 'contact_number' => '09170000000']);
        $femaleLandlord = $this->account('landlord', 'female@example.test', 'femaleowner');
        LandlordProfile::create(['user_id' => $femaleLandlord->id, 'full_name' => $femaleLandlord->name, 'gender' => 'Female', 'contact_number' => '09170000001']);
        $tenant = $this->account('tenant', 'tenant@example.test', 'tenantone');
        TenantProfile::create(['user_id' => $tenant->id, 'full_name' => $tenant->name, 'gender' => 'Male', 'contact_number' => '09170000002', 'address' => 'Manila', 'emergency_contact_name' => 'Contact', 'emergency_contact_number' => '09170000003']);

        foreach ([
            ['rootadmin', 'administrator', '/admin', 'Administrator'],
            ['male@example.test', 'landlord', '/landlord', 'Landlord'],
            ['femaleowner', 'landlord', '/landlord', 'Landlady'],
            ['tenant@example.test', 'tenant', '/tenant', 'Tenant'],
        ] as [$identifier, $role, $redirect, $label]) {
            $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', ['identifier' => $identifier, 'password' => 'secure-password-123'])
                ->assertOk()->assertJsonPath('user.role', $role)->assertJsonPath('user.role_label', $label)->assertJsonPath('redirect', $redirect);
            $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/logout')->assertOk();
        }
    }

    public function test_login_rejects_invalid_and_inactive_credentials(): void
    {
        $user = $this->account('tenant', 'inactive@example.test', 'inactiveuser');
        $user->update(['status' => 'inactive']);

        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', ['identifier' => 'inactiveuser', 'password' => 'secure-password-123'])->assertUnprocessable();
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', ['identifier' => 'inactive@example.test', 'password' => 'wrong-password'])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_login_errors_identify_missing_and_incorrect_fields(): void
    {
        $this->account('tenant', 'field-errors@example.test', 'fielderrors');

        $this->postJson('/api/auth/login', ['identifier' => '', 'password' => 'value'])
            ->assertUnprocessable()->assertJsonPath('errors.identifier.0', 'Please enter your username or email.');
        $this->postJson('/api/auth/login', ['identifier' => 'fielderrors', 'password' => ''])
            ->assertUnprocessable()->assertJsonPath('errors.password.0', 'Please enter your password.');
        $this->postJson('/api/auth/login', ['identifier' => 'fielderrors', 'password' => 'wrong-password'])
            ->assertUnprocessable()->assertJsonPath('errors.password.0', 'Incorrect password.');
        $this->postJson('/api/auth/login', ['identifier' => 'unknown-user', 'password' => 'wrong-password'])
            ->assertUnprocessable()->assertJsonPath('errors.identifier.0', 'Incorrect username or password.');
    }

    public function test_role_middleware_denies_other_dashboards_and_logout_succeeds(): void
    {
        $landlord = $this->account('landlord', 'guarded@example.test', 'guardedowner');
        LandlordProfile::create(['user_id' => $landlord->id, 'full_name' => $landlord->name, 'gender' => 'Female', 'contact_number' => '09170000000']);

        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', ['identifier' => 'guardedowner', 'password' => 'secure-password-123', 'remember' => true])->assertOk();
        $rememberToken = $landlord->fresh()->remember_token;
        $this->withHeader('Origin', 'http://localhost:5173')->getJson('/api/admin/dashboard')->assertForbidden();
        $this->withHeader('Origin', 'http://localhost:5173')->getJson('/api/tenant/dashboard')->assertForbidden();
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/logout')->assertOk();
        $this->assertNotSame($rememberToken, $landlord->fresh()->remember_token);
    }

    public function test_tenant_session_remains_valid_across_dashboard_endpoints_logout_and_relogin_for_both_local_hosts(): void
    {
        $tenant = $this->account('tenant', 'tenant-session@example.test', 'tenantsession');
        TenantProfile::create([
            'user_id' => $tenant->id, 'full_name' => $tenant->name, 'gender' => 'Female',
            'contact_number' => '09171111111', 'address' => 'Manila',
            'emergency_contact_name' => 'Emergency Contact', 'emergency_contact_number' => '09172222222',
        ]);
        $endpoints = [
            '/api/auth/me',
            '/api/profile',
            '/api/notifications',
            '/api/tenant/dashboard',
            '/api/tenant/rentals',
            '/api/tenant/charges',
            '/api/tenant/payments',
            '/api/tenant/advance',
            '/api/tenant/security-deposit',
            '/api/tenant/announcements',
            '/api/tenant/concerns',
        ];

        foreach (['http://localhost:5173', 'http://127.0.0.1:5173'] as $origin) {
            $credentials = ['identifier' => $tenant->username, 'password' => 'secure-password-123'];
            $this->postJsonWithFreshGuard($origin, '/api/auth/login', $credentials)->assertOk();
            foreach ($endpoints as $endpoint) {
                $this->getJsonWithFreshGuard($origin, $endpoint)->assertOk();
            }

            $this->postJsonWithFreshGuard($origin, '/api/auth/logout')->assertOk();
            $this->postJsonWithFreshGuard($origin, '/api/auth/login', $credentials)->assertOk();
            foreach ($endpoints as $endpoint) {
                $this->getJsonWithFreshGuard($origin, $endpoint)->assertOk();
            }
        }
    }

    public function test_invitation_registered_tenant_receives_a_valid_session_for_dashboard_endpoints(): void
    {
        $landlord = $this->account('landlord', 'invitation-owner@example.test', 'invitationowner');
        LandlordProfile::create([
            'user_id' => $landlord->id, 'full_name' => $landlord->name,
            'gender' => 'Male', 'contact_number' => '09170000000',
        ]);
        $room = Room::create([
            'landlord_id' => $landlord->id, 'room_number' => 'SESSION-1',
            'room_type' => 'single', 'monthly_rent' => 5000, 'status' => 'available',
        ]);
        $rental = Rental::create([
            'landlord_id' => $landlord->id, 'room_id' => $room->id,
            'tenant_full_name' => 'Invitation Tenant', 'tenant_gender' => 'Female',
            'tenant_contact_number' => '09173333333', 'tenant_address' => 'Manila',
            'emergency_contact_name' => 'Emergency Contact', 'emergency_contact_number' => '09174444444',
            'monthly_rent' => 5000, 'advance_required' => 0, 'security_deposit_required' => 0,
            'rent_due_day' => now()->day, 'planned_move_in_date' => now()->toDateString(),
            'status' => 'invitation_pending', 'created_by' => $landlord->id,
        ]);
        $code = Str::upper(Str::random(5));
        TenantInvitation::create([
            'rental_id' => $rental->id, 'created_by' => $landlord->id,
            'code_hash' => hash('sha256', $code),
        ]);
        $payload = [
            'invitation_code' => $code, 'full_name' => 'Invitation Tenant', 'gender' => 'Female',
            'contact_number' => '09173333333', 'address' => 'Manila',
            'emergency_contact_name' => 'Emergency Contact', 'emergency_contact_number' => '09174444444',
            'username' => 'invitationtenant', 'email' => 'invitationtenant@gmail.com',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123',
        ];

        $this->postJsonWithFreshGuard('http://127.0.0.1:5173', '/api/auth/register/tenant', $payload)
            ->assertCreated()->assertJsonPath('user.role', 'tenant');

        foreach ([
            '/api/auth/me', '/api/profile', '/api/notifications', '/api/tenant/dashboard',
            '/api/tenant/rentals', '/api/tenant/charges', '/api/tenant/payments',
            '/api/tenant/advance', '/api/tenant/security-deposit', '/api/tenant/announcements',
            '/api/tenant/concerns',
        ] as $endpoint) {
            $this->getJsonWithFreshGuard('http://127.0.0.1:5173', $endpoint)->assertOk();
        }

        $tenant = User::where('username', 'invitationtenant')->firstOrFail();
        Auth::forgetGuards();
        $csrfCookie = $this->withHeader('Origin', 'http://127.0.0.1:5173')
            ->get('/sanctum/csrf-cookie')->getCookie('XSRF-TOKEN', false);
        $this->assertNotNull($csrfCookie);
        $loginResponse = $this->withCookie('XSRF-TOKEN', $csrfCookie->getValue())
            ->withHeader('Origin', 'http://127.0.0.1:5173')
            ->withHeader('X-XSRF-TOKEN', $csrfCookie->getValue())
            ->postJson('/api/auth/login', [
                'identifier' => $tenant->username,
                'password' => 'secure-password-123',
                'remember' => true,
            ])->assertOk();
        $rememberCookie = collect($loginResponse->headers->getCookies())
            ->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'));
        $this->assertNotNull($rememberCookie);
        Auth::forgetGuards();
        $this->flushSession();
        $guard = Auth::guard('web');
        $guard->setRequest(\Illuminate\Http\Request::create('/api/auth/me', 'GET', [], [
            $rememberCookie->getName() => $loginResponse->getCookie($rememberCookie->getName())->getValue(),
        ]));
        $this->assertSame($tenant->id, $guard->user()?->id);
        $this->assertTrue($guard->viaRemember());
    }

    public function test_landlord_and_administrator_sessions_remain_valid_for_their_dashboards(): void
    {
        $landlord = $this->account('landlord', 'landlord-session@example.test', 'landlordsession');
        LandlordProfile::create([
            'user_id' => $landlord->id, 'full_name' => $landlord->name,
            'gender' => 'Female', 'contact_number' => '09175555555',
        ]);
        $administrator = $this->account('administrator', 'admin-session@example.test', 'adminsession');
        AdminProfile::create(['user_id' => $administrator->id, 'full_name' => $administrator->name]);

        foreach ([
            [$landlord, 'http://localhost:5173', '/api/landlord/dashboard'],
            [$administrator, 'http://localhost:5173', '/api/admin/dashboard'],
        ] as [$user, $origin, $dashboard]) {
            $credentials = ['identifier' => $user->username, 'password' => 'secure-password-123'];
            $this->postJsonWithFreshGuard($origin, '/api/auth/login', $credentials)
                ->assertOk()->assertJsonPath('user.role', $user->role);
            $this->getJsonWithFreshGuard($origin, '/api/auth/me')
                ->assertOk()->assertJsonPath('user.role', $user->role);
            $dashboardResponse = $this->getJsonWithFreshGuard($origin, $dashboard);
            $this->assertSame(200, $dashboardResponse->status(), $dashboardResponse->getContent());
            $this->postJsonWithFreshGuard($origin, '/api/auth/logout')->assertOk();
            $this->postJsonWithFreshGuard($origin, '/api/auth/login', $credentials)->assertOk();
            $this->getJsonWithFreshGuard($origin, $dashboard)->assertOk();
        }
    }

    public function test_remember_me_survives_without_a_session_cookie_for_all_roles_and_expires_after_thirty_days(): void
    {
        foreach (['administrator', 'landlord', 'tenant'] as $role) {
            $user = $this->account($role, $role.'-remember@example.test', $role.'remember');
            $csrfResponse = $this->withHeader('Origin', 'http://localhost:5173')->get('/sanctum/csrf-cookie');
            $csrfCookie = $csrfResponse->getCookie('XSRF-TOKEN', false);
            $this->assertNotNull($csrfCookie);
            $response = $this->withHeader('Origin', 'http://localhost:5173')
                ->withCookie('XSRF-TOKEN', $csrfCookie->getValue())
                ->withHeader('X-XSRF-TOKEN', $csrfCookie->getValue())
                ->postJson('/api/auth/login', [
                    'identifier' => $user->username,
                    'password' => 'secure-password-123',
                    'remember' => true,
                ])->assertOk();
            $rememberCookie = collect($response->headers->getCookies())->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'));

            $this->assertNotNull($rememberCookie);
            $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $rememberCookie->getExpiresTime(), 2);
            $this->assertSame('/', $rememberCookie->getPath());
            $this->assertNull($rememberCookie->getDomain());
            $this->assertTrue($rememberCookie->isHttpOnly());
            $this->assertSame('lax', strtolower($rememberCookie->getSameSite()));

            Auth::forgetGuards();
            $this->flushSession();
            $decryptedCookie = $response->getCookie($rememberCookie->getName());
            $segments = explode('|', $decryptedCookie->getValue());
            $this->assertSame((string) $user->id, $segments[0]);
            $this->assertSame($user->fresh()->remember_token, $segments[1]);
            $guard = Auth::guard('web');
            $guard->setRequest(\Illuminate\Http\Request::create('/api/auth/me', 'GET', [], [
                $rememberCookie->getName() => $decryptedCookie->getValue(),
            ]));
            $this->assertSame($user->id, $guard->user()?->id);
            $this->assertTrue($guard->viaRemember());
            Auth::forgetGuards();
        }
    }

    public function test_unchecked_remember_uses_normal_session_lifetime_without_a_remember_cookie(): void
    {
        $user = $this->account('tenant', 'normal-session@example.test', 'normalsession');
        $response = $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', [
            'identifier' => $user->username,
            'password' => 'secure-password-123',
            'remember' => false,
        ])->assertOk();
        $cookies = collect($response->headers->getCookies());
        $rememberCookie = $cookies->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'));
        $sessionCookie = $cookies->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

        $this->assertNull($rememberCookie);
        $this->assertNotNull($sessionCookie);
        if (config('session.expire_on_close')) {
            $this->assertSame(0, $sessionCookie->getExpiresTime());
        } else {
            $this->assertEqualsWithDelta(now()->addMinutes(config('session.lifetime'))->getTimestamp(), $sessionCookie->getExpiresTime(), 2);
        }
    }

    public function test_password_change_requires_current_password_and_rotates_remember_token(): void
    {
        $user = $this->account('tenant', 'password-change@example.test', 'passwordchange');
        $loginResponse = $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', [
            'identifier' => $user->username, 'password' => 'secure-password-123', 'remember' => true,
        ])->assertOk();
        $rememberCookie = collect($loginResponse->headers->getCookies())->first(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_web_'));
        $oldCookieValue = $loginResponse->getCookie($rememberCookie->getName())->getValue();
        $rememberToken = $user->fresh()->remember_token;

        $this->patchJson('/api/profile/password', [
            'current_password' => 'wrong-password',
            'password' => 'replacement-password-456',
            'password_confirmation' => 'replacement-password-456',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertSame($rememberToken, $user->fresh()->remember_token);

        $this->patchJson('/api/profile/password', [
            'current_password' => 'secure-password-123',
            'password' => 'replacement-password-456',
            'password_confirmation' => 'replacement-password-456',
        ])->assertOk();

        $this->assertTrue(password_verify('replacement-password-456', $user->fresh()->password));
        $this->assertNotSame($rememberToken, $user->fresh()->remember_token);
        Auth::forgetGuards();
        $this->flushSession();
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/auth/login', [
            'identifier' => $user->username, 'password' => 'replacement-password-456',
        ])->assertOk();
        $this->getJson('/api/auth/me')->assertOk();
        Auth::forgetGuards();
        $this->flushSession();
        $guard = Auth::guard('web');
        $guard->setRequest(\Illuminate\Http\Request::create('/api/auth/me', 'GET', [], [
            $rememberCookie->getName() => $oldCookieValue,
        ]));
        $this->assertNull($guard->user());
    }

    private function account(string $role, string $email, string $username): User
    {
        return User::create(['name' => ucfirst($role), 'username' => $username, 'email' => $email, 'password' => 'secure-password-123', 'role' => $role, 'status' => 'active']);
    }

    private function getJsonWithFreshGuard(string $origin, string $path)
    {
        Auth::forgetGuards();
        return $this->withHeader('Origin', $origin)->getJson($path);
    }

    private function postJsonWithFreshGuard(string $origin, string $path, array $data = [])
    {
        Auth::forgetGuards();
        return $this->withHeader('Origin', $origin)->postJson($path, $data);
    }
}

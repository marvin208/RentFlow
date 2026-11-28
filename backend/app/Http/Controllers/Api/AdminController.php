<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Rental;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LandlordInactivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    public function simulateLandlordInactivity(Request $request, LandlordInactivity $inactivity)
    {
        $data = $request->validate([
            'landlord_id' => ['sometimes', 'required', 'integer', 'exists:users,id'],
            'test_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'stage' => ['sometimes', 'required', Rule::in(['warning', 'grace', 'deactivation', 'recovery'])],
        ]);
        $payload = ['actual_date' => now('Asia/Manila')->toDateString()];
        if (empty($data['landlord_id'])) return response()->json($payload);

        $landlord = User::query()->where('role', 'landlord')->whereNull('deleted_at')->findOrFail($data['landlord_id']);
        $testDate = $data['test_date'] ?? $payload['actual_date'];
        $result = $inactivity->evaluate($landlord, CarbonImmutable::parse($testDate, 'Asia/Manila'));
        $simulatedStage = null;
        if (isset($data['stage'])) {
            $simulatedStage = $data['stage'];
            $testDate = match ($data['stage']) {
                'warning' => $result['warning_at']->toDateString(),
                'grace' => $result['warning_at']->addDay()->toDateString(),
                'deactivation', 'recovery' => $result['deactivate_at']->toDateString(),
            };
            $result = $inactivity->evaluate($landlord, CarbonImmutable::parse($testDate, 'Asia/Manila'));
        }

        return response()->json($payload + [
            'test_date' => $testDate,
            'landlord' => ['id' => $landlord->id, 'name' => $landlord->name, 'status' => $landlord->status, 'registered_at' => $landlord->created_at, 'last_login_at' => $landlord->last_login_at, 'last_activity_at' => $landlord->last_activity_at],
            'reference_at' => $result['reference_at']->toDateString(),
            'warning_at' => $result['warning_at']->toDateString(),
            'deactivate_at' => $result['deactivate_at']->toDateString(),
            'inactivity_days' => $result['inactivity_days'],
            'grace_days_remaining' => $result['grace_days_remaining'],
            'simulated_status' => $simulatedStage === 'recovery' ? 'active' : $result['status'],
            'simulated_stage' => $simulatedStage ? match ($simulatedStage) {
                'warning' => 'warned',
                'grace' => 'grace_period',
                'deactivation' => 'deactivated',
                'recovery' => 'recovered',
            } : null,
            'simulated' => true,
        ]);
    }

    public function users(Request $request)
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::in(['administrator', 'landlord', 'tenant'])],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'deactivated', 'inactivity'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $term = mb_strtolower(trim($data['q'] ?? ''), 'UTF-8');

        return User::query()
            ->whereNull('deleted_at')
            ->addSelect(['active_tenant_count' => DB::table('rentals')
                ->selectRaw('COUNT(DISTINCT tenant_user_id)')
                ->whereColumn('landlord_id', 'users.id')
                ->where('status', 'active')
                ->whereNotNull('tenant_user_id')])
            ->with([
                'adminProfile:id,user_id,full_name,contact_number',
                'landlordProfile:id,user_id,full_name,gender,contact_number',
                'tenantProfile:id,user_id,full_name,gender,contact_number,address,emergency_contact_name,emergency_contact_number',
            ])
            ->when($data['role'] ?? null, fn ($query, $role) => $query->where('role', $role))
            ->when(($data['status'] ?? null) === 'active', fn ($query) => $query->where('status', 'active'))
            ->when(($data['status'] ?? null) === 'inactive', fn ($query) => $query->whereIn('status', ['inactive', 'inactive_warning']))
            ->when(($data['status'] ?? null) === 'deactivated', fn ($query) => $query->where('status', 'deactivated'))
            ->when(($data['status'] ?? null) === 'inactivity', fn ($query) => $query
                ->where('role', 'landlord')
                ->where(function ($inactivity) {
                    $inactivity->where('status', 'inactive_warning')
                        ->orWhere('landlord_deactivated_for_inactivity', true)
                        ->orWhereNotNull('landlord_inactivity_recovered_at');
                }))
            ->when($term !== '', function ($query) use ($term) {
                $like = '%'.$term.'%';
                $query->where(function ($search) use ($like) {
                    $search->whereRaw('LOWER(users.name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(users.username) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(users.email) LIKE ?', [$like])
                        ->orWhereHas('adminProfile', fn ($profile) => $profile->whereRaw('LOWER(contact_number) LIKE ?', [$like]))
                        ->orWhereHas('landlordProfile', fn ($profile) => $profile->whereRaw('LOWER(contact_number) LIKE ?', [$like]))
                        ->orWhereHas('tenantProfile', fn ($profile) => $profile->whereRaw('LOWER(contact_number) LIKE ?', [$like]));
                });
            })
            ->latest('users.created_at')
            ->paginate($data['per_page'] ?? 25)
            ->through(fn (User $user) => $this->userSummary($user));
    }

    public function userDetails(Request $request, int $userId, AuditLogger $audit)
    {
        $user = $this->managedUser($userId);
        $user->load(['adminProfile', 'landlordProfile', 'tenantProfile']);
        $details = $this->userSummary($user) + [
            'gender' => $user->landlordProfile?->gender ?? $user->tenantProfile?->gender,
            'address' => $user->tenantProfile?->address,
            'emergency_contact_name' => $user->tenantProfile?->emergency_contact_name,
            'emergency_contact_number' => $user->tenantProfile?->emergency_contact_number,
            'registration_date' => $user->created_at,
        ];
        if ($user->role === 'tenant') {
            $details['tenant_registration'] = $this->tenantRegistrationPayload($user);
            $audit->record($request->user()->id, 'admin.tenant_registration_viewed', 'tenant', $user->id, null, ['tenant_id' => $user->id], $request);
        }
        $audit->record($request->user()->id, 'admin.user_viewed', 'user', $user->id, null, ['role' => $user->role], $request);

        return response()->json(['user' => $details]);
    }

    public function updateUser(Request $request, int $userId, AuditLogger $audit)
    {
        $user = $this->managedUser($userId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')->ignore($user->id)],
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'contact_number' => [$user->role === 'administrator' ? 'nullable' : 'required', 'string', 'regex:/^\d{11}$/'],
            'role' => ['prohibited'],
        ]);
        $user->load(['adminProfile', 'landlordProfile', 'tenantProfile']);
        $before = $this->userSummary($user);

        DB::transaction(function () use ($user, $data) {
            $user->forceFill([
                'name' => $data['name'],
                'username' => $data['username'],
                'email' => $data['email'],
            ])->save();
            if ($user->role === 'administrator') {
                $user->adminProfile()->updateOrCreate(
                    ['user_id' => $user->id],
                    ['full_name' => $data['name'], 'contact_number' => $data['contact_number'] ?? null]
                );
            } elseif ($user->role === 'landlord') {
                $user->landlordProfile()->updateOrCreate(
                    ['user_id' => $user->id],
                    ['full_name' => $data['name'], 'contact_number' => $data['contact_number'] ?? '']
                );
            } else {
                $user->tenantProfile()->updateOrCreate(
                    ['user_id' => $user->id],
                    ['full_name' => $data['name'], 'contact_number' => $data['contact_number'] ?? '']
                );
            }
        });

        $user->refresh()->load(['adminProfile', 'landlordProfile', 'tenantProfile']);
        $after = $this->userSummary($user);
        $audit->record($request->user()->id, 'admin.user_updated', 'user', $user->id, $before, $after, $request);

        return response()->json(['message' => 'User account updated.', 'user' => $after]);
    }

    public function updateUserStatus(Request $request, int $userId, AuditLogger $audit)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'deactivated'])]]);
        $user = $this->managedUser($userId);
        $actorId = $request->user()->id;
        if ($user->id === $actorId && $data['status'] !== 'active') {
            throw ValidationException::withMessages(['status' => ['You cannot deactivate your own administrator account.']]);
        }

        DB::transaction(function () use ($user, $data, $request, $audit) {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($lockedUser->role === 'administrator' && $data['status'] !== 'active') {
                $activeAdministrators = User::query()->where('role', 'administrator')->where('status', 'active')->whereNull('deleted_at')->count();
                if ($activeAdministrators <= 1) {
                    throw ValidationException::withMessages(['status' => ['The last active administrator cannot be deactivated.']]);
                }
            }
            if ($lockedUser->status === $data['status']) {
                if ($data['status'] === 'deactivated' && $lockedUser->role === 'landlord' && $lockedUser->landlord_deactivated_for_inactivity) {
                    $before = ['status' => 'deactivated', 'deactivation_reason' => 'inactivity'];
                    $lockedUser->forceFill([
                        'landlord_deactivated_for_inactivity' => false,
                        'landlord_inactivity_warning_at' => null,
                        'landlord_inactivity_deactivate_at' => null,
                        'landlord_inactivity_warning_sent_at' => null,
                        'landlord_inactivity_recovered_at' => null,
                    ])->save();
                    if (Schema::hasTable('landlord_recovery_tokens')) {
                        DB::table('landlord_recovery_tokens')->where('user_id', $lockedUser->id)->delete();
                    }
                    $audit->record($request->user()->id, 'admin.user_status_changed', 'user', $lockedUser->id, $before, [
                        'status' => 'deactivated',
                        'deactivation_reason' => 'administrator',
                    ], $request);
                }
                return;
            }
            $before = ['status' => $lockedUser->status];
            $attributes = ['status' => $data['status']];
            if ($data['status'] === 'deactivated') {
                $attributes['remember_token'] = Str::random(60);
                if ($lockedUser->role === 'landlord') {
                    $attributes += [
                        'landlord_deactivated_for_inactivity' => false,
                        'landlord_inactivity_warning_at' => null,
                        'landlord_inactivity_deactivate_at' => null,
                        'landlord_inactivity_warning_sent_at' => null,
                        'landlord_inactivity_recovered_at' => null,
                    ];
                }
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
                }
            } elseif ($lockedUser->role === 'landlord') {
                $wasInactivityState = $lockedUser->status === 'inactive_warning' || $lockedUser->landlord_inactivity_warning_at !== null || $lockedUser->landlord_deactivated_for_inactivity;
                $attributes += [
                    'landlord_inactivity_warning_at' => null,
                    'landlord_inactivity_deactivate_at' => null,
                    'landlord_inactivity_warning_sent_at' => null,
                    'landlord_deactivated_for_inactivity' => false,
                    'last_activity_at' => CarbonImmutable::now('Asia/Manila'),
                ];
                if ($wasInactivityState) {
                    $attributes['landlord_inactivity_recovered_at'] = CarbonImmutable::now('Asia/Manila');
                    if (Schema::hasTable('landlord_recovery_tokens')) {
                        DB::table('landlord_recovery_tokens')->where('user_id', $lockedUser->id)->delete();
                    }
                }
            }
            $lockedUser->forceFill($attributes)->save();
            $audit->record($request->user()->id, 'admin.user_status_changed', 'user', $lockedUser->id, $before, ['status' => $data['status']], $request);
        });

        return response()->json(['message' => 'Account status updated.', 'user' => $this->userSummary($this->managedUser($user->id))]);
    }

    public function extendLandlordInactivityGrace(Request $request, int $landlordId, AuditLogger $audit)
    {
        $data = $request->validate(['days' => ['required', 'integer', 'between:1,90']]);
        $landlord = User::query()->where('role', 'landlord')->whereNull('deleted_at')->findOrFail($landlordId);

        DB::transaction(function () use ($landlord, $data, $request, $audit) {
            $locked = User::query()->whereKey($landlord->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'inactive_warning' || ! $locked->landlord_inactivity_deactivate_at) {
                throw ValidationException::withMessages(['days' => ['Only a landlord in the grace period can have it extended.']]);
            }
            $before = ['deactivate_at' => $locked->landlord_inactivity_deactivate_at];
            $newDate = CarbonImmutable::parse($locked->landlord_inactivity_deactivate_at, 'Asia/Manila')->addDays((int) $data['days']);
            $locked->forceFill(['landlord_inactivity_deactivate_at' => $newDate])->save();
            $audit->record($request->user()->id, 'admin.landlord_inactivity_grace_extended', 'user', $locked->id, $before, [
                'deactivate_at' => $newDate,
                'days_added' => (int) $data['days'],
            ], $request);
        });

        return response()->json(['message' => 'The landlord grace period was extended.']);
    }

    public function reactivateLandlordInactivity(Request $request, int $landlordId, AuditLogger $audit)
    {
        $landlord = User::query()->where('role', 'landlord')->whereNull('deleted_at')->findOrFail($landlordId);

        DB::transaction(function () use ($landlord, $request, $audit) {
            $locked = User::query()->whereKey($landlord->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'active' || ($locked->status === 'deactivated' && ! $locked->landlord_deactivated_for_inactivity)) {
                throw ValidationException::withMessages(['landlord' => ['This landlord is not in an inactivity warning or deactivation state.']]);
            }
            $before = [
                'status' => $locked->status,
                'deactivation_reason' => $locked->landlord_deactivated_for_inactivity ? 'inactivity' : null,
            ];
            $now = CarbonImmutable::now('Asia/Manila');
            $locked->forceFill([
                'status' => 'active',
                'last_activity_at' => $now,
                'landlord_inactivity_warning_at' => null,
                'landlord_inactivity_deactivate_at' => null,
                'landlord_inactivity_warning_sent_at' => null,
                'landlord_deactivated_for_inactivity' => false,
                'landlord_inactivity_recovered_at' => $now,
                'remember_token' => Str::random(60),
            ])->save();
            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $locked->id)->delete();
            }
            if (Schema::hasTable('landlord_recovery_tokens')) {
                DB::table('landlord_recovery_tokens')->where('user_id', $locked->id)->delete();
            }
            $audit->record($request->user()->id, 'admin.landlord_inactivity_reactivated', 'user', $locked->id, $before, [
                'status' => 'active',
            ], $request);
        });

        return response()->json(['message' => 'The landlord account was reactivated.']);
    }

    public function resetUserPassword(Request $request, int $userId, AuditLogger $audit)
    {
        $user = $this->managedUser($userId);
        $actorId = $request->user()->id;
        if ($user->id === $actorId) {
            throw ValidationException::withMessages(['user' => ['Use Profile > Change password to update your own password.']]);
        }

        $temporaryPassword = Str::password(20);
        $before = ['must_change_password' => (bool) $user->must_change_password];
        $user->forceFill([
            'password' => $temporaryPassword,
            'remember_token' => Str::random(60),
            'must_change_password' => true,
        ])->save();
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        $audit->record(
            $actorId,
            'admin.user_password_reset',
            'user',
            $user->id,
            $before,
            ['must_change_password' => true],
            $request
        );

        return response()->json([
            'message' => 'Temporary password generated. Share it securely; it will not be shown again.',
            'temporary_password' => $temporaryPassword,
            'must_change_password' => true,
        ]);
    }

    public function permissions()
    {
        return response()->json([
            'roles' => ['administrator', 'landlord', 'tenant'],
            'permissions' => $this->permissionRows(),
        ]);
    }

    public function updatePermissions(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*.permission_name' => ['required', 'string', 'distinct', Rule::exists('permission_catalog', 'permission_name')],
            'permissions.*.default_roles' => ['present', 'array'],
            'permissions.*.default_roles.*' => ['string', Rule::in(['administrator', 'landlord', 'tenant'])],
        ]);
        $incoming = collect($data['permissions'])->keyBy('permission_name');
        $catalog = DB::table('permission_catalog')->orderBy('permission_name')->get();
        if ($incoming->count() !== $catalog->count() || $catalog->contains(fn ($item) => ! $incoming->has($item->permission_name))) {
            throw ValidationException::withMessages(['permissions' => ['Submit the complete permission matrix.']]);
        }
        foreach ($incoming as $permission) {
            if (count(array_unique($permission['default_roles'])) !== count($permission['default_roles'])) {
                throw ValidationException::withMessages(['permissions' => ['A role can only be selected once for each feature.']]);
            }
        }

        foreach (['users.view', 'users.manage', 'permissions.manage'] as $critical) {
            if (! in_array('administrator', $incoming[$critical]['default_roles'], true)) {
                throw ValidationException::withMessages(['permissions' => ['Administrator access to User Management and User Privileges cannot be removed.']]);
            }
        }
        foreach (['payments.view.any', 'reports.system', 'payment.receipts.view'] as $restricted) {
            if (in_array('administrator', $incoming[$restricted]['default_roles'], true)) {
                throw ValidationException::withMessages(['permissions' => ['Administrator access to tenant financial records is not permitted.']]);
            }
        }

        $before = $this->permissionRows();
        DB::transaction(function () use ($incoming) {
            foreach ($incoming as $name => $permission) {
                DB::table('permission_catalog')->where('permission_name', $name)->update([
                    'default_roles' => json_encode(array_values($permission['default_roles'])),
                    'updated_at' => now(),
                ]);
            }
        });
        $after = $this->permissionRows();
        $audit->record($request->user()->id, 'admin.role_permissions_updated', 'permission_catalog', 'role-matrix', $before, $after, $request);

        return response()->json(['message' => 'Role permissions updated.', 'roles' => ['administrator', 'landlord', 'tenant'], 'permissions' => $after]);
    }

    public function dashboard()
    {
        $landlords = User::where('role', 'landlord')->whereNull('deleted_at');
        $activeLandlords = (clone $landlords)->where('status', 'active')->count();
        $inactiveLandlords = (clone $landlords)->whereIn('status', ['inactive', 'inactive_warning', 'deactivated'])->count();
        $tenants = User::where('role', 'tenant')->whereNull('deleted_at')->count();
        return response()->json(['metrics' => [
            'landlords' => (clone $landlords)->count(),
            'tenants' => $tenants,
            'active_landlords' => $activeLandlords,
            'inactive_landlords' => $inactiveLandlords,
        ], 'distribution' => ['tenants' => $tenants, 'active_landlords' => $activeLandlords, 'inactive_landlords' => $inactiveLandlords]]);
    }

    public function landlords(Request $request)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:active,inactive,inactive_warning,deactivated'], 'per_page' => ['nullable', 'integer', 'between:1,100']]);
        $term = trim($data['q'] ?? '');
        $counts = DB::table('rentals')->where('status', 'active')->whereNotNull('tenant_user_id')
            ->select('landlord_id')->selectRaw('COUNT(DISTINCT tenant_user_id) as active_tenant_count')->groupBy('landlord_id')->pluck('active_tenant_count', 'landlord_id');
        return User::query()->where('role', 'landlord')->with('landlordProfile:id,user_id,full_name,gender,contact_number')
            ->when($term !== '', fn ($query) => $query->whereRaw('LOWER(name) LIKE ?', [mb_strtolower($term, 'UTF-8').'%']) )
            ->whereNull('deleted_at')
            ->when(($data['status'] ?? null) === 'inactive', fn ($query) => $query->whereIn('status', ['inactive', 'inactive_warning', 'deactivated']))
            ->when(($data['status'] ?? null) === 'active', fn ($query) => $query->where('status', 'active'))
            ->latest()->paginate($data['per_page'] ?? 25)
            ->through(fn (User $user) => [
                'id' => $user->id, 'name' => $user->name, 'username' => $user->username, 'email' => $user->email,
                'status' => $user->status, 'created_at' => $user->created_at, 'last_login_at' => $user->last_login_at,
                'gender' => $user->landlordProfile?->gender,
                'role_label' => $user->landlordProfile?->gender === 'Female' ? 'Landlady' : 'Landlord',
                'contact_number' => $user->landlordProfile?->contact_number,
                'active_tenant_count' => (int) ($counts[$user->id] ?? 0),
            ]);
    }

    public function tenants(Request $request)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'between:1,100']]);
        $term = trim($data['q'] ?? '');
        return User::query()->where('role', 'tenant')->whereNull('deleted_at')->with('tenantProfile:id,user_id,full_name,contact_number')
            ->when($term !== '', fn ($query) => $query->whereRaw('LOWER(name) LIKE ?', [mb_strtolower($term, 'UTF-8').'%']))
            ->latest()->paginate($data['per_page'] ?? 25)
            ->through(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'username' => $user->username, 'email' => $user->email, 'status' => $user->status, 'contact_number' => $user->tenantProfile?->contact_number]);
    }

    public function tenantRegistrationRecord(Request $request, int $tenantId, AuditLogger $audit)
    {
        $tenant = User::query()->where('role', 'tenant')->whereNull('deleted_at')->with('tenantProfile')->findOrFail($tenantId);
        $audit->record($request->user()->id, 'admin.tenant_registration_viewed', 'tenant', $tenant->id, null, ['tenant_id' => $tenant->id], $request);

        return response()->json($this->tenantRegistrationPayload($tenant));
    }

    public function activities(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'user' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::in(['administrator', 'landlord', 'tenant'])],
            'action' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $userTerm = mb_strtolower(trim($data['user'] ?? ''), 'UTF-8');
        $searchTerm = mb_strtolower(trim($data['q'] ?? ''), 'UTF-8');

        return ActivityLog::query()
            ->select(['id', 'actor_user_id', 'action', 'record_type', 'record_id', 'created_at'])
            ->with('actor:id,name,username,email,role')
            ->when($data['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->when($data['role'] ?? null, fn ($query, $role) => $query->whereHas('actor', fn ($actor) => $actor->where('role', $role)))
            ->when($userTerm !== '', function ($query) use ($userTerm) {
                $query->whereHas('actor', function ($actor) use ($userTerm) {
                    if (ctype_digit($userTerm)) {
                        $actor->where('users.id', (int) $userTerm);
                    } else {
                        $like = '%'.$userTerm.'%';
                        $actor->whereRaw('LOWER(name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(username) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(email) LIKE ?', [$like]);
                    }
                });
            })
            ->when(($data['action'] ?? '') !== '', fn ($query) => $query->whereRaw('LOWER(action) LIKE ?', ['%'.mb_strtolower($data['action'], 'UTF-8').'%']))
            ->when($searchTerm !== '', function ($query) use ($searchTerm) {
                $like = '%'.$searchTerm.'%';
                $query->where(function ($search) use ($like) {
                    $search->whereRaw('LOWER(action) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(record_type) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(record_id) LIKE ?', [$like])
                        ->orWhereHas('actor', function ($actor) use ($like) {
                            $actor->whereRaw('LOWER(name) LIKE ?', [$like])
                                ->orWhereRaw('LOWER(username) LIKE ?', [$like]);
                        });
                });
            })
            ->latest('created_at')
            ->paginate($data['per_page'] ?? 50)
            ->through(fn (ActivityLog $log) => [
                'id' => $log->id,
                'actor' => $log->actor ? [
                    'id' => $log->actor->id,
                    'name' => $log->actor->name,
                    'username' => $log->actor->username,
                    'email' => $log->actor->email,
                    'role' => $log->actor->role,
                ] : null,
                'action' => $log->action,
                'record_type' => $log->record_type,
                'record_id' => $log->record_id,
                'created_at' => $log->created_at,
            ]);
    }

    private function managedUser(int $userId): User
    {
        return User::query()->whereNull('deleted_at')->findOrFail($userId);
    }

    private function userSummary(User $user): array
    {
        $contactNumber = match ($user->role) {
            'administrator' => $user->adminProfile?->contact_number,
            'landlord' => $user->landlordProfile?->contact_number,
            'tenant' => $user->tenantProfile?->contact_number,
            default => null,
        };
        $status = in_array($user->status, ['inactive', 'inactive_warning'], true) ? 'inactive' : $user->status;

        $summary = [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'contact_number' => $contactNumber,
            'role' => $user->role,
            'role_label' => $user->role === 'landlord' && $user->landlordProfile?->gender === 'Female' ? 'Landlady' : ucfirst($user->role),
            'status' => $status,
            'registered_at' => $user->created_at,
            'last_login_at' => $user->last_login_at,
        ];
        if ($user->role === 'landlord') {
            $warningAt = $user->landlord_inactivity_warning_at;
            $deactivateAt = $user->landlord_inactivity_deactivate_at;
            $summary['inactivity_warning_at'] = $warningAt;
            $summary['inactivity_deactivate_at'] = $deactivateAt;
            $summary['inactivity_days_until_deactivation'] = $deactivateAt
                ? max(0, CarbonImmutable::now('Asia/Manila')->startOfDay()->diffInDays(CarbonImmutable::parse($deactivateAt, 'Asia/Manila')->startOfDay(), false))
                : null;
            $summary['inactivity_status'] = $user->landlord_deactivated_for_inactivity
                ? 'deactivated'
                : ($user->landlord_inactivity_recovered_at && ! $warningAt
                    ? 'recovered'
                    : ($warningAt
                        ? (CarbonImmutable::now('Asia/Manila')->isSameDay($warningAt) ? 'warned' : 'grace_period')
                        : null));
        }
        if (isset($user->active_tenant_count)) {
            $summary['active_tenant_count'] = (int) $user->active_tenant_count;
        }

        return $summary;
    }

    private function permissionRows(): array
    {
        return DB::table('permission_catalog')
            ->orderBy('permission_name')
            ->get(['permission_name', 'description', 'default_roles'])
            ->map(fn ($permission) => [
                'permission_name' => $permission->permission_name,
                'description' => $permission->description,
                'default_roles' => is_array($permission->default_roles)
                    ? $permission->default_roles
                    : (json_decode($permission->default_roles ?? '[]', true) ?: []),
            ])->all();
    }

    private function tenantRegistrationPayload(User $tenant): array
    {
        $tenant->loadMissing('tenantProfile');
        $profile = $tenant->tenantProfile;
        $registrations = Rental::query()->where('tenant_user_id', $tenant->id)
            ->select([
                'id', 'landlord_id', 'room_id', 'tenant_full_name', 'tenant_gender', 'tenant_contact_number',
                'tenant_email', 'tenant_address', 'emergency_contact_name', 'emergency_contact_number',
                'status', 'planned_move_in_date', 'actual_move_in_date', 'planned_move_out_date',
                'actual_move_out_date', 'created_at',
            ])
            ->with(['landlord:id,name,username,email', 'room:id,room_number,room_type'])
            ->latest('created_at')
            ->get()
            ->map(fn (Rental $rental) => [
                'id' => $rental->id,
                'registration_details' => [
                    'full_name' => $rental->tenant_full_name,
                    'gender' => $rental->tenant_gender,
                    'contact_number' => $rental->tenant_contact_number,
                    'email' => $rental->tenant_email,
                    'address' => $rental->tenant_address,
                    'emergency_contact_name' => $rental->emergency_contact_name,
                    'emergency_contact_number' => $rental->emergency_contact_number,
                ],
                'landlord' => $rental->landlord ? [
                    'id' => $rental->landlord->id,
                    'name' => $rental->landlord->name,
                    'username' => $rental->landlord->username,
                    'email' => $rental->landlord->email,
                ] : null,
                'room' => $rental->room ? [
                    'number' => $rental->room->room_number,
                    'type' => $rental->room->room_type,
                ] : null,
                'status' => $rental->status,
                'planned_move_in_date' => $rental->planned_move_in_date,
                'actual_move_in_date' => $rental->actual_move_in_date,
                'planned_move_out_date' => $rental->planned_move_out_date,
                'actual_move_out_date' => $rental->actual_move_out_date,
            ]);

        return [
            'account' => [
                'id' => $tenant->id,
                'full_name' => $profile?->full_name ?: $tenant->name,
                'gender' => $profile?->gender,
                'contact_number' => $profile?->contact_number,
                'address' => $profile?->address,
                'emergency_contact_name' => $profile?->emergency_contact_name,
                'emergency_contact_number' => $profile?->emergency_contact_number,
                'email' => $tenant->email,
                'username' => $tenant->username,
                'status' => $tenant->status,
                'registration_date' => $tenant->created_at,
            ],
            'registrations' => $registrations,
        ];
    }
}

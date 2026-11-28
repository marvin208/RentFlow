<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LandlordProfile;
use App\Models\Lease;
use App\Models\Payment;
use App\Models\MoveInOutRecord;
use App\Models\Rental;
use App\Models\TenantInvitation;
use App\Models\TenantProfile;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RentFlowSystemDate;
use App\Notifications\RentFlowNotification;
use App\Services\LandlordInactivity;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ], ['identifier.required' => 'Please enter your username or email.', 'password.required' => 'Please enter your password.']);

        $identifier = trim($data['identifier']);
        $user = User::query()
            ->where(fn ($query) => $query->where('username', $identifier)->orWhereRaw('LOWER(email) = ?', [mb_strtolower($identifier)]))
            ->first();

        $canSignIn = $user && ($user->status === 'active' || ($user->role === 'landlord' && $user->status === 'inactive_warning')) && ! $user->deleted_at;
        if ($user && ! $user->deleted_at && $user->role === 'landlord' && $user->status === 'deactivated'
            && $user->landlord_deactivated_for_inactivity && Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'identifier' => ['This landlord account was deactivated due to inactivity. Use the reactivation link to restore access.'],
            ]);
        }
        if ($user && $canSignIn && ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => ['Incorrect password.']]);
        }
        if (! $user || ! $canSignIn) {
            throw ValidationException::withMessages(['identifier' => ['Incorrect username or password.']]);
        }

        Auth::guard('web')->login($user, $data['remember'] ?? false);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => CarbonImmutable::now('Asia/Manila')])->save();
        if ($user->role === 'landlord') {
            app(LandlordInactivity::class)->recordActivity($user, CarbonImmutable::now('Asia/Manila'));
        } else {
            $user->forceFill(['status' => 'active'])->save();
        }

        $redirect = $user->must_change_password ? '/change-password' : match ($user->role) {
            'administrator' => '/admin',
            'landlord' => '/landlord',
            'tenant' => '/tenant',
            default => null,
        };
        if (! $redirect) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            throw ValidationException::withMessages(['identifier' => ['This account role is not supported.']]);
        }

        $user->load(['landlordProfile', 'tenantProfile', 'adminProfile']);
        return response()->json(['user' => $this->userPayload($user), 'redirect' => $redirect]);
    }

    public function registerLandlord(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'gender' => ['required', 'in:Male,Female'],
            'contact_number' => ['required', 'string', 'regex:/^\d{11}$/'],
            'username' => ['required', 'string', 'max:255', 'unique:users,username'],
            'email' => ['required', 'email:rfc', 'regex:/^[^@\s]+@gmail\.com$/i', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', 'string', 'min:10', 'max:128'],
        ]);

        $user = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['full_name'], 'username' => $data['username'] ?? null,
                'email' => $data['email'] ?? null, 'password' => $data['password'],
                'role' => 'landlord', 'status' => 'active',
            ]);
            LandlordProfile::create([
                'user_id' => $user->id, 'full_name' => $data['full_name'],
                'gender' => $data['gender'], 'contact_number' => $data['contact_number'],
            ]);
            return $user;
        });

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $audit->record($user->id, 'account.landlord_registered', 'user', $user->id, null, ['role' => 'landlord'], $request);
        return response()->json(['user' => $this->userPayload($user), 'redirect' => '/landlord'], 201);
    }

    public function registerTenant(Request $request, AuditLogger $audit, RentFlowSystemDate $systemDate)
    {
        foreach (['full_name', 'address'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => preg_replace('/\s+/', ' ', trim($request->input($field)))]);
            }
        }
        if (is_string($request->input('contact_number'))) {
            $request->merge(['contact_number' => preg_replace('/\s+/', '', trim($request->input('contact_number')))]);
        }

        $data = $request->validate([
            'invitation_code' => ['required', 'string', 'size:5', 'regex:/^[A-Z0-9]{5}$/'],
            'full_name' => ['required', 'string', 'max:160'],
            'gender' => ['required', 'in:Male,Female'],
            'contact_number' => ['required', 'string', 'regex:/^\d{11}$/'],
            'address' => ['required', 'string', 'max:5000'],
            'emergency_contact_name' => ['required', 'string', 'max:160'],
            'emergency_contact_number' => ['required', 'string', 'regex:/^\d{11}$/'],
            'username' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'regex:/^[^@\s]+@gmail\.com$/i', 'max:255'],
            'password' => ['required', 'string', 'min:10', 'max:128'],
            'password_confirmation' => ['required', 'same:password'],
        ], [
            'invitation_code.required' => 'Please enter your invitation code.',
            'invitation_code.size' => 'Incorrect invitation code.',
            'invitation_code.regex' => 'Incorrect invitation code.',
            'full_name.required' => 'Please enter your full name.',
            'username.required' => 'Please enter a username.',
            'username.unique' => 'This username already exists.',
            'email.required' => 'Please enter a valid Gmail address.',
            'email.email' => 'Please enter a valid Gmail address.',
            'email.regex' => 'Please enter a valid Gmail address.',
            'email.unique' => 'This Gmail address is already registered.',
            'contact_number.required' => 'Please enter a valid contact number.',
            'contact_number.regex' => 'Please enter a valid contact number.',
            'password.required' => 'Please enter a password.',
            'password_confirmation.same' => 'Passwords do not match.',
            'emergency_contact_number.regex' => 'Please enter a valid contact number.',
        ]);

        $byUsername = ! empty($data['username']) ? User::where('username', $data['username'])->first() : null;
        $byEmail = ! empty($data['email']) ? User::where('email', $data['email'])->first() : null;
        if ($byUsername && $byEmail && $byUsername->id !== $byEmail->id) throw ValidationException::withMessages(['username' => ['This username already exists.']]);
        $existingTenant = $byUsername ?: $byEmail;
        if ($byUsername && ($byUsername->role !== 'tenant' || $byUsername->status !== 'deactivated' || $byUsername->deleted_at)) {
            throw ValidationException::withMessages(['username' => ['This username already exists.']]);
        }
        if ($byEmail && ($byEmail->id !== $byUsername?->id) && ($byEmail->role !== 'tenant' || $byEmail->status !== 'deactivated' || $byEmail->deleted_at)) {
            throw ValidationException::withMessages(['email' => ['This Gmail address is already registered.']]);
        }
        $unique = Validator::make($data, [
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')->ignore($existingTenant?->id)],
            'email' => ['required', 'email:rfc', 'regex:/^[^@\s]+@gmail\.com$/i', 'max:255', Rule::unique('users', 'email')->ignore($existingTenant?->id)],
        ], [
            'username.unique' => 'This username already exists.',
            'email.unique' => 'This Gmail address is already registered.',
            'email.email' => 'Please enter a valid Gmail address.',
            'email.regex' => 'Please enter a valid Gmail address.',
        ]);
        if ($unique->fails()) throw new ValidationException($unique);

        $user = DB::transaction(function () use ($data, $existingTenant, $audit, $request, $systemDate) {
            $invitation = TenantInvitation::query()->where('code_hash', hash('sha256', strtoupper($data['invitation_code'])))->lockForUpdate()->first();
            if (! $invitation || $invitation->used_at || $invitation->revoked_at) {
                throw ValidationException::withMessages(['invitation_code' => ['Incorrect invitation code.']]);
            }

            $rental = Rental::query()->whereKey($invitation->rental_id)->lockForUpdate()->firstOrFail();
            if ($rental->tenant_user_id || $rental->status !== 'invitation_pending') {
                throw ValidationException::withMessages(['invitation_code' => ['Incorrect invitation code.']]);
            }
            $room = $rental->room()->lockForUpdate()->firstOrFail();
            $capacity = $room->room_type === 'single' ? 1 : 2;
            $occupants = $rental->additionalOccupants()->count() + 1;
            if ($occupants > $capacity) {
                throw ValidationException::withMessages(['room_id' => ['The room does not have enough capacity for this rental.']]);
            }
            if ($rental->tenant_email && (! isset($data['email']) || strcasecmp($rental->tenant_email, $data['email']) !== 0)) {
                throw ValidationException::withMessages(['email' => ['Use the email address provided for this invitation.']]);
            }
            foreach (['full_name' => 'tenant_full_name', 'gender' => 'tenant_gender', 'contact_number' => 'tenant_contact_number', 'address' => 'tenant_address'] as $field => $rentalField) {
                $submitted = $field === 'contact_number'
                    ? preg_replace('/\s+/', '', trim($data[$field]))
                    : preg_replace('/\s+/', ' ', trim($data[$field]));
                $expected = $field === 'contact_number'
                    ? preg_replace('/\s+/', '', trim((string) $rental->{$rentalField}))
                    : preg_replace('/\s+/', ' ', trim((string) $rental->{$rentalField}));
                if (mb_strtolower($submitted) !== mb_strtolower($expected)) {
                    throw ValidationException::withMessages([$field => ['The information must match the tenant details on this invitation. Contact your landlord if it needs correction.']]);
                }
            }

            if ($existingTenant) {
                $user = User::whereKey($existingTenant->id)->lockForUpdate()->firstOrFail();
                if ($user->role !== 'tenant' || $user->status !== 'deactivated' || $user->rentalsAsTenant()->whereIn('status', ['invitation_pending', 'move_in_pending', 'active', 'move_out_pending'])->exists()) {
                    throw ValidationException::withMessages(['invitation_code' => ['This tenant account is not eligible to be connected to another rental.']]);
                }
                $user->update(['name' => $rental->tenant_full_name, 'username' => $data['username'] ?? null, 'email' => $data['email'] ?? null, 'password' => $data['password'], 'status' => 'active']);
            } else {
                $user = User::create([
                    'name' => $rental->tenant_full_name, 'username' => $data['username'] ?? null,
                    'email' => $data['email'] ?? null, 'password' => $data['password'],
                    'role' => 'tenant', 'status' => 'active',
                ]);
            }
            TenantProfile::updateOrCreate(['user_id' => $user->id], [
                'full_name' => $rental->tenant_full_name,
                'gender' => $rental->tenant_gender, 'contact_number' => $rental->tenant_contact_number,
                'address' => $rental->tenant_address, 'emergency_contact_name' => $data['emergency_contact_name'],
                'emergency_contact_number' => $data['emergency_contact_number'],
            ]);

            $rental->tenant_user_id = $user->id;
            $rental->status = 'move_in_pending';
            $rental->save();
            $invitation->used_at = now();
            $invitation->used_by = $user->id;
            $invitation->save();
            Payment::where('rental_id', $rental->id)->where('payment_type', 'initial_payment')->whereNull('payer_user_id')->update(['payer_user_id' => $user->id]);
            $payment = Payment::where('rental_id', $rental->id)->where('payment_type', 'initial_payment')->where('status', 'verified')->lockForUpdate()->first();
            $allocated = (float) $payment?->initialAllocations()->sum('amount');
            $depositReceived = (float) $rental->securityDeposit?->transactions()->where('transaction_type', 'received')->where('status', 'verified')->sum('amount');
            $depositReady = $rental->securityDeposit && $depositReceived >= (float) $rental->security_deposit_required;
            if ($payment && abs($allocated - (float) $payment->amount) < 0.005 && $depositReady && $room->status === 'available' && 1 + $rental->additionalOccupants()->count() <= $capacity) {
                $today = $systemDate->today()->toDateString();
                $rental->update(['status' => 'active', 'actual_move_in_date' => $today]);
                $room->update(['status' => 'occupied']);
                MoveInOutRecord::firstOrCreate(['rental_id' => $rental->id, 'event_type' => 'move_in'], [
                    'recorded_by' => $rental->landlord_id, 'event_date' => $today, 'inspection_details' => [],
                    'notes' => 'Move-in activated after the tenant completed registration and the initial payment was verified.',
                ]);
                $audit->record($rental->landlord_id, 'rental.move_in_auto_activated', 'rental', $rental->id, ['status' => 'invitation_pending'], ['status' => 'active', 'actual_move_in_date' => $today], $request);
            }
            return [$user, $rental->fresh()];
        });

        [$user, $rental] = $user;

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $rental->landlord?->notify(new RentFlowNotification('tenant.invited_registered', 'Tenant registration complete', $rental->status === 'active' ? $user->name.' registered and move-in is active.' : $user->name.' registered. Move-in still needs payment verification.', '/landlord/move-in-out'));
        $audit->record($user->id, 'account.tenant_registered', 'user', $user->id, null, ['role' => 'tenant', 'rental_id' => $rental->id], $request);
        return response()->json(['user' => $this->userPayload($user), 'redirect' => '/tenant'], 201);
    }

    public function validateInvitation(Request $request)
    {
        $data = $request->validate(['invitation_code' => ['required', 'string', 'size:5', 'regex:/^[A-Z0-9]{5}$/']], [
            'invitation_code.size' => 'Incorrect invitation code.',
            'invitation_code.regex' => 'Incorrect invitation code.',
        ]);
        $invitation = TenantInvitation::where('code_hash', hash('sha256', strtoupper($data['invitation_code'])))->with('rental')->first();
        if (! $invitation || $invitation->used_at || $invitation->revoked_at || ! $invitation->rental || $invitation->rental->status !== 'invitation_pending' || ! $invitation->rental->landlord) {
            throw ValidationException::withMessages(['invitation_code' => ['Incorrect invitation code.']]);
        }
        return response()->json(['valid' => true, 'message' => 'Correct invitation code.']);
    }

    public function me(Request $request)
    {
        return response()->json(['user' => $this->userPayload($request->user())]);
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->json(['message' => 'Logged out.']);
    }

    private function userPayload(User $user): array
    {
        $profile = match ($user->role) {
            'landlord' => $user->landlordProfile,
            'tenant' => $user->tenantProfile,
            default => $user->adminProfile,
        };
        return ['id' => $user->id, 'name' => $user->name, 'username' => $user->username, 'email' => $user->email, 'role' => $user->role, 'status' => $user->status, 'must_change_password' => (bool) $user->must_change_password, 'gender' => $profile?->gender, 'role_label' => $user->role === 'landlord' && $profile?->gender === 'Female' ? 'Landlady' : ucfirst($user->role), 'profile' => $profile];
    }
}

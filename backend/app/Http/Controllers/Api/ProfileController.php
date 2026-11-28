<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function show(Request $request)
    {
        return response()->json(['user' => $request->user()->load(['landlordProfile', 'tenantProfile'])]);
    }

    public function update(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')->ignore($user->id)],
            'email' => ['required', 'email:rfc', 'regex:/^[^@\s]+@gmail\.com$/i', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'gender' => ['required', Rule::in(['Male', 'Female'])],
            'contact_number' => ['required', 'string', 'regex:/^\d{11}$/'],
            'address' => [$user->role === 'tenant' ? 'required' : 'nullable', 'string', 'max:5000'],
            'emergency_contact_name' => [$user->role === 'tenant' ? 'required' : 'nullable', 'string', 'max:160'],
            'emergency_contact_number' => [$user->role === 'tenant' ? 'required' : 'nullable', 'string', 'regex:/^\d{11}$/'],
        ]);
        DB::transaction(function () use ($user, $data) {
            $user->update(['name' => $data['full_name'], 'username' => $data['username'] ?? null, 'email' => $data['email'] ?? null]);
            if ($user->role === 'landlord') {
                $user->landlordProfile()->updateOrCreate(['user_id' => $user->id], ['full_name' => $data['full_name'], 'gender' => $data['gender'], 'contact_number' => $data['contact_number']]);
            } elseif ($user->role === 'tenant') {
                $user->tenantProfile()->updateOrCreate(['user_id' => $user->id], ['full_name' => $data['full_name'], 'gender' => $data['gender'], 'contact_number' => $data['contact_number'], 'address' => $data['address'], 'emergency_contact_name' => $data['emergency_contact_name'], 'emergency_contact_number' => $data['emergency_contact_number']]);
            } else {
                throw ValidationException::withMessages(['role' => ['Administrator profile changes require the restricted account administration process.']]);
            }
        });
        return response()->json(['message' => 'Profile updated.', 'user' => $user->fresh(['landlordProfile', 'tenantProfile'])]);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:10', 'max:128', 'confirmed', 'different:current_password'],
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['The current password is incorrect.']]);
        }

        $user->forceFill([
            'password' => $data['password'],
            'remember_token' => Str::random(60),
            'must_change_password' => false,
        ])->save();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Password changed. Please sign in again.']);
    }
}

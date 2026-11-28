<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\PasswordResetLink;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends Controller
{
    private const GENERIC_MESSAGE = 'If an active account matches that information, a password reset link will be sent.';

    public function forgot(Request $request)
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
        ]);
        $identifier = trim($data['identifier']);
        $user = User::query()
            ->where(fn ($query) => $query->where('username', $identifier)->orWhereRaw('LOWER(email) = ?', [mb_strtolower($identifier)]))
            ->first();

        $rateKey = 'password-reset:account:'.hash('sha256', mb_strtolower($user?->email ?? $identifier));
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            abort(429, 'Too many password reset requests. Please try again later.');
        }
        RateLimiter::hit($rateKey, 60);

        if ($user && $this->canReset($user)) {
            $token = Str::random(64);
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                ['token' => Hash::make($token), 'created_at' => now()]
            );
            $resetUrl = rtrim(config('app.frontend_url'), '/').'/reset-password?'.http_build_query([
                'token' => $token,
                'email' => $user->email,
            ], '', '&', PHP_QUERY_RFC3986);
            Mail::to($user->email)->send(new PasswordResetLink($resetUrl, $user->name));
        }

        return response()->json(['message' => self::GENERIC_MESSAGE]);
    }

    public function reset(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', 'string', 'min:10', 'max:128'],
        ]);

        DB::transaction(function () use ($data, $request, $audit) {
            $reset = DB::table('password_reset_tokens')->where('email', $data['email'])->lockForUpdate()->first();
            $user = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($data['email'])])->lockForUpdate()->first();
            $expired = ! $reset || Carbon::parse($reset->created_at)->lt(now()->subMinutes(config('auth.passwords.users.expire', 60)));
            if (! $reset || ! $user || ! $this->canReset($user) || $expired || ! Hash::check($data['token'], $reset->token)) {
                throw ValidationException::withMessages([
                    'token' => ['This password reset link is invalid or has expired. Request a new one.'],
                ]);
            }

            $user->forceFill([
                'password' => $data['password'],
                'remember_token' => Str::random(60),
                'must_change_password' => false,
            ])->save();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)->delete();
            }
            $audit->record(null, 'account.password_reset', 'user', $user->id, null, ['role' => $user->role], $request);
        });

        return response()->json(['message' => 'Password reset successfully.']);
    }

    private function canReset(User $user): bool
    {
        return ! $user->deleted_at && ($user->status === 'active' || ($user->role === 'landlord' && $user->status === 'inactive_warning'));
    }
}

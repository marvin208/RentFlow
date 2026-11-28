<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\LandlordReactivationLink;
use App\Models\User;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LandlordInactivityRecoveryController extends Controller
{
    private const GENERIC_MESSAGE = 'If an eligible account matches that information, a reactivation link will be sent.';
    private const EXPIRES_IN_HOURS = 24;

    public function requestRecovery(Request $request)
    {
        $data = $request->validate(['identifier' => ['required', 'string', 'max:255']]);
        $identifier = trim($data['identifier']);
        $user = User::query()
            ->where(fn ($query) => $query
                ->where('username', $identifier)
                ->orWhereRaw('LOWER(email) = ?', [mb_strtolower($identifier)]))
            ->first();

        $accountKey = 'landlord-recovery:account:'.hash('sha256', mb_strtolower($user?->email ?? $identifier));
        $ipKey = 'landlord-recovery:ip:'.hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($accountKey, 5) || RateLimiter::tooManyAttempts($ipKey, 10)) {
            abort(429, 'Too many reactivation requests. Please try again later.');
        }
        RateLimiter::hit($accountKey, 3600);
        RateLimiter::hit($ipKey, 3600);

        if ($user && $user->role === 'landlord' && $user->status === 'deactivated'
            && $user->landlord_deactivated_for_inactivity && ! $user->deleted_at) {
            $token = Str::random(64);
            DB::table('landlord_recovery_tokens')->updateOrInsert(
                ['user_id' => $user->id],
                [
                    'token_hash' => Hash::make($token),
                    'expires_at' => now()->addHours(self::EXPIRES_IN_HOURS),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
            $reactivationUrl = rtrim(config('app.frontend_url'), '/').'/reactivate-account?'.http_build_query([
                'token' => $token,
                'email' => $user->email,
            ], '', '&', PHP_QUERY_RFC3986);
            Mail::to($user->email)->send(new LandlordReactivationLink(
                $user->name,
                $reactivationUrl,
                self::EXPIRES_IN_HOURS
            ));
        }

        return response()->json(['message' => self::GENERIC_MESSAGE]);
    }

    public function recover(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($data, $request, $audit) {
            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [mb_strtolower($data['email'])])
                ->lockForUpdate()
                ->first();
            $recovery = $user
                ? DB::table('landlord_recovery_tokens')->where('user_id', $user->id)->lockForUpdate()->first()
                : null;

            if (! $user || $user->role !== 'landlord' || $user->status !== 'deactivated'
                || ! $user->landlord_deactivated_for_inactivity || $user->deleted_at
                || ! $recovery || CarbonImmutable::parse($recovery->expires_at)->lessThanOrEqualTo(CarbonImmutable::now())
                || ! Hash::check($data['token'], $recovery->token_hash)) {
                throw ValidationException::withMessages([
                    'token' => ['This reactivation link is invalid, expired, or no longer available. Request a new one.'],
                ]);
            }

            $user->forceFill([
                'status' => 'active',
                'last_activity_at' => CarbonImmutable::now('Asia/Manila'),
                'landlord_inactivity_warning_at' => null,
                'landlord_inactivity_deactivate_at' => null,
                'landlord_inactivity_warning_sent_at' => null,
                'landlord_deactivated_for_inactivity' => false,
                'landlord_inactivity_recovered_at' => CarbonImmutable::now('Asia/Manila'),
                'remember_token' => Str::random(60),
            ])->save();
            DB::table('landlord_recovery_tokens')->where('user_id', $user->id)->delete();
            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', $user->getMorphClass())
                    ->where('tokenable_id', $user->id)
                    ->delete();
            }
            $audit->record($user->id, 'landlord.inactivity_recovered', 'user', $user->id, [
                'status' => 'deactivated',
                'deactivation_reason' => 'inactivity',
            ], ['status' => 'active'], $request);
        });

        return response()->json(['message' => 'Your account has been reactivated. You can now sign in.']);
    }
}

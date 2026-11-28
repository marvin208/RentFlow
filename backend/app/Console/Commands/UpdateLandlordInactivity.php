<?php

namespace App\Console\Commands;

use App\Mail\LandlordInactivityWarning;
use App\Models\User;
use App\Notifications\RentFlowNotification;
use App\Services\LandlordInactivity;
use App\Services\RentFlowSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class UpdateLandlordInactivity extends Command
{
    protected $signature = 'rentflow:landlords:update-inactivity';
    protected $description = 'Update landlord inactivity warnings and account status.';

    public function handle(LandlordInactivity $inactivity, RentFlowSettings $settings, \App\Services\AuditLogger $audit): int
    {
        $asOf = CarbonImmutable::now('Asia/Manila');
        $updated = 0;
        User::query()->where('role', 'landlord')->whereNull('deleted_at')->chunkById(100, function ($users) use ($inactivity, $settings, $asOf, $audit, &$updated) {
            foreach ($users as $user) {
                DB::transaction(function () use ($user, $inactivity, $settings, $asOf, $audit, &$updated) {
                    $locked = User::whereKey($user->id)->lockForUpdate()->first();
                    if (! $locked || $locked->deleted_at || $locked->status === 'deactivated') {
                        return;
                    }

                    $evaluation = $inactivity->evaluate($locked, $asOf);
                    $isWarning = $locked->status === 'inactive_warning';
                    $activityAt = $locked->last_activity_at ?: $locked->last_login_at;
                    if ($isWarning && $activityAt && $locked->landlord_inactivity_warning_at
                        && CarbonImmutable::parse($activityAt, 'Asia/Manila')->gt($locked->landlord_inactivity_warning_at)) {
                        $inactivity->recordActivity($locked, CarbonImmutable::parse($activityAt, 'Asia/Manila'));
                        $updated++;
                        return;
                    }

                    if (! $isWarning && $evaluation['status'] !== 'active') {
                        $warningAt = $asOf->startOfDay();
                        $deactivateAt = $warningAt->addDays((int) $settings->get('landlord_inactivity_grace_days'));
                        $locked->forceFill([
                            'status' => 'inactive_warning',
                            'landlord_inactivity_warning_at' => $warningAt,
                            'landlord_inactivity_deactivate_at' => $deactivateAt,
                            'landlord_inactivity_warning_sent_at' => null,
                            'landlord_deactivated_for_inactivity' => false,
                            'landlord_inactivity_recovered_at' => null,
                        ])->save();
                        $isWarning = true;
                        $updated++;
                    } elseif ($isWarning && (! $locked->landlord_inactivity_warning_at || ! $locked->landlord_inactivity_deactivate_at)) {
                        $warningAt = $locked->landlord_inactivity_warning_at
                            ? CarbonImmutable::parse($locked->landlord_inactivity_warning_at, 'Asia/Manila')
                            : $asOf->startOfDay();
                        $locked->forceFill([
                            'landlord_inactivity_warning_at' => $warningAt,
                            'landlord_inactivity_deactivate_at' => $warningAt->addDays((int) $settings->get('landlord_inactivity_grace_days')),
                        ])->save();
                        $updated++;
                    }

                    if (! $isWarning) {
                        return;
                    }

                    if (! $locked->landlord_inactivity_warning_sent_at) {
                        $warningAt = CarbonImmutable::parse($locked->landlord_inactivity_warning_at, 'Asia/Manila');
                        $deactivateAt = CarbonImmutable::parse($locked->landlord_inactivity_deactivate_at, 'Asia/Manila');
                        $locked->forceFill(['landlord_inactivity_warning_sent_at' => $asOf])->save();
                        $locked->notify(new RentFlowNotification(
                            'account.inactivity_warning',
                            'Your account needs attention',
                            'Sign in or use RentFlow by '.$deactivateAt->format('m/d/Y').' to keep your landlord account active.',
                            '/login',
                            'landlord-inactivity-warning-'.$locked->id.'-'.$warningAt->format('Ymd')
                        ));
                        Mail::to($locked->email)->send(new LandlordInactivityWarning(
                            $locked->name,
                            $warningAt->format('m/d/Y'),
                            $deactivateAt->format('m/d/Y')
                        ));
                    }

                    $deactivateAt = CarbonImmutable::parse($locked->landlord_inactivity_deactivate_at, 'Asia/Manila');
                    if ($asOf->greaterThanOrEqualTo($deactivateAt) && (bool) $settings->get('landlord_inactivity_deactivation_enabled')) {
                        $before = ['status' => $locked->status, 'deactivation_at' => $locked->landlord_inactivity_deactivate_at];
                        $locked->forceFill([
                            'status' => 'deactivated',
                            'landlord_deactivated_for_inactivity' => true,
                            'remember_token' => Str::random(60),
                        ])->save();
                        if (Schema::hasTable('sessions')) {
                            DB::table('sessions')->where('user_id', $locked->id)->delete();
                        }
                        if (Schema::hasTable('personal_access_tokens')) {
                            DB::table('personal_access_tokens')
                                ->where('tokenable_type', $locked->getMorphClass())
                                ->where('tokenable_id', $locked->id)
                                ->delete();
                        }
                        $audit->record(null, 'landlord.inactivity_deactivated', 'user', $locked->id, $before, [
                            'status' => 'deactivated',
                            'deactivation_reason' => 'inactivity',
                        ]);
                        $updated++;
                    }
                });
            }
        });
        $this->info("Updated {$updated} landlord account status(es).");
        return self::SUCCESS;
    }
}

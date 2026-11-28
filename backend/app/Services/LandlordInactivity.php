<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;

class LandlordInactivity
{
    public function __construct(private readonly RentFlowSettings $settings)
    {
    }

    public function evaluate(User $user, CarbonImmutable $asOf): array
    {
        $reference = CarbonImmutable::parse($user->last_activity_at ?: $user->last_login_at ?: $user->created_at, 'Asia/Manila')->startOfDay();
        $warningAt = $reference->addYearsNoOverflow((int) $this->settings->get('landlord_inactivity_warning_years'));
        $deactivateAt = $warningAt->addDays((int) $this->settings->get('landlord_inactivity_grace_days'));
        $status = $asOf->startOfDay()->lt($warningAt)
            ? 'active'
            : ($asOf->startOfDay()->lt($deactivateAt) ? 'inactive_warning' : 'deactivated');

        return [
            'reference_at' => $reference,
            'warning_at' => $warningAt,
            'deactivate_at' => $deactivateAt,
            'inactivity_days' => max(0, $reference->diffInDays($asOf->startOfDay(), false)),
            'grace_days_remaining' => $status === 'inactive_warning' ? max(0, $asOf->startOfDay()->diffInDays($deactivateAt, false)) : 0,
            'status' => $status,
        ];
    }

    public function recordActivity(User $user, CarbonImmutable $at): void
    {
        $wasInactivityWarning = $user->status === 'inactive_warning' || $user->landlord_inactivity_warning_at !== null;
        $wasInactivityDeactivated = (bool) $user->landlord_deactivated_for_inactivity;
        $clearWarning = $wasInactivityWarning || $wasInactivityDeactivated;

        $user->forceFill([
            'last_activity_at' => $at,
            'status' => $clearWarning ? 'active' : $user->status,
            'landlord_inactivity_warning_at' => $clearWarning ? null : $user->landlord_inactivity_warning_at,
            'landlord_inactivity_deactivate_at' => $clearWarning ? null : $user->landlord_inactivity_deactivate_at,
            'landlord_inactivity_warning_sent_at' => $clearWarning ? null : $user->landlord_inactivity_warning_sent_at,
            'landlord_deactivated_for_inactivity' => $clearWarning ? false : $wasInactivityDeactivated,
            'landlord_inactivity_recovered_at' => $clearWarning ? $at : $user->landlord_inactivity_recovered_at,
        ])->save();
    }
}

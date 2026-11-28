<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\RentFlowSettings;
use App\Services\RentFlowSystemDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class AdminSystemSettingsController extends Controller
{
    public function show(RentFlowSettings $settings, RentFlowSystemDate $systemDate)
    {
        return response()->json([
            'settings' => $settings->all(),
            'system_date' => $systemDate->today()->toDateString(),
        ]);
    }

    public function update(Request $request, RentFlowSettings $settings, AuditLogger $audit)
    {
        $data = $request->validate([
            'settings' => ['required', 'array:system_name,support_email,default_rent_due_day,reminder_lead_days,landlord_inactivity_warning_years,landlord_inactivity_grace_days,landlord_inactivity_deactivation_enabled'],
            'settings.system_name' => ['required', 'string', 'min:2', 'max:120'],
            'settings.support_email' => ['present', 'nullable', 'email', 'max:255'],
            'settings.default_rent_due_day' => ['required', 'integer', 'between:1,28'],
            'settings.reminder_lead_days' => ['required', 'integer', 'between:0,30'],
            'settings.landlord_inactivity_warning_years' => ['required', 'integer', 'between:1,10'],
            'settings.landlord_inactivity_grace_days' => ['required', 'integer', 'between:7,90'],
            'settings.landlord_inactivity_deactivation_enabled' => ['required', 'boolean'],
        ]);

        $before = $settings->all();
        $after = $data['settings'];
        foreach ([
            'default_rent_due_day',
            'reminder_lead_days',
            'landlord_inactivity_warning_years',
            'landlord_inactivity_grace_days',
        ] as $key) {
            $after[$key] = (int) $after[$key];
        }
        $after['landlord_inactivity_deactivation_enabled'] = (bool) $after['landlord_inactivity_deactivation_enabled'];
        $actor = $request->user();
        DB::transaction(function () use ($settings, $after, $actor, $audit, $request, $before) {
            $settings->save($after, $actor->id);
            if ($before !== $after) {
                $audit->record($actor->id, 'admin.settings_updated', 'system_settings', 'general', $before, [
                    ...$after,
                    'actor' => [
                        'name' => $actor->name,
                        'username' => $actor->username,
                        'email' => $actor->email,
                        'role' => $actor->role,
                    ],
                ], $request);
            }
        });

        return response()->json(['settings' => $settings->all()]);
    }

    public function resetSystemDate(Request $request, RentFlowSystemDate $systemDate, AuditLogger $audit)
    {
        $actor = $request->user();
        $before = $systemDate->today()->toDateString();
        $date = CarbonImmutable::now('Asia/Manila')->toDateString();

        DB::transaction(function () use ($systemDate, $date, $actor, $audit, $request, $before) {
            $systemDate->save($date, $actor->id);
            abort_unless(Artisan::call('rentflow:schedule:run', ['--date' => $date]) === 0, 500, 'The system date could not be reset because reminder synchronization failed.');
            $audit->record($actor->id, 'admin.settings.system_date_reset', 'system_settings', RentFlowSystemDate::SETTING_KEY, [
                'system_date' => $before,
            ], [
                'system_date' => $date,
                'actor' => [
                    'name' => $actor->name,
                    'username' => $actor->username,
                    'email' => $actor->email,
                    'role' => $actor->role,
                ],
            ], $request);
        });

        return response()->json([
            'system_date' => $date,
            'message' => 'The system date has been reset to today and reminders synchronized.',
        ]);
    }
}

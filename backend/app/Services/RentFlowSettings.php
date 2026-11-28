<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class RentFlowSettings
{
    public function defaults(): array
    {
        return [
            'system_name' => 'RentFlow',
            'support_email' => '',
            'default_rent_due_day' => 1,
            'reminder_lead_days' => 1,
            'landlord_inactivity_warning_years' => 1,
            'landlord_inactivity_grace_days' => 30,
            'landlord_inactivity_deactivation_enabled' => (bool) config('app.landlord_inactivity_deactivation_enabled', false),
        ];
    }

    public function all(): array
    {
        $values = $this->defaults();
        foreach (DB::table('system_settings')->get(['setting_key', 'value']) as $row) {
            if (array_key_exists($row->setting_key, $values)) {
                $values[$row->setting_key] = json_decode((string) $row->value, true);
            }
        }

        return $values;
    }

    public function get(string $key): mixed
    {
        $row = DB::table('system_settings')->where('setting_key', $key)->first(['value']);
        if ($row) {
            return json_decode((string) $row->value, true);
        }

        return $this->defaults()[$key] ?? null;
    }

    public function hasStored(string $key): bool
    {
        return DB::table('system_settings')->where('setting_key', $key)->exists();
    }

    public function save(array $values, ?int $updatedBy): void
    {
        $now = now();
        foreach ($values as $key => $value) {
            $existing = DB::table('system_settings')->where('setting_key', $key)->exists();
            $attributes = [
                'value' => json_encode($value, JSON_THROW_ON_ERROR),
                'updated_by' => $updatedBy,
                'updated_at' => $now,
            ];
            if ($existing) {
                DB::table('system_settings')->where('setting_key', $key)->update($attributes);
            } else {
                DB::table('system_settings')->insert($attributes + [
                    'setting_key' => $key,
                    'created_at' => $now,
                ]);
            }
        }
    }
}

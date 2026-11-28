<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class RentFlowSystemDate
{
    public const SETTING_KEY = 'rentflow_system_date';
    private const TIMEZONE = 'Asia/Manila';

    public function today(): CarbonImmutable
    {
        $stored = DB::table('system_settings')->where('setting_key', self::SETTING_KEY)->value('value');
        $date = is_string($stored) ? json_decode($stored, true) : null;
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            try {
                return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE)->startOfDay();
            } catch (\Throwable) {
                // A malformed saved value falls back safely to the Manila calendar date.
            }
        }

        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    public function save(string $date, ?int $updatedBy): void
    {
        $settings = DB::table('system_settings');
        $existing = $settings->where('setting_key', self::SETTING_KEY)->first();
        $values = ['value' => json_encode($date), 'updated_by' => $updatedBy, 'updated_at' => now()];
        if ($existing) $settings->where('setting_key', self::SETTING_KEY)->update($values);
        else $settings->insert($values + ['setting_key' => self::SETTING_KEY, 'created_at' => now()]);
    }
}

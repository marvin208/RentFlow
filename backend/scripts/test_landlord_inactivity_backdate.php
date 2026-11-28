<?php

use App\Models\User;
use App\Services\RentFlowSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const TEST_USER_ID = 16;
const TEST_USERNAME = 'test_landlord';

function stopSafely(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

if (($argv[1] ?? '') !== (string) TEST_USER_ID) {
    stopSafely('Refusing to run: the only permitted user id is 16.');
}

$days = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
if ($days === false || $days < 366) {
    stopSafely('Usage: php scripts\\test_landlord_inactivity_backdate.php 16 <days>=366');
}

$connection = DB::connection();
if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== 'rentflow_db') {
    stopSafely('Refusing to run: the active database must be MySQL rentflow_db.');
}
if (! app()->environment('local')) {
    stopSafely('Refusing to run: APP_ENV must be local.');
}

$user = User::query()->find(TEST_USER_ID);
if (! $user || $user->username !== TEST_USERNAME || $user->role !== 'landlord') {
    stopSafely('Refusing to run: user 16 is not the expected test_landlord account.');
}
if ($user->status !== 'active' || $user->landlord_deactivated_for_inactivity
    || $user->landlord_inactivity_warning_at || $user->landlord_inactivity_deactivate_at
    || $user->landlord_inactivity_warning_sent_at) {
    stopSafely('Refusing to run: test_landlord must be active with no current inactivity warning.');
}

$warningYears = (int) app(RentFlowSettings::class)->get('landlord_inactivity_warning_years');
if ($days < ($warningYears * 366)) {
    stopSafely("Refusing to run: use at least {$warningYears} × 366 days for the configured warning period.");
}

$backupFile = storage_path('app/test_landlord_inactivity_16_original.json');
if (is_file($backupFile)) {
    $snapshot = json_decode((string) file_get_contents($backupFile), true, 512, JSON_THROW_ON_ERROR);
    if (($snapshot['id'] ?? null) !== TEST_USER_ID || ($snapshot['username'] ?? null) !== TEST_USERNAME) {
        stopSafely('Refusing to run: the existing backup does not match test_landlord (id 16).');
    }
} else {
    $snapshot = [
        'id' => TEST_USER_ID,
        'username' => TEST_USERNAME,
        'status' => $user->status,
        'last_login_at' => $user->last_login_at?->toDateTimeString(),
        'last_activity_at' => $user->last_activity_at?->toDateTimeString(),
        'landlord_inactivity_warning_at' => $user->landlord_inactivity_warning_at?->toDateTimeString(),
        'landlord_inactivity_deactivate_at' => $user->landlord_inactivity_deactivate_at?->toDateTimeString(),
        'landlord_inactivity_warning_sent_at' => $user->landlord_inactivity_warning_sent_at?->toDateTimeString(),
        'landlord_deactivated_for_inactivity' => (bool) $user->landlord_deactivated_for_inactivity,
        'landlord_inactivity_recovered_at' => $user->landlord_inactivity_recovered_at?->toDateTimeString(),
    ];
    if (file_put_contents($backupFile, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
        stopSafely('Could not write the private test_landlord backup file.');
    }
}

$before = [
    'id' => $user->id,
    'username' => $user->username,
    'last_login_at' => $user->last_login_at?->toDateTimeString(),
    'last_activity_at' => $user->last_activity_at?->toDateTimeString(),
];
$backdatedAt = CarbonImmutable::now('Asia/Manila')->subDays($days);
$user->forceFill([
    'last_login_at' => $backdatedAt,
    'last_activity_at' => $backdatedAt,
])->save();
$user->refresh();
$after = [
    'id' => $user->id,
    'username' => $user->username,
    'last_login_at' => $user->last_login_at?->toDateTimeString(),
    'last_activity_at' => $user->last_activity_at?->toDateTimeString(),
];

fwrite(STDOUT, "Saved original test_landlord fields to: {$backupFile}".PHP_EOL);
fwrite(STDOUT, 'Before: '.json_encode($before, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
fwrite(STDOUT, 'After: '.json_encode($after, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);

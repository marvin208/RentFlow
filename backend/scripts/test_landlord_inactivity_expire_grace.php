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

$connection = DB::connection();
if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== 'rentflow_db') {
    stopSafely('Refusing to run: the active database must be MySQL rentflow_db.');
}
if (! app()->environment('local')) {
    stopSafely('Refusing to run: APP_ENV must be local.');
}

$backupFile = storage_path('app/test_landlord_inactivity_16_original.json');
$snapshot = is_file($backupFile)
    ? json_decode((string) file_get_contents($backupFile), true, 512, JSON_THROW_ON_ERROR)
    : null;
if (($snapshot['id'] ?? null) !== TEST_USER_ID || ($snapshot['username'] ?? null) !== TEST_USERNAME) {
    stopSafely('Refusing to run: the private test_landlord backup is missing or does not match id 16.');
}

$user = User::query()->find(TEST_USER_ID);
if (! $user || $user->username !== TEST_USERNAME || $user->role !== 'landlord') {
    stopSafely('Refusing to run: user 16 is not the expected test_landlord account.');
}
if ($user->status !== 'inactive_warning' || ! $user->landlord_inactivity_warning_at
    || ! $user->landlord_inactivity_deactivate_at || ! $user->landlord_inactivity_warning_sent_at
    || $user->landlord_deactivated_for_inactivity) {
    stopSafely('Refusing to run: test_landlord must have an active, already-sent inactivity warning.');
}

$graceDays = (int) app(RentFlowSettings::class)->get('landlord_inactivity_grace_days');
if ($graceDays < 7 || $graceDays > 90) {
    stopSafely('Refusing to run: the saved grace period must be between 7 and 90 days.');
}

$before = [
    'status' => $user->status,
    'warning_at' => $user->landlord_inactivity_warning_at->toDateTimeString(),
    'deactivate_at' => $user->landlord_inactivity_deactivate_at->toDateTimeString(),
    'warning_sent_at' => $user->landlord_inactivity_warning_sent_at->toDateTimeString(),
];
$warningAt = CarbonImmutable::now('Asia/Manila')->startOfDay()->subDays($graceDays + 1);
$deactivateAt = $warningAt->addDays($graceDays);
$user->forceFill([
    'landlord_inactivity_warning_at' => $warningAt,
    'landlord_inactivity_deactivate_at' => $deactivateAt,
])->save();
$user->refresh();
$after = [
    'status' => $user->status,
    'warning_at' => $user->landlord_inactivity_warning_at->toDateTimeString(),
    'deactivate_at' => $user->landlord_inactivity_deactivate_at->toDateTimeString(),
    'warning_sent_at' => $user->landlord_inactivity_warning_sent_at->toDateTimeString(),
];

fwrite(STDOUT, 'Grace period configured: '.$graceDays.' days'.PHP_EOL);
fwrite(STDOUT, 'Before: '.json_encode($before, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
fwrite(STDOUT, 'After: '.json_encode($after, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);

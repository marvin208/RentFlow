<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
if (! is_file($backupFile)) {
    stopSafely('Refusing to run: the private original-values backup is missing.');
}
$snapshot = json_decode((string) file_get_contents($backupFile), true, 512, JSON_THROW_ON_ERROR);
if (($snapshot['id'] ?? null) !== TEST_USER_ID || ($snapshot['username'] ?? null) !== TEST_USERNAME
    || ($snapshot['status'] ?? null) !== 'active') {
    stopSafely('Refusing to run: the backup does not match the original active test_landlord account.');
}

$user = User::query()->find(TEST_USER_ID);
if (! $user || $user->username !== TEST_USERNAME || $user->role !== 'landlord') {
    stopSafely('Refusing to run: user 16 is not the expected test_landlord account.');
}
$before = [
    'status' => $user->status,
    'last_login_at' => $user->last_login_at?->toDateTimeString(),
    'last_activity_at' => $user->last_activity_at?->toDateTimeString(),
    'inactivity_deactivated' => (bool) $user->landlord_deactivated_for_inactivity,
];

$user->forceFill([
    'status' => $snapshot['status'],
    'last_login_at' => $snapshot['last_login_at'],
    'last_activity_at' => $snapshot['last_activity_at'],
    'landlord_inactivity_warning_at' => $snapshot['landlord_inactivity_warning_at'],
    'landlord_inactivity_deactivate_at' => $snapshot['landlord_inactivity_deactivate_at'],
    'landlord_inactivity_warning_sent_at' => $snapshot['landlord_inactivity_warning_sent_at'],
    'landlord_deactivated_for_inactivity' => $snapshot['landlord_deactivated_for_inactivity'],
    'landlord_inactivity_recovered_at' => $snapshot['landlord_inactivity_recovered_at'],
])->save();

if (Schema::hasTable('landlord_recovery_tokens')) {
    DB::table('landlord_recovery_tokens')->where('user_id', TEST_USER_ID)->delete();
}
$user->refresh();
$after = [
    'status' => $user->status,
    'last_login_at' => $user->last_login_at?->toDateTimeString(),
    'last_activity_at' => $user->last_activity_at?->toDateTimeString(),
    'inactivity_deactivated' => (bool) $user->landlord_deactivated_for_inactivity,
];

if (! unlink($backupFile)) {
    stopSafely('Account fields were restored, but the backup file could not be removed.');
}

fwrite(STDOUT, 'Before cleanup: '.json_encode($before, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
fwrite(STDOUT, 'Restored original account fields: '.json_encode($after, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
fwrite(STDOUT, 'Deleted only test_landlord recovery-token rows and the private backup file.'.PHP_EOL);
fwrite(STDOUT, 'Remember tokens remain rotated; sign in again after cleanup.'.PHP_EOL);

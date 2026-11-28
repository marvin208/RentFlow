<?php

use App\Models\User;
use App\Services\LandlordInactivity;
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

$connection = DB::connection();
if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== 'rentflow_db') {
    stopSafely('Refusing to run: the active database must be MySQL rentflow_db.');
}
if (! app()->environment('local')) {
    stopSafely('Refusing to run: APP_ENV must be local.');
}

$testLandlord = User::query()->whereKey(TEST_USER_ID)->where('username', TEST_USERNAME)->where('role', 'landlord')->first();
if (! $testLandlord) {
    stopSafely('Refusing to run: user 16 is not the expected test_landlord account.');
}

$settings = app(RentFlowSettings::class);
$inactivity = app(LandlordInactivity::class);
$asOf = CarbonImmutable::now('Asia/Manila');
$warningYears = (int) $settings->get('landlord_inactivity_warning_years');
$candidates = [];

User::query()
    ->where('role', 'landlord')
    ->whereNull('deleted_at')
    ->where('id', '<>', TEST_USER_ID)
    ->where('status', '<>', 'deactivated')
    ->select(['id', 'username', 'status', 'created_at', 'last_login_at', 'last_activity_at'])
    ->chunkById(100, function ($users) use ($inactivity, $asOf, &$candidates) {
        foreach ($users as $user) {
            if ($user->status !== 'active' || $inactivity->evaluate($user, $asOf)['status'] !== 'active') {
                $candidates[] = ['id' => $user->id, 'status' => $user->status];
            }
        }
    });

if ($candidates !== []) {
    fwrite(STDERR, "STOP: the global job may affect landlord accounts other than id 16.".PHP_EOL);
    fwrite(STDERR, "Other eligible or non-active landlord ids: ".json_encode($candidates, JSON_THROW_ON_ERROR).PHP_EOL);
    fwrite(STDERR, 'Do not run rentflow:landlords:update-inactivity until those accounts are handled through an isolated test database or a scoped job.'.PHP_EOL);
    exit(2);
}

fwrite(STDOUT, "Preflight passed: no other non-deactivated landlord is eligible for a status change or warning.".PHP_EOL);
fwrite(STDOUT, "Safe candidate: test_landlord (id 16) only; warning threshold is {$warningYears} year(s).".PHP_EOL);
fwrite(STDOUT, "Read-only check completed at ".$asOf->format('m/d/Y H:i:s')." Asia/Manila.".PHP_EOL);

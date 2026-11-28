<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestoreLog;
use App\Models\Rental;
use App\Models\Room;
use App\Models\User;
use App\Services\DatabaseProcessRunner;
use App\Services\LandlordInactivity;
use App\Services\RentFlowSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminDatabaseBackupSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'database.backup_connection' => 'mysql',
            'database.connections.mysql.database' => 'rentflow_test',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => '3306',
            'database.connections.mysql.username' => 'backup-test',
            'database.connections.mysql.password' => 'not-a-real-password',
        ]);
    }

    public function test_admin_can_create_list_download_and_delete_a_recorded_backup(): void
    {
        $admin = $this->account('administrator', 'backupadmin');
        $dump = "-- RentFlow test dump\nSELECT 1;\n";
        $this->bindRunner(function (array $command, $input, $onOutput) use ($dump): void {
            $this->assertIsArray($command);
            $this->assertStringContainsString('--defaults-extra-file=', $command[1]);
            $this->assertStringNotContainsString('not-a-real-password', implode(' ', $command));
            $this->assertContains('--single-transaction', $command);
            $this->assertContains('--routines', $command);
            $this->assertContains('--triggers', $command);
            $this->assertIsCallable($onOutput);
            $onOutput(Process::OUT, $dump);
        });

        $created = $this->actingAs($admin)->postJson('/api/admin/database-backups')
            ->assertCreated()
            ->assertJsonPath('backup.status', 'complete')
            ->assertJsonPath('backup.size_bytes', strlen($dump));
        $backupId = $created->json('backup.id');
        $backup = DatabaseBackup::findOrFail($backupId);
        $this->assertSame(hash('sha256', $dump), $backup->sha256);
        $this->assertStringStartsWith('backups/', $backup->file_path);
        $this->assertSame($dump, Storage::disk('local')->get($backup->file_path));
        $audit = ActivityLog::where('action', 'admin.database_backup_created')->firstOrFail();
        $this->assertSame($admin->name, $audit->after_data['actor']['name']);
        $this->assertSame($admin->username, $audit->after_data['actor']['username']);
        $this->assertSame($admin->role, $audit->after_data['actor']['role']);

        $this->actingAs($admin)->getJson('/api/admin/database-backups')
            ->assertOk()->assertJsonPath('data.0.id', $backupId)
            ->assertJsonMissingPath('data.0.file_path');
        $download = $this->actingAs($admin)->get('/api/admin/database-backups/'.$backupId.'/download');
        $download->assertOk();
        $this->assertSame($dump, $download->getFile()->getContent());

        $this->actingAs($admin)->deleteJson('/api/admin/database-backups/'.$backupId)->assertNoContent();
        $this->assertDatabaseMissing('database_backups', ['id' => $backupId]);
        $this->assertFalse(Storage::disk('local')->exists($backup->file_path));
    }

    public function test_backup_failure_shows_safe_actionable_messages_and_keeps_full_diagnostics(): void
    {
        $admin = $this->account('administrator', 'backupfailureadmin');
        $failures = [
            [
                'details' => 'Executable not found: C:\\xampp\\mysql\\bin\\mysqldump.exe',
                'message' => 'mysqldump was not found. Check MYSQLDUMP_PATH.',
            ],
            [
                'details' => 'mysqldump: Got error: 1045: Access denied for user; diagnostic marker',
                'message' => 'Database login failed. Check DB_USERNAME and DB_PASSWORD.',
            ],
            [
                'details' => 'mysqldump: Got error: 2004: Can\'t create TCP/IP socket (10106)',
                'message' => 'Could not connect to MySQL/MariaDB. Check that MySQL is running and DB_HOST/DB_PORT are correct.',
            ],
        ];

        foreach ($failures as $failure) {
            $this->bindRunner(function () use ($failure): void {
                throw new \RuntimeException($failure['details']);
            });

            $this->actingAs($admin)->postJson('/api/admin/database-backups')
                ->assertStatus(500)
                ->assertJsonPath('message', $failure['message']);

            $backup = DatabaseBackup::query()->where('status', 'failed')->latest('id')->firstOrFail();
            $this->assertSame($failure['details'], $backup->failure_reason);
            $listed = $this->actingAs($admin)->getJson('/api/admin/database-backups')
                ->assertOk()
                ->json('data.0.failure_reason');
            $this->assertSame($failure['message'], $listed);
            $this->assertStringNotContainsString($failure['details'], $listed);
        }
    }

    public function test_database_backup_download_and_delete_reject_paths_outside_the_backups_folder(): void
    {
        $admin = $this->account('administrator', 'pathadmin');
        $backup = $this->recordedBackup($admin, 'backups/../outside.sql', "SELECT 'outside';");

        $this->actingAs($admin)->get('/api/admin/database-backups/'.$backup->id.'/download')->assertNotFound();
        $this->actingAs($admin)->deleteJson('/api/admin/database-backups/'.$backup->id)->assertNotFound();
        $this->assertDatabaseHas('database_backups', ['id' => $backup->id]);
    }

    public function test_database_backup_download_returns_json_for_guests_and_is_admin_only(): void
    {
        $admin = $this->account('administrator', 'downloadadmin');
        $landlord = $this->account('landlord', 'downloadlandlord');
        $tenant = $this->account('tenant', 'downloadtenant');
        $contents = "-- RentFlow download test\nSELECT 1;\n";
        $backup = $this->recordedBackup($admin, null, $contents);
        $url = '/api/admin/database-backups/'.$backup->id.'/download';
        $htmlHeaders = ['Accept' => 'text/html'];

        $this->get($url, $htmlHeaders)
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);

        $this->actingAs($landlord)->get($url, $htmlHeaders)->assertForbidden();
        $this->actingAs($tenant)->get($url, $htmlHeaders)->assertForbidden();

        $download = $this->actingAs($admin)->get($url, $htmlHeaders);
        $download->assertOk()->assertDownload(basename($backup->file_path));
        $this->assertSame($contents, $download->getFile()->getContent());
    }

    public function test_restore_requires_database_confirmation_and_verifies_the_recorded_hash(): void
    {
        $admin = $this->account('administrator', 'restoreadmin');
        $backup = $this->recordedBackup($admin, null, 'SELECT 1;');
        $runner = Mockery::mock(DatabaseProcessRunner::class);
        $runner->shouldNotReceive('run');
        $this->app->instance(DatabaseProcessRunner::class, $runner);

        $this->actingAs($admin)->postJson('/api/admin/database-backups/'.$backup->id.'/restore', [
            'database_name_confirmation' => 'another_database',
        ])->assertUnprocessable();
        $this->assertDatabaseHas('database_restore_logs', ['requested_by' => $admin->id, 'status' => 'failed']);

        $backup->update(['sha256' => str_repeat('0', 64)]);
        $this->actingAs($admin)->postJson('/api/admin/database-backups/'.$backup->id.'/restore', [
            'database_name_confirmation' => 'rentflow_test',
        ])->assertUnprocessable();
        $this->assertSame(0, DatabaseRestoreLog::where('status', 'validated')->count());

        $this->actingAs($admin)->postJson('/api/admin/database-backups/999999/restore', [
            'database_name_confirmation' => 'rentflow_test',
        ])->assertNotFound();
        $this->assertSame(3, DatabaseRestoreLog::where('requested_by', $admin->id)->count());
    }

    public function test_restore_takes_a_pre_restore_backup_and_records_validation_and_completion(): void
    {
        $admin = $this->account('administrator', 'completeadmin');
        $backup = $this->recordedBackup($admin, null, 'CREATE TABLE restored_marker (id INT);');
        $calls = 0;
        $this->bindRunner(function (array $command, $input, $onOutput = null) use (&$calls): void {
            $calls++;
            if ($calls === 1) {
                $this->assertContains('--single-transaction', $command);
                $onOutput(Process::OUT, 'pre-restore dump');

                return;
            }

            $this->assertIsResource($input);
            $this->assertSame('CREATE TABLE restored_marker (id INT);', stream_get_contents($input));
        });

        $this->actingAs($admin)->postJson('/api/admin/database-backups/'.$backup->id.'/restore', [
            'database_name_confirmation' => 'rentflow_test',
        ])->assertOk()->assertJsonPath('restore.status', 'completed');
        $this->assertSame(2, $calls);
        $this->assertDatabaseHas('database_restore_logs', ['requested_by' => $admin->id, 'status' => 'validated']);
        $this->assertDatabaseHas('database_restore_logs', ['requested_by' => $admin->id, 'status' => 'completed']);
        $this->assertDatabaseHas('database_backups', ['created_by' => $admin->id, 'status' => 'complete']);
    }

    public function test_backup_and_restore_pass_windows_environment_and_explicit_tcp_options_to_the_runner(): void
    {
        $admin = $this->account('administrator', 'processenvironmentadmin');
        $sourceBackup = $this->recordedBackup($admin, null, 'CREATE TABLE environment_restore_marker (id INT);');
        $windowsEnvironment = [
            'SystemRoot' => 'C:\\Windows',
            'windir' => 'C:\\Windows',
            'PATH' => 'C:\\Windows\\System32',
            'TEMP' => 'C:\\Temp',
            'TMP' => 'C:\\Temp',
        ];
        $calls = 0;
        $this->bindRunner(function (array $command, $input, $onOutput, array $environment) use (&$calls, $windowsEnvironment): void {
            $calls++;
            $normalizedEnvironment = array_change_key_case($environment, CASE_LOWER);
            foreach ($windowsEnvironment as $name => $value) {
                $this->assertSame($value, $normalizedEnvironment[strtolower($name)] ?? null);
            }
            $this->assertContains('--protocol=TCP', $command);
            $this->assertContains('--host=127.0.0.1', $command);
            $this->assertContains('--port=3306', $command);
            $this->assertStringNotContainsString('not-a-real-password', implode(' ', $command));

            if ($calls === 3) {
                $this->assertIsResource($input);
                $this->assertSame('CREATE TABLE environment_restore_marker (id INT);', stream_get_contents($input));

                return;
            }

            $this->assertIsCallable($onOutput);
            $onOutput(Process::OUT, "-- RentFlow dump test\n-- Dump completed on 2026-11-24 14:00:00\n");
        });

        $this->withProcessEnvironment($windowsEnvironment, function () use ($admin, $sourceBackup): void {
            $created = $this->actingAs($admin)->postJson('/api/admin/database-backups')
                ->assertCreated();
            $createdBackup = DatabaseBackup::findOrFail($created->json('backup.id'));
            $contents = Storage::disk('local')->get($createdBackup->file_path);
            $this->assertStringContainsString('Dump completed', $contents);

            $this->actingAs($admin)->postJson('/api/admin/database-backups/'.$sourceBackup->id.'/restore', [
                'database_name_confirmation' => 'rentflow_test',
            ])->assertOk()->assertJsonPath('restore.status', 'completed');
        });

        $this->assertSame(3, $calls);
    }

    public function test_restore_is_refused_when_the_automatic_pre_restore_backup_fails(): void
    {
        $admin = $this->account('administrator', 'prebackupadmin');
        $backup = $this->recordedBackup($admin, null, 'SELECT 1;');
        $calls = 0;
        $this->bindRunner(function () use (&$calls): void {
            $calls++;
            throw new \RuntimeException('Mocked dump failure.');
        });

        $this->actingAs($admin)->postJson('/api/admin/database-backups/'.$backup->id.'/restore', [
            'database_name_confirmation' => 'rentflow_test',
        ])->assertServerError();
        $this->assertSame(1, $calls);
        $this->assertDatabaseHas('database_restore_logs', ['requested_by' => $admin->id, 'status' => 'failed']);
    }

    public function test_system_settings_validate_values_audit_changes_and_reset_saved_date(): void
    {
        $admin = $this->account('administrator', 'settingsadmin');
        $this->actingAs($admin)->getJson('/api/admin/settings')->assertOk()
            ->assertJsonPath('settings.system_name', 'RentFlow')
            ->assertJsonPath('settings.landlord_inactivity_grace_days', 30);

        $this->actingAs($admin)->putJson('/api/admin/settings', [
            'settings' => [
                'system_name' => 'RentFlow Homes',
                'support_email' => 'support@example.test',
                'default_rent_due_day' => 28,
                'reminder_lead_days' => 2,
                'landlord_inactivity_warning_years' => 2,
                'landlord_inactivity_grace_days' => 45,
                'landlord_inactivity_deactivation_enabled' => true,
            ],
        ])->assertOk()->assertJsonPath('settings.system_name', 'RentFlow Homes');

        $this->assertDatabaseHas('activity_logs', [
            'actor_user_id' => $admin->id,
            'action' => 'admin.settings_updated',
        ]);
        $settingsAudit = ActivityLog::where('action', 'admin.settings_updated')->firstOrFail();
        $this->assertSame($admin->username, $settingsAudit->after_data['actor']['username']);
        $this->assertSame('administrator', $settingsAudit->after_data['actor']['role']);
        $this->assertDatabaseHas('system_settings', ['setting_key' => 'reminder_lead_days']);

        $landlord = $this->account('landlord', 'inactivitysettings');
        $landlord->forceFill(['created_at' => CarbonImmutable::parse('2026-01-01', 'Asia/Manila')])->save();
        $inactivity = app(LandlordInactivity::class);
        $this->assertSame('inactive_warning', $inactivity->evaluate($landlord, CarbonImmutable::parse('2028-01-01', 'Asia/Manila'))['status']);
        $this->assertSame('deactivated', $inactivity->evaluate($landlord, CarbonImmutable::parse('2028-02-15', 'Asia/Manila'))['status']);

        $this->actingAs($admin)->putJson('/api/admin/settings', [
            'settings' => [
                'system_name' => '',
                'support_email' => 'not-an-email',
                'default_rent_due_day' => 0,
                'reminder_lead_days' => 31,
                'landlord_inactivity_warning_years' => 0,
                'landlord_inactivity_grace_days' => 6,
                'landlord_inactivity_deactivation_enabled' => 'sometimes',
            ],
        ])->assertUnprocessable();

        $this->actingAs($admin)->postJson('/api/admin/settings/system-date/reset')
            ->assertOk()->assertJsonPath('system_date', now('Asia/Manila')->toDateString());
        $this->assertDatabaseHas('system_settings', ['setting_key' => 'rentflow_system_date']);
        $dateAudit = ActivityLog::where('action', 'admin.settings.system_date_reset')->firstOrFail();
        $this->assertSame($admin->username, $dateAudit->after_data['actor']['username']);
    }

    public function test_saved_default_rent_due_day_applies_to_new_rentals(): void
    {
        $landlord = $this->account('landlord', 'duedaylandlord');
        app(RentFlowSettings::class)->save(['default_rent_due_day' => 28], $landlord->id);
        $room = Room::create([
            'landlord_id' => $landlord->id,
            'room_number' => 'DUE-28',
            'room_type' => 'single',
            'monthly_rent' => 3000,
            'status' => 'available',
        ]);
        $moveIn = CarbonImmutable::now('Asia/Manila')->toDateString();

        $this->actingAs($landlord)->postJson('/api/landlord/rentals', [
            'room_id' => $room->id,
            'tenant_full_name' => 'Due Day Tenant',
            'tenant_gender' => 'Female',
            'tenant_contact_number' => '09171112222',
            'tenant_address' => 'Manila',
            'covered_bills' => ['advance_deposit'],
            'amount_received' => 6000,
            'payment_method' => 'cash',
            'planned_move_in_date' => $moveIn,
        ])->assertCreated();

        $this->assertSame(28, (int) Rental::where('room_id', $room->id)->value('rent_due_day'));
    }

    public function test_backup_and_settings_routes_are_administrator_only(): void
    {
        $admin = $this->account('administrator', 'scopeadmin');
        $landlord = $this->account('landlord', 'scopelandlord');
        $tenant = $this->account('tenant', 'scopetenant');
        $this->actingAs($admin)->getJson('/api/admin/settings')->assertOk();

        foreach ([$landlord, $tenant] as $user) {
            $this->actingAs($user)->getJson('/api/admin/settings')->assertForbidden();
            $this->actingAs($user)->getJson('/api/admin/database-backups')->assertForbidden();
            $this->actingAs($user)->postJson('/api/admin/database-backups')->assertForbidden();
        }
    }

    private function account(string $role, string $username): User
    {
        return User::create([
            'name' => ucfirst($username),
            'username' => $username,
            'email' => $username.'@example.test',
            'password' => Hash::make('secure-password-123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function recordedBackup(User $admin, ?string $path, string $contents): DatabaseBackup
    {
        Storage::disk('local')->makeDirectory('backups');
        $path ??= 'backups/'.uniqid('recorded-', true).'.sql';
        if (! str_contains(str_replace('\\', '/', $path), '../')) {
            Storage::disk('local')->put($path, $contents);
        }

        return DatabaseBackup::create([
            'created_by' => $admin->id,
            'scope' => 'platform',
            'file_path' => $path,
            'sha256' => hash('sha256', $contents),
            'size_bytes' => strlen($contents),
            'status' => 'complete',
        ]);
    }

    private function bindRunner(callable $callback): void
    {
        $runner = Mockery::mock(DatabaseProcessRunner::class);
        $runner->shouldReceive('run')->andReturnUsing($callback);
        $this->app->instance(DatabaseProcessRunner::class, $runner);
    }

    private function withProcessEnvironment(array $environment, callable $callback): void
    {
        $originalValues = [];
        $serverValues = [];
        foreach ($environment as $name => $value) {
            $originalValues[$name] = getenv($name);
            $serverValues[$name] = [
                'exists' => array_key_exists($name, $_SERVER),
                'value' => $_SERVER[$name] ?? null,
            ];
            putenv($name.'='.$value);
            $_SERVER[$name] = $value;
        }

        try {
            $callback();
        } finally {
            foreach ($environment as $name => $_value) {
                if ($originalValues[$name] === false) {
                    putenv($name);
                } else {
                    putenv($name.'='.$originalValues[$name]);
                }
                if ($serverValues[$name]['exists']) {
                    $_SERVER[$name] = $serverValues[$name]['value'];
                } else {
                    unset($_SERVER[$name]);
                }
            }
        }
    }
}

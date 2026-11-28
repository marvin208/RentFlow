<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\DatabaseBackup;
use App\Models\DatabaseRestoreLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DatabaseBackupException;
use App\Services\DatabaseBackupService;
use App\Services\DatabaseProcessRunner;
use App\Services\MysqlDatabaseConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AdminDatabaseBackupController extends Controller
{
    public function index(Request $request, DatabaseBackupService $backups, MysqlDatabaseConnection $mysql)
    {
        $validated = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,100']]);
        $page = DatabaseBackup::query()
            ->where('scope', 'platform')
            ->with('creator:id,name,username,role')
            ->latest('id')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn (DatabaseBackup $backup) => $backups->serialize($backup)),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'database_name' => $mysql->databaseName(),
        ]);
    }

    public function store(Request $request, DatabaseBackupService $backups)
    {
        try {
            $backup = $backups->create($request->user(), $request);
        } catch (DatabaseBackupException $exception) {
            return response()->json(['message' => $exception->getMessage()], 500);
        }

        return response()->json(['backup' => $backups->serialize($backup)], 201);
    }

    public function download(Request $request, DatabaseBackup $backup, DatabaseBackupService $backups, AuditLogger $audit)
    {
        abort_unless($backup->scope === 'platform' && in_array($backup->status, ['complete', 'restored'], true), 404);
        $path = $backups->resolveBackupFile($backup);
        $audit->record($request->user()->id, 'admin.database_backup_downloaded', 'database_backup', $backup->id, null, [
            'filename' => basename($path),
            'sha256' => $backup->sha256,
            'actor' => $backups->actorSnapshot($request->user()),
        ], $request);

        return response()->download($path, basename($path));
    }

    public function destroy(Request $request, DatabaseBackup $backup, DatabaseBackupService $backups, AuditLogger $audit)
    {
        abort_unless($backup->scope === 'platform', 404);
        $actor = $request->user();
        $snapshot = $backups->serialize($backup);
        $actorData = $backups->actorSnapshot($actor);
        $audit->record($actor->id, 'admin.database_backup_delete_requested', 'database_backup', $backup->id, $snapshot, [
            'actor' => $actorData,
        ], $request);
        $path = $backups->resolveBackupFile($backup, false);

        DB::transaction(function () use ($backup, $path, $actor, $actorData, $snapshot, $request, $audit) {
            $backup->delete();
            if (is_file($path) && ! unlink($path)) {
                throw new \RuntimeException('The backup file could not be deleted.');
            }
            $audit->record($actor->id, 'admin.database_backup_deleted', 'database_backup', $backup->id, $snapshot, [
                'actor' => $actorData,
            ], $request);
        });

        return response()->noContent();
    }

    public function restore(
        Request $request,
        int $backupId,
        DatabaseBackupService $backups,
        DatabaseProcessRunner $runner,
        MysqlDatabaseConnection $mysql,
        AuditLogger $audit,
    ) {
        $actor = $request->user();
        $attemptId = (string) Str::uuid();
        $actorData = $backups->actorSnapshot($actor);
        $backup = DatabaseBackup::find($backupId);
        $databasePort = null;
        $log = DatabaseRestoreLog::create([
            'backup_id' => $backup?->id,
            'requested_by' => $actor->id,
            'scope' => 'platform',
            'status' => 'failed',
            'details' => [
                'attempt_id' => $attemptId,
                'phase' => 'received',
                'requested_backup_id' => $backupId,
                'actor' => $actorData,
            ],
            'created_at' => now(),
        ]);
        if (! $backup) {
            $audit->record($actor->id, 'admin.database_restore_failed', 'database_backup', $backupId, null, [
                'attempt_id' => $attemptId,
                'reason' => 'backup_not_found',
                'actor' => $actorData,
            ], $request);

            return response()->json(['message' => 'The recorded backup was not found.'], 404);
        }

        try {
            $data = $request->validate([
                'database_name_confirmation' => ['required', 'string', 'max:120'],
            ]);
            if ($backup->scope !== 'platform' || ! in_array($backup->status, ['complete', 'restored'], true)) {
                throw ValidationException::withMessages(['backup' => ['Only a completed platform backup can be restored.']]);
            }

            $database = $mysql->details();
            $databaseName = $database['database'];
            $databasePort = $database['port'];
            if (! hash_equals($databaseName, $data['database_name_confirmation'])) {
                throw ValidationException::withMessages(['database_name_confirmation' => ['The database name does not match.']]);
            }

            $restorePath = $backups->resolveBackupFile($backup);
            $actualHash = hash_file('sha256', $restorePath);
            if ($actualHash === false || ! hash_equals((string) $backup->sha256, $actualHash)) {
                throw ValidationException::withMessages(['backup' => ['The backup file failed SHA-256 verification.']]);
            }
        } catch (ValidationException $exception) {
            $details = [...($log->details ?? []), 'phase' => 'validation_failed', 'errors' => $exception->errors()];
            $log->update(['status' => 'failed', 'details' => $details]);
            $audit->record($actor->id, 'admin.database_restore_failed', 'database_backup', $backup->id, null, [
                'attempt_id' => $attemptId,
                'reason' => 'validation_failed',
                'actor' => $actorData,
            ], $request);
            throw $exception;
        } catch (Throwable $exception) {
            $log->update(['status' => 'failed', 'details' => [...($log->details ?? []), 'phase' => 'validation_failed']]);
            $audit->record($actor->id, 'admin.database_restore_failed', 'database_backup', $backup->id, null, [
                'attempt_id' => $attemptId,
                'reason' => 'backup_validation_failed',
                'actor' => $actorData,
            ], $request);
            if ($exception instanceof HttpExceptionInterface) {
                throw $exception;
            }
            report($exception);

            return response()->json(['message' => 'The backup could not be validated. Check server logs for details.'], 500);
        }

        $validatedDetails = [
            'attempt_id' => $attemptId,
            'phase' => 'validated',
            'requested_backup_id' => $backup->id,
            'database_name' => $databaseName,
            'sha256' => $actualHash,
            'validated_at' => now()->toIso8601String(),
            'actor' => $actorData,
        ];
        $log->update(['status' => 'validated', 'details' => $validatedDetails]);
        $audit->record($actor->id, 'admin.database_restore_validated', 'database_backup', $backup->id, null, $validatedDetails, $request);
        $sourceSnapshot = $this->backupSnapshot($backup);

        try {
            $preRestoreBackup = $backups->create($actor, $request, 'pre_restore');
        } catch (DatabaseBackupException $exception) {
            $this->recordRestoreOutcome($actor, $attemptId, 'failed', [
                ...$validatedDetails,
                'phase' => 'pre_restore_backup_failed',
                'reason' => $exception->getMessage(),
            ]);
            $audit->record($actor->id, 'admin.database_restore_failed', 'database_backup', $backup->id, null, [
                'attempt_id' => $attemptId,
                'reason' => 'pre_restore_backup_failed',
                'actor' => $actorData,
            ], $request);

            return response()->json(['message' => 'Restore was not run because the automatic pre-restore backup failed.'], 500);
        }

        $defaultsFile = null;
        $input = null;
        $restoreFailure = null;
        try {
            $defaultsFile = $mysql->createDefaultsFile();
            $input = fopen($restorePath, 'rb');
            if ($input === false) {
                throw new \RuntimeException('The verified backup could not be opened for restore.');
            }
            $runner->run([
                $mysql->mysqlBinary(),
                '--defaults-extra-file='.$defaultsFile,
                '--protocol=TCP',
                '--host=127.0.0.1',
                '--port='.$databasePort,
                $databaseName,
            ], $input, null, DatabaseProcessRunner::inheritedEnvironment());
        } catch (Throwable $exception) {
            $restoreFailure = $exception;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if ($defaultsFile !== null) {
                try {
                    $mysql->removeDefaultsFile($defaultsFile);
                } catch (Throwable $exception) {
                    $restoreFailure ??= $exception;
                }
            }
        }

        if ($restoreFailure !== null) {
            report($restoreFailure);
            $this->recordRestoreOutcome($actor, $attemptId, 'failed', [
                ...$validatedDetails,
                'phase' => 'restore_failed',
                'reason' => 'The database client could not complete the restore.',
            ]);
            $audit->record($actor->id, 'admin.database_restore_failed', 'database_backup', $backup->id, null, [
                'attempt_id' => $attemptId,
                'reason' => 'restore_process_failed',
                'actor' => $actorData,
            ], $request);

            return response()->json(['message' => 'Database restore failed. Check server logs for details.'], 500);
        }

        try {
            $connectionName = $mysql->connectionName();
            if ($connectionName === DB::getDefaultConnection()) {
                DB::purge($connectionName);
                DB::reconnect($connectionName);
            }
            $restoredBackup = $this->preserveBackup($sourceSnapshot, $actor, 'restored');
            $preRestoreSnapshot = $this->backupSnapshot($preRestoreBackup);
            $savedPreRestoreBackup = $this->preserveBackup($preRestoreSnapshot, $actor, 'complete');
            $this->ensureBackupAudit($savedPreRestoreBackup, $actor, $actorData, $request, 'pre_restore');

            $completedDetails = [
                ...$validatedDetails,
                'phase' => 'completed',
                'pre_restore_backup_id' => $savedPreRestoreBackup->id,
                'completed_at' => now()->toIso8601String(),
                'actor' => $actorData,
            ];
            $this->recordRestoreOutcome($actor, $attemptId, 'completed', $completedDetails);
            $audit->record($actor->id, 'admin.database_restored', 'database_backup', $restoredBackup->id, null, $completedDetails, $request);

            return response()->json(['restore' => [
                'status' => 'completed',
                'backup_id' => $restoredBackup->id,
                'pre_restore_backup_id' => $savedPreRestoreBackup->id,
            ]]);
        } catch (Throwable $exception) {
            report($exception);
            $this->recordRestoreOutcome($actor, $attemptId, 'failed', [
                ...$validatedDetails,
                'phase' => 'restore_finalization_failed',
                'reason' => 'The restore completed but its final records could not be saved.',
            ]);
            $audit->record($actor->id, 'admin.database_restore_failed', 'database_backup', $backup->id, null, [
                'attempt_id' => $attemptId,
                'reason' => 'restore_finalization_failed',
                'actor' => $actorData,
            ], $request);

            return response()->json(['message' => 'The database restore ran, but its final audit records could not be saved. Check server logs immediately.'], 500);
        }
    }

    private function backupSnapshot(DatabaseBackup $backup): array
    {
        return [
            'file_path' => $backup->file_path,
            'sha256' => $backup->sha256,
            'size_bytes' => (int) $backup->size_bytes,
            'scope' => 'platform',
        ];
    }

    private function preserveBackup(array $snapshot, User $actor, string $status): DatabaseBackup
    {
        $backup = DatabaseBackup::query()
            ->where('file_path', $snapshot['file_path'])
            ->where('sha256', $snapshot['sha256'])
            ->first();

        if ($backup) {
            $backup->update(['status' => $status]);

            return $backup;
        }

        return DatabaseBackup::create([
            'created_by' => $actor->id,
            'scope' => 'platform',
            'file_path' => $snapshot['file_path'],
            'sha256' => $snapshot['sha256'],
            'size_bytes' => $snapshot['size_bytes'],
            'status' => $status,
        ]);
    }

    private function recordRestoreOutcome(User $actor, string $attemptId, string $status, array $details): void
    {
        DatabaseRestoreLog::create([
            'backup_id' => null,
            'requested_by' => $actor->id,
            'scope' => 'platform',
            'status' => $status,
            'details' => [...$details, 'attempt_id' => $attemptId],
            'created_at' => now(),
        ]);
    }

    private function ensureBackupAudit(DatabaseBackup $backup, User $actor, array $actorData, Request $request, string $purpose): void
    {
        $exists = ActivityLog::query()
            ->where('action', 'admin.database_backup_created')
            ->where('record_type', 'database_backup')
            ->where('record_id', (string) $backup->id)
            ->exists();
        if ($exists) {
            return;
        }

        app(AuditLogger::class)->record($actor->id, 'admin.database_backup_created', 'database_backup', $backup->id, null, [
            'purpose' => $purpose,
            'status' => $backup->status,
            'sha256' => $backup->sha256,
            'size_bytes' => $backup->size_bytes,
            'actor' => $actorData,
        ], $request);
    }
}

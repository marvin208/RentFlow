<?php

namespace App\Services;

use App\Models\DatabaseBackup;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

class DatabaseBackupService
{
    public function __construct(
        private readonly DatabaseProcessRunner $runner,
        private readonly MysqlDatabaseConnection $mysql,
        private readonly AuditLogger $audit,
    ) {}

    public function create(User $actor, ?Request $request = null, string $purpose = 'manual'): DatabaseBackup
    {
        $disk = Storage::disk('local');
        $relativePath = 'backups/rentflow_'.now('Asia/Manila')->format('Ymd_His').'_'.Str::uuid().'.sql';
        $absolutePath = $disk->path($relativePath);

        $stream = null;
        $defaultsFile = null;
        $failure = null;
        $sha256 = hash('sha256', '');
        $size = 0;

        try {
            File::ensureDirectoryExists(dirname($absolutePath));
            $database = $this->mysql->details();
            $defaultsFile = $this->mysql->createDefaultsFile();
            $stream = fopen($absolutePath, 'xb');
            if ($stream === false) {
                throw new \RuntimeException('Could not create the backup file.');
            }

            $this->runner->run([
                $this->mysql->dumpBinary(),
                '--defaults-extra-file='.$defaultsFile,
                '--protocol=TCP',
                '--host=127.0.0.1',
                '--port='.$database['port'],
                '--single-transaction',
                '--routines',
                '--triggers',
                '--databases',
                $database['database'],
            ], null, function (string $type, string $buffer) use (&$stream): void {
                if ($type === Process::OUT && $buffer !== '' && fwrite($stream, $buffer) !== strlen($buffer)) {
                    throw new \RuntimeException('Could not write the database dump to the backup file.');
                }
            }, DatabaseProcessRunner::inheritedEnvironment());

            if (! fflush($stream)) {
                throw new \RuntimeException('Could not flush the database dump to the backup file.');
            }
            fclose($stream);
            $stream = null;

            $size = filesize($absolutePath);
            $sha256 = hash_file('sha256', $absolutePath);
            if ($size === false || $size === 0 || $sha256 === false) {
                throw new \RuntimeException('The database dump did not produce a valid backup file.');
            }
        } catch (Throwable $exception) {
            $failure = $exception;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if ($defaultsFile !== null) {
                try {
                    $this->mysql->removeDefaultsFile($defaultsFile);
                } catch (Throwable $exception) {
                    $failure ??= $exception;
                }
            }
        }

        if ($failure !== null) {
            if (is_file($absolutePath)) {
                $size = filesize($absolutePath) ?: 0;
                if (! unlink($absolutePath)) {
                    report(new \RuntimeException('Could not remove an incomplete database backup file.', 0, $failure));
                }
            }

            $backup = DatabaseBackup::create([
                'created_by' => $actor->id,
                'scope' => 'platform',
                'file_path' => $relativePath,
                'sha256' => hash('sha256', ''),
                'size_bytes' => 0,
                'status' => 'failed',
                'failure_reason' => $this->failureDetails($failure),
            ]);
            report($failure);
            $this->audit->record($actor->id, 'admin.database_backup_failed', 'database_backup', $backup->id, null, [
                'purpose' => $purpose,
                'status' => 'failed',
                'failure_reason' => 'The database client could not complete the backup.',
                'actor' => $this->actorSnapshot($actor),
            ], $request);

            throw new DatabaseBackupException(
                $this->safeFailureMessage($backup->failure_reason),
                0,
                $failure
            );
        }

        return DB::transaction(function () use ($actor, $request, $relativePath, $sha256, $size, $purpose) {
            $backup = DatabaseBackup::create([
                'created_by' => $actor->id,
                'scope' => 'platform',
                'file_path' => $relativePath,
                'sha256' => $sha256,
                'size_bytes' => $size,
                'status' => 'complete',
                'failure_reason' => null,
            ]);
            $this->audit->record($actor->id, 'admin.database_backup_created', 'database_backup', $backup->id, null, [
                'purpose' => $purpose,
                'status' => 'complete',
                'sha256' => $sha256,
                'size_bytes' => $size,
                'actor' => $this->actorSnapshot($actor),
            ], $request);

            return $backup;
        });
    }

    public function resolveBackupFile(DatabaseBackup $backup, bool $mustExist = true): string
    {
        $relative = str_replace('\\', '/', (string) $backup->file_path);
        $parts = explode('/', $relative);
        abort_unless(
            count($parts) === 2
                && $parts[0] === 'backups'
                && preg_match('/^[A-Za-z0-9._-]+$/', $parts[1]) === 1
                && $parts[1] !== '.'
                && $parts[1] !== '..',
            404
        );

        $disk = Storage::disk('local');
        $basePath = $disk->path('backups');
        File::ensureDirectoryExists($basePath);
        $base = realpath($basePath);
        abort_unless($base !== false, 404);

        $candidate = $disk->path($relative);
        $resolved = realpath($candidate);
        if ($mustExist) {
            abort_unless($resolved !== false && is_file($resolved), 404);
        }
        if ($resolved !== false) {
            abort_unless($this->isInsideDirectory($resolved, $base), 404);

            return $resolved;
        }

        $parent = realpath(dirname($candidate));
        abort_unless($parent !== false && $this->samePath($parent, $base), 404);

        return $candidate;
    }

    public function actorSnapshot(User $actor): array
    {
        return [
            'name' => $actor->name,
            'username' => $actor->username,
            'email' => $actor->email,
            'role' => $actor->role,
        ];
    }

    public function serialize(DatabaseBackup $backup): array
    {
        return [
            'id' => $backup->id,
            'scope' => $backup->scope,
            'filename' => basename(str_replace('\\', '/', $backup->file_path)),
            'sha256' => $backup->sha256,
            'size_bytes' => $backup->size_bytes,
            'status' => $backup->status,
            'failure_reason' => $backup->failure_reason === null
                ? null
                : $this->safeFailureMessage($backup->failure_reason),
            'created_at' => $backup->created_at,
            'created_by' => $backup->creator ? [
                'id' => $backup->creator->id,
                'name' => $backup->creator->name,
                'username' => $backup->creator->username,
                'role' => $backup->creator->role,
            ] : null,
        ];
    }

    private function failureDetails(Throwable $failure): string
    {
        $messages = [];
        for ($exception = $failure; $exception !== null; $exception = $exception->getPrevious()) {
            if ($exception->getMessage() !== '') {
                $messages[] = $exception->getMessage();
            }
        }

        return implode("\nCaused by: ", $messages);
    }

    private function safeFailureMessage(string $failureReason): string
    {
        $reason = strtolower($failureReason);

        if (
            str_contains($reason, 'executable not found')
            || str_contains($reason, 'could not be started')
            || str_contains($reason, 'the system cannot find the file specified')
        ) {
            return 'mysqldump was not found. Check MYSQLDUMP_PATH.';
        }

        if (
            str_contains($reason, 'access denied for user')
            || str_contains($reason, 'error 1045')
            || str_contains($reason, 'authentication failed')
        ) {
            return 'Database login failed. Check DB_USERNAME and DB_PASSWORD.';
        }

        if (
            str_contains($reason, 'can\'t create tcp/ip socket')
            || str_contains($reason, 'error 2002')
            || str_contains($reason, 'error 2003')
            || str_contains($reason, 'error 2004')
            || str_contains($reason, '10061')
            || str_contains($reason, '10106')
            || str_contains($reason, 'connection refused')
        ) {
            return 'Could not connect to MySQL/MariaDB. Check that MySQL is running and DB_HOST/DB_PORT are correct.';
        }

        if (
            str_contains($reason, 'could not create the backup file')
            || str_contains($reason, 'could not write the database dump')
            || str_contains($reason, 'could not flush the database dump')
            || str_contains($reason, 'permission denied')
            || str_contains($reason, 'access is denied')
        ) {
            return 'The backup folder is not writable. Check storage/app/private/backups permissions.';
        }

        return 'Database backup failed. Check server logs for details.';
    }

    private function isInsideDirectory(string $path, string $directory): bool
    {
        $path = rtrim($path, '\\/');
        $directory = rtrim($directory, '\\/');
        $prefix = $directory.DIRECTORY_SEPARATOR;

        return DIRECTORY_SEPARATOR === '\\'
            ? strncasecmp($path, $prefix, strlen($prefix)) === 0
            : str_starts_with($path, $prefix);
    }

    private function samePath(string $left, string $right): bool
    {
        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($left, $right) === 0 : $left === $right;
    }
}

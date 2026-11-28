<?php

namespace App\Services;

use RuntimeException;

class MysqlDatabaseConnection
{
    public function connectionName(): string
    {
        return (string) (config('database.backup_connection') ?: config('database.default'));
    }

    public function details(): array
    {
        $name = $this->connectionName();
        $connection = config('database.connections.'.$name);
        if (! is_array($connection) || ! in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Database backups require a MySQL or MariaDB connection.');
        }

        $database = (string) ($connection['database'] ?? '');
        if ($database === '') {
            throw new RuntimeException('The backup database name is not configured.');
        }

        return [
            'database' => $database,
            'host' => (string) ($connection['host'] ?? ''),
            'port' => (string) ($connection['port'] ?? ''),
            'username' => (string) ($connection['username'] ?? ''),
            'password' => (string) ($connection['password'] ?? ''),
        ];
    }

    public function databaseName(): string
    {
        return $this->details()['database'];
    }

    public function dumpBinary(): string
    {
        return (string) config('database.mysqldump_path', 'mysqldump');
    }

    public function mysqlBinary(): string
    {
        return (string) config('database.mysql_client_path', 'mysql');
    }

    public function createDefaultsFile(): string
    {
        $details = $this->details();
        $path = tempnam(sys_get_temp_dir(), 'rentflow-mysql-');
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary MySQL client configuration file.');
        }

        $lines = ['[client]'];
        foreach ([
            'host' => $details['host'],
            'port' => $details['port'],
            'user' => $details['username'],
            'password' => $details['password'],
        ] as $key => $value) {
            if (str_contains($value, "\n") || str_contains($value, "\r")) {
                $this->removeTemporaryFile($path);
                throw new RuntimeException('The MySQL client configuration contains an invalid value.');
            }
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
            $lines[] = $key.'="'.$escaped.'"';
        }

        $contents = implode(PHP_EOL, $lines).PHP_EOL;
        if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
            $this->removeTemporaryFile($path);
            throw new RuntimeException('Could not write a temporary MySQL client configuration file.');
        }

        return $path;
    }

    public function removeDefaultsFile(string $path): void
    {
        if (is_file($path) && ! unlink($path)) {
            throw new RuntimeException('Could not remove the temporary MySQL client configuration file.');
        }
    }

    private function removeTemporaryFile(string $path): void
    {
        if (is_file($path) && ! unlink($path)) {
            report(new RuntimeException('Could not remove a temporary MySQL client configuration file.'));
        }
    }
}

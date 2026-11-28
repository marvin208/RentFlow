<?php

namespace App\Services;

use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

class DatabaseProcessRunner
{
    public function run(
        array $command,
        mixed $input = null,
        ?callable $onOutput = null,
        ?array $environment = null
    ): void
    {
        $processEnvironment = $environment ?? self::inheritedEnvironment();
        $process = new Process($command, null, $processEnvironment === [] ? null : $processEnvironment);
        $process->setTimeout((float) config('database.backup_process_timeout', 900));
        if ($input !== null) {
            $process->setInput($input);
        }
        $process->run($onOutput);

        if (! $process->isSuccessful()) {
            throw new ProcessFailedException($process);
        }
    }

    public static function inheritedEnvironment(): array
    {
        $environment = getenv();
        if (! is_array($environment)) {
            $environment = [];
        }

        foreach (['SystemRoot', 'windir', 'PATH', 'TEMP', 'TMP'] as $name) {
            $value = getenv($name);
            if ($value === false || $value === '') {
                $value = self::serverEnvironmentValue($name);
            }
            if ($value === false || $value === '') {
                continue;
            }

            foreach (array_keys($environment) as $existingName) {
                if (strcasecmp($existingName, $name) === 0) {
                    unset($environment[$existingName]);
                }
            }
            $environment[$name] = (string) $value;
        }

        return $environment;
    }

    private static function serverEnvironmentValue(string $name): string|false
    {
        foreach ([ $_SERVER, $_ENV ] as $source) {
            foreach ($source as $key => $value) {
                if (strcasecmp((string) $key, $name) === 0 && is_string($value) && $value !== '') {
                    return $value;
                }
            }
        }

        return false;
    }
}

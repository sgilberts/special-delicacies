<?php

namespace App\Services\Deployment\Agents;

use App\Services\Deployment\Redactor;

/**
 * Run one argv step without a shell.
 *
 * An array command never passes through a shell, so nothing in the arguments
 * can be interpreted as a second command. The child's stdout and stderr are
 * streamed to the caller as they arrive, which is what feeds the live log.
 */
final class ProcessRunner
{
    /**
     * @param  list<string>  $argv
     * @param  callable(string): void|null  $onOutput
     * @return array{exit_code: int, output: string, timed_out: bool, started: bool, error: string}
     */
    public static function run(array $argv, string $cwd, int $timeout, ?callable $onOutput = null, ?string $stdin = null): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        if (! is_dir($cwd)) {
            return [
                'exit_code' => 127,
                'output' => 'The directory '.$cwd.' does not exist on this host.',
                'timed_out' => false,
                'started' => false,
                'error' => 'missing_directory',
            ];
        }

        $env = self::environment();
        $argv[0] = self::resolveBinary($argv[0], $env['PATH'] ?? '');

        $process = @proc_open($argv, $descriptors, $pipes, $cwd, $env);
        if (! is_resource($process)) {
            return [
                'exit_code' => 127,
                'output' => 'The command could not be started on this host: '.$argv[0].' is not available on the server PATH.',
                'timed_out' => false,
                'started' => false,
                'error' => 'not_started',
            ];
        }

        if ($stdin !== null && $stdin !== '') {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $deadline = microtime(true) + $timeout;
        $timedOut = false;

        while (true) {
            $read = array_filter([$pipes[1], $pipes[2]], static fn ($pipe): bool => is_resource($pipe) && ! feof($pipe));
            if ($read === []) {
                break;
            }

            $ready = $read;
            $write = null;
            $except = null;
            @stream_select($ready, $write, $except, 0, 200000);

            foreach ($ready as $pipe) {
                $chunk = (string) stream_get_contents($pipe);
                if ($chunk === '') {
                    continue;
                }
                $output .= $chunk;
                if ($onOutput !== null) {
                    foreach (preg_split('/\r?\n/', $chunk) ?: [] as $line) {
                        if (trim($line) !== '') {
                            $onOutput(Redactor::clean($line));
                        }
                    }
                }
            }

            if (microtime(true) > $deadline) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
        }

        foreach ([$pipes[1], $pipes[2]] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        $exitCode = proc_close($process);

        return [
            'exit_code' => $timedOut ? 124 : $exitCode,
            'output' => Redactor::clean(trim($output)),
            'timed_out' => $timedOut,
            'started' => true,
            'error' => $timedOut ? 'timed_out' : '',
        ];
    }

    /**
     * Run one argv step with data on standard input (used to upload a snapshot
     * patch over SSH without a shell redirect).
     *
     * @param  list<string>  $argv
     * @return array{exit_code: int, output: string, timed_out: bool, started: bool, error: string}
     */
    public static function runWithInput(array $argv, string $cwd, int $timeout, ?callable $onOutput = null, ?string $stdin = null): array
    {
        return self::run($argv, $cwd, $timeout, $onOutput, $stdin);
    }

    /** A printable form of an argv, for the log. */
    public static function describe(array $argv): string
    {
        return Redactor::clean(implode(' ', array_map(static function (string $part): string {
            return preg_match('/^[A-Za-z0-9_@%+=:,.\/-]+$/', $part) === 1 ? $part : escapeshellarg($part);
        }, $argv)));
    }

    /**
     * Build a child environment with common tool directories appended to PATH
     * so binaries like node, npm, composer and git resolve under Apache/PHP-FPM.
     *
     * @return array<string, string>
     */
    private static function environment(): array
    {
        $env = [];
        foreach (array_merge($_ENV, getenv()) as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $env[$key] = (string) $value;
            }
        }

        $sep = DIRECTORY_SEPARATOR === '\\' ? ';' : ':';
        $current = $env['PATH'] ?? $env['Path'] ?? '';
        $parts = array_values(array_filter(array_map('trim', explode($sep, $current)), static fn (string $dir): bool => $dir !== ''));

        foreach (self::commonBinaryDirs() as $dir) {
            if (is_dir($dir) && ! in_array($dir, $parts, true)) {
                $parts[] = $dir;
            }
        }

        $path = implode($sep, $parts);
        $env['PATH'] = $path;
        if (DIRECTORY_SEPARATOR === '\\') {
            $env['Path'] = $path;
        }

        return $env;
    }

    /** Resolve a bare command name (e.g. php, node) against the augmented PATH. */
    private static function resolveBinary(string $binary, string $path): string
    {
        if ($binary === '' || str_contains($binary, '/') || str_contains($binary, '\\')) {
            return $binary;
        }

        if ($binary === 'php' && PHP_SAPI === 'cli' && defined('PHP_BINARY') && PHP_BINARY !== '' && is_file(PHP_BINARY)) {
            return PHP_BINARY;
        }

        $sep = DIRECTORY_SEPARATOR === '\\' ? ';' : ':';
        $extensions = DIRECTORY_SEPARATOR === '\\' ? ['.exe', '.cmd', '.bat', ''] : [''];

        foreach (array_filter(explode($sep, $path)) as $dir) {
            $dir = rtrim($dir, '/\\');
            foreach ($extensions as $ext) {
                $candidate = $dir.DIRECTORY_SEPARATOR.$binary.$ext;
                if (is_file($candidate) && (DIRECTORY_SEPARATOR === '\\' || is_executable($candidate))) {
                    return $candidate;
                }
            }
        }

        return $binary;
    }

    /** @return list<string> */
    private static function commonBinaryDirs(): array
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return [
                'C:\\ServBay\\bin',
                'C:\\ServBay\\packages\\node\\current',
                'C:\\Program Files\\nodejs',
                'C:\\Program Files\\Git\\cmd',
            ];
        }

        $dirs = ['/usr/local/bin', '/usr/bin', '/bin', '/opt/homebrew/bin'];
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            $dirs[] = $home.'/.local/bin';
            $dirs[] = $home.'/.composer/vendor/bin';
            $nvmBins = @glob($home.'/.nvm/versions/node/*/bin');
            if (is_array($nvmBins) && $nvmBins !== []) {
                rsort($nvmBins);
                foreach ($nvmBins as $bin) {
                    $dirs[] = $bin;
                }
            }
        }

        return $dirs;
    }
}

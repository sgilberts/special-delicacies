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

        $process = @proc_open($argv, $descriptors, $pipes, $cwd);
        if (! is_resource($process)) {
            return [
                'exit_code' => 127,
                'output' => 'The command could not be started on this host: '.$argv[0].' is not available or the directory is missing.',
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
}

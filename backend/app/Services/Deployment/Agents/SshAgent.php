<?php

namespace App\Services\Deployment\Agents;

use App\Models\DeploymentEnvironment;
use App\Services\Deployment\ApprovedOperations;
use App\Services\Deployment\Redactor;
use RuntimeException;

/**
 * The agent for a host reached over SSH: a VPS, a staging server or shared
 * hosting that grants shell access.
 *
 * Only the approved operations run, each argument is escaped, the connection is
 * non-interactive (BatchMode) so a missing key fails instead of hanging, and
 * the key exists only as a 0600 temporary file for the duration of the call.
 */
final class SshAgent implements DeploymentAgent
{
    use ParsesOperationOutput;

    public function mode(): string
    {
        return DeploymentEnvironment::AGENT_SSH;
    }

    public function run(DeploymentEnvironment $env, string $operation, array $params = [], ?callable $onOutput = null): AgentResult
    {
        if (! ApprovedOperations::isApproved($operation)) {
            return AgentResult::failure('That operation is not approved for deployment.');
        }

        $key = $this->materialiseKey($env);
        try {
            if ($operation === ApprovedOperations::REPO_BACKUP) {
                return $this->backup($env, $key, $onOutput);
            }

            $strict = $operation !== ApprovedOperations::PROBE;
            $steps = [];
            $ok = true;

            foreach (ApprovedOperations::commands($operation, $env, $params) as $command) {
                $step = $this->execute($env, $key, $command, $operation, $onOutput);
                $steps[] = $step;
                if (! $step['ok'] && $strict) {
                    $ok = false;
                    break;
                }
            }

            $data = $this->parse($operation, $steps);

            if ($operation === ApprovedOperations::PROBE) {
                $capabilities = [];
                foreach ($steps as $step) {
                    $capabilities[$step['key']] = $step['ok'];
                }
                $data['capabilities'] = $capabilities;
                $ok = ($capabilities['worktree'] ?? false) === true;
            }

            return $ok
                ? AgentResult::success($steps, $data)
                : AgentResult::failure($this->failureMessage($operation, $steps), $steps, $data);
        } finally {
            if ($key !== null) {
                @unlink($key);
            }
        }
    }

    /**
     * @param  array{key: string, cwd: string, argv: list<string>}  $command
     * @return array{key: string, command: string, exit_code: int, output: string, ok: bool}
     */
    private function execute(DeploymentEnvironment $env, ?string $key, array $command, string $operation, ?callable $onOutput): array
    {
        $remote = 'cd '.escapeshellarg($command['cwd']).' && '.implode(' ', array_map('escapeshellarg', $command['argv']));
        $onOutput?->__invoke('$ ssh '.Redactor::clean($this->target($env)).' — '.ProcessRunner::describe($command['argv']));

        $result = $this->ssh($env, $key, $remote, ApprovedOperations::timeout($operation), $onOutput);

        return [
            'key' => $command['key'],
            'command' => ProcessRunner::describe($command['argv']),
            'exit_code' => $result['exit_code'],
            'output' => mb_substr($result['output'], 0, 8000),
            'ok' => $result['exit_code'] === 0,
        ];
    }

    /**
     * Snapshot before a synchronisation, written on the remote host inside
     * `.git` so it is never tracked and never served.
     */
    private function backup(DeploymentEnvironment $env, ?string $key, ?callable $onOutput): AgentResult
    {
        $project = rtrim((string) $env->project_dir, '/');
        $base = $project.'/.git/deployment-backups';
        $path = $base.'/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
        $steps = [];

        $head = $this->ssh($env, $key, 'cd '.escapeshellarg($project).' && git rev-parse HEAD', 60, $onOutput);
        if ($head['exit_code'] !== 0) {
            return AgentResult::failure('The deployed commit could not be read over SSH: '.mb_substr(trim($head['output']), -400));
        }

        $diff = $this->ssh($env, $key, 'cd '.escapeshellarg($project).' && git diff HEAD', 180, $onOutput);
        if ($diff['exit_code'] !== 0) {
            return AgentResult::failure('The working tree could not be captured for the snapshot over SSH.');
        }

        $mkdir = $this->ssh($env, $key, 'mkdir -p '.escapeshellarg($path), 60, $onOutput);
        $steps[] = [
            'key' => 'mkdir',
            'command' => 'mkdir -p '.Redactor::clean($path),
            'exit_code' => $mkdir['exit_code'],
            'output' => $mkdir['output'],
            'ok' => $mkdir['exit_code'] === 0,
        ];
        if ($mkdir['exit_code'] !== 0) {
            return AgentResult::failure('A snapshot directory could not be created on the remote host.', $steps);
        }

        $upload = $this->ssh(
            $env,
            $key,
            'cat > '.escapeshellarg($path.'/working-tree.patch'),
            120,
            $onOutput,
            $diff['output'],
        );
        $steps[] = [
            'key' => 'patch',
            'command' => 'cat > '.Redactor::clean($path.'/working-tree.patch'),
            'exit_code' => $upload['exit_code'],
            'output' => $upload['output'],
            'ok' => $upload['exit_code'] === 0,
        ];

        $preserved = [];
        foreach (['.env', 'backend/.env', 'frontend/.env', 'frontend/.env.local'] as $relative) {
            $source = $project.'/'.$relative;
            $target = $path.'/'.str_replace('/', '-', $relative);
            $copy = $this->ssh(
                $env,
                $key,
                'test -f '.escapeshellarg($source).' && cp '.escapeshellarg($source).' '.escapeshellarg($target),
                60,
            );
            if ($copy['exit_code'] === 0) {
                $preserved[] = $relative;
            }
        }

        $onOutput?->__invoke('Snapshot written to '.Redactor::clean($path));

        return AgentResult::success($steps, [
            'path' => $path,
            'commit' => trim($head['output']),
            'patch_bytes' => strlen($diff['output']),
            'preserved' => $preserved,
        ]);
    }

    /**
     * Run one remote command line over SSH. The line is built only from
     * escaped approved arguments, so the remote shell never sees user input.
     *
     * @return array{exit_code: int, output: string}
     */
    private function ssh(DeploymentEnvironment $env, ?string $key, string $remote, int $timeout, ?callable $onOutput = null, ?string $stdin = null): array
    {
        $argv = [
            'ssh',
            '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=accept-new',
            '-o', 'ConnectTimeout=15',
            '-o', 'ServerAliveInterval=15',
            '-p', (string) ($env->agent_port ?: 22),
        ];
        if ($key !== null) {
            $argv[] = '-i';
            $argv[] = $key;
        }
        $argv[] = $this->target($env);
        $argv[] = $remote;

        return ProcessRunner::runWithInput($argv, sys_get_temp_dir(), $timeout, $onOutput, $stdin);
    }

    private function target(DeploymentEnvironment $env): string
    {
        $endpoint = trim((string) $env->endpoint);
        $user = trim((string) $env->ssh_user);

        if ($endpoint === '') {
            throw new RuntimeException('This environment has no SSH endpoint configured.');
        }

        return $user !== '' && ! str_contains($endpoint, '@') ? $user.'@'.$endpoint : $endpoint;
    }

    /** Write the stored private key to a 0600 temporary file for this call only. */
    private function materialiseKey(DeploymentEnvironment $env): ?string
    {
        $key = trim((string) $env->ssh_private_key);
        if ($key === '') {
            return null;
        }

        $directory = storage_path('app/deployment/keys');
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The deployment key directory could not be created.');
        }

        $path = $directory.'/'.bin2hex(random_bytes(8));
        if (file_put_contents($path, str_ends_with($key, "\n") ? $key : $key."\n") === false) {
            throw new RuntimeException('The deployment key could not be written for this operation.');
        }
        @chmod($path, 0600);

        return $path;
    }

    /** @param list<array{key: string, command: string, exit_code: int, output: string, ok: bool}> $steps */
    private function failureMessage(string $operation, array $steps): string
    {
        foreach ($steps as $step) {
            if ($step['ok']) {
                continue;
            }
            $detail = trim($step['output']);

            return sprintf(
                '%s failed at “%s” (exit %d).%s',
                $operation,
                $step['key'],
                $step['exit_code'],
                $detail !== '' ? ' '.mb_substr($detail, -600) : '',
            );
        }

        return $operation.' did not complete.';
    }
}

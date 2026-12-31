<?php

namespace App\Services\Deployment\Agents;

use App\Models\DeploymentEnvironment;
use App\Services\Deployment\ApprovedOperations;
use App\Services\Deployment\Redactor;
use RuntimeException;

/**
 * The agent for the host that runs this Laravel application.
 *
 * A VPS, a staging box or a container where the project directory lives on the
 * same filesystem needs no extra software: the server process is the agent.
 * A ServBay Windows machine or a separate shared-hosting account uses the
 * signed HTTP agent instead.
 */
final class LocalAgent implements DeploymentAgent
{
    use ParsesOperationOutput;

    public function mode(): string
    {
        return DeploymentEnvironment::AGENT_LOCAL;
    }

    public function run(DeploymentEnvironment $env, string $operation, array $params = [], ?callable $onOutput = null): AgentResult
    {
        if (! ApprovedOperations::isApproved($operation)) {
            return AgentResult::failure('That operation is not approved for deployment.');
        }

        if ($operation === ApprovedOperations::REPO_BACKUP) {
            return $this->backup($env, $onOutput);
        }

        $strict = $operation !== ApprovedOperations::PROBE;
        $steps = [];
        $ok = true;

        foreach (ApprovedOperations::commands($operation, $env, $params) as $command) {
            $step = $this->execute($command, $operation, $onOutput);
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

        if ($ok) {
            return AgentResult::success($steps, $data);
        }

        return AgentResult::failure($this->failureMessage($operation, $steps), $steps, $data);
    }

    /**
     * @param  array{key: string, cwd: string, argv: list<string>}  $command
     * @return array{key: string, command: string, exit_code: int, output: string, ok: bool}
     */
    private function execute(array $command, string $operation, ?callable $onOutput): array
    {
        $cwd = is_dir($command['cwd']) ? $command['cwd'] : sys_get_temp_dir();
        $onOutput?->__invoke('$ '.ProcessRunner::describe($command['argv']));

        $result = ProcessRunner::run($command['argv'], $cwd, ApprovedOperations::timeout($operation), $onOutput);

        if (! $result['started'] && ! is_dir($command['cwd'])) {
            $result['output'] = 'The directory '.$command['cwd'].' does not exist on this host.';
        }

        return [
            'key' => $command['key'],
            'command' => ProcessRunner::describe($command['argv']),
            'exit_code' => $result['exit_code'],
            'output' => mb_substr($result['output'], 0, 8000),
            'ok' => $result['exit_code'] === 0,
        ];
    }

    /**
     * Snapshot before a synchronisation: the working-tree diff as a patch, the
     * current commit, and copies of the environment files. It lives inside
     * `.git`, so it is never tracked and never served.
     */
    private function backup(DeploymentEnvironment $env, ?callable $onOutput): AgentResult
    {
        $project = rtrim((string) $env->project_dir, '/');
        $steps = [];

        try {
            $path = $this->backupDirectory($project);
        } catch (RuntimeException $exception) {
            return AgentResult::failure($exception->getMessage());
        }

        $diff = ProcessRunner::run(['git', '-C', $project, 'diff', 'HEAD'], $project, 120, $onOutput);
        $steps[] = [
            'key' => 'diff',
            'command' => ProcessRunner::describe(['git', '-C', $project, 'diff', 'HEAD']),
            'exit_code' => $diff['exit_code'],
            'output' => $diff['output'],
            'ok' => $diff['exit_code'] === 0,
        ];
        if ($diff['exit_code'] !== 0) {
            return AgentResult::failure('The working tree could not be captured for the snapshot.', $steps);
        }

        $patch = $path.DIRECTORY_SEPARATOR.'working-tree.patch';
        file_put_contents($patch, $diff['output']);

        $head = ProcessRunner::run(['git', '-C', $project, 'rev-parse', 'HEAD'], $project, 60);
        $commit = trim($head['output']);

        $preserved = [];
        foreach (['.env', 'backend/.env', 'frontend/.env', 'frontend/.env.local'] as $relative) {
            $source = $project.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (! is_file($source)) {
                continue;
            }
            $target = $path.DIRECTORY_SEPARATOR.str_replace('/', '-', $relative);
            if (copy($source, $target)) {
                $preserved[] = $relative;
            }
        }

        $onOutput?->__invoke('Snapshot written to '.Redactor::clean($path));

        return AgentResult::success($steps, [
            'path' => $path,
            'commit' => $commit,
            'patch_bytes' => strlen($diff['output']),
            'preserved' => $preserved,
        ]);
    }

    private function backupDirectory(string $project): string
    {
        if (! is_dir($project)) {
            throw new RuntimeException('The project directory does not exist on this host.');
        }

        $base = $project.'/.git/deployment-backups';
        if (! is_dir($base) && ! @mkdir($base, 0755, true) && ! is_dir($base)) {
            throw new RuntimeException('A snapshot directory could not be created inside the project.');
        }

        $path = $base.'/'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
        if (! @mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new RuntimeException('A snapshot directory could not be created inside the project.');
        }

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

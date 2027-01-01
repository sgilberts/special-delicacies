<?php

namespace App\Services\Deployment;

use App\Models\DeploymentEnvironment;
use App\Models\User;
use App\Services\Deployment\Agents\AgentFactory;
use App\Services\Deployment\Agents\AgentResult;
use App\Services\Deployment\Agents\DeploymentAgent;
use Throwable;

/**
 * Build the application in one environment using the project's own commands.
 *
 * Frontend: the package manager is detected from the committed lockfile and the
 * production build is the project's own `build` script. Backend: dependencies
 * are installed from `composer.lock` with production-safe flags, validated, and
 * the application is asked to boot. Nothing here migrates, seeds or resets a
 * database — a build never changes data.
 */
final class BuildService
{
    public const SCOPE_FRONTEND = 'frontend';

    public const SCOPE_BACKEND = 'backend';

    public const SCOPE_FULL = 'full';

    public const SCOPES = [self::SCOPE_FRONTEND, self::SCOPE_BACKEND, self::SCOPE_FULL];

    public function __construct(
        private readonly AgentFactory $agents,
        private readonly RepositoryStatusService $status,
    ) {}

    /**
     * @param  array{checks?: bool, build_dir?: string}  $options
     * @param  callable(string): void|null  $onOutput
     * @return array{ok: bool, code: string, message: string, report: array<string, mixed>, operation_id: int|null}
     */
    public function build(DeploymentEnvironment $environment, string $scope, ?User $actor, array $options = [], ?callable $onOutput = null): array
    {
        if (! in_array($scope, self::SCOPES, true)) {
            return $this->result(false, 'invalid_scope', 'That build scope is not supported.', []);
        }

        if (! $environment->is_active) {
            return $this->result(false, 'inactive', 'This environment is inactive. Activate it before building.', []);
        }

        $agent = $this->agents->for($environment);
        $wantsFrontend = in_array($scope, [self::SCOPE_FRONTEND, self::SCOPE_FULL], true);
        $wantsBackend = in_array($scope, [self::SCOPE_BACKEND, self::SCOPE_FULL], true);
        $withChecks = (bool) ($options['checks'] ?? false);
        $buildDir = trim((string) ($options['build_dir'] ?? 'dist')) ?: 'dist';

        // The lock is taken before anything is read or run. Probing the
        // environment first would let a slow read finish after a concurrent
        // operation released the lock, and the two would then run together.
        $run = DeploymentRun::start('build.'.$scope, $environment, $actor, $environment->reference());
        if ($onOutput !== null) {
            $run->listen($onOutput);
        }
        $startedAt = microtime(true);

        $status = $this->status->status($environment);
        $probe = $agent->run($environment, ApprovedOperations::PROBE);
        $report = [
            'scope' => $scope,
            'environment' => $environment->name,
            'environment_type' => $environment->type,
            'branch' => $status['repository']['branch'] ?? $environment->branch,
            'commit' => $status['deployed']['commit'] ?? null,
            'commit_short' => $status['deployed']['short'] ?? null,
            'remote_commit' => $status['remote']['commit'] ?? null,
            'synchronisation_required' => (bool) ($status['updates']['available'] ?? false),
            'checks_requested' => $withChecks,
            'tools' => (array) ($probe->data['versions'] ?? []),
            'build_dir' => $buildDir,
            'steps' => [],
            'warnings' => [],
            'assets' => ['verified' => false, 'path' => $environment->frontendRelative().'/'.$buildDir.'/index.html'],
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'duration_ms' => 0,
        ];

        if (($report['commit'] ?? null) !== null) {
            $run->operation->forceFill(['previous_commit' => mb_substr((string) $report['commit'], 0, 64)])->save();
        }

        if (! ($status['connection']['ok'] ?? false)) {
            return $this->fail($run, $environment, 'unreachable', (string) ($status['connection']['message'] ?? 'The environment could not be read.'), $report);
        }

        if (! $probe->ok) {
            return $this->fail($run, $environment, 'unreachable', 'The environment tools could not be probed: '.$this->reason($probe), $report);
        }

        $run->log(sprintf('Building %s in %s at commit %s.', $scope, $environment->name, $report['commit_short'] ?? 'unknown'));

        if ($report['synchronisation_required']) {
            $run->log('Note: the environment is behind GitHub. Build the deployed commit as-is, or synchronise first.');
            $report['warnings'][] = 'The environment is behind GitHub; this build used the deployed commit.';
        }

        try {
            $manager = 'npm';
            $scripts = [];

            if ($wantsFrontend) {
                $inspect = $agent->run($environment, ApprovedOperations::FRONTEND_INSPECT);
                if (! $inspect->ok) {
                    return $this->fail($run, $environment, 'frontend_missing', 'The frontend directory could not be read: '.$this->reason($inspect), $report);
                }
                $data = $inspect->data;
                if (isset($data['error'])) {
                    return $this->fail($run, $environment, 'frontend_missing', (string) $data['error'], $report);
                }
                $manager = match ($data['lock'] ?? null) {
                    'pnpm-lock.yaml' => 'pnpm',
                    'yarn.lock' => 'yarn',
                    default => 'npm',
                };
                $scripts = is_array($data['scripts'] ?? null) ? $data['scripts'] : [];
                $report['package_manager'] = $manager;
                $report['frontend_scripts'] = array_keys($scripts);

                if (! isset($scripts['build'])) {
                    return $this->fail($run, $environment, 'frontend_build_script_missing', 'The frontend package.json has no “build” script, so no production build can be run.', $report);
                }

                if (! $this->step($run, $agent, $environment, ApprovedOperations::FRONTEND_INSTALL, [
                    'package_manager' => $manager,
                    'locked' => ($data['lock'] ?? null) !== null,
                ], $report, 'Frontend dependencies')) {
                    $exit = $report['steps'][array_key_last($report['steps'])]['exit_code'] ?? 1;
                    $message = $exit === 127
                        ? "Frontend dependencies could not be installed because {$manager} / Node.js is not available on this host. Install Node.js on the server (or add it to PATH), or build frontend assets locally/in CI and deploy them."
                        : 'Frontend dependencies could not be installed.';

                    return $this->fail($run, $environment, 'frontend_install_failed', $message, $report);
                }

                if ($withChecks && isset($scripts['typecheck'])) {
                    if (! $this->step($run, $agent, $environment, ApprovedOperations::FRONTEND_TYPECHECK, ['package_manager' => $manager], $report, 'TypeScript check')) {
                        return $this->fail($run, $environment, 'typecheck_failed', 'The TypeScript check reported errors.', $report);
                    }
                }

                if ($withChecks && isset($scripts['lint'])) {
                    if (! $this->step($run, $agent, $environment, ApprovedOperations::FRONTEND_LINT, ['package_manager' => $manager], $report, 'Lint check')) {
                        return $this->fail($run, $environment, 'lint_failed', 'The lint check reported problems.', $report);
                    }
                }

                if (! $this->step($run, $agent, $environment, ApprovedOperations::FRONTEND_BUILD, ['package_manager' => $manager], $report, 'Frontend build')) {
                    $exit = $report['steps'][array_key_last($report['steps'])]['exit_code'] ?? 1;
                    $message = $exit === 127
                        ? "The frontend build could not run because {$manager} / Node.js is not available on this host. Install Node.js on the server (or add it to PATH), or build frontend assets locally/in CI and deploy them."
                        : 'The frontend build failed.';

                    return $this->fail($run, $environment, 'frontend_build_failed', $message, $report);
                }

                if (! $this->step($run, $agent, $environment, ApprovedOperations::VERIFY_ASSETS, ['build_dir' => $buildDir], $report, 'Generated assets')) {
                    return $this->fail($run, $environment, 'assets_missing', 'The build finished but '.$report['assets']['path'].' was not produced.', $report);
                }
                $report['assets']['verified'] = true;
            }

            if ($wantsBackend) {
                $inspect = $agent->run($environment, ApprovedOperations::BACKEND_INSPECT);
                if (! $inspect->ok) {
                    return $this->fail($run, $environment, 'backend_missing', 'The backend directory could not be read: '.$this->reason($inspect), $report);
                }
                $data = $inspect->data;
                $report['backend'] = $data;

                if (! ($data['composer'] ?? false) || ! ($data['lock'] ?? false)) {
                    return $this->fail($run, $environment, 'backend_incomplete', 'composer.json and composer.lock are both required in the backend directory before it can be prepared.', $report);
                }
                if (! ($data['env'] ?? false)) {
                    $report['warnings'][] = 'The backend has no .env file yet. Configuration checks may fail until the server environment file exists.';
                }

                if (! $this->step($run, $agent, $environment, ApprovedOperations::BACKEND_INSTALL, [], $report, 'Backend dependencies (composer install --no-dev)')) {
                    return $this->fail($run, $environment, 'backend_install_failed', 'Backend dependencies could not be installed from composer.lock.', $report);
                }

                if (! $this->step($run, $agent, $environment, ApprovedOperations::BACKEND_VALIDATE, [], $report, 'Composer configuration check')) {
                    return $this->fail($run, $environment, 'backend_validate_failed', 'Composer reported a problem with the backend configuration.', $report);
                }

                if (! $this->step($run, $agent, $environment, ApprovedOperations::BACKEND_BOOT, [], $report, 'Backend boot check')) {
                    return $this->fail($run, $environment, 'backend_boot_failed', 'The backend application could not boot after preparation.', $report);
                }
            }

            $report['finished_at'] = now()->toIso8601String();
            $report['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

            $environment->forceFill([
                'last_build_at' => now(),
                'last_build_status' => 'success',
                'last_build_scope' => $scope,
            ])->save();

            $message = sprintf(
                '%s build completed in %s at commit %s.',
                ucfirst($scope),
                $environment->name,
                $report['commit_short'] ?? 'unknown',
            );

            $operation = $run->finish(true, $message, '', ['report' => $report], $environment);

            return $this->result(true, 'built', $message, $report, $operation->id);
        } catch (Throwable $exception) {
            return $this->fail($run, $environment, 'exception', 'The build could not complete: '.$exception->getMessage(), $report);
        }
    }

    /**
     * Run one approved step, append it to the report, and report whether it
     * succeeded.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $report
     */
    private function step(
        DeploymentRun $run,
        DeploymentAgent $agent,
        DeploymentEnvironment $environment,
        string $operation,
        array $params,
        array &$report,
        string $label,
    ): bool {
        $run->log('→ '.$label);
        $started = microtime(true);
        $result = $agent->run($environment, $operation, $params, $run->log(...));
        $duration = (int) round((microtime(true) - $started) * 1000);

        $report['steps'][] = [
            'key' => $operation,
            'label' => $label,
            'ok' => $result->ok,
            'duration_ms' => $duration,
            'exit_code' => $result->failedStep()['exit_code'] ?? 0,
            'output' => mb_substr($result->output(), -4000),
            'error' => $result->ok ? null : $result->error,
        ];

        return $result->ok;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{ok: bool, code: string, message: string, report: array<string, mixed>, operation_id: int|null}
     */
    private function fail(DeploymentRun $run, DeploymentEnvironment $environment, string $code, string $message, array $report): array
    {
        $run->log($message);
        $report['finished_at'] = now()->toIso8601String();

        $environment->forceFill([
            'last_build_at' => now(),
            'last_build_status' => 'failed',
            'last_build_scope' => $report['scope'] ?? null,
        ])->save();

        $operation = $run->finish(false, 'Build failed: '.$code, $message, ['report' => $report], $environment);

        return $this->result(false, $code, $message, $report, $operation->id);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{ok: bool, code: string, message: string, report: array<string, mixed>, operation_id: int|null}
     */
    private function result(bool $ok, string $code, string $message, array $report, ?int $operationId = null): array
    {
        return ['ok' => $ok, 'code' => $code, 'message' => $message, 'report' => $report, 'operation_id' => $operationId];
    }

    private function reason(AgentResult $result): string
    {
        if ($result->error !== '') {
            return $result->error;
        }
        $failed = $result->failedStep();

        return $failed !== null ? mb_substr(trim((string) $failed['output']), -400) : 'no detail was returned.';
    }
}

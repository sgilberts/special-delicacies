<?php

namespace App\Services\Deployment;

use App\Models\DeploymentEnvironment;
use App\Models\DeploymentGitHubSetting;
use App\Models\User;
use App\Services\Deployment\Agents\AgentFactory;
use App\Services\Deployment\Agents\AgentResult;
use Throwable;

/**
 * Bring an environment up to the remote branch, safely.
 *
 * The order is deliberate and never varies: read the working tree, take a
 * snapshot, fetch, fast-forward, verify the new commit. A dirty working tree
 * stops the run unless the administrator explicitly approved a snapshot, and
 * the merge is `--ff-only` so a diverged branch is reported rather than forced.
 * No command here resets, cleans or deletes anything, and ignored files such
 * as `.env`, `storage/` and uploads are never touched by a merge.
 */
final class GitSyncService
{
    public function __construct(
        private readonly AgentFactory $agents,
        private readonly RepositoryStatusService $status,
    ) {}

    /**
     * @param  array{allow_snapshot?: bool, confirm?: string}  $options
     * @param  callable(string): void|null  $onOutput
     * @return array{ok: bool, code: string, message: string, data: array<string, mixed>, operation_id: int|null}
     */
    public function sync(DeploymentEnvironment $environment, ?User $actor, array $options = [], ?callable $onOutput = null): array
    {
        if (! $environment->is_active) {
            return $this->result(false, 'inactive', 'This environment is inactive. Activate it before synchronising.');
        }

        $settings = DeploymentGitHubSetting::current();
        $branch = $environment->branch ?: $settings->branch;
        $cloneUrl = $settings->authenticatedUrl((string) ($environment->repository_url ?: $settings->repository_url));
        $agent = $this->agents->for($environment);

        // The lock is taken before anything is read or run. Probing the
        // environment first would let a slow read finish after a concurrent
        // operation released the lock, and the two would then run together.
        $run = DeploymentRun::start('github.sync', $environment, $actor, $environment->reference());
        if ($onOutput !== null) {
            $run->listen($onOutput);
        }
        $run->log('Synchronising '.$environment->name.' to '.$branch.' from '.DeploymentGitHubSetting::stripCredential((string) ($environment->repository_url ?: $settings->repository_url)));

        $before = $this->status->status($environment);
        if (! ($before['connection']['ok'] ?? false)) {
            return $this->fail($run, $environment, 'unreachable', (string) ($before['connection']['message'] ?? 'The environment could not be read.'), '', ['environment' => $before['environment']]);
        }

        $previous = (string) ($before['deployed']['commit'] ?? '');
        $remote = (string) ($before['remote']['commit'] ?? '');
        $dirty = (array) ($before['deployed']['dirty'] ?? []);

        if ($previous !== '') {
            $run->operation->forceFill(['previous_commit' => mb_substr($previous, 0, 64)])->save();
        }

        if ($dirty !== [] && ! ($options['allow_snapshot'] ?? false)) {
            return $this->fail(
                $run,
                $environment,
                'local_changes',
                sprintf(
                    '%d local file(s) have uncommitted changes in %s. Review them, or approve a snapshot so they are stored before synchronising.',
                    count($dirty),
                    $environment->name,
                ),
                $previous,
                [
                    'dirty_files' => $dirty,
                    'remote_commit' => $remote,
                    'updates' => $before['updates'],
                ],
            );
        }

        try {
            $snapshot = $agent->run($environment, ApprovedOperations::REPO_BACKUP, [], $run->log(...));
            if (! $snapshot->ok) {
                return $this->fail($run, $environment, 'snapshot_failed', 'The pre-synchronisation snapshot could not be created: '.$this->reason($snapshot), $previous);
            }
            $run->log('Snapshot: '.($snapshot->data['path'] ?? 'created'));

            if ($dirty !== []) {
                $stash = $agent->run($environment, ApprovedOperations::REPO_STASH, ['label' => 'pre-sync '.now()->toIso8601String()], $run->log(...));
                if (! $stash->ok) {
                    return $this->fail($run, $environment, 'stash_failed', 'Local changes could not be stored before synchronising: '.$this->reason($stash), $previous, ['snapshot' => $snapshot->data]);
                }
                $run->log('Local changes stored as a stash entry (recoverable with git stash pop).');
            }

            $fetch = $agent->run($environment, ApprovedOperations::REPO_FETCH, ['branch' => $branch, 'url' => $cloneUrl], $run->log(...));
            if (! $fetch->ok) {
                return $this->fail($run, $environment, 'fetch_failed', 'GitHub could not be fetched: '.$this->reason($fetch), $previous, ['snapshot' => $snapshot->data]);
            }

            $compare = $agent->run($environment, ApprovedOperations::REPO_COMPARE);
            $commits = (array) ($compare->data['commits'] ?? []);
            $files = (array) ($compare->data['files'] ?? []);

            if ($commits === []) {
                $run->log('The environment is already on the latest commit.');

                return $this->success($run, $environment, 'already_current', 'Already up to date on '.$branch.'.', [
                    'previous_commit' => $previous,
                    'new_commit' => $previous,
                    'commits' => [],
                    'files' => [],
                    'snapshot' => $snapshot->data,
                    'stashed' => $dirty !== [],
                ], $previous);
            }

            $run->log(sprintf('%d new commit(s) and %d changed file(s) to apply.', count($commits), count($files)));

            $merge = $agent->run($environment, ApprovedOperations::REPO_SYNC, [], $run->log(...));
            if (! $merge->ok) {
                return $this->fail(
                    $run,
                    $environment,
                    'diverged',
                    'The branch has diverged from the deployed commit, so a fast-forward was refused. The previous release is untouched and the snapshot is available. Resolve the divergence on the server, then synchronise again. '.$this->reason($merge),
                    $previous,
                    ['snapshot' => $snapshot->data, 'commits' => $commits, 'files' => $files],
                );
            }

            $after = $agent->run($environment, ApprovedOperations::REPO_STATUS);
            $newHead = (string) ($after->data['head'] ?? '');
            if (! $after->ok || $newHead === '') {
                return $this->fail($run, $environment, 'verification_failed', 'The synchronisation ran but the new commit could not be verified.', $previous, ['snapshot' => $snapshot->data]);
            }

            $run->log('Verified: the environment is now on commit '.substr($newHead, 0, 7).'.');

            return $this->success($run, $environment, 'synchronised', sprintf(
                'Synchronised %s to %s (%d commit(s) applied).',
                $environment->name,
                substr($newHead, 0, 7),
                count($commits),
            ), [
                'previous_commit' => $previous,
                'new_commit' => $newHead,
                'commits' => $commits,
                'files' => $files,
                'snapshot' => $snapshot->data,
                'stashed' => $dirty !== [],
                'deployed_commit_matches' => $newHead === $remote || $remote === '',
            ], $newHead);
        } catch (Throwable $exception) {
            return $this->fail($run, $environment, 'exception', 'The synchronisation could not complete: '.$exception->getMessage(), $previous);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, code: string, message: string, data: array<string, mixed>, operation_id: int|null}
     */
    private function success(DeploymentRun $run, DeploymentEnvironment $environment, string $code, string $message, array $data, string $newCommit): array
    {
        $environment->forceFill([
            'deployed_commit' => $newCommit !== '' ? $newCommit : $environment->deployed_commit,
            'deployed_commit_at' => $newCommit !== '' ? now() : $environment->deployed_commit_at,
            'last_sync_at' => now(),
            'connection_status' => DeploymentEnvironment::STATUS_CONNECTED,
            'connection_detail' => mb_substr($message, 0, 500),
        ])->save();

        $run->operation->forceFill([
            'new_commit' => $newCommit !== '' ? mb_substr($newCommit, 0, 64) : null,
        ])->save();

        $operation = $run->finish(true, $message, '', $data, $environment);

        return $this->result(true, $code, $message, $data, $operation->id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, code: string, message: string, data: array<string, mixed>, operation_id: int|null}
     */
    private function fail(DeploymentRun $run, DeploymentEnvironment $environment, string $code, string $message, string $previous, array $data = []): array
    {
        $run->log($message);
        $environment->forceFill([
            'connection_status' => $code === 'fetch_failed' || $code === 'unreachable'
                ? DeploymentEnvironment::STATUS_DISCONNECTED
                : $environment->connection_status,
            'connection_detail' => mb_substr($message, 0, 500),
        ])->save();

        $operation = $run->finish(false, 'Synchronisation failed: '.$code, $message, array_merge($data, ['previous_commit' => $previous]), $environment);

        return $this->result(false, $code, $message, array_merge($data, ['previous_commit' => $previous]), $operation->id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, code: string, message: string, data: array<string, mixed>, operation_id: int|null}
     */
    private function result(bool $ok, string $code, string $message, array $data = [], ?int $operationId = null): array
    {
        return ['ok' => $ok, 'code' => $code, 'message' => $message, 'data' => $data, 'operation_id' => $operationId];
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

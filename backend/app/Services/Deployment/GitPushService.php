<?php

namespace App\Services\Deployment;

use App\Models\DeploymentEnvironment;
use App\Models\DeploymentGitHubSetting;
use App\Models\User;
use App\Services\Deployment\Agents\AgentFactory;
use App\Services\Deployment\Agents\AgentResult;
use Throwable;

/**
 * Commit safe working-tree changes and push them to the remote branch.
 *
 * Sensitive files (`.env`, `.env.*` other than `.env.example`, `*.env`,
 * `.DS_Store`, and private SSH key filenames) are automatically unstaged before
 * committing so secrets are never pushed to GitHub. The push is never forced.
 */
final class GitPushService
{
    public function __construct(
        private readonly AgentFactory $agents,
        private readonly RepositoryStatusService $status,
    ) {}

    /**
     * @param  callable(string): void|null  $onOutput
     * @return array{ok: bool, code: string, message: string, data: array<string, mixed>, operation_id: int|null}
     */
    public function push(DeploymentEnvironment $environment, ?User $actor, string $commitMessage, ?callable $onOutput = null): array
    {
        if (! $environment->is_active) {
            return $this->result(false, 'inactive', 'This environment is inactive. Activate it before pushing.');
        }

        $commitMessage = trim($commitMessage);
        if (mb_strlen($commitMessage) < 3) {
            return $this->result(false, 'invalid_message', 'Enter a commit message of at least 3 characters.');
        }

        $settings = DeploymentGitHubSetting::current();
        $branch = $environment->branch ?: $settings->branch;
        $rawUrl = (string) ($environment->repository_url ?: $settings->repository_url);
        $cloneUrl = $settings->authenticatedUrl($rawUrl);
        $agent = $this->agents->for($environment);

        // Lock first so a concurrent sync/build/push cannot race this run.
        $run = DeploymentRun::start('github.push', $environment, $actor, $environment->reference());
        if ($onOutput !== null) {
            $run->listen($onOutput);
        }
        $run->log('Preparing commit and push from '.$environment->name.' to '.$branch.' at '.DeploymentGitHubSetting::stripCredential($rawUrl));

        $local = $agent->run($environment, ApprovedOperations::REPO_STATUS);
        if (! $local->ok) {
            return $this->fail($run, $environment, 'unreachable', 'The environment could not be read: '.$this->reason($local), '');
        }

        $previous = (string) ($local->data['head'] ?? '');
        $dirty = (array) ($local->data['dirty'] ?? []);

        if ($previous !== '') {
            $run->operation->forceFill(['previous_commit' => mb_substr($previous, 0, 64)])->save();
        }

        $committed = false;
        $committedFiles = [];
        $skippedFiles = array_values(array_filter($dirty, static fn (string $path): bool => self::isSensitivePath($path)));
        $expectedHead = $previous;

        try {
            if ($dirty !== []) {
                $identity = $agent->run($environment, ApprovedOperations::REPO_IDENTITY);
                if (! $identity->ok || trim((string) ($identity->data['identity'] ?? '')) === '') {
                    return $this->fail($run, $environment, 'git_identity_missing', 'Git author identity is not configured for this repository. Configure user.name and user.email on the environment, then retry. No files were committed or pushed. '.$this->reason($identity), $previous);
                }

                $approvedPaths = array_values(array_filter($dirty, static fn (string $path): bool => ! self::isSensitivePath($path)));
                if ($approvedPaths !== []) {
                    $run->log(sprintf('Staging %d approved changed path(s)…', count($approvedPaths)));
                    $stage = $agent->run($environment, ApprovedOperations::REPO_STAGE, ['paths' => $approvedPaths], $run->log(...));
                    if (! $stage->ok) {
                        return $this->fail($run, $environment, 'stage_failed', 'Changes could not be staged: '.$this->reason($stage), $previous);
                    }
                }

                $stagedResult = $agent->run($environment, ApprovedOperations::REPO_STAGED);
                if (! $stagedResult->ok) {
                    return $this->fail($run, $environment, 'stage_read_failed', 'Staged files could not be read: '.$this->reason($stagedResult), $previous);
                }

                $staged = array_values(array_map('strval', (array) ($stagedResult->data['files'] ?? [])));
                $blocked = array_values(array_filter($staged, static fn (string $file): bool => self::isSensitivePath($file)));

                if ($blocked !== []) {
                    $skippedFiles = array_values(array_unique([...$skippedFiles, ...$blocked]));
                    $run->log('Skipping sensitive/local file(s): '.implode(', ', $blocked));
                    $unstage = $agent->run($environment, ApprovedOperations::REPO_UNSTAGE, ['paths' => $blocked]);
                    if (! $unstage->ok) {
                        return $this->fail($run, $environment, 'unstage_failed', 'Sensitive files could not be unstaged safely. Nothing was committed or pushed.', $previous, ['skipped_files' => $blocked]);
                    }
                }

                $remainingResult = $agent->run($environment, ApprovedOperations::REPO_STAGED);
                $committedFiles = $remainingResult->ok
                    ? array_values(array_map('strval', (array) ($remainingResult->data['files'] ?? [])))
                    : [];

                if ($committedFiles !== []) {
                    $run->log(sprintf('Committing %d file(s): %s', count($committedFiles), $commitMessage));
                    $commit = $agent->run($environment, ApprovedOperations::REPO_COMMIT, [
                        'message' => $commitMessage,
                        'author_name' => (string) ($actor?->name ?: 'Deployment Manager'),
                        'author_email' => (string) ($actor?->email ?: 'deployment@special-delicacies.local'),
                    ], $run->log(...));

                    if (! $commit->ok) {
                        return $this->fail($run, $environment, 'commit_failed', 'The commit could not be created: '.$this->reason($commit), $previous, [
                            'skipped_files' => $skippedFiles,
                        ]);
                    }
                    $committed = true;
                    $commitStatus = $agent->run($environment, ApprovedOperations::REPO_STATUS);
                    $expectedHead = (string) ($commitStatus->data['head'] ?? '');
                    if (! $commitStatus->ok || $expectedHead === '' || hash_equals($previous, $expectedHead)) {
                        return $this->fail($run, $environment, 'commit_verification_failed', 'Git did not confirm a new commit after the commit command. Nothing was pushed.', $previous, [
                            'committed_files' => $committedFiles,
                        ]);
                    }
                } else {
                    $run->log('No non-sensitive files remained staged to commit. Checking whether existing local commits can be pushed…');
                }
            } else {
                $run->log('Working tree is clean. Pushing any local commits to '.$branch.'…');
            }

            $run->log('Pushing HEAD to '.$branch.'…');
            $push = $agent->run($environment, ApprovedOperations::REPO_PUSH, [
                'branch' => $branch,
                'url' => $cloneUrl,
            ], $run->log(...));

            if (! $push->ok) {
                $reason = $this->reason($push);
                $hint = '';
                if (! $settings->hasCredential() && str_starts_with(strtolower($rawUrl), 'https://')) {
                    $hint = ' Add a fine-grained GitHub access token with Contents: Read and write permission in GitHub connection settings.';
                } elseif (str_contains(strtolower($reason), '403') || str_contains(strtolower($reason), 'permission')) {
                    $hint = ' Ensure the GitHub access token has Contents: Read and write permission for this repository.';
                } elseif (str_contains(strtolower($reason), 'non-fast-forward') || str_contains(strtolower($reason), 'rejected')) {
                    $hint = ' Pull the latest changes from GitHub first, then try pushing again.';
                }

                return $this->fail($run, $environment, 'push_failed', 'Push failed: '.$reason.$hint, $previous, [
                    'committed' => $committed,
                    'committed_files' => $committedFiles,
                    'skipped_files' => $skippedFiles,
                ]);
            }

            $remote = $agent->run($environment, ApprovedOperations::REPO_REMOTE, [
                'branch' => $branch,
                'url' => $cloneUrl,
            ]);
            $remoteHead = (string) ($remote->data['remote_sha'] ?? '');
            if (! $remote->ok || $remoteHead === '' || $expectedHead === '' || ! hash_equals($expectedHead, $remoteHead)) {
                $detail = $remote->ok
                    ? 'GitHub reports '.$remoteHead.' for '.$branch.' but the expected commit was '.$expectedHead.'.'
                    : $this->reason($remote);

                return $this->fail($run, $environment, 'push_verification_failed', 'Git push could not be verified against the remote branch: '.$detail, $previous, [
                    'committed' => $committed,
                    'committed_files' => $committedFiles,
                    'remote_commit' => $remoteHead,
                    'expected_commit' => $expectedHead,
                ]);
            }

            $after = $agent->run($environment, ApprovedOperations::REPO_STATUS);
            $newHead = (string) ($after->data['head'] ?? '');
            if (! $after->ok || $newHead === '' || ! hash_equals($remoteHead, $newHead)) {
                return $this->fail($run, $environment, 'push_verification_failed', 'GitHub accepted the push, but the environment could not confirm that its HEAD matches the remote branch.', $previous, [
                    'remote_commit' => $remoteHead,
                    'local_commit' => $newHead,
                ]);
            }

            $skippedNote = $skippedFiles !== []
                ? sprintf(' Skipped %d sensitive/local file(s): %s.', count($skippedFiles), implode(', ', $skippedFiles))
                : '';

            $message = $committed
                ? sprintf(
                    'Committed %d file(s) and pushed %s (%s) to %s.%s',
                    count($committedFiles),
                    $environment->name,
                    substr($newHead, 0, 7),
                    $branch,
                    $skippedNote,
                )
                : sprintf('Pushed %s (%s) to %s.%s', $environment->name, substr($newHead, 0, 7), $branch, $skippedNote);

            $run->log($message);

            $environment->forceFill([
                'deployed_commit' => $newHead !== '' ? $newHead : $environment->deployed_commit,
                'deployed_commit_at' => $newHead !== '' ? now() : $environment->deployed_commit_at,
                'last_sync_at' => now(),
                'connection_status' => DeploymentEnvironment::STATUS_CONNECTED,
                'connection_detail' => mb_substr($message, 0, 500),
            ])->save();

            $run->operation->forceFill([
                'new_commit' => $newHead !== '' ? mb_substr($newHead, 0, 64) : null,
            ])->save();

            $data = [
                'previous_commit' => $previous,
                'new_commit' => $newHead,
                'committed' => $committed,
                'committed_files' => $committedFiles,
                'skipped_files' => $skippedFiles,
            ];

            $operation = $run->finish(true, $message, '', $data, $environment);

            // Refresh cached remote commit metadata best-effort.
            try {
                $this->status->status($environment);
            } catch (Throwable) {
                // Push already succeeded.
            }

            return $this->result(true, 'pushed', $message, $data, $operation->id);
        } catch (Throwable $exception) {
            return $this->fail($run, $environment, 'exception', 'The commit and push could not complete: '.$exception->getMessage(), $previous, [
                'committed' => $committed,
                'committed_files' => $committedFiles,
                'skipped_files' => $skippedFiles,
            ]);
        }
    }

    /** Exclude environment secrets, OS metadata, and private keys from commits. */
    public static function isSensitivePath(string $path): bool
    {
        $normalised = str_replace('\\', '/', trim($path));
        $base = basename($normalised);

        if (strtolower($base) === '.ds_store') {
            return true;
        }
        if (preg_match('/^\.env(\.(?!example$).+)?$/i', $base) === 1) {
            return true;
        }
        if (preg_match('/\.env$/i', $base) === 1) {
            return true;
        }
        if (preg_match('/^(id_(rsa|ed25519|ecdsa|dsa)|.*\.(pem|key))$/i', $base) === 1) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, code: string, message: string, data: array<string, mixed>, operation_id: int|null}
     */
    private function fail(DeploymentRun $run, DeploymentEnvironment $environment, string $code, string $message, string $previous, array $data = []): array
    {
        $run->log($message);
        $operation = $run->finish(false, 'Commit & push failed: '.$code, $message, array_merge($data, ['previous_commit' => $previous]), $environment);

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

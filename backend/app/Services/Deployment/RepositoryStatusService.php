<?php

namespace App\Services\Deployment;

use App\Models\DeploymentEnvironment;
use App\Models\DeploymentGitHubSetting;
use App\Services\Deployment\Agents\AgentFactory;
use App\Services\Deployment\Agents\AgentResult;
use App\Services\Deployment\Agents\DeploymentAgent;
use App\Services\Deployment\GitHub\GitHubClient;
use App\Services\Deployment\GitHub\GitHubException;

/**
 * Where the environment actually is, compared with where GitHub is.
 *
 * Two sources are used, and the payload says which one answered: the GitHub
 * REST API when a credential is configured (it reports permissions and file
 * statistics), and otherwise the environment's own git — `ls-remote`, a fetch
 * and a commit-range diff, which works for a public repository and needs no
 * token. A fetch only updates `.git/FETCH_HEAD`; the working tree is untouched.
 */
final class RepositoryStatusService
{
    public function __construct(private readonly AgentFactory $agents) {}

    /**
     * Verify the GitHub connection: credential, repository access, branch
     * availability and permissions.
     *
     * @return array<string, mixed>
     */
    public function testConnection(?DeploymentEnvironment $environment = null): array
    {
        $settings = DeploymentGitHubSetting::current();
        $branch = $settings->branch;
        $client = GitHubClient::fromSettings($settings);

        if ($client->hasCredential()) {
            $result = $client->testConnection($branch);
            $result['source'] = 'api';

            $settings->forceFill([
                'last_tested_at' => now(),
                'last_test_ok' => $result['ok'],
                'last_test_message' => mb_substr((string) $result['message'], 0, 500),
                'last_fetched_commit' => $result['commit']['sha'] ?? $settings->last_fetched_commit,
                'last_fetched_commit_message' => $result['commit']['message'] ?? $settings->last_fetched_commit_message,
                'last_fetched_at' => $result['ok'] ? now() : $settings->last_fetched_at,
            ])->save();

            return $result;
        }

        // No credential: prove reachability and the branch through an agent's
        // git transport when one is available. This cannot report permissions,
        // and says so.
        $environment ??= DeploymentEnvironment::query()->where('is_active', true)->orderBy('id')->first();
        if ($environment === null) {
            if ($settings->isGitHubHosted()) {
                $result = $client->testConnection($branch);
                $result['source'] = 'api';
                if ($result['ok']) {
                    $result['message'] .= ' No token is configured, so this verified public read-only access only (anonymous GitHub API rate limits apply). Register an environment below to pull changes and build.';
                } else {
                    $result['message'] .= ' Add a fine-grained access token in the GitHub connection settings (required for private repositories) or register an environment to check through git.';
                }

                return $this->remember($settings, $result);
            }

            return $this->remember($settings, [
                'ok' => false,
                'message' => 'No GitHub credential is configured and no environment is available to check the repository through git. Add a fine-grained access token in the GitHub connection settings.',
                'source' => 'none',
            ]);
        }

        $result = $this->agents->for($environment)->run($environment, ApprovedOperations::REPO_REMOTE, [
            'branch' => $branch,
            'url' => $settings->authenticatedUrl((string) ($environment->repository_url ?: $settings->repository_url)),
        ]);

        if (! $result->ok || ($result->data['remote_sha'] ?? '') === '') {
            return $this->remember($settings, [
                'ok' => false,
                'message' => 'The repository could not be read through '.$environment->name.'. '.$this->reason($result),
                'source' => 'git',
                'environment' => $environment->name,
            ]);
        }

        $sha = (string) $result->data['remote_sha'];

        return $this->remember($settings, [
            'ok' => true,
            'message' => sprintf(
                'Reached %s on branch %s at commit %s through the %s agent. No token is configured, so this verifies reachability and the branch only — add a token to verify permissions.',
                $settings->fullName(),
                $branch,
                substr($sha, 0, 7),
                $environment->name,
            ),
            'source' => 'git',
            'environment' => $environment->name,
            'branch' => $branch,
            'commit' => ['sha' => $sha, 'short_sha' => substr($sha, 0, 7), 'message' => '', 'author' => '', 'date' => null],
        ]);
    }

    /**
     * The full picture for the dashboard: connection, deployed commit, remote
     * commit and the changes waiting between them.
     *
     * @return array<string, mixed>
     */
    public function status(DeploymentEnvironment $environment, bool $refresh = false): array
    {
        $settings = DeploymentGitHubSetting::current();
        $agent = $this->agents->for($environment);
        $branch = $environment->branch ?: $settings->branch;
        $cloneUrl = $settings->authenticatedUrl((string) ($environment->repository_url ?: $settings->repository_url));
        $client = GitHubClient::fromSettings($settings);

        $payload = [
            'environment' => $this->environmentPayload($environment),
            'repository' => [
                'owner' => $settings->repository_owner,
                'name' => $settings->repository_name,
                'full_name' => $settings->fullName(),
                'url' => DeploymentGitHubSetting::stripCredential((string) ($environment->repository_url ?: $settings->repository_url)),
                'branch' => $branch,
                'credential' => $client->hasCredential(),
            ],
            'connection' => ['ok' => false, 'message' => 'Not checked yet.', 'source' => 'none', 'checked_at' => now()->toIso8601String()],
            'deployed' => ['commit' => null, 'short' => null, 'branch' => null, 'dirty' => [], 'working_tree' => 'unknown'],
            'remote' => ['commit' => null, 'short' => null, 'message' => null, 'author' => null, 'date' => null],
            'updates' => ['available' => false, 'ahead_by' => 0, 'commits' => [], 'files' => [], 'source' => 'none', 'truncated' => false],
            'synchronised' => null,
        ];

        $local = $agent->run($environment, ApprovedOperations::REPO_STATUS);
        if (! $local->ok) {
            $payload['connection'] = [
                'ok' => false,
                'message' => 'The environment could not be read. '.$this->reason($local),
                'source' => $agent->mode(),
                'checked_at' => now()->toIso8601String(),
            ];
            $this->markEnvironment($environment, false, $payload['connection']['message']);

            return $payload;
        }

        $head = (string) ($local->data['head'] ?? '');
        $dirty = (array) ($local->data['dirty'] ?? []);
        $changes = (array) ($local->data['changes'] ?? []);
        $payload['deployed'] = [
            'commit' => $head !== '' ? $head : null,
            'short' => $head !== '' ? substr($head, 0, 7) : null,
            'branch' => (string) ($local->data['branch'] ?? $branch),
            'dirty' => array_slice($dirty, 0, 100),
            'changes' => array_slice($changes, 0, 100),
            'working_tree' => $dirty === [] ? 'clean' : 'modified',
        ];

        $remote = ['commit' => null, 'short' => null, 'message' => null, 'author' => null, 'date' => null];
        $source = 'git';
        $notes = [];

        if ($client->hasCredential()) {
            try {
                $head_commit = $client->branch($branch);
                $remote = [
                    'commit' => $head_commit['sha'] !== '' ? $head_commit['sha'] : null,
                    'short' => $head_commit['sha'] !== '' ? substr($head_commit['sha'], 0, 7) : null,
                    'message' => $head_commit['message'],
                    'author' => $head_commit['author'],
                    'date' => $head_commit['date'],
                ];
                $source = 'api';
            } catch (GitHubException $exception) {
                $notes[] = 'The GitHub API did not answer ('.$exception->getMessage().'), so the git transport was used.';
                $source = 'git';
            }
        }

        if ($remote['commit'] === null) {
            $remoteResult = $agent->run($environment, ApprovedOperations::REPO_REMOTE, ['branch' => $branch, 'url' => $cloneUrl]);
            if (! $remoteResult->ok || ($remoteResult->data['remote_sha'] ?? '') === '') {
                $message = 'The environment is reachable, but GitHub could not be read. '.$this->reason($remoteResult);
                $payload['connection'] = [
                    'ok' => false,
                    'message' => $message,
                    'source' => $agent->mode(),
                    'checked_at' => now()->toIso8601String(),
                ];
                $this->markEnvironment($environment, false, $message, $head);

                return $payload;
            }
            $sha = (string) $remoteResult->data['remote_sha'];
            $remote['commit'] = $sha;
            $remote['short'] = substr($sha, 0, 7);
        }

        $payload['remote'] = $remote;
        $payload['updates']['source'] = $source;

        if ($remote['commit'] !== null && $head !== '' && $remote['commit'] !== $head) {
            $payload['updates'] = array_merge($payload['updates'], $this->compare($client, $agent, $environment, $source, $head, $remote['commit'], $branch, $cloneUrl, $notes));
        }

        $payload['synchronised'] = $remote['commit'] !== null && $head !== '' && $remote['commit'] === $head;
        $payload['updates']['available'] = $payload['synchronised'] === false;

        $message = $payload['synchronised']
            ? 'Connected. The environment is on the latest commit of '.$branch.'.'
            : sprintf(
                'Connected. %d new commit(s) on %s are not deployed yet.',
                (int) ($payload['updates']['ahead_by'] ?? 0),
                $branch,
            );
        if ($notes !== []) {
            $message .= ' '.implode(' ', $notes);
        }

        $payload['connection'] = [
            'ok' => true,
            'message' => $message,
            'source' => $source,
            'checked_at' => now()->toIso8601String(),
        ];

        $this->markEnvironment($environment, true, $message, $head);
        $settings->forceFill([
            'last_fetched_commit' => $remote['commit'],
            'last_fetched_commit_message' => mb_substr((string) ($remote['message'] ?? ''), 0, 500),
            'last_fetched_at' => now(),
        ])->save();

        return $payload;
    }

    /**
     * The commits and files between the deployed commit and the remote branch.
     *
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private function compare(
        GitHubClient $client,
        DeploymentAgent $agent,
        DeploymentEnvironment $environment,
        string $source,
        string $head,
        string $remote,
        string $branch,
        string $cloneUrl,
        array &$notes,
    ): array {
        if ($source === 'api') {
            try {
                $compare = $client->compare($head, $remote);

                return [
                    'available' => true,
                    'ahead_by' => $compare['ahead_by'],
                    'commits' => $compare['commits'],
                    'files' => $compare['files'],
                    'source' => 'api',
                    'truncated' => $compare['truncated'],
                ];
            } catch (GitHubException $exception) {
                $notes[] = 'The commit range could not be read through the API ('.$exception->getMessage().'), so the environment fetched it instead.';
            }
        }

        $fetch = $agent->run($environment, ApprovedOperations::REPO_FETCH, ['branch' => $branch, 'url' => $cloneUrl]);
        if (! $fetch->ok) {
            $notes[] = 'The fetch failed: '.$this->reason($fetch);

            return ['available' => true, 'ahead_by' => 0, 'commits' => [], 'files' => [], 'source' => 'git', 'truncated' => false];
        }

        $diff = $agent->run($environment, ApprovedOperations::REPO_COMPARE);
        if (! $diff->ok) {
            $notes[] = 'The commit range could not be read: '.$this->reason($diff);

            return ['available' => true, 'ahead_by' => 0, 'commits' => [], 'files' => [], 'source' => 'git', 'truncated' => false];
        }

        $commits = array_slice((array) ($diff->data['commits'] ?? []), 0, 100);
        $files = array_slice((array) ($diff->data['files'] ?? []), 0, 300);

        return [
            'available' => true,
            'ahead_by' => count($commits),
            'commits' => $commits,
            'files' => $files,
            'source' => 'git',
            'truncated' => count($commits) >= 100 || count($files) >= 300,
        ];
    }

    /** @return array<string, mixed> */
    public function environmentPayload(DeploymentEnvironment $environment): array
    {
        return [
            'id' => $environment->id,
            'name' => $environment->name,
            'type' => $environment->type,
            'agent_mode' => $environment->agent_mode,
            'endpoint' => $environment->endpoint,
            'project_dir' => $environment->project_dir,
            'frontend_dir' => $environment->frontend_dir,
            'backend_dir' => $environment->backend_dir,
            'branch' => $environment->branch,
            'connection_status' => $environment->connection_status,
            'connection_detail' => $environment->connection_detail,
            'last_checked_at' => $environment->last_checked_at?->toIso8601String(),
            'last_sync_at' => $environment->last_sync_at?->toIso8601String(),
            'last_build_at' => $environment->last_build_at?->toIso8601String(),
            'last_build_status' => $environment->last_build_status,
            'last_build_scope' => $environment->last_build_scope,
            'deployed_commit' => $environment->deployed_commit,
            'deployed_commit_at' => $environment->deployed_commit_at?->toIso8601String(),
            'is_active' => $environment->is_active,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function remember(DeploymentGitHubSetting $settings, array $payload): array
    {
        $settings->forceFill([
            'last_tested_at' => now(),
            'last_test_ok' => (bool) $payload['ok'],
            'last_test_message' => mb_substr((string) $payload['message'], 0, 500),
            'last_fetched_commit' => $payload['commit']['sha'] ?? $settings->last_fetched_commit,
            'last_fetched_commit_message' => $payload['commit']['message'] ?? $settings->last_fetched_commit_message,
            'last_fetched_at' => $payload['ok'] ? now() : $settings->last_fetched_at,
        ])->save();

        return $payload;
    }

    private function markEnvironment(DeploymentEnvironment $environment, bool $connected, string $detail, ?string $head = null): void
    {
        $attributes = [
            'connection_status' => $connected ? DeploymentEnvironment::STATUS_CONNECTED : DeploymentEnvironment::STATUS_DISCONNECTED,
            'connection_detail' => mb_substr($detail, 0, 500),
            'last_checked_at' => now(),
        ];

        if ($connected && $head !== null && $head !== '' && $head !== $environment->deployed_commit) {
            $attributes['deployed_commit'] = $head;
            $attributes['deployed_commit_at'] = now();
        }

        $environment->forceFill($attributes)->save();
    }

    private function reason(AgentResult $result): string
    {
        if ($result->error !== '') {
            return $result->error;
        }
        $failed = $result->failedStep();

        return $failed !== null
            ? mb_substr(trim((string) $failed['output']), -400)
            : 'The agent returned no result.';
    }
}

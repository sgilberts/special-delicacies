<?php

namespace App\Services\Deployment\GitHub;

use App\Models\DeploymentGitHubSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Read-only GitHub REST client for the Sync & Build Manager.
 *
 * Every call is a read: repository metadata, branch heads, commit ranges and
 * changed files. Nothing here pushes, merges or edits the repository, and the
 * credential is only ever attached to the request — never logged, never put in
 * an exception message and never returned to the browser.
 */
class GitHubClient
{
    public function __construct(
        private readonly ?string $token,
        private readonly string $owner,
        private readonly string $repository,
    ) {}

    public static function fromSettings(DeploymentGitHubSetting $settings): self
    {
        return new self($settings->resolvedToken(), $settings->repository_owner, $settings->repository_name);
    }

    public function hasCredential(): bool
    {
        return $this->token !== null && $this->token !== '';
    }

    /**
     * Verify the credential, repository access and branch availability in one
     * call, and report exactly which part failed.
     *
     * @return array{ok: bool, message: string, repository?: array<string, mixed>, default_branch?: string, branch?: string, commit?: array<string, mixed>}
     */
    public function testConnection(string $branch): array
    {
        try {
            $repository = $this->repository();
        } catch (GitHubException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        try {
            $head = $this->branch($branch);
        } catch (GitHubException $exception) {
            return [
                'ok' => false,
                'message' => 'The repository is reachable, but the branch “'.$branch.'” could not be read. '.$exception->getMessage(),
                'repository' => $repository,
            ];
        }

        $permissions = $repository['permissions'] ?? [];
        $readable = ($permissions['pull'] ?? true) !== false;
        if (! $readable) {
            return [
                'ok' => false,
                'message' => 'The credential can see the repository but has no read (contents) permission on it.',
                'repository' => $repository,
            ];
        }

        return [
            'ok' => true,
            'message' => sprintf(
                'Connected to %s on branch %s at commit %s.',
                $repository['full_name'],
                $branch,
                substr((string) $head['sha'], 0, 7),
            ),
            'repository' => $repository,
            'default_branch' => $repository['default_branch'] ?? null,
            'branch' => $branch,
            'commit' => $head,
        ];
    }

    /** @return array<string, mixed> */
    public function repository(): array
    {
        $data = $this->get('/repos/'.$this->path());

        return [
            'full_name' => (string) ($data['full_name'] ?? $this->owner.'/'.$this->repository),
            'private' => (bool) ($data['private'] ?? false),
            'default_branch' => (string) ($data['default_branch'] ?? ''),
            'html_url' => (string) ($data['html_url'] ?? ''),
            'permissions' => is_array($data['permissions'] ?? null) ? $data['permissions'] : [],
        ];
    }

    /** @return array{sha: string, message: string, author: string, date: ?string, url: ?string} */
    public function branch(string $branch): array
    {
        $data = $this->get('/repos/'.$this->path().'/branches/'.rawurlencode($branch));
        $commit = is_array($data['commit'] ?? null) ? $data['commit'] : [];
        $inner = is_array($commit['commit'] ?? null) ? $commit['commit'] : [];

        return [
            'sha' => (string) ($commit['sha'] ?? ''),
            'message' => $this->firstLine((string) ($inner['message'] ?? '')),
            'author' => (string) ($inner['author']['name'] ?? ''),
            'date' => $inner['author']['date'] ?? null,
            'url' => $commit['html_url'] ?? null,
        ];
    }

    /**
     * The commits and changed files between two commits, as GitHub's compare
     * API reports them.
     *
     * @return array{status: string, ahead_by: int, behind_by: int, commits: list<array<string, mixed>>, files: list<array<string, mixed>>, truncated: bool}
     */
    public function compare(string $base, string $head): array
    {
        $data = $this->get('/repos/'.$this->path().'/compare/'.rawurlencode($base).'...'.rawurlencode($head));

        $commits = [];
        foreach (array_slice((array) ($data['commits'] ?? []), 0, 100) as $commit) {
            if (! is_array($commit)) {
                continue;
            }
            $inner = is_array($commit['commit'] ?? null) ? $commit['commit'] : [];
            $commits[] = [
                'sha' => (string) ($commit['sha'] ?? ''),
                'short_sha' => substr((string) ($commit['sha'] ?? ''), 0, 7),
                'message' => $this->firstLine((string) ($inner['message'] ?? '')),
                'author' => (string) ($inner['author']['name'] ?? ($commit['author']['login'] ?? '')),
                'date' => $inner['author']['date'] ?? null,
                'url' => $commit['html_url'] ?? null,
            ];
        }

        $files = [];
        foreach (array_slice((array) ($data['files'] ?? []), 0, 300) as $file) {
            if (! is_array($file)) {
                continue;
            }
            $files[] = [
                'filename' => (string) ($file['filename'] ?? ''),
                'status' => (string) ($file['status'] ?? 'modified'),
                'additions' => (int) ($file['additions'] ?? 0),
                'deletions' => (int) ($file['deletions'] ?? 0),
            ];
        }

        return [
            'status' => (string) ($data['status'] ?? 'unknown'),
            'ahead_by' => (int) ($data['ahead_by'] ?? count($commits)),
            'behind_by' => (int) ($data['behind_by'] ?? 0),
            'commits' => $commits,
            'files' => $files,
            'truncated' => count($commits) >= 100 || count($files) >= 300,
        ];
    }

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        $request = Http::withHeaders([
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => 'SpecialDelicacies-Deployment',
        ])->timeout((int) config('services.github.timeout', 20));

        if ($this->hasCredential()) {
            $request = $request->withToken((string) $this->token);
        }

        try {
            $response = $request->get(rtrim((string) config('services.github.api_url', 'https://api.github.com'), '/').$path);
        } catch (ConnectionException) {
            throw new GitHubException('GitHub could not be reached from this server. Check outbound HTTPS access and try again.');
        }

        if (! $response->successful()) {
            throw new GitHubException($this->message($response), $response->status());
        }

        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function message(Response $response): string
    {
        $status = $response->status();
        $remaining = (string) $response->header('X-RateLimit-Remaining');
        $authenticated = $this->hasCredential();

        return match (true) {
            $status === 401 => 'GitHub rejected the credential (401). Check that the token is correct and has not expired.',
            $status === 403 && $remaining === '0' => $authenticated
                ? 'The GitHub API rate limit was reached for this credential (403). Try again shortly.'
                : 'GitHub’s anonymous API rate limit was reached (403). Add a fine-grained access token in the GitHub connection settings, or use the git transport fallback.',
            $status === 403 => 'The credential is not allowed to read this repository (403). Give the token read access to contents and metadata.',
            $status === 404 => 'The repository or branch was not found, or the credential cannot see it (404).',
            $status === 422 => 'GitHub could not compare those commits (422). The branch may have been force-pushed.',
            $status >= 500 => 'GitHub returned a server error ('.$status.'). Try again shortly.',
            default => 'The GitHub request failed ('.$status.').',
        };
    }

    private function path(): string
    {
        return rawurlencode($this->owner).'/'.rawurlencode($this->repository);
    }

    private function firstLine(string $message): string
    {
        $line = trim(strtok($message, "\n") ?: '');

        return mb_substr($line, 0, 200);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The single GitHub connection the Sync & Build Manager uses.
 *
 * The access token is stored with Laravel's `encrypted` cast, so the column
 * holds ciphertext at rest and the value is never serialised to the API. A
 * server-wide token may also be supplied through the environment
 * (`GITHUB_TOKEN`); the panel value wins when both are present.
 */
#[Fillable([
    'repository_owner',
    'repository_name',
    'repository_url',
    'branch',
    'auth_method',
    'token',
    'last_tested_at',
    'last_test_ok',
    'last_test_message',
    'last_fetched_commit',
    'last_fetched_commit_message',
    'last_fetched_at',
])]
class DeploymentGitHubSetting extends Model
{
    public const AUTH_TOKEN = 'token';
    public const AUTH_NONE = 'none';

    /** Laravel would infer deployment_git_hub_settings; the migration uses github. */
    protected $table = 'deployment_github_settings';

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'last_tested_at' => 'datetime',
            'last_fetched_at' => 'datetime',
            'last_test_ok' => 'boolean',
        ];
    }

    /** The one settings row, created with the project defaults on first use. */
    public static function current(): self
    {
        /** @var self $settings */
        $settings = self::query()->firstOrCreate([], [
            'repository_owner' => 'sgilberts',
            'repository_name' => 'special-delicacies',
            'repository_url' => 'https://github.com/sgilberts/special-delicacies.git',
            'branch' => 'main',
            'auth_method' => self::AUTH_TOKEN,
        ]);

        return $settings;
    }

    /**
     * The credential to authenticate with, if any. The stored token wins; a
     * deployment may also be given one through the server environment.
     */
    public function resolvedToken(): ?string
    {
        $stored = trim((string) $this->token);
        if ($stored !== '') {
            return $stored;
        }

        $environment = trim((string) config('services.github.token', ''));

        return $environment !== '' ? $environment : null;
    }

    public function hasCredential(): bool
    {
        return $this->resolvedToken() !== null;
    }

    /** `owner/repo`, as GitHub names it. */
    public function fullName(): string
    {
        return $this->repository_owner.'/'.$this->repository_name;
    }

    /**
     * Whether the configured repository lives on github.com and can therefore
     * be probed via the GitHub REST API when no token or git agent is present.
     */
    public function isGitHubHosted(): bool
    {
        if (trim((string) $this->repository_owner) === '' || trim((string) $this->repository_name) === '') {
            return false;
        }

        $url = trim((string) $this->repository_url);
        if ($url === '') {
            return true;
        }

        if (str_starts_with(strtolower($url), 'git@github.com:')) {
            return true;
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && strtolower($host) === 'github.com';
    }

    /**
     * The clone URL to hand to git, with the token embedded when one exists.
     *
     * The result is only ever passed to a git command; it is never logged,
     * returned by the API or stored in an operation record.
     */
    public function authenticatedCloneUrl(): string
    {
        return $this->authenticatedUrl((string) $this->repository_url);
    }

    /** The same, for an environment that deploys a different repository URL. */
    public function authenticatedUrl(string $repositoryUrl): string
    {
        $url = trim($repositoryUrl);
        if ($url === '') {
            $url = 'https://github.com/'.$this->fullName().'.git';
        }

        $token = $this->resolvedToken();
        if ($token === null || ! str_starts_with($url, 'https://')) {
            return $url;
        }

        return (string) preg_replace(
            '#^https://#',
            'https://x-access-token:'.rawurlencode($token).'@',
            $url,
            1,
        );
    }

    /** The same URL with any embedded credential removed, for display and logs. */
    public static function stripCredential(string $url): string
    {
        return (string) preg_replace('#^https://[^/@]+@#', 'https://', $url);
    }
}

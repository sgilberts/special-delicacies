<?php

namespace App\Services\Deployment;

use App\Models\DeploymentEnvironment;
use InvalidArgumentException;

/**
 * The complete list of operations a deployment agent may execute.
 *
 * Nothing else can ever run: the browser names an operation from this list and
 * the agent builds the command itself. No user-supplied string is ever
 * concatenated into a shell command — every step is an argv array executed
 * without a shell — and the branch, URL and directory parameters are validated
 * before they are used.
 */
final class ApprovedOperations
{
    public const PROBE = 'probe';

    public const REPO_STATUS = 'repo.status';

    public const REPO_IDENTITY = 'repo.identity';

    public const REPO_REMOTE = 'repo.remote';

    public const REPO_FETCH = 'repo.fetch';

    public const REPO_COMPARE = 'repo.compare';

    public const REPO_BACKUP = 'repo.backup';

    public const REPO_STASH = 'repo.stash';

    public const REPO_SYNC = 'repo.sync';

    public const REPO_STAGE = 'repo.stage';

    public const REPO_STAGED = 'repo.staged';

    public const REPO_UNSTAGE = 'repo.unstage';

    public const REPO_COMMIT = 'repo.commit';

    public const REPO_PUSH = 'repo.push';

    public const FRONTEND_INSPECT = 'frontend.inspect';

    public const FRONTEND_INSTALL = 'frontend.install';

    public const FRONTEND_BUILD = 'frontend.build';

    public const FRONTEND_TYPECHECK = 'frontend.typecheck';

    public const FRONTEND_LINT = 'frontend.lint';

    public const BACKEND_INSPECT = 'backend.inspect';

    public const BACKEND_INSTALL = 'backend.install';

    public const BACKEND_VALIDATE = 'backend.validate';

    public const BACKEND_BOOT = 'backend.boot';

    public const VERIFY_ASSETS = 'verify.assets';

    public const ALL = [
        self::PROBE,
        self::REPO_STATUS,
        self::REPO_IDENTITY,
        self::REPO_REMOTE,
        self::REPO_FETCH,
        self::REPO_COMPARE,
        self::REPO_BACKUP,
        self::REPO_STASH,
        self::REPO_SYNC,
        self::REPO_STAGE,
        self::REPO_STAGED,
        self::REPO_UNSTAGE,
        self::REPO_COMMIT,
        self::REPO_PUSH,
        self::FRONTEND_INSPECT,
        self::FRONTEND_INSTALL,
        self::FRONTEND_BUILD,
        self::FRONTEND_TYPECHECK,
        self::FRONTEND_LINT,
        self::BACKEND_INSPECT,
        self::BACKEND_INSTALL,
        self::BACKEND_VALIDATE,
        self::BACKEND_BOOT,
        self::VERIFY_ASSETS,
    ];

    /** Operations that are allowed to be long-running. */
    private const LONG_RUNNING = [
        self::REPO_FETCH,
        self::FRONTEND_INSTALL,
        self::FRONTEND_BUILD,
        self::BACKEND_INSTALL,
    ];

    public static function isApproved(string $operation): bool
    {
        return in_array($operation, self::ALL, true);
    }

    public static function timeout(string $operation): int
    {
        return in_array($operation, self::LONG_RUNNING, true) ? 1800 : 180;
    }

    /**
     * The argv steps one operation runs, in order.
     *
     * @param  array<string, mixed>  $params
     * @return list<array{key: string, cwd: string, argv: list<string>}>
     */
    public static function commands(string $operation, DeploymentEnvironment $env, array $params = []): array
    {
        if (! self::isApproved($operation)) {
            throw new InvalidArgumentException('That operation is not approved for deployment.');
        }

        $project = rtrim((string) $env->project_dir, '/');
        if ($project === '') {
            throw new InvalidArgumentException('This environment has no project directory configured.');
        }

        $frontend = self::join($project, $env->frontendRelative() ?? 'frontend');
        $backend = self::join($project, $env->backendRelative() ?? 'backend');
        $branch = self::branch((string) ($params['branch'] ?? $env->branch));
        // Only the operations that talk to the remote need a URL, and an
        // environment may leave it to the GitHub connection. Resolving it here
        // would make a probe or a build fail on an otherwise valid host.
        $url = static fn (): string => self::url((string) ($params['url'] ?? $env->repository_url ?? ''));
        $manager = self::packageManager((string) ($params['package_manager'] ?? 'npm'));

        return match ($operation) {
            self::PROBE => [
                ['key' => 'git', 'cwd' => $project, 'argv' => ['git', '--version']],
                ['key' => 'worktree', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'rev-parse', '--show-toplevel']],
                ['key' => 'node', 'cwd' => $project, 'argv' => ['node', '--version']],
                ['key' => 'npm', 'cwd' => $project, 'argv' => ['npm', '--version']],
                ['key' => 'php', 'cwd' => $project, 'argv' => ['php', '--version']],
                ['key' => 'composer', 'cwd' => $project, 'argv' => ['composer', '--version']],
            ],
            self::REPO_STATUS => [
                ['key' => 'branch', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'rev-parse', '--abbrev-ref', 'HEAD']],
                ['key' => 'head', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'rev-parse', 'HEAD']],
                ['key' => 'working_tree', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'status', '--porcelain=v1', '--untracked-files=all']],
            ],
            self::REPO_IDENTITY => [
                ['key' => 'identity', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'var', 'GIT_AUTHOR_IDENT']],
            ],
            self::REPO_REMOTE => [
                ['key' => 'remote', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'ls-remote', $url(), 'refs/heads/'.$branch]],
            ],
            self::REPO_FETCH => [
                ['key' => 'fetch', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'fetch', '--no-tags', '--prune', $url(), $branch]],
            ],
            self::REPO_COMPARE => [
                ['key' => 'commits', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'log', '--pretty=format:%H%x1f%h%x1f%an%x1f%aI%x1f%s', 'FETCH_HEAD', '^HEAD']],
                ['key' => 'files', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'diff', '--name-status', 'HEAD', 'FETCH_HEAD']],
            ],
            self::REPO_STASH => [
                // Recoverable: the changes are kept as a named stash entry.
                ['key' => 'stash', 'cwd' => $project, 'argv' => [
                    'git', '-C', $project, 'stash', 'push', '--include-untracked',
                    '-m', 'pre-sync snapshot '.(string) ($params['label'] ?? gmdate('Y-m-d H:i:s')),
                ]],
            ],
            self::REPO_SYNC => [
                // Fast-forward only: a diverged branch is reported, never forced.
                ['key' => 'merge', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'merge', '--ff-only', 'FETCH_HEAD']],
            ],
            self::REPO_STAGE => [
                ['key' => 'stage', 'cwd' => $project, 'argv' => array_merge(
                    ['git', '-C', $project, 'add', '--'],
                    array_map(static fn (string $path): string => ':(literal)'.$path, self::paths((array) ($params['paths'] ?? []))),
                )],
            ],
            self::REPO_STAGED => [
                ['key' => 'staged', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'diff', '--cached', '--name-only']],
            ],
            self::REPO_UNSTAGE => [
                ['key' => 'unstage', 'cwd' => $project, 'argv' => array_merge(
                    ['git', '-C', $project, 'reset', '-q', 'HEAD', '--'],
                    array_map(static fn (string $path): string => ':(literal)'.$path, self::paths((array) ($params['paths'] ?? []))),
                )],
            ],
            self::REPO_COMMIT => [
                ['key' => 'commit', 'cwd' => $project, 'argv' => [
                    'git', '-C', $project,
                    'commit', '--no-gpg-sign', '-m', self::commitMessage((string) ($params['message'] ?? '')),
                ]],
            ],
            self::REPO_PUSH => [
                // Never force-push: a diverged remote is refused cleanly.
                ['key' => 'push', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'push', $url(), 'HEAD:refs/heads/'.$branch]],
            ],
            self::FRONTEND_INSPECT => [
                ['key' => 'inspect', 'cwd' => $frontend, 'argv' => [
                    'php', '-r',
                    '$lock=null;foreach([\'package-lock.json\',\'pnpm-lock.yaml\',\'yarn.lock\'] as $f){if(is_file($f)){$lock=$f;break;}}'
                    .'$raw=@file_get_contents(\'package.json\');$pkg=$raw!==false?json_decode($raw,true):null;'
                    .'if(!is_array($pkg)){echo json_encode([\'error\'=>\'package.json is missing or unreadable\']);exit(0);}'
                    .'$scripts=is_array($pkg[\'scripts\']??null)?$pkg[\'scripts\']:new stdClass();'
                    .'echo json_encode([\'lock\'=>$lock,\'scripts\'=>$scripts]);',
                ]],
            ],
            self::FRONTEND_INSTALL => [
                ['key' => 'install', 'cwd' => $frontend, 'argv' => match ($manager) {
                    'pnpm' => ['pnpm', 'install', '--frozen-lockfile', '--reporter=append-only'],
                    'yarn' => ['yarn', 'install', '--frozen-lockfile'],
                    default => $params['locked'] ?? true
                        ? ['npm', 'ci', '--no-audit', '--no-fund']
                        : ['npm', 'install', '--no-audit', '--no-fund'],
                }],
            ],
            self::FRONTEND_BUILD => [
                ['key' => 'build', 'cwd' => $frontend, 'argv' => match ($manager) {
                    'pnpm' => ['pnpm', 'run', 'build'],
                    'yarn' => ['yarn', 'run', 'build'],
                    default => ['npm', 'run', 'build'],
                }],
            ],
            self::FRONTEND_TYPECHECK => [
                ['key' => 'typecheck', 'cwd' => $frontend, 'argv' => match ($manager) {
                    'pnpm' => ['pnpm', 'run', 'typecheck'],
                    'yarn' => ['yarn', 'run', 'typecheck'],
                    default => ['npm', 'run', 'typecheck'],
                }],
            ],
            self::FRONTEND_LINT => [
                ['key' => 'lint', 'cwd' => $frontend, 'argv' => match ($manager) {
                    'pnpm' => ['pnpm', 'run', 'lint'],
                    'yarn' => ['yarn', 'run', 'lint'],
                    default => ['npm', 'run', 'lint'],
                }],
            ],
            self::BACKEND_INSPECT => [
                ['key' => 'inspect', 'cwd' => $backend, 'argv' => [
                    'php', '-r',
                    "echo json_encode(['artisan'=>file_exists('artisan'),'composer'=>file_exists('composer.json'),'lock'=>file_exists('composer.lock'),'env'=>file_exists('.env'),'php'=>PHP_VERSION]);",
                ]],
            ],
            self::BACKEND_INSTALL => [
                ['key' => 'install', 'cwd' => $backend, 'argv' => [
                    'composer', 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--optimize-autoloader', '--no-progress',
                ]],
            ],
            self::BACKEND_VALIDATE => [
                ['key' => 'validate', 'cwd' => $backend, 'argv' => ['composer', 'validate', '--no-check-publish', '--no-interaction']],
            ],
            self::BACKEND_BOOT => [
                ['key' => 'boot', 'cwd' => $backend, 'argv' => ['php', 'artisan', '--version']],
            ],
            self::VERIFY_ASSETS => [
                ['key' => 'assets', 'cwd' => $frontend, 'argv' => [
                    'php', '-r',
                    'exit(is_file($argv[1])?0:1);',
                    self::join($frontend, (string) ($params['build_dir'] ?? 'dist').'/index.html'),
                ]],
            ],
            default => throw new InvalidArgumentException('That operation is not approved for deployment.'),
        };
    }

    /** @return list<array{key: string, cwd: string, argv: list<string>}> */
    public static function backupCommands(DeploymentEnvironment $env): array
    {
        $project = rtrim((string) $env->project_dir, '/');

        return [
            ['key' => 'diff', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'diff', 'HEAD']],
            ['key' => 'head', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'rev-parse', 'HEAD']],
        ];
    }

    public static function branch(string $branch): string
    {
        if (preg_match('#^[A-Za-z0-9._/-]{1,160}$#', $branch) !== 1 || str_contains($branch, '..')) {
            throw new InvalidArgumentException('That branch name is not valid.');
        }

        return $branch;
    }

    public static function url(string $url): string
    {
        if (preg_match('#^(https?://|ssh://|git@|file://)#', $url) !== 1 || preg_match('/\s/', $url) === 1) {
            throw new InvalidArgumentException('That repository URL is not valid.');
        }

        return $url;
    }

    public static function packageManager(string $manager): string
    {
        return in_array($manager, ['npm', 'pnpm', 'yarn'], true) ? $manager : 'npm';
    }

    /**
     * Validate a non-empty list of repository-relative paths to unstage.
     *
     * @param  array<int, mixed>  $paths
     * @return list<string>
     */
    public static function paths(array $paths): array
    {
        $clean = [];
        foreach ($paths as $path) {
            $item = str_replace('\\', '/', trim((string) $path));
            if ($item === '' || str_starts_with($item, '-') || str_starts_with($item, '/') || str_contains($item, '..') || str_contains($item, "\0")) {
                throw new InvalidArgumentException('One of the repository paths is not valid.');
            }
            $clean[] = $item;
        }
        if ($clean === []) {
            throw new InvalidArgumentException('At least one path is required.');
        }

        return array_values(array_unique($clean));
    }

    public static function commitMessage(string $message): string
    {
        $message = trim(str_replace("\0", '', $message));
        if ($message === '') {
            throw new InvalidArgumentException('A commit message is required.');
        }

        return mb_substr($message, 0, 500);
    }

    public static function authorField(string $value, string $fallback): string
    {
        $clean = trim(preg_replace('/[\r\n\0<>]+/', ' ', $value) ?? '');

        return $clean !== '' ? mb_substr($clean, 0, 120) : $fallback;
    }

    /** Join a project directory and a relative directory with the agent's separator. */
    public static function join(string $base, string $relative): string
    {
        $relative = trim(str_replace('\\', '/', $relative), '/');

        return rtrim($base, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}

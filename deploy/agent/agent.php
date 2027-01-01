<?php

declare(strict_types=1);

/**
 * Special Delicacies deployment agent.
 *
 * A single-file, dependency-free agent for a host the Laravel server cannot
 * reach directly: a ServBay installation on Windows or a shared-hosting
 * account. The server sends an operation name and validated parameters — never
 * a command line — signed with the environment's shared secret. This agent
 * checks the signature and the clock, builds the command itself from its own
 * approved list, runs it as an argv array (no shell) and returns the output.
 *
 * Run it with the PHP built-in server:
 *   php -S 0.0.0.0:9443 agent.php
 * behind IIS (ServBay), Apache or nginx, point the document root at this file
 * with the /run route mapped to it. See README.md.
 */

const AGENT_VERSION = '1.0.0';
const CLOCK_SKEW = 300;

// The complete list of operations this agent will ever run. It mirrors
// App\Services\Deployment\ApprovedOperations in the application.
const OPERATIONS = [
    'probe', 'repo.status', 'repo.identity', 'repo.remote', 'repo.fetch', 'repo.compare', 'repo.backup',
    'repo.stash', 'repo.sync', 'repo.stage', 'repo.staged', 'repo.unstage', 'repo.commit',
    'repo.push', 'frontend.inspect', 'frontend.install', 'frontend.build',
    'frontend.typecheck', 'frontend.lint', 'backend.inspect', 'backend.install',
    'backend.validate', 'backend.boot', 'verify.assets',
];

const LONG_RUNNING = ['repo.fetch', 'frontend.install', 'frontend.build', 'backend.install'];

function agent_config(): array
{
    $file = __DIR__.'/agent.config.php';
    if (! is_file($file)) {
        return ['error' => 'agent.config.php is missing. Copy config.example.php and fill it in.'];
    }

    $config = require $file;

    return is_array($config) ? $config : ['error' => 'agent.config.php must return an array.'];
}

function agent_respond(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function agent_log(array $config, string $line): void
{
    $file = (string) ($config['log_file'] ?? '');
    if ($file === '') {
        return;
    }
    @file_put_contents($file, '['.gmdate('c').'] '.$line."\n", FILE_APPEND);
}

function agent_branch(string $branch): string
{
    if (preg_match('#^[A-Za-z0-9._/-]{1,160}$#', $branch) !== 1 || str_contains($branch, '..')) {
        throw new InvalidArgumentException('That branch name is not valid.');
    }

    return $branch;
}

function agent_url(string $url): string
{
    if (preg_match('#^(https?://|ssh://|git@|file://)#', $url) !== 1 || preg_match('/\s/', $url) === 1) {
        throw new InvalidArgumentException('That repository URL is not valid.');
    }

    return $url;
}

function agent_package_manager(string $manager): string
{
    return in_array($manager, ['npm', 'pnpm', 'yarn'], true) ? $manager : 'npm';
}

function agent_join(string $base, string $relative): string
{
    $relative = trim(str_replace('\\', '/', $relative), '/');

    return rtrim($base, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
}

/** @return list<array{key: string, cwd: string, argv: list<string>}> */
function agent_commands(string $operation, array $params, array $config): array
{
    if (! in_array($operation, OPERATIONS, true)) {
        throw new InvalidArgumentException('That operation is not approved for deployment.');
    }

    $project = rtrim((string) ($config['project_dir'] ?? ''), '/\\');
    if ($project === '') {
        throw new InvalidArgumentException('This agent has no project directory configured.');
    }

    $frontend = agent_join($project, (string) ($config['frontend_dir'] ?? 'frontend'));
    $backend = agent_join($project, (string) ($config['backend_dir'] ?? 'backend'));
    $branch = agent_branch((string) ($params['branch'] ?? ($config['branch'] ?? 'main')));
    // Only the operations that talk to the remote need a URL; validating it
    // eagerly would make a probe or a build fail on a host that does not
    // configure one.
    $url = static fn (): string => agent_url((string) ($params['url'] ?? ($config['repository_url'] ?? '')));
    $manager = agent_package_manager((string) ($params['package_manager'] ?? 'npm'));
    $buildDir = trim((string) ($params['build_dir'] ?? 'dist')) ?: 'dist';

    switch ($operation) {
        case 'probe':
            return [
                ['key' => 'git', 'cwd' => $project, 'argv' => ['git', '--version']],
                ['key' => 'worktree', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'rev-parse', '--show-toplevel']],
                ['key' => 'node', 'cwd' => $project, 'argv' => ['node', '--version']],
                ['key' => 'npm', 'cwd' => $project, 'argv' => ['npm', '--version']],
                ['key' => 'php', 'cwd' => $project, 'argv' => ['php', '--version']],
                ['key' => 'composer', 'cwd' => $project, 'argv' => ['composer', '--version']],
            ];
        case 'repo.status':
            return [
                ['key' => 'branch', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'rev-parse', '--abbrev-ref', 'HEAD']],
                ['key' => 'head', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'rev-parse', 'HEAD']],
                ['key' => 'working_tree', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'status', '--porcelain=v1', '--untracked-files=all']],
            ];
        case 'repo.identity':
            return [['key' => 'identity', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'var', 'GIT_AUTHOR_IDENT']]];
        case 'repo.remote':
            return [['key' => 'remote', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'ls-remote', $url(), 'refs/heads/'.$branch]]];
        case 'repo.fetch':
            return [['key' => 'fetch', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'fetch', '--no-tags', '--prune', $url(), $branch]]];
        case 'repo.compare':
            return [
                ['key' => 'commits', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'log', '--pretty=format:%H%x1f%h%x1f%an%x1f%aI%x1f%s', 'FETCH_HEAD', '^HEAD']],
                ['key' => 'files', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'diff', '--name-status', 'HEAD', 'FETCH_HEAD']],
            ];
        case 'repo.backup':
            return [
                ['key' => 'diff', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'diff', 'HEAD']],
                ['key' => 'head', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'rev-parse', 'HEAD']],
            ];
        case 'repo.stash':
            return [['key' => 'stash', 'cwd' => $project, 'argv' => [
                'git', '-C', $project, 'stash', 'push', '--include-untracked',
                '-m', 'pre-sync snapshot '.gmdate('Y-m-d H:i:s'),
            ]]];
        case 'repo.sync':
            return [['key' => 'merge', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'merge', '--ff-only', 'FETCH_HEAD']]];
        case 'repo.stage':
            $paths = [];
            foreach ((array) ($params['paths'] ?? []) as $path) {
                $item = str_replace('\\', '/', trim((string) $path));
                if ($item === '' || str_starts_with($item, '-') || str_starts_with($item, '/') || str_contains($item, '..') || str_contains($item, "\0")) {
                    throw new InvalidArgumentException('One of the repository paths is not valid.');
                }
                $paths[] = $item;
            }
            if ($paths === []) {
                throw new InvalidArgumentException('At least one path is required.');
            }

            return [['key' => 'stage', 'cwd' => $project, 'argv' => array_merge(['git', '-C', $project, 'add', '--'], array_values(array_unique($paths)))]];
        case 'repo.staged':
            return [['key' => 'staged', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'diff', '--cached', '--name-only']]];
        case 'repo.unstage':
            $paths = [];
            foreach ((array) ($params['paths'] ?? []) as $path) {
                $item = str_replace('\\', '/', trim((string) $path));
                if ($item === '' || str_starts_with($item, '-') || str_starts_with($item, '/') || str_contains($item, '..') || str_contains($item, "\0")) {
                    throw new InvalidArgumentException('One of the repository paths is not valid.');
                }
                $paths[] = $item;
            }
            if ($paths === []) {
                throw new InvalidArgumentException('At least one path is required.');
            }

            return [['key' => 'unstage', 'cwd' => $project, 'argv' => array_merge(['git', '-C', $project, 'reset', '-q', 'HEAD', '--'], array_values(array_unique($paths)))]];
        case 'repo.commit':
            $message = trim(str_replace("\0", '', (string) ($params['message'] ?? '')));
            if ($message === '') {
                throw new InvalidArgumentException('A commit message is required.');
            }
            return [['key' => 'commit', 'cwd' => $project, 'argv' => [
                'git', '-C', $project,
                'commit', '--no-gpg-sign', '-m', mb_substr($message, 0, 500),
            ]]];
        case 'repo.push':
            return [['key' => 'push', 'cwd' => $project, 'argv' => ['git', '-C', $project, 'push', $url(), 'HEAD:refs/heads/'.$branch]]];
        case 'frontend.inspect':
            return [['key' => 'inspect', 'cwd' => $frontend, 'argv' => [
                'php', '-r',
                '$lock=null;foreach([\'package-lock.json\',\'pnpm-lock.yaml\',\'yarn.lock\'] as $f){if(is_file($f)){$lock=$f;break;}}'
                .'$raw=@file_get_contents(\'package.json\');$pkg=$raw!==false?json_decode($raw,true):null;'
                .'if(!is_array($pkg)){echo json_encode([\'error\'=>\'package.json is missing or unreadable\']);exit(0);}'
                .'$scripts=is_array($pkg[\'scripts\']??null)?$pkg[\'scripts\']:new stdClass();'
                .'echo json_encode([\'lock\'=>$lock,\'scripts\'=>$scripts]);',
            ]]];
        case 'frontend.install':
            return [['key' => 'install', 'cwd' => $frontend, 'argv' => match ($manager) {
                'pnpm' => ['pnpm', 'install', '--frozen-lockfile', '--reporter=append-only'],
                'yarn' => ['yarn', 'install', '--frozen-lockfile'],
                default => ($params['locked'] ?? true)
                    ? ['npm', 'ci', '--no-audit', '--no-fund']
                    : ['npm', 'install', '--no-audit', '--no-fund'],
            }]];
        case 'frontend.build':
            return [['key' => 'build', 'cwd' => $frontend, 'argv' => match ($manager) {
                'pnpm' => ['pnpm', 'run', 'build'],
                'yarn' => ['yarn', 'run', 'build'],
                default => ['npm', 'run', 'build'],
            }]];
        case 'frontend.typecheck':
            return [['key' => 'typecheck', 'cwd' => $frontend, 'argv' => [$manager, 'run', 'typecheck']]];
        case 'frontend.lint':
            return [['key' => 'lint', 'cwd' => $frontend, 'argv' => [$manager, 'run', 'lint']]];
        case 'backend.inspect':
            return [['key' => 'inspect', 'cwd' => $backend, 'argv' => [
                'php', '-r',
                "echo json_encode(['artisan'=>file_exists('artisan'),'composer'=>file_exists('composer.json'),'lock'=>file_exists('composer.lock'),'env'=>file_exists('.env'),'php'=>PHP_VERSION]);",
            ]]];
        case 'backend.install':
            return [['key' => 'install', 'cwd' => $backend, 'argv' => [
                'composer', 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--optimize-autoloader', '--no-progress',
            ]]];
        case 'backend.validate':
            return [['key' => 'validate', 'cwd' => $backend, 'argv' => ['composer', 'validate', '--no-check-publish', '--no-interaction']]];
        case 'backend.boot':
            return [['key' => 'boot', 'cwd' => $backend, 'argv' => ['php', 'artisan', '--version']]];
        case 'verify.assets':
            return [['key' => 'assets', 'cwd' => $frontend, 'argv' => [
                'php', '-r',
                'exit(is_file($argv[1])?0:1);',
                agent_join($frontend, $buildDir.'/index.html'),
            ]]];
    }

    throw new InvalidArgumentException('That operation is not approved for deployment.');
}

/**
 * Run one argv step without a shell.
 *
 * @param  array{key: string, cwd: string, argv: list<string>}  $command
 * @return array{key: string, command: string, exit_code: int, output: string, ok: bool}
 */
function agent_execute(array $command, int $timeout): array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $output = '';
    $exit = 127;
    $ok = false;

    if (! is_dir($command['cwd'])) {
        return [
            'key' => $command['key'],
            'command' => implode(' ', $command['argv']),
            'exit_code' => 127,
            'output' => 'The directory '.$command['cwd'].' does not exist on this host.',
            'ok' => false,
        ];
    }

    $process = @proc_open($command['argv'], $descriptors, $pipes, $command['cwd']);
    if (is_resource($process)) {
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = microtime(true) + $timeout;

        while (true) {
            $read = array_values(array_filter([$pipes[1], $pipes[2]], static fn ($pipe): bool => is_resource($pipe) && ! feof($pipe)));
            if ($read === []) {
                break;
            }
            $write = null;
            $except = null;
            @stream_select($read, $write, $except, 0, 200000);
            foreach ($read as $pipe) {
                $chunk = (string) stream_get_contents($pipe);
                if ($chunk !== '') {
                    $output .= $chunk;
                }
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                $output .= "\nThe command timed out after ".$timeout." seconds.";
                break;
            }
        }

        $exit = proc_close($process);
        $ok = $exit === 0;
    } else {
        $output = 'The command could not be started: '.$command['argv'][0].' is not installed on this host or the directory is missing.';
    }

    return [
        'key' => $command['key'],
        'command' => implode(' ', $command['argv']),
        'exit_code' => $exit,
        'output' => mb_substr($output, -20000),
        'ok' => $ok,
    ];
}

/** @param list<array{key: string, command: string, exit_code: int, output: string, ok: bool}> $steps */
function agent_data(string $operation, array $steps): array
{
    $byKey = [];
    foreach ($steps as $step) {
        $byKey[$step['key']] = $step['output'];
    }

    $firstLine = static fn (string $value): string => mb_substr(trim((string) strtok($value, "\n")), 0, 120);
    $json = static function (string $value): array {
        $decoded = json_decode(trim($value), true);

        return is_array($decoded) ? $decoded : [];
    };

    switch ($operation) {
        case 'probe':
            return [
                'versions' => [
                    'git' => $firstLine($byKey['git'] ?? ''),
                    'node' => $firstLine($byKey['node'] ?? ''),
                    'npm' => $firstLine($byKey['npm'] ?? ''),
                    'php' => $firstLine($byKey['php'] ?? ''),
                    'composer' => $firstLine($byKey['composer'] ?? ''),
                ],
                'project_root' => trim($byKey['worktree'] ?? ''),
            ];
        case 'repo.status':
            $dirty = [];
            $changes = [];
            foreach (preg_split('/\r?\n/', $byKey['working_tree'] ?? '') ?: [] as $line) {
                $line = rtrim($line);
                if (strlen($line) > 3) {
                    $path = trim(substr($line, 3));
                    $index = $line[0] ?? ' ';
                    $worktree = $line[1] ?? ' ';
                    $dirty[] = $path;
                    $kind = ($index === '?' || $worktree === '?') ? 'untracked'
                        : (($index !== ' ' && $worktree === ' ') ? 'staged'
                            : (($index === ' ' && $worktree !== ' ') ? 'unstaged' : 'staged_and_unstaged'));
                    $changes[] = ['path' => $path, 'index' => $index, 'worktree' => $worktree, 'kind' => $kind];
                }
            }

            return [
                'branch' => trim($byKey['branch'] ?? ''),
                'head' => trim($byKey['head'] ?? ''),
                'dirty' => array_values(array_unique($dirty)),
                'changes' => $changes,
            ];
        case 'repo.identity':
            return ['identity' => trim($byKey['identity'] ?? '')];
        case 'repo.remote':
            foreach (preg_split('/\r?\n/', $byKey['remote'] ?? '') ?: [] as $line) {
                $parts = preg_split('/\s+/', trim($line)) ?: [];
                if (count($parts) >= 2 && preg_match('/^[0-9a-f]{7,40}$/', $parts[0]) === 1) {
                    return ['remote_sha' => $parts[0]];
                }
            }

            return ['remote_sha' => ''];
        case 'repo.compare':
            $commits = [];
            foreach (preg_split('/\r?\n/', $byKey['commits'] ?? '') ?: [] as $line) {
                $parts = explode("\x1f", $line);
                if (count($parts) < 5) {
                    continue;
                }
                $commits[] = [
                    'sha' => $parts[0], 'short_sha' => $parts[1], 'author' => $parts[2],
                    'date' => $parts[3], 'message' => $parts[4], 'url' => null,
                ];
            }

            $map = ['A' => 'added', 'M' => 'modified', 'D' => 'deleted', 'R' => 'renamed', 'C' => 'copied', 'T' => 'modified'];
            $files = [];
            foreach (preg_split('/\r?\n/', $byKey['files'] ?? '') ?: [] as $line) {
                $parts = preg_split('/\t/', rtrim($line)) ?: [];
                $filename = (string) end($parts);
                if ($filename === '') {
                    continue;
                }
                $files[] = [
                    'filename' => $filename,
                    'status' => $map[substr((string) ($parts[0] ?? 'M'), 0, 1)] ?? 'modified',
                    'additions' => 0,
                    'deletions' => 0,
                ];
            }

            return ['commits' => $commits, 'files' => $files];
        case 'repo.backup':
            return ['diff' => (string) ($byKey['diff'] ?? ''), 'head' => trim($byKey['head'] ?? '')];
        case 'repo.staged':
            return ['files' => array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $byKey['staged'] ?? '') ?: [])))];
        case 'frontend.inspect':
        case 'backend.inspect':
            return $json($byKey['inspect'] ?? '');
        default:
            return [];
    }
}

$config = agent_config();
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if ($path === '/health') {
    if (isset($config['error'])) {
        agent_respond(500, ['ok' => false, 'error' => $config['error'], 'version' => AGENT_VERSION]);
    }
    agent_respond(200, [
        'ok' => true,
        'version' => AGENT_VERSION,
        'php' => PHP_VERSION,
        'project_dir' => (string) ($config['project_dir'] ?? ''),
    ]);
}

if ($path !== '/run' || $method !== 'POST') {
    agent_respond(404, ['ok' => false, 'error' => 'Unknown endpoint. POST /run is the only operation endpoint.']);
}

if (isset($config['error'])) {
    agent_respond(500, ['ok' => false, 'error' => $config['error']]);
}

$secret = (string) ($config['secret'] ?? '');
if ($secret === '') {
    agent_respond(500, ['ok' => false, 'error' => 'The agent has no shared secret configured.']);
}

$body = (string) file_get_contents('php://input');
$timestamp = (string) ($_SERVER['HTTP_X_DEPLOYMENT_TIMESTAMP'] ?? '');
$signature = (string) ($_SERVER['HTTP_X_DEPLOYMENT_SIGNATURE'] ?? '');

if ($timestamp === '' || $signature === '' || ! ctype_digit($timestamp)) {
    agent_respond(401, ['ok' => false, 'error' => 'The request is not signed.']);
}

if (abs(time() - (int) $timestamp) > CLOCK_SKEW) {
    agent_respond(401, ['ok' => false, 'error' => 'The request timestamp is outside the allowed window. Check the clock on both hosts.']);
}

if (! hash_equals(hash_hmac('sha256', $timestamp.'.'.$body, $secret), $signature)) {
    agent_respond(401, ['ok' => false, 'error' => 'The request signature is not valid.']);
}

$payload = json_decode($body, true);
if (! is_array($payload) || ! isset($payload['operation'])) {
    agent_respond(422, ['ok' => false, 'error' => 'The request body must name an operation.']);
}

$operation = (string) $payload['operation'];
$params = is_array($payload['params'] ?? null) ? $payload['params'] : [];

if (! in_array($operation, OPERATIONS, true)) {
    agent_respond(422, ['ok' => false, 'error' => 'That operation is not approved for deployment.']);
}

$timeout = in_array($operation, LONG_RUNNING, true) ? 1800 : 180;
$steps = [];
$ok = true;

try {
    foreach (agent_commands($operation, $params, $config) as $command) {
        $step = agent_execute($command, $timeout);
        $steps[] = $step;
        agent_log($config, $operation.' '.$step['key'].' exit='.$step['exit_code']);
        if (! $step['ok'] && $operation !== 'probe') {
            $ok = false;
            break;
        }
    }
} catch (Throwable $exception) {
    agent_respond(422, ['ok' => false, 'error' => $exception->getMessage(), 'steps' => $steps]);
}

$data = agent_data($operation, $steps);

if ($operation === 'probe') {
    $capabilities = [];
    foreach ($steps as $step) {
        $capabilities[$step['key']] = $step['ok'];
    }
    $data['capabilities'] = $capabilities;
    $ok = ($capabilities['worktree'] ?? false) === true;
}

$failed = null;
foreach ($steps as $step) {
    if (! $step['ok']) {
        $failed = $step;
        break;
    }
}

agent_respond(200, [
    'ok' => $ok,
    'version' => AGENT_VERSION,
    'steps' => $steps,
    'data' => $data,
    'error' => $ok ? '' : mb_substr(trim((string) ($failed['output'] ?? 'The operation failed.')), -500),
]);

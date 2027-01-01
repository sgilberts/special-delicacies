<?php

namespace App\Services;

use App\Exceptions\DeploymentBusyException;
use App\Models\DeploymentOperation;
use App\Models\RestaurantSetting;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\DeliveryZoneSeeder;
use Database\Seeders\ReservationSeeder;
use Database\Seeders\RestaurantSettingSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\StaffUserSeeder;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Deployment state, migrations and approved seeders.
 *
 * Two operational modes share this service:
 *
 * - Initial installation (`deploy:install` on the server console) needs no
 *   administrator session at all: it checks the database, runs pending
 *   migrations and the approved initial seeders, then records completion.
 * - Ongoing management (the deployment page) runs the same operations behind
 *   an authenticated, authorised administrator, and only while an
 *   administrator has the deployment feature switched on.
 *
 * Neither mode is destructive: only `migrate` and named seeders are ever run,
 * never `migrate:fresh`, `migrate:refresh` or `db:wipe`.
 */
class DeploymentService
{
    public const SETTING_ENABLED = 'deployment.management_enabled';

    public const SETTING_INITIALIZED = 'deployment.initialized_at';

    public const SETTING_LAST_INSTALL = 'deployment.last_install_at';

    public const LOCK_KEY = 'deployment:operations';

    /**
     * The only seeders that may be run from the deployment interface or the
     * installer. Every one of them is idempotent (`firstOrCreate` /
     * `updateOrCreate`), so a retry never duplicates settings, roles,
     * permissions or accounts and never resets an existing password.
     *
     * @var array<string, array{class: class-string, label: string, group: string, description: string}>
     */
    public const SEEDERS = [
        'roles' => [
            'class' => RoleAndPermissionSeeder::class,
            'label' => 'Roles and permissions',
            'group' => 'essential',
            'description' => 'Creates the staff roles and their permission grants. Existing grants are never removed.',
        ],
        'settings' => [
            'class' => RestaurantSettingSeeder::class,
            'label' => 'Restaurant settings',
            'group' => 'essential',
            'description' => 'Creates missing default settings only; values you have changed are left untouched.',
        ],
        'reservations' => [
            'class' => ReservationSeeder::class,
            'label' => 'Reservation defaults',
            'group' => 'essential',
            'description' => 'Creates the reservation policy settings and booking categories when they are missing.',
        ],
        'delivery_zones' => [
            'class' => DeliveryZoneSeeder::class,
            'label' => 'Delivery zones',
            'group' => 'essential',
            'description' => 'Creates the starter delivery zones when none exist.',
        ],
        'admin' => [
            'class' => AdminUserSeeder::class,
            'label' => 'Super Administrator account',
            'group' => 'bootstrap',
            'description' => 'Creates the first Super Administrator only if the account does not exist yet. Never resets an existing password.',
        ],
        'staff' => [
            'class' => StaffUserSeeder::class,
            'label' => 'Starter staff accounts',
            'group' => 'bootstrap',
            'description' => 'Creates the seeded waiter, kitchen and delivery accounts when missing. Optional for production.',
        ],
    ];

    /** Actions the deployment interface may never run. */
    private const FORBIDDEN_COMMANDS = ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'db:wipe'];

    /**
     * Deployment management is on unless an administrator switched it off.
     *
     * A fresh installation, a new deployment and an installation whose setting
     * was never written (or was written as null) all report enabled; only an
     * explicit "false" disables the public page, its API and the footer link.
     * A database that is not migrated yet has no settings table at all, which
     * is likewise treated as the default: enabled.
     */
    public function managementEnabled(): bool
    {
        try {
            return RestaurantSetting::getValue(self::SETTING_ENABLED) !== 'false';
        } catch (Throwable) {
            return true;
        }
    }

    public function setManagementEnabled(bool $enabled, ?User $actor = null): void
    {
        RestaurantSetting::setValue(self::SETTING_ENABLED, $enabled ? 'true' : 'false', 'deployment');

        app(AuditService::class)->log(
            $actor,
            'deployment.management_visibility',
            $enabled ? 'Deployment management enabled.' : 'Deployment management disabled.',
            null,
            ['enabled' => ! $enabled],
            ['enabled' => $enabled],
        );

        Log::notice('Deployment management visibility changed.', [
            'enabled' => $enabled,
            'actor_id' => $actor?->getKey(),
        ]);
    }

    public function initialized(): bool
    {
        return RestaurantSetting::getValue(self::SETTING_INITIALIZED) !== null;
    }

    /** @return array{connected: bool, driver: string, database: string, error?: string} */
    public function database(): array
    {
        $driver = (string) config('database.default');
        $name = (string) config("database.connections.{$driver}.database");

        try {
            DB::connection()->getPdo();
            DB::select('select 1');

            return [
                'connected' => true,
                'driver' => $driver,
                'database' => $this->safeDatabaseName($driver, $name),
            ];
        } catch (Throwable $exception) {
            Log::warning('Deployment database check failed.', ['exception' => $exception::class]);

            return [
                'connected' => false,
                'driver' => $driver,
                'database' => $this->safeDatabaseName($driver, $name),
                'error' => 'The configured database could not be reached. Check the connection settings on the server.',
            ];
        }
    }

    /**
     * Pending migrations, read from Laravel's own migration repository so the
     * report is exactly what `php artisan migrate` would apply.
     *
     * @return array{pending: list<string>, pending_count: int, applied_count: int, repository: bool}
     */
    public function migrations(): array
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([database_path('migrations')]);
        $repository = $migrator->getRepository();

        $exists = false;
        $ran = [];
        try {
            $exists = $repository->repositoryExists();
            if ($exists) {
                $ran = $repository->getRan();
            }
        } catch (Throwable $exception) {
            Log::warning('Deployment migration repository could not be read.', ['exception' => $exception::class]);
        }

        $pending = array_values(array_diff(array_keys($files), $ran));

        return [
            'pending' => $pending,
            'pending_count' => count($pending),
            'applied_count' => count($ran),
            'repository' => $exists,
        ];
    }

    /**
     * Report the deployment state. Status is the first thing an operator runs
     * on a brand-new database, where the application's own tables do not exist
     * yet, so every read here tolerates a schema that has not been migrated.
     *
     * @return array<string, mixed>
     */
    public function status(?User $actor = null): array
    {
        $database = $this->database();
        $migrations = $database['connected']
            ? $this->migrations()
            : ['pending' => [], 'pending_count' => 0, 'applied_count' => 0, 'repository' => false];

        $settingsReady = $database['connected'] && Schema::hasTable('restaurant_settings');
        $operationsReady = $database['connected'] && Schema::hasTable('deployment_operations');

        $initialized = $settingsReady && $this->initialized();
        $managementEnabled = $settingsReady && $this->managementEnabled();

        return [
            'initialized' => $initialized,
            'initialized_at' => $settingsReady ? RestaurantSetting::getValue(self::SETTING_INITIALIZED) : null,
            'last_install_at' => $settingsReady ? RestaurantSetting::getValue(self::SETTING_LAST_INSTALL) : null,
            'management_enabled' => $managementEnabled,
            'environment' => app()->environment(),
            'database' => $database,
            'migrations' => $migrations,
            // Bootstrap (first installation from the console) is still needed
            // until a completed installation is recorded.
            'bootstrap_available' => ! $initialized,
            'seeders' => $operationsReady ? $this->seeders() : $this->seedersWithoutHistory(),
            'operations' => $operationsReady ? $this->operations(10) : [],
            'busy' => $this->busy(),
            'capabilities' => [
                'migrate' => $database['connected'] && $migrations['pending_count'] > 0,
                'seed' => $database['connected'],
            ],
        ];
    }

    /**
     * Real health probes behind the deployment page's status tiles. Every
     * value comes from an actual check in this process, never from a stored
     * flag, so the page cannot show a green tile for a service that is down.
     *
     * @return array<string, array{ok: bool, detail: string}>
     */
    public function health(): array
    {
        $database = $this->database();

        return [
            'backend' => ['ok' => true, 'detail' => 'The API answered this request.'],
            'database' => [
                'ok' => $database['connected'],
                'detail' => $database['driver'].' · '.$database['database'],
            ],
            'reverb' => $this->reverbHealth(),
            'storage' => $this->storageHealth(),
        ];
    }

    /** @return array{ok: bool, detail: string} */
    private function reverbHealth(): array
    {
        // The address the application itself connects to, not the bind address
        // the Reverb server listens on: on a multi-service host those differ.
        $host = (string) config('reverb.apps.apps.0.options.host', '');
        if ($host === '') {
            $host = (string) config('reverb.servers.reverb.host', '127.0.0.1');
        }
        $host = rtrim((string) preg_replace('#^https?://#', '', $host), '/');
        if (in_array($host, ['0.0.0.0', '::', '', 'localhost'], true)) {
            $host = '127.0.0.1';
        }
        $port = (int) config('reverb.apps.apps.0.options.port', config('reverb.servers.reverb.port', 8080));

        $connection = @fsockopen($host, $port, $errorCode, $errorMessage, 1.0);
        if (is_resource($connection)) {
            fclose($connection);

            return ['ok' => true, 'detail' => $host.':'.$port.' reachable'];
        }

        return ['ok' => false, 'detail' => $host.':'.$port.' unreachable'];
    }

    /** @return array{ok: bool, detail: string} */
    private function storageHealth(): array
    {
        $disk = storage_path('app/public');
        $link = public_path('storage');

        $diskState = ! is_dir($disk) ? 'missing' : (is_writable($disk) ? 'writable' : 'not writable');
        // A symlink whose target is missing reads as a directory only when the
        // target exists, so it is reported as broken rather than present.
        $linkState = is_link($link) ? (is_dir($link) ? 'present' : 'broken') : (is_dir($link) ? 'present' : 'missing');

        return [
            'ok' => $diskState === 'writable' && $linkState === 'present',
            'detail' => sprintf('public disk %s · storage link %s', $diskState, $linkState),
        ];
    }

    /**
     * Whether a deployment operation is running. The lock flag lives in the
     * configured cache store, whose table only exists after migrations.
     */
    private function busy(): bool
    {
        try {
            return Cache::get(self::LOCK_KEY.':busy') === true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The approved seeder list before the operations table exists.
     *
     * @return list<array<string, mixed>>
     */
    private function seedersWithoutHistory(): array
    {
        return array_values(array_map(fn (string $key, array $seeder): array => [
            'key' => $key,
            'label' => $seeder['label'],
            'group' => $seeder['group'],
            'description' => $seeder['description'],
            'last_status' => null,
            'last_run_at' => null,
        ], array_keys(self::SEEDERS), self::SEEDERS));
    }

    /** @return list<array<string, mixed>> */
    public function seeders(): array
    {
        $rows = [];
        foreach (self::SEEDERS as $key => $seeder) {
            $last = DeploymentOperation::query()
                ->where('action', 'seed:'.$key)
                ->latest('id')
                ->first();

            $rows[] = [
                'key' => $key,
                'label' => $seeder['label'],
                'group' => $seeder['group'],
                'description' => $seeder['description'],
                'last_status' => $last?->status,
                'last_run_at' => $last?->finished_at?->toIso8601String(),
            ];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function operations(int $limit = 20): array
    {
        return DeploymentOperation::query()
            ->latest('id')
            ->limit(max(1, min($limit, 50)))
            ->get()
            ->map(fn (DeploymentOperation $operation) => [
                'id' => $operation->id,
                'action' => $operation->action,
                'status' => $operation->status,
                'actor' => $operation->actor_label
                    ?? ($operation->actor_type === DeploymentOperation::ACTOR_SYSTEM ? 'System / deployment' : 'Administrator'),
                'environment' => $operation->environment,
                'summary' => $operation->summary,
                'started_at' => $operation->started_at?->toIso8601String(),
                'finished_at' => $operation->finished_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Apply pending migrations. `$force` supplies Laravel's `--force` flag,
     * which only skips the interactive production confirmation; it never
     * resets, wipes or refreshes the database.
     *
     * @return array<string, mixed>
     */
    public function migrate(bool $force, ?User $actor = null): array
    {
        $this->assertNotForbidden('migrate');

        return $this->runLocked('migrate', $actor, function () use ($force): array {
            $before = $this->migrations();
            // An HTTP request cannot answer Laravel's interactive production
            // prompt, so production runs always supply the confirmation flag.
            $needsForce = $force || app()->environment('production');
            $arguments = $needsForce ? ['--force' => true] : [];

            $exitCode = Artisan::call('migrate', $arguments);
            $output = trim(Artisan::output());
            $after = $this->migrations();

            return [
                'success' => $exitCode === 0,
                'mode' => $force ? 'force' : 'normal',
                'forced' => $needsForce,
                'exit_code' => $exitCode,
                'applied' => $before['pending'],
                'remaining' => $after['pending'],
                'output' => $this->sanitize($output !== '' ? $output : 'Nothing to migrate.'),
                'summary' => sprintf(
                    '%s migration run: %d pending before, %d pending after.',
                    $force ? 'Force' : 'Normal',
                    $before['pending_count'],
                    $after['pending_count'],
                ),
            ];
        });
    }

    /** @return array<string, mixed> */
    public function seed(string $key, ?User $actor = null): array
    {
        $seeder = self::SEEDERS[$key] ?? null;
        if ($seeder === null) {
            throw new RuntimeException('That seeder is not approved for deployment.');
        }

        return $this->runLocked('seed:'.$key, $actor, function () use ($key, $seeder): array {
            $exitCode = Artisan::call('db:seed', ['--class' => $seeder['class'], '--force' => true]);
            $output = trim(Artisan::output());

            return [
                'success' => $exitCode === 0,
                'seeder' => $key,
                'label' => $seeder['label'],
                'exit_code' => $exitCode,
                'output' => $this->sanitize($output !== '' ? $output : 'Seeder finished with no output.'),
                'summary' => 'Ran the '.$seeder['label'].' seeder.',
            ];
        });
    }

    /**
     * Initial installation, used by the `deploy:install` console command. It
     * needs no authenticated administrator: the operator runs it on the server.
     *
     * @param  callable(string): void|null  $progress
     * @return array<string, mixed>
     */
    public function install(bool $withAccounts = false, bool $skipSeed = false, ?callable $progress = null): array
    {
        $progress ??= static function (string $line): void {};

        return $this->runLocked('install', null, function () use ($withAccounts, $skipSeed, $progress): array {
            $steps = [];

            $database = $this->database();
            $progress('Database: '.$database['driver'].' / '.$database['database'].' — '.($database['connected'] ? 'connected' : 'unreachable'));
            $steps[] = ['step' => 'database', 'ok' => $database['connected'], 'detail' => $database['database']];
            if (! $database['connected']) {
                return ['success' => false, 'steps' => $steps, 'message' => 'The database could not be reached.', 'output' => ''];
            }

            $before = $this->migrations();
            $progress(sprintf('Migrations: %d applied, %d pending.', $before['applied_count'], $before['pending_count']));

            $exit = Artisan::call('migrate', ['--force' => true]);
            $output = trim(Artisan::output());
            $after = $this->migrations();
            $progress(sprintf('Migrate exited %d — %d pending remaining.', $exit, $after['pending_count']));
            $steps[] = ['step' => 'migrate', 'ok' => $exit === 0 && $after['pending_count'] === 0, 'detail' => $after['pending_count'].' pending'];

            if ($exit !== 0 || $after['pending_count'] > 0) {
                return [
                    'success' => false,
                    'steps' => $steps,
                    'message' => 'Migrations did not complete.',
                    'output' => $this->sanitize($output),
                ];
            }

            $seedKeys = $skipSeed ? [] : ['roles', 'settings', 'reservations', 'delivery_zones'];
            if ($withAccounts) {
                $seedKeys[] = 'admin';
                $seedKeys[] = 'staff';
            }

            $seedOk = true;
            foreach ($seedKeys as $key) {
                $seeder = self::SEEDERS[$key];
                $seedExit = Artisan::call('db:seed', ['--class' => $seeder['class'], '--force' => true]);
                $seedOutput = trim(Artisan::output());
                $output .= "\n".$seedOutput;
                $progress(sprintf('Seeder %s exited %d.', $seeder['label'], $seedExit));
                $steps[] = ['step' => 'seed:'.$key, 'ok' => $seedExit === 0, 'detail' => $seeder['label']];
                $seedOk = $seedOk && $seedExit === 0;
                $this->record('seed:'.$key, $seedExit === 0 ? DeploymentOperation::STATUS_SUCCESS : DeploymentOperation::STATUS_FAILED, null, $seeder['label'].' seeder (install).', $seedOutput);
            }

            if (! $seedOk) {
                return [
                    'success' => false,
                    'steps' => $steps,
                    'message' => 'One or more initial seeders failed.',
                    'output' => $this->sanitize($output),
                ];
            }

            $now = now();
            RestaurantSetting::setValue(self::SETTING_INITIALIZED, $now->toIso8601String(), 'deployment');
            RestaurantSetting::setValue(self::SETTING_LAST_INSTALL, $now->toIso8601String(), 'deployment');
            // A completed installation makes the management page available to
            // the administrator, who can switch it off from Settings at any time.
            RestaurantSetting::setValue(self::SETTING_ENABLED, 'true', 'deployment');

            $progress('Deployment initialised. Deployment management is now available in Settings.');

            return [
                'success' => true,
                'steps' => $steps,
                'message' => 'Deployment completed.',
                'output' => $this->sanitize($output),
            ];
        });
    }

    /**
     * Run one deployment operation under a lock so two requests can never run
     * migrations at the same time.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function runLocked(string $action, ?User $actor, callable $operation)
    {
        $lock = $this->acquireLock();

        try {
            Cache::put(self::LOCK_KEY.':busy', true, 300);
        } catch (Throwable) {
            // The cache table only exists after migrations; the lock itself is
            // what guarantees exclusivity, this flag is informational.
        }

        $startedAt = now();

        try {
            $result = $operation();

            $this->record(
                $action,
                ($result['success'] ?? false) ? DeploymentOperation::STATUS_SUCCESS : DeploymentOperation::STATUS_FAILED,
                $actor,
                (string) ($result['summary'] ?? $result['message'] ?? $action),
                (string) ($result['output'] ?? ''),
                $startedAt,
            );

            $this->audit($action, $actor, (bool) ($result['success'] ?? false), (string) ($result['summary'] ?? $action));

            return $result;
        } catch (Throwable $exception) {
            $this->record($action, DeploymentOperation::STATUS_FAILED, $actor, $exception->getMessage(), '', $startedAt);
            $this->audit($action, $actor, false, $exception->getMessage());

            throw $exception;
        } finally {
            try {
                Cache::forget(self::LOCK_KEY.':busy');
            } catch (Throwable) {
                // See above: the flag is informational only.
            }
            $lock->release();
        }
    }

    /**
     * Take the deployment lock.
     *
     * The configured cache store is usually the database, whose lock table is
     * created by the very migrations the first installation has to run. When
     * that store cannot provide a lock, the file store provides the same
     * exclusivity for the bootstrap run instead of silently running unlocked.
     */
    public function acquireLock(): Lock
    {
        try {
            $lock = Cache::lock(self::LOCK_KEY, 300);
            $acquired = $lock->get();
        } catch (Throwable) {
            $lock = Cache::store('file')->lock(self::LOCK_KEY, 300);
            $acquired = $lock->get();
        }

        if (! $acquired) {
            throw new DeploymentBusyException('Another deployment operation is already running. Wait for it to finish.');
        }

        return $lock;
    }

    /**
     * Record the operation. The record is best effort: on a database that is
     * unreachable or not yet migrated there is nowhere to write it, and that
     * must never replace the real result with a second exception.
     */
    private function record(string $action, string $status, ?User $actor, string $summary, string $output = '', ?\DateTimeInterface $startedAt = null): void
    {
        try {
            DeploymentOperation::create([
                'action' => $action,
                'status' => $status,
                'actor_type' => $actor ? DeploymentOperation::ACTOR_USER : DeploymentOperation::ACTOR_SYSTEM,
                'actor_id' => $actor?->getKey(),
                'actor_label' => $actor?->email,
                'environment' => app()->environment(),
                'summary' => mb_substr($summary, 0, 1000),
                'output' => mb_substr($output, 0, 12000),
                'started_at' => $startedAt ?? now(),
                'finished_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Deployment operation could not be recorded.', [
                'action' => $action,
                'status' => $status,
                'exception' => $exception::class,
            ]);
        }
    }

    private function audit(string $action, ?User $actor, bool $success, string $summary): void
    {
        try {
            app(AuditService::class)->log(
                $actor,
                'deployment.'.$action,
                $summary,
                null,
                null,
                ['success' => $success, 'environment' => app()->environment()],
            );
        } catch (Throwable $exception) {
            Log::warning('Deployment audit entry could not be recorded.', [
                'action' => $action,
                'exception' => $exception::class,
            ]);
        }
    }

    /** Strip anything that could carry a credential out of captured output. */
    private function sanitize(string $output): string
    {
        $clean = preg_replace('/(password|passwd|secret|token|api[_-]?key)\s*=\s*\S+/i', '$1=[redacted]', $output) ?? $output;

        return mb_substr($clean, 0, 12000);
    }

    private function safeDatabaseName(string $driver, string $name): string
    {
        // Never echo a full DSN (it can contain a password).
        if (str_contains($name, '://')) {
            return $driver;
        }

        return $name;
    }

    private function assertNotForbidden(string $command): void
    {
        if (in_array($command, self::FORBIDDEN_COMMANDS, true)) {
            throw new RuntimeException('Destructive database commands are never run from deployment.');
        }
    }
}

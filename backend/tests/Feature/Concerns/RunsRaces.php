<?php

namespace Tests\Feature\Concerns;

use App\Exceptions\PhoneAlreadyVerified;
use App\Models\ReservationLock;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Jobs running in separate PHP processes against a disposable MySQL database. */
trait RunsRaces
{
    private static bool $schemaReady = false;

    protected function setUpRaceDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Concurrency evidence requires the disposable MySQL test database.');
        }
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required to fork concurrent processes.');
        }
        // Rows are committed so the workers can see them. The schema is rebuilt
        // once for each class, and again by whichever class runs next.
        if (! self::$schemaReady) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            self::$schemaReady = true;
        }
        RefreshDatabaseState::$migrated = false;
        ReservationLock::query()->firstOrCreate(['name' => 'reservations']);
        // Workers do not share an in-memory cache, so locks must live in the database.
        config(['cache.default' => 'database']);
    }

    /** Refusals are a normal outcome of losing a race; database errors are not. */
    private function tolerating(callable $work): callable
    {
        return function () use ($work): void {
            try {
                $work();
            } catch (DomainException|ValidationException|PhoneAlreadyVerified) {
            }
        };
    }

    /** Run every job in its own process at the same instant; none may fail or deadlock. */
    private function raceCleanly(array $jobs): void
    {
        $deadlocks = $this->deadlocks();
        $startAt = microtime(true) + 0.4;
        $pids = [];
        foreach ($jobs as $job) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::purge();
                    DB::reconnect();
                    DB::select('select 1');
                    while (microtime(true) < $startAt) {
                        usleep(500);
                    }
                    $job();
                    posix_kill(getmypid(), SIGKILL);
                } catch (\Throwable $exception) {
                    fwrite(STDERR, "\n  worker: ".substr($exception->getMessage(), 0, 220));
                    exit(1);
                }
            }
            $pids[] = $pid;
        }
        DB::purge();
        $failed = 0;
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            // A worker that finished ends itself without running test teardown.
            $failed += pcntl_wifsignaled($status) ? 0 : 1;
        }
        $this->assertSame(0, $failed, 'Every worker must finish without a database error.');
        if ($deadlocks !== null) {
            $this->assertSame($deadlocks, $this->deadlocks(), 'MySQL must report no deadlock.');
        }
    }

    /** MySQL's own count, when the test user may read it (needs PROCESS). */
    private function deadlocks(): ?int
    {
        try {
            return (int) DB::table('information_schema.INNODB_METRICS')->where('NAME', 'lock_deadlocks')->value('COUNT');
        } catch (\Throwable) {
            return null;
        }
    }
}

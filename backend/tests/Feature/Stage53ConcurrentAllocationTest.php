<?php

namespace Tests\Feature;

use App\Exceptions\TableAllocationConflictException;
use App\Models\Reservation;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\Venue;
use App\Services\ReservationAllocationGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Stage 5.3 — concurrency rule (9F, item 28).
 *
 * Two independent MySQL 8.4 connections race for the same table and overlapping
 * period. The suite's usual wrapping transaction is disabled here
 * (`connectionsToTransact()` returns none), because an uncommitted transaction
 * would hide the winner's row from the second connection. The fixtures this
 * test commits are removed in tearDown, so the shared migrated schema is left
 * clean.
 *
 * Skipped on SQLite: `SELECT … FOR UPDATE` row locking only exists on MySQL.
 */
class Stage53ConcurrentAllocationTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-24';
    private const CONNECTION = 'mysql_concurrent';

    private ReservationAllocationGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->isMySql()) {
            $this->markTestSkipped('The concurrent allocation guard test requires MySQL 8.4.');
        }

        $this->guard = app(ReservationAllocationGuard::class);
    }

    /** Run without the suite's wrapping transaction so both connections see committed rows. */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function tearDown(): void
    {
        if (! $this->isMySql()) {
            parent::tearDown();

            return;
        }

        if (DB::getDefaultConnection() !== config('database.default')) {
            DB::setDefaultConnection((string) config('database.default'));
        }

        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        ReservationTableAllocation::query()->delete();
        Reservation::query()->delete();
        RestaurantTable::query()->delete();
        Venue::query()->delete();

        parent::tearDown();
    }

    public function test_concurrent_allocations_cannot_both_succeed_for_the_same_table_and_overlap(): void
    {
        $venue = Venue::create([
            'name' => 'Main Dining Room',
            'code' => 'MAIN',
            'venue_type' => Venue::TYPE_DINING_AREA,
            'operational_status' => Venue::STATUS_ACTIVE,
            'reservation_enabled' => true,
        ]);

        $table = RestaurantTable::create([
            'table_number' => 'T1',
            'venue_id' => $venue->id,
            'capacity' => 4,
            'is_active' => true,
        ]);

        $reservation = Reservation::create([
            'reference' => 'RES-CONCURRENT-1',
            'venue_id' => $venue->id,
            'category' => Reservation::CATEGORY_SINGLE_TABLE,
            'reservation_date' => self::DATE,
            'start_time' => '19:00',
            'end_time' => '21:00',
            'guest_count' => 4,
            'requested_table_count' => 1,
            'status' => Reservation::STATUS_CONFIRMED,
        ]);

        $startsAt = CarbonImmutable::createFromFormat('Y-m-d H:i', self::DATE.' 19:00', (string) config('app.timezone'));
        $endsAt = CarbonImmutable::createFromFormat('Y-m-d H:i', self::DATE.' 21:00', (string) config('app.timezone'));

        $default = DB::getDefaultConnection();
        $winner = DB::connection();
        $concurrent = $this->openConcurrentConnection();

        // 1. The winner locks the table row and writes its allocation without
        //    committing, exactly as the future reservation lifecycle will.
        $winner->beginTransaction();

        try {
            $this->guard->assertTableAvailableInTransaction($table->id, $startsAt, $endsAt);

            ReservationTableAllocation::create([
                'reservation_id' => $reservation->id,
                'restaurant_table_id' => $table->id,
                'occupancy_start' => self::DATE.' 19:00:00',
                'occupancy_end' => self::DATE.' 21:00:00',
            ]);

            // 2. The competing transaction runs on its own connection and must
            //    not be able to allocate the same table for the same period.
            DB::setDefaultConnection(self::CONNECTION);
            $concurrent->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $concurrent->beginTransaction();

            $blocked = null;
            try {
                $this->guard->assertTableAvailableInTransaction($table->id, $startsAt, $endsAt);
            } catch (TableAllocationConflictException $exception) {
                $blocked = $exception;
            } catch (QueryException $exception) {
                $blocked = $exception;
            } finally {
                $concurrent->rollBack();
                DB::setDefaultConnection($default);
            }

            $this->assertNotNull(
                $blocked,
                'The competing transaction must not pass the guard while the winner holds the row lock.'
            );
            $this->assertInstanceOf(
                QueryException::class,
                $blocked,
                'The competing transaction must be stopped by the row lock itself, not by an unrelated error.'
            );
            $this->assertStringContainsStringIgnoringCase(
                'Lock wait timeout',
                $blocked->getMessage(),
                'The competing transaction must wait on the table row lock until it times out.'
            );

            $winner->commit();
        } catch (\Throwable $exception) {
            if ($winner->transactionLevel() > 0) {
                $winner->rollBack();
            }
            DB::setDefaultConnection($default);

            throw $exception;
        }

        // 3. Only the winner's allocation exists.
        $this->assertSame(1, ReservationTableAllocation::query()->count());

        // 4. Once the winner has committed, a fresh transaction on the other
        //    connection sees the allocation and is rejected with a conflict —
        //    proving the re-check reads committed data, not a stale snapshot.
        DB::setDefaultConnection(self::CONNECTION);
        $concurrent->beginTransaction();

        try {
            $this->guard->assertTableAvailableInTransaction($table->id, $startsAt, $endsAt);
            $this->fail('The guard must reject an allocation that another committed transaction already holds.');
        } catch (TableAllocationConflictException $exception) {
            $this->assertSame(ReservationAllocationGuard::REASON_RESERVATION_CONFLICT, $exception->reasonCode());
        } finally {
            $concurrent->rollBack();
            DB::setDefaultConnection($default);
        }

        $this->assertSame(1, ReservationTableAllocation::query()->count());
    }

    private function isMySql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    private function openConcurrentConnection(): \Illuminate\Database\Connection
    {
        config([
            'database.connections.'.self::CONNECTION => config('database.connections.mysql'),
        ]);

        DB::purge(self::CONNECTION);

        return DB::connection(self::CONNECTION);
    }
}

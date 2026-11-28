<?php

namespace Tests\Feature;

use App\Exceptions\TableAllocationConflictException;
use App\Models\AdminAuditLog;
use App\Models\Customer;
use App\Models\Reservation;
use App\Models\ReservationStatusHistory;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueOperatingHour;
use App\Services\ReservationAllocationGuard;
use App\Services\ReservationLifecycleService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Stage 5.4 — concurrency rules (items 25 and 40), MySQL 8.4 only.
 *
 * Two independent connections race for the same physical table. The suite's
 * wrapping transaction is disabled because an uncommitted transaction would
 * hide the winner's rows from the second connection; the fixtures this test
 * commits are removed in tearDown.
 *
 * Skipped on SQLite: `SELECT … FOR UPDATE` row locking only exists on MySQL, so
 * sequential SQLite tests can never prove this.
 */
class Stage54ConcurrentReservationTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-24';
    private const CONNECTION = 'mysql_concurrent';

    private ReservationLifecycleService $lifecycle;

    private User $actor;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->isMySql()) {
            $this->markTestSkipped('The concurrent reservation lifecycle test requires MySQL 8.4.');
        }

        $this->seed(RoleAndPermissionSeeder::class);

        $this->lifecycle = app(ReservationLifecycleService::class);

        $this->actor = User::factory()->create();
        $this->actor->roles()->attach(Role::where('slug', 'admin')->first());
    }

    /**
     * Run without the suite's wrapping transaction so both connections see
     * committed rows. On SQLite the class skips itself, so it keeps the normal
     * wrapping connection — returning an empty list there would leave the
     * in-memory database un-restored for the tests that follow.
     */
    protected function connectionsToTransact(): array
    {
        return $this->isMySql() ? [] : [(string) config('database.default')];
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
        ReservationStatusHistory::query()->delete();
        Reservation::query()->delete();
        RestaurantTable::query()->delete();
        Venue::query()->delete();
        AdminAuditLog::query()->delete();
        Customer::query()->delete();
        User::query()->delete();

        parent::tearDown();
    }

    public function test_40_two_concurrent_creations_cannot_double_book_the_same_table(): void
    {
        [$venue, $table] = $this->venueWithTable();
        $first = $this->customer('First Guest');
        $second = $this->customer('Second Guest');

        $default = DB::getDefaultConnection();
        $winner = DB::connection();
        $concurrent = $this->openConcurrentConnection();

        // 1. The winner books the table without committing, holding the row lock.
        $winner->beginTransaction();

        try {
            $booked = $this->lifecycle->create($this->actor, $this->payload($venue, $first, [$table->id]));

            // 2. The competitor books the same table on its own connection.
            DB::setDefaultConnection(self::CONNECTION);
            $concurrent->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $concurrent->beginTransaction();

            $blocked = null;

            try {
                $this->lifecycle->create($this->actor, $this->payload($venue, $second, [$table->id]));
            } catch (DeadlockException|QueryException $exception) {
                // Laravel converts a MySQL lock-wait timeout raised inside a
                // managed transaction into DeadlockException (a PDOException),
                // so both shapes are accepted here.
                $blocked = $exception;
            } finally {
                $concurrent->rollBack();
                DB::setDefaultConnection($default);
            }

            $this->assertNotNull(
                $blocked,
                'The competing booking must not pass the guard while the winner holds the row lock.'
            );
            $this->assertStringContainsStringIgnoringCase(
                'Lock wait timeout',
                $blocked->getMessage(),
                'The competing booking must be stopped by the table row lock itself.'
            );

            $winner->commit();
        } catch (\Throwable $exception) {
            if ($winner->transactionLevel() > 0) {
                $winner->rollBack();
            }
            DB::setDefaultConnection($default);

            throw $exception;
        }

        // 3. Only the winner's reservation and allocation exist.
        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(1, ReservationTableAllocation::query()->count());
        $this->assertSame($booked->id, Reservation::query()->sole()->id);

        // 4. Once committed, a fresh attempt is refused with a structured
        //    conflict — the re-check reads committed data, not a stale snapshot.
        DB::setDefaultConnection(self::CONNECTION);
        $concurrent->beginTransaction();

        try {
            $this->lifecycle->create($this->actor, $this->payload($venue, $second, [$table->id]));
            $this->fail('A committed allocation must refuse the second booking.');
        } catch (TableAllocationConflictException $exception) {
            $this->assertSame(ReservationAllocationGuard::REASON_RESERVATION_CONFLICT, $exception->reasonCode());
        } finally {
            $concurrent->rollBack();
            DB::setDefaultConnection($default);
        }

        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(1, ReservationTableAllocation::query()->count());
    }

    public function test_25_two_concurrent_reschedules_cannot_claim_the_same_table(): void
    {
        [$venue, $shared] = $this->venueWithTable();
        $mover = $this->table($venue, 'T2');
        $sitter = $this->table($venue, 'T3');

        $first = $this->lifecycle->create($this->actor, $this->payload($venue, $this->customer('Mover'), [$mover->id]));
        $second = $this->lifecycle->create($this->actor, $this->payload($venue, $this->customer('Sitter'), [$sitter->id]));

        $default = DB::getDefaultConnection();
        $winner = DB::connection();
        $concurrent = $this->openConcurrentConnection();

        $winner->beginTransaction();

        try {
            // 1. The winner reschedules onto the shared table, uncommitted.
            $this->lifecycle->reschedule($this->actor, $first, ['table_ids' => [$shared->id]]);

            // 2. The competitor tries to move a different reservation onto the
            //    same table on its own connection.
            DB::setDefaultConnection(self::CONNECTION);
            $concurrent->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $concurrent->beginTransaction();

            $blocked = null;

            try {
                $this->lifecycle->reschedule($this->actor, $second, ['table_ids' => [$shared->id]]);
            } catch (DeadlockException|QueryException $exception) {
                // Laravel converts a MySQL lock-wait timeout raised inside a
                // managed transaction into DeadlockException (a PDOException),
                // so both shapes are accepted here.
                $blocked = $exception;
            } finally {
                $concurrent->rollBack();
                DB::setDefaultConnection($default);
            }

            $this->assertNotNull(
                $blocked,
                'The competing reschedule must not pass the guard while the winner holds the row lock.'
            );
            $this->assertStringContainsStringIgnoringCase('Lock wait timeout', $blocked->getMessage());

            $winner->commit();
        } catch (\Throwable $exception) {
            if ($winner->transactionLevel() > 0) {
                $winner->rollBack();
            }
            DB::setDefaultConnection($default);

            throw $exception;
        }

        // 3. Exactly one active allocation on the shared table, held by the winner.
        $activeOnShared = ReservationTableAllocation::query()
            ->where('restaurant_table_id', $shared->id)
            ->whereNull('released_at')
            ->get();

        $this->assertCount(1, $activeOnShared);
        $this->assertSame($first->id, (int) $activeOnShared->first()->reservation_id);

        // 4. The losing reservation keeps the table it already held.
        $stillHeld = $second->fresh()->allocations()->whereNull('released_at')->get();
        $this->assertCount(1, $stillHeld);
        $this->assertSame($sitter->id, (int) $stillHeld->first()->restaurant_table_id);
    }

    // ---------------------------------------------------------------- helpers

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

    /**
     * @return array{0: Venue, 1: RestaurantTable}
     */
    private function venueWithTable(): array
    {
        $this->sequence++;

        $venue = Venue::create([
            'name' => 'Main Dining Room '.$this->sequence,
            'code' => 'MAIN'.$this->sequence,
            'venue_type' => Venue::TYPE_DINING_AREA,
            'operational_status' => Venue::STATUS_ACTIVE,
            'reservation_enabled' => true,
        ]);

        for ($day = 0; $day <= 6; $day++) {
            VenueOperatingHour::create([
                'venue_id' => $venue->id,
                'day_of_week' => $day,
                'opens_at' => '11:00',
                'closes_at' => '22:00',
                'is_closed' => false,
            ]);
        }

        return [$venue, $this->table($venue, 'T1')];
    }

    private function table(Venue $venue, string $number): RestaurantTable
    {
        return RestaurantTable::create([
            'table_number' => $number,
            'venue_id' => $venue->id,
            'capacity' => 4,
            'is_active' => true,
            'operational_status' => RestaurantTable::OPERATIONAL_AVAILABLE,
            'reservation_eligible' => true,
        ]);
    }

    private function customer(string $name): Customer
    {
        $phone = '0209'.random_int(100000, 999999);

        return Customer::create([
            'name' => $name,
            'email' => $phone.'@example.test',
            'phone' => $phone,
            'password' => 'Secret123!',
        ]);
    }

    /**
     * @param  list<int>  $tableIds
     * @return array<string, mixed>
     */
    private function payload(Venue $venue, Customer $customer, array $tableIds): array
    {
        return [
            'customer_id' => $customer->id,
            'venue_id' => $venue->id,
            'reservation_date' => self::DATE,
            'start_time' => '19:00',
            'end_time' => '21:00',
            'guest_count' => 4,
            'table_ids' => $tableIds,
        ];
    }
}

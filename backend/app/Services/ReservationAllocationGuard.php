<?php

namespace App\Services;

use App\Exceptions\TableAllocationConflictException;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\ReservationTableAllocation;
use App\Models\RestaurantTable;
use App\Models\TableUnavailabilityPeriod;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Stage 5.3 — transactional allocation-conflict guard.
 *
 * Availability results are advisory: two staff members can evaluate the same
 * table at the same time. This guard is the authoritative check the future
 * reservation lifecycle must run immediately before writing a
 * `reservation_table_allocations` row, inside the same database transaction.
 *
 * Concurrency strategy (MySQL 8.4):
 *  - The physical `restaurant_tables` row is locked `FOR UPDATE`, which makes
 *    every allocation attempt for that table serialise on one mutex.
 *  - The conflict re-checks use locking reads (`FOR UPDATE`), i.e. MySQL
 *    *current* reads. A plain SELECT inside REPEATABLE READ could read the
 *    transaction's snapshot and miss a competing allocation committed after
 *    the transaction started; a locking read always sees the latest committed
 *    row.
 */
class ReservationAllocationGuard
{
    public const REASON_INVALID_PERIOD = 'invalid_period';
    public const REASON_TABLE_NOT_FOUND = 'table_not_found';
    public const REASON_TABLE_NOT_AVAILABLE = 'table_not_available';
    public const REASON_MAINTENANCE_PERIOD = 'maintenance_period';
    public const REASON_RESERVATION_CONFLICT = 'reservation_conflict';
    public const REASON_DINE_IN_OCCUPANCY = 'dine_in_occupancy';

    /**
     * Standalone entry point: opens its own transaction so the lock is held for
     * the duration of the check.
     */
    public function assertTableAvailable(
        int $restaurantTableId,
        DateTimeInterface $start,
        DateTimeInterface $end,
        ?int $ignoreReservationId = null
    ): void {
        DB::transaction(function () use ($restaurantTableId, $start, $end, $ignoreReservationId): void {
            $this->assertTableAvailableInTransaction($restaurantTableId, $start, $end, $ignoreReservationId);
        });
    }

    /**
     * Call inside the caller's transaction, together with the allocation write.
     * The row lock is released when that transaction ends, which is what makes
     * the check authoritative.
     *
     * Stage 5.4 passes `$ignoreReservationId` when a reservation is rescheduled
     * or re-confirmed: its own live allocation is being replaced in the same
     * transaction and must not conflict with itself. Every other reservation's
     * allocation still blocks, so the check is not weakened.
     */
    public function assertTableAvailableInTransaction(
        int $restaurantTableId,
        DateTimeInterface $start,
        DateTimeInterface $end,
        ?int $ignoreReservationId = null
    ): void {
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $startsAt = CarbonImmutable::instance($start)->setTimezone($timezone);
        $endsAt = CarbonImmutable::instance($end)->setTimezone($timezone);

        if ($endsAt <= $startsAt) {
            throw new TableAllocationConflictException(
                self::REASON_INVALID_PERIOD,
                'The requested period must end after it starts.'
            );
        }

        // Serialisation point for every allocation attempt on this table.
        $table = RestaurantTable::query()->whereKey($restaurantTableId)->lockForUpdate()->first();

        if (! $table) {
            throw new TableAllocationConflictException(self::REASON_TABLE_NOT_FOUND, 'Table not found.');
        }

        if (! $table->is_active
            || ! $table->reservation_eligible
            || $table->operational_status !== RestaurantTable::OPERATIONAL_AVAILABLE) {
            throw new TableAllocationConflictException(
                self::REASON_TABLE_NOT_AVAILABLE,
                'Table is not available for reservations.'
            );
        }

        $maintenance = TableUnavailabilityPeriod::query()
            ->where('restaurant_table_id', $table->id)
            ->where('starts_at', '<', $endsAt)
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $startsAt))
            ->lockForUpdate()
            ->exists();

        if ($maintenance) {
            throw new TableAllocationConflictException(
                self::REASON_MAINTENANCE_PERIOD,
                'Table has maintenance scheduled in this period.'
            );
        }

        $reservationConflict = ReservationTableAllocation::query()
            ->where('restaurant_table_id', $table->id)
            ->whereNull('released_at')
            ->when($ignoreReservationId !== null, fn ($query) => $query->where('reservation_id', '!=', $ignoreReservationId))
            ->where('occupancy_start', '<', $endsAt)
            ->where('occupancy_end', '>', $startsAt)
            ->whereHas('reservation', fn ($query) => $query->whereIn('status', Reservation::OCCUPYING_STATUSES))
            ->lockForUpdate()
            ->exists();

        if ($reservationConflict) {
            throw new TableAllocationConflictException(
                self::REASON_RESERVATION_CONFLICT,
                'Table is already allocated to an overlapping reservation.'
            );
        }

        $dineInOrders = Order::query()
            ->where('restaurant_table_id', $table->id)
            ->where('order_type', Order::TYPE_DINE_IN)
            ->whereIn('status', Order::ACTIVE_STATUSES)
            ->lockForUpdate()
            ->get(['id', 'created_at']);

        if ($this->isOccupiedByActiveDineInOrder($dineInOrders, $startsAt, $timezone)) {
            throw new TableAllocationConflictException(
                self::REASON_DINE_IN_OCCUPANCY,
                'Table is occupied by an active dine-in order.'
            );
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Order>  $orders
     */
    private function isOccupiedByActiveDineInOrder($orders, CarbonImmutable $startsAt, string $timezone): bool
    {
        $requestedDate = $startsAt->toDateString();

        return $orders->contains(
            fn (Order $order): bool => $order->created_at?->copy()->setTimezone($timezone)->toDateString() === $requestedDate
        );
    }
}

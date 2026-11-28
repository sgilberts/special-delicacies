<?php

namespace Tests\Support;

use App\Services\ReservationAllocationGuard;
use DateTimeInterface;

/**
 * Stage 5.4 — records which tables the lifecycle actually sent to the Stage 5.3
 * guard, so a test can prove the guard sits on the real write path instead of
 * only in its own unit test.
 */
class RecordingReservationAllocationGuard extends ReservationAllocationGuard
{
    /** @var list<array{table_id: int, ignored: int|null}> */
    public array $calls = [];

    public function assertTableAvailableInTransaction(
        int $restaurantTableId,
        DateTimeInterface $start,
        DateTimeInterface $end,
        ?int $ignoreReservationId = null
    ): void {
        $this->calls[] = [
            'table_id' => $restaurantTableId,
            'ignored' => $ignoreReservationId,
        ];

        parent::assertTableAvailableInTransaction($restaurantTableId, $start, $end, $ignoreReservationId);
    }
}

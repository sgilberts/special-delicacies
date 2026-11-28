<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Stage 5.4 — the venue itself cannot serve the requested period (closed,
 * maintenance closure, outside operating hours, reservations disabled, or an
 * invalid period).
 *
 * This is the Stage 5.3 availability verdict surfaced to the caller as 422:
 * the request is well formed but the venue rejects it. Table-level allocation
 * conflicts are reported separately as 409 by TableAllocationConflictException.
 */
class ReservationPeriodUnavailableException extends RuntimeException
{
    /**
     * @param  list<array{code: string, message: string}>  $blockers
     */
    public function __construct(
        private readonly array $blockers,
        string $message
    ) {
        parent::__construct($message);
    }

    /**
     * @return list<array{code: string, message: string}>
     */
    public function blockers(): array
    {
        return $this->blockers;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'reservation_period_unavailable',
            'message' => $this->getMessage(),
            'blockers' => $this->blockers,
        ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
    }
}

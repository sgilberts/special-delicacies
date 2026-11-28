<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Stage 5.4 — a lifecycle transition the approved transition table does not
 * permit (a terminal reservation being changed, or a status skipped).
 *
 * Reported as 422: the request is understood but the reservation's state
 * forbids it. The message names statuses only, never customer or allocation
 * detail.
 */
class InvalidReservationTransitionException extends RuntimeException
{
    public function __construct(
        private readonly string $fromStatus,
        private readonly ?string $toStatus,
        string $message
    ) {
        parent::__construct($message);
    }

    public function fromStatus(): string
    {
        return $this->fromStatus;
    }

    public function toStatus(): ?string
    {
        return $this->toStatus;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'invalid_transition',
            'message' => $this->getMessage(),
            'from_status' => $this->fromStatus,
            'to_status' => $this->toStatus,
        ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
    }
}

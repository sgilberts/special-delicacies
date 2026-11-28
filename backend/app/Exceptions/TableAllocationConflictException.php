<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Stage 5.3 — thrown by the allocation guard when a table cannot be allocated
 * for the requested period. Carries a stable reason code so the reservation
 * lifecycle can return a structured conflict response.
 */
class TableAllocationConflictException extends RuntimeException
{
    public function __construct(
        private readonly string $reasonCode,
        string $message
    ) {
        parent::__construct($message);
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }

    /**
     * Stage 5.4 — the losing side of a concurrent allocation receives a stable
     * machine-readable reason code and a generic message. Nothing about the
     * other reservation, its customer or its dine-in order is disclosed.
     */
    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $this->reasonCode,
            'message' => $this->getMessage(),
        ], JsonResponse::HTTP_CONFLICT);
    }
}

<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Stage 5.3 — thrown by the allocation guard when a table cannot be allocated
 * for the requested period. Carries a stable reason code so the future
 * reservation lifecycle can return a structured conflict response.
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
}

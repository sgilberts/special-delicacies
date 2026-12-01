<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Phase 26 — a contract or recurring-service rule was violated. Rendered as
 * HTTP 422 by the API, like a validation failure.
 */
class ContractRuleException extends RuntimeException
{
    public function __construct(string $message, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}

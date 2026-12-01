<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Phase 25 — a financial management rule was violated. Rendered as HTTP 422 by
 * the API, like a validation failure.
 */
class FinanceRuleException extends RuntimeException
{
    public function __construct(string $message, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}

<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A stock or procurement rule was violated. Rendered as HTTP 422 by the API.
 */
class InventoryRuleException extends RuntimeException
{
    public function __construct(string $message, public readonly array $context = [])
    {
        parent::__construct($message);
    }
}

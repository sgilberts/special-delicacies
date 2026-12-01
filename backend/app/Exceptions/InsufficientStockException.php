<?php

namespace App\Exceptions;

/**
 * An outgoing movement would take a stock balance below zero (S6).
 */
class InsufficientStockException extends InventoryRuleException
{
}

<?php

namespace App\Services\Finance;

use App\Services\PaymentAllocationService;

/**
 * Phase 25 — money helpers for financial reporting.
 *
 * The canonical allocation engine works in integer minor units. Reporting adds
 * SQL aggregates, and a database may return those as floating-point values, so
 * values are rounded to the nearest cent before they become minor units. This
 * keeps every Phase 25 total consistent with the canonical balance rule instead
 * of accumulating representation noise.
 */
final class Money
{
    public static function minor(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        return (int) round(((float) $amount) * 100);
    }

    public static function format(int $minor): string
    {
        return PaymentAllocationService::formatMinorUnits($minor);
    }

    /** Sum a list of decimal amounts and return a two-decimal string. */
    public static function sum(array $amounts): string
    {
        $total = 0;
        foreach ($amounts as $amount) {
            $total += self::minor($amount);
        }

        return self::format($total);
    }
}

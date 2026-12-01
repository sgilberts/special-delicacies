<?php

namespace App\Services\Inventory;

/**
 * Exact decimal arithmetic for quantities and money.
 *
 * PHP floats cannot represent 0.1 exactly, so every stock quantity, unit price
 * and money total is calculated with bcmath and rounded half-up to the scale of
 * the column it is stored in. Nothing in Phase 21 performs binary floating-point
 * arithmetic on a quantity or an amount.
 */
final class Decimal
{
    public static function of(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0';
        }

        if (is_float($value)) {
            return rtrim(rtrim(sprintf('%.12F', $value), '0'), '.') ?: '0';
        }

        return (string) $value;
    }

    public static function add(mixed $a, mixed $b, int $scale = 6): string
    {
        return bcadd(self::of($a), self::of($b), $scale);
    }

    public static function sub(mixed $a, mixed $b, int $scale = 6): string
    {
        return bcsub(self::of($a), self::of($b), $scale);
    }

    public static function mul(mixed $a, mixed $b, int $scale = 6): string
    {
        return bcmul(self::of($a), self::of($b), $scale);
    }

    public static function div(mixed $a, mixed $b, int $scale = 6): string
    {
        if (self::compare($b, '0') === 0) {
            throw new \DivisionByZeroError('Cannot divide by zero.');
        }

        return bcdiv(self::of($a), self::of($b), $scale);
    }

    public static function compare(mixed $a, mixed $b): int
    {
        return bccomp(self::of($a), self::of($b), 6);
    }

    public static function isNegative(mixed $value): bool
    {
        return self::compare($value, '0') < 0;
    }

    /** Round half-up to the given scale (all Phase 21 values are non-negative). */
    public static function round(mixed $value, int $scale): string
    {
        $value = self::of($value);
        // Half of the last stored digit: scale 3 adds 0.0005, scale 2 adds 0.005.
        $half = '0.'.str_repeat('0', $scale).'5';

        return bcadd($value, self::isNegative($value) ? '-'.$half : $half, $scale);
    }

    /** Truncate (never round) to the storage scale of a quantity. */
    public static function quantity(mixed $value): string
    {
        return self::round($value, 3);
    }

    /** Round to the two-decimal scale used by money columns. */
    public static function money(mixed $value): string
    {
        return self::round($value, 2);
    }
}

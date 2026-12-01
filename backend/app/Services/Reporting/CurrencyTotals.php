<?php

namespace App\Services\Reporting;

/**
 * Phase 19 — currency-separated money totals.
 *
 * Reporting never adds different currencies together. Every amount is summed
 * in integer minor units per currency and returned as a list of
 * `{currency, amount}` rows, matching the existing financial precision of
 * two decimal places.
 */
final class CurrencyTotals
{
    /** @var array<string, int> */
    private array $minorUnits = [];

    public function add(mixed $amount, ?string $currency): void
    {
        $code = strtoupper(trim((string) ($currency ?: 'GHS')));
        $this->minorUnits[$code] = ($this->minorUnits[$code] ?? 0) + self::toMinor((string) $amount);
    }

    /** @param iterable<object> $rows rows carrying `amount` and `currency` */
    public static function fromRows(iterable $rows, string $amountField = 'amount', string $currencyField = 'currency'): self
    {
        $totals = new self;

        foreach ($rows as $row) {
            $totals->add($row->{$amountField} ?? 0, $row->{$currencyField} ?? 'GHS');
        }

        return $totals;
    }

    /** @return list<array{currency: string, amount: string}> */
    public function rows(): array
    {
        ksort($this->minorUnits);

        $rows = [];
        foreach ($this->minorUnits as $currency => $minor) {
            $rows[] = ['currency' => $currency, 'amount' => self::format($minor)];
        }

        return $rows;
    }

    public function isEmpty(): bool
    {
        return $this->minorUnits === [];
    }

    public static function toMinor(string $amount): int
    {
        if (preg_match('/^(-?)(\d{1,12})(?:\.(\d{1,4}))?$/', trim($amount), $parts) !== 1) {
            return 0;
        }

        $fraction = (int) substr(str_pad($parts[3] ?? '', 4, '0'), 0, 2);
        $minor = ((int) $parts[2] * 100) + $fraction;

        return ($parts[1] ?? '') === '-' ? -$minor : $minor;
    }

    public static function format(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $minor = abs($minor);

        return $sign.intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}

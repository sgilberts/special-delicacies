<?php

namespace App\Services;

/**
 * The financial side of a booked service, kept apart from its operational
 * status: finishing the work never settles the invoice, and paying the invoice
 * never finishes the work.
 */
class ServiceFinancials
{
    public const NOT_BILLED = 'not_billed';
    public const UNPAID = 'unpaid';
    public const DEPOSIT_PAID = 'deposit_paid';
    public const PARTIALLY_PAID = 'partially_paid';
    public const FULLY_PAID = 'fully_paid';
    public const REFUNDED = 'refunded';

    public const LABELS = [
        self::NOT_BILLED => 'Not billed yet',
        self::UNPAID => 'Unpaid',
        self::DEPOSIT_PAID => 'Deposit paid',
        self::PARTIALLY_PAID => 'Partially paid',
        self::FULLY_PAID => 'Fully paid',
        self::REFUNDED => 'Refunded',
    ];

    public static function status(int $totalMinor, int $paidMinor, int $depositMinor, bool $completed, int $refundedMinor = 0): string
    {
        return match (true) {
            $paidMinor <= 0 && $refundedMinor > 0 => self::REFUNDED,
            $totalMinor <= 0 => self::NOT_BILLED,
            $paidMinor <= 0 => self::UNPAID,
            $paidMinor >= $totalMinor => self::FULLY_PAID,
            // Exactly the deposit, before the service: the balance is simply not
            // due yet. After completion the same money is a part payment.
            $paidMinor === $depositMinor && ! $completed => self::DEPOSIT_PAID,
            default => self::PARTIALLY_PAID,
        };
    }

    /** @return array<string, mixed> */
    public static function block(string $currency, int $totalMinor, int $paidMinor, int $depositMinor, bool $completed, int $refundedMinor = 0): array
    {
        $status = self::status($totalMinor, $paidMinor, $depositMinor, $completed, $refundedMinor);
        $outstanding = max(0, $totalMinor - $paidMinor);

        return [
            'currency' => $currency,
            'status' => $status,
            'status_label' => self::LABELS[$status],
            'total' => PaymentAllocationService::formatMinorUnits($totalMinor),
            'deposit' => PaymentAllocationService::formatMinorUnits($depositMinor),
            'paid' => PaymentAllocationService::formatMinorUnits($paidMinor),
            'refunded' => PaymentAllocationService::formatMinorUnits($refundedMinor),
            'outstanding' => PaymentAllocationService::formatMinorUnits($outstanding),
            'service_completed' => $completed,
            'completed_with_balance' => $completed && $outstanding > 0,
        ];
    }
}

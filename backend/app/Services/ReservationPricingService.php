<?php

namespace App\Services;

use App\Models\ReservationCategory;
use DomainException;

/**
 * Phase 15 — reservation pricing and deposit arithmetic.
 *
 * Every calculation is performed in integer minor units (pesewas) through the
 * application's established conversion helper. Percentages are stored with two
 * decimals, so a percentage of 12.50 is 1250 in "percentage minor units".
 */
class ReservationPricingService
{
    /**
     * @return array{
     *   pricing_mode: string, price_per_guest: ?string, party_size: int,
     *   total: string, total_minor: int, deposit_percentage: string,
     *   deposit_required: string, deposit_minor: int, breakdown: array
     * }
     */
    public function quote(ReservationCategory $category, int $partySize, ?string $overrideTotal = null): array
    {
        $partySize = max(1, $partySize);
        $breakdown = [
            'pricing_mode' => $category->pricing_mode,
            'price_per_guest' => $category->price_per_guest !== null ? (string) $category->price_per_guest : null,
            'party_size' => $partySize,
            'category_code' => $category->code,
            'category_name' => $category->name,
        ];

        if ($overrideTotal !== null) {
            $totalMinor = PaymentAllocationService::toMinorUnits($overrideTotal);
        } elseif ($category->pricing_mode === ReservationCategory::PRICING_PER_GUEST && $category->price_per_guest !== null) {
            $totalMinor = PaymentAllocationService::toMinorUnits((string) $category->price_per_guest) * $partySize;
        } else {
            // `quote` categories are priced by authorized staff on the booking.
            $totalMinor = 0;
        }

        $percentage = (string) $category->deposit_percentage;
        $depositMinor = $this->depositFor($totalMinor, $percentage);

        return [
            'pricing_mode' => $category->pricing_mode,
            'price_per_guest' => $breakdown['price_per_guest'],
            'party_size' => $partySize,
            'total' => PaymentAllocationService::formatMinorUnits($totalMinor),
            'total_minor' => $totalMinor,
            'deposit_percentage' => $percentage,
            'deposit_required' => PaymentAllocationService::formatMinorUnits($depositMinor),
            'deposit_minor' => $depositMinor,
            'breakdown' => $breakdown,
        ];
    }

    /** Deposit = total × percentage, rounded half-up to the nearest pesewa. */
    public function depositFor(int $totalMinor, string $percentage): int
    {
        if ($totalMinor < 0) {
            throw new DomainException('A reservation total cannot be negative.');
        }
        if (! is_numeric($percentage) || (float) $percentage < 0 || (float) $percentage > 100) {
            throw new DomainException('The deposit percentage must be between 0 and 100.');
        }

        $percentageMinor = PaymentAllocationService::toMinorUnits(number_format((float) $percentage, 2, '.', ''));
        $deposit = intdiv($totalMinor * $percentageMinor + 5000, 10000);

        return max(0, min($totalMinor, $deposit));
    }

    public function outstanding(int $totalMinor, int $paidMinor): int
    {
        return max(0, $totalMinor - $paidMinor);
    }

    public function normalisePercentage(string $percentage): string
    {
        if (! preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', trim($percentage))) {
            throw new DomainException('The deposit percentage must be a number with at most two decimal places.');
        }
        $value = (float) $percentage;
        if ($value < 0 || $value > 100) {
            throw new DomainException('The deposit percentage must be between 0 and 100.');
        }

        return number_format($value, 2, '.', '');
    }

    public function normaliseAmount(string $amount): string
    {
        $minor = PaymentAllocationService::toMinorUnits(trim($amount));

        return PaymentAllocationService::formatMinorUnits($minor);
    }
}

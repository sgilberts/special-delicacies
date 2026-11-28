<?php

namespace App\Services;

use App\Models\ReservationDepositPolicy;
use DomainException;

/**
 * Stage 5.5 — deposit calculation.
 *
 * Pure arithmetic, no persistence. Every amount is an integer count of minor
 * currency units (pesewas for GHS), and percentages are basis points, so the
 * calculation never touches a float.
 *
 * Rounding rule (documented in the Stage 5.5 discovery report): a percentage
 * result is rounded to the nearest pesewa, halves rounded up. Integer form:
 * `intdiv(value_minor * basis_points + 5_000, 10_000)`.
 *
 * The engine supports the two bases the mandate asks about — percentage of the
 * booking value and a fixed amount. Per-person, tiered or venue-weighted bases
 * are not implemented because D-5E is undecided.
 */
class ReservationDepositCalculator
{
    public const ROUNDING_HALF_UP = 'half_up';

    /** 100 % expressed in basis points. */
    private const BASIS_POINT_SCALE = 10000;

    /**
     * @return array<string, mixed> the calculation inputs and the amount owed
     */
    public function calculate(ReservationDepositPolicy $policy, ?string $bookingValue, int $guestCount): array
    {
        $bookingValueMinor = null;

        if ($policy->basis === ReservationDepositPolicy::BASIS_PERCENTAGE) {
            if ($bookingValue === null || trim($bookingValue) === '') {
                throw new DomainException('A percentage deposit policy needs a booking value on the reservation.');
            }

            $bookingValueMinor = PaymentAllocationService::toMinorUnits($bookingValue);

            if ($bookingValueMinor <= 0) {
                throw new DomainException('A percentage deposit policy needs a booking value greater than zero.');
            }

            $required = intdiv(
                ($bookingValueMinor * (int) $policy->percentage_basis_points) + intdiv(self::BASIS_POINT_SCALE, 2),
                self::BASIS_POINT_SCALE
            );

            if ($policy->minimum_amount_minor !== null) {
                $required = max($required, (int) $policy->minimum_amount_minor);
            }

            if ($policy->maximum_amount_minor !== null) {
                $required = min($required, (int) $policy->maximum_amount_minor);
            }
        } elseif ($policy->basis === ReservationDepositPolicy::BASIS_FIXED_AMOUNT) {
            $required = (int) $policy->fixed_amount_minor;
        } else {
            throw new DomainException("Unsupported deposit basis [{$policy->basis}].");
        }

        if ($required <= 0) {
            throw new DomainException('A deposit policy must produce an amount greater than zero.');
        }

        return [
            'basis' => $policy->basis,
            'percentage_basis_points' => $policy->percentage_basis_points,
            'fixed_amount_minor' => $policy->fixed_amount_minor,
            'minimum_amount_minor' => $policy->minimum_amount_minor,
            'maximum_amount_minor' => $policy->maximum_amount_minor,
            'booking_value_minor' => $bookingValueMinor,
            'guest_count' => $guestCount,
            'required_amount_minor' => $required,
            'currency' => $policy->currency,
            'rounding' => self::ROUNDING_HALF_UP,
        ];
    }
}

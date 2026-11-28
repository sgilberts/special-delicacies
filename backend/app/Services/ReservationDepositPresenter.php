<?php

namespace App\Services;

use App\Models\ReservationDepositObligation;
use App\Models\ReservationDepositPolicy;

/**
 * Stage 5.5 — the staff-facing shape of deposit configuration and obligations.
 *
 * Amounts are always exposed twice: the authoritative integer minor-unit value
 * and a formatted decimal string for display. Nothing here implies a payment
 * was taken; an obligation's `payment_recorded` is always false in Stage 5.5
 * because payment collection does not exist yet.
 */
class ReservationDepositPresenter
{
    /**
     * @return array<string, mixed>|null
     */
    public static function policy(?ReservationDepositPolicy $policy): ?array
    {
        if (! $policy) {
            return null;
        }

        return [
            'id' => $policy->id,
            'name' => $policy->name,
            'description' => $policy->description,
            'status' => $policy->status,
            'basis' => $policy->basis,
            'percentage_basis_points' => $policy->percentage_basis_points,
            'percentage' => $policy->percentage_basis_points === null
                ? null
                : self::formatBasisPoints($policy->percentage_basis_points),
            'fixed_amount_minor' => $policy->fixed_amount_minor,
            'fixed_amount' => $policy->fixed_amount_minor === null
                ? null
                : PaymentAllocationService::formatMinorUnits($policy->fixed_amount_minor),
            'minimum_amount_minor' => $policy->minimum_amount_minor,
            'maximum_amount_minor' => $policy->maximum_amount_minor,
            'currency' => $policy->currency,
            'category' => $policy->category,
            'venue_id' => $policy->venue_id,
            'effective_from' => $policy->effective_from?->toDateString(),
            'effective_to' => $policy->effective_to?->toDateString(),
            'activated_at' => $policy->activated_at?->toIso8601String(),
            'deactivated_at' => $policy->deactivated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function obligation(?ReservationDepositObligation $obligation): ?array
    {
        if (! $obligation) {
            return null;
        }

        return [
            'id' => $obligation->id,
            'reservation_id' => $obligation->reservation_id,
            'policy_id' => $obligation->policy_id,
            'trigger' => $obligation->trigger,
            'status' => $obligation->status,
            'basis' => $obligation->basis,
            'percentage_basis_points' => $obligation->percentage_basis_points,
            'booking_value_minor' => $obligation->booking_value_minor,
            'guest_count' => $obligation->guest_count,
            'required_amount_minor' => $obligation->required_amount_minor,
            'required_amount' => PaymentAllocationService::formatMinorUnits($obligation->required_amount_minor),
            // No payment exists in Stage 5.5, so the whole obligation is still owed.
            'outstanding_amount_minor' => $obligation->isOpen() ? $obligation->required_amount_minor : 0,
            'payment_recorded' => false,
            'currency' => $obligation->currency,
            'created_at' => $obligation->created_at?->toIso8601String(),
            'superseded_at' => $obligation->superseded_at?->toIso8601String(),
            'cancelled_at' => $obligation->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $obligation->cancellation_reason,
        ];
    }

    /** 2500 basis points -> "25.00". */
    private static function formatBasisPoints(int $basisPoints): string
    {
        return intdiv($basisPoints, 100).'.'.str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT);
    }
}

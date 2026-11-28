<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\ReservationDepositPolicy;
use DomainException;

/**
 * Stage 5.5 — chooses the deposit policy that applies to a reservation.
 *
 * Applicability criteria are still an owner decision (D-5F), so the resolver
 * only reads the selectors the policy itself declares: an optional category and
 * an optional venue (NULL meaning "any"), narrowed by the policy's effective
 * window measured against the reservation date.
 *
 * It never picks between candidates. If two active policies both match, that is
 * a configuration fault: the resolver refuses instead of silently choosing one,
 * so a deposit amount can never depend on row order.
 */
class ReservationDepositPolicyResolver
{
    public function resolve(Reservation $reservation): ?ReservationDepositPolicy
    {
        $date = $reservation->reservation_date?->toDateString();

        if ($date === null) {
            throw new DomainException('A reservation needs a reservation date before a deposit policy can apply.');
        }

        $matches = ReservationDepositPolicy::query()
            ->active()
            ->where(function ($query) use ($reservation): void {
                $query->whereNull('category')->orWhere('category', $reservation->category);
            })
            ->where(function ($query) use ($reservation): void {
                $query->whereNull('venue_id')->orWhere('venue_id', $reservation->venue_id);
            })
            ->where(function ($query) use ($date): void {
                $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $date);
            })
            ->where(function ($query) use ($date): void {
                $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date);
            })
            ->orderBy('id')
            ->get();

        if ($matches->count() > 1) {
            throw new DomainException(
                'More than one active deposit policy matches this reservation; deactivate the overlapping policies.'
            );
        }

        return $matches->first();
    }
}

<?php

namespace App\Services;

use App\Exceptions\AmbiguousDepositPolicyException;
use App\Models\Reservation;
use App\Models\ReservationDepositPolicy;
use DomainException;

/**
 * Stage 5.5 — chooses the deposit policy that applies to a reservation.
 *
 * Applicability criteria are still an owner decision (D-5F), so the resolver
 * only reads the selectors the policy itself declares: an optional category and
 * an optional venue (NULL meaning "any"), narrowed by the policy's effective
 * window.
 *
 * D-5K: the window is measured against the reservation date — never against the
 * row's creation date, the activation date or the date a staff member processes
 * the booking. Both boundaries are inclusive. Nothing here reads `created_at`,
 * so a reservation created inside a window but dining outside it is not
 * eligible, and one created before the window but dining inside it is.
 *
 * D-5L: it never picks between candidates and never combines them. If two
 * active policies both match, that is a configuration fault: the resolver
 * refuses with AmbiguousDepositPolicyException instead of silently choosing
 * one, so a deposit amount can never depend on row order or on a precedence
 * rule nobody approved.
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
            throw new AmbiguousDepositPolicyException($matches);
        }

        return $matches->first();
    }
}

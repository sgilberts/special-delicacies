<?php

namespace App\Services;

use App\Models\Reservation;

/**
 * Public access tokens for a reservation.
 *
 * A guest booking issues a random token whose SHA-256 hash is stored; the raw
 * value is only ever known to the browser that created the booking. E-mails are
 * composed later — and repeatedly — by the server, so they cannot reuse that
 * one-time token. This service derives a second, stable token from the
 * application key: it is never stored in plain text, cannot be produced without
 * the key, and lets every reservation e-mail link to the same public tracking
 * page without weakening the original token.
 */
class ReservationAccess
{
    /** Stable, key-derived token embedded in reservation e-mails. */
    public function tokenFor(Reservation $reservation): string
    {
        return hash_hmac(
            'sha256',
            'reservation-access|'.$reservation->reference,
            (string) config('app.key'),
        );
    }

    /** Accept either the booking's one-time token or the e-mail token. */
    public function matches(Reservation $reservation, string $token): bool
    {
        if ($token === '') {
            return false;
        }

        if ($reservation->access_token_hash
            && hash_equals($reservation->access_token_hash, hash('sha256', $token))) {
            return true;
        }

        return hash_equals($this->tokenFor($reservation), $token);
    }
}

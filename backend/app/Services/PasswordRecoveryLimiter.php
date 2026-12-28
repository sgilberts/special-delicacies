<?php

namespace App\Services;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * How often a recovery PIN may be requested for one email address or phone
 * number.
 *
 * The limits are keyed to what was typed, whether or not an account exists, so
 * hitting one says nothing about the account. The hourly and daily caps bound
 * how many PINs can ever be guessed against, across all IP addresses.
 */
class PasswordRecoveryLimiter
{
    public const COOLDOWN_SECONDS = 60;

    /** Window in seconds => maximum requests. */
    private const CAPS = [3600 => 5, 86400 => 10];

    /** Claim one request slot. Returns 0 when allowed, else seconds to wait. */
    public function reserve(string $accountType, string $channel, string $identifier): int
    {
        $base = 'password-recovery-pin:'.$accountType.':'.$channel.':'.hash('sha256', $this->normalize($channel, $identifier));
        $limits = [self::COOLDOWN_SECONDS => 1] + self::CAPS;

        $wait = 0;
        foreach ($limits as $seconds => $maximum) {
            if (RateLimiter::tooManyAttempts("$base:$seconds", $maximum)) {
                $wait = max($wait, RateLimiter::availableIn("$base:$seconds"), 1);
            }
        }
        if ($wait > 0) {
            return $wait;
        }

        foreach ($limits as $seconds => $maximum) {
            // The increment is atomic, so of two simultaneous requests only one
            // sees the first cooldown hit and is allowed to send.
            if (RateLimiter::hit("$base:$seconds", $seconds) > $maximum) {
                return max(1, RateLimiter::availableIn("$base:$seconds"));
            }
        }

        return 0;
    }

    private function normalize(string $channel, string $identifier): string
    {
        if ($channel === 'phone') {
            try {
                return GhanaPhoneNumber::normalize($identifier);
            } catch (ValidationException) {
                // Not a Ghanaian number: limit the text as typed.
            }
        }

        return mb_strtolower(trim($identifier));
    }
}

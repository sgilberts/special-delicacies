<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

class ApiTokenSession
{
    public const STAFF_COOKIE = 'sd_staff_remember';
    public const CUSTOMER_COOKIE = 'sd_customer_remember';

    /**
     * Issue a Sanctum token for the account.
     *
     * The token row id is returned alongside the plaintext value so the login
     * session can be linked to the exact token that authorises requests. That
     * link is what makes remote revocation authoritative: deleting the token
     * rejects the next request even if the browser still holds the value.
     *
     * @return array{token:string, minutes:int, access_token_id:?int, expires_at:string}
     */
    public function issue(Model $actor, string $name, bool $remember): array
    {
        $minutes = $remember ? 60 * 24 * 30 : 60 * 8;
        $expiresAt = now()->addMinutes($minutes);
        $newToken = $actor->createToken($name, ['*'], $expiresAt);

        return [
            'token' => $newToken->plainTextToken,
            'minutes' => $minutes,
            'access_token_id' => $newToken->accessToken?->getKey(),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function attachRememberCookie($response, string $cookieName, string $token, int $minutes, Request $request)
    {
        return $response->withCookie(Cookie::create(
            $cookieName,
            $token,
            now()->addMinutes($minutes),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }

    public function clearRememberCookie($response, string $cookieName, Request $request)
    {
        return $response->withCookie(Cookie::create(
            $cookieName,
            '',
            now()->subYear(),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }
}

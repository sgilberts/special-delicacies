<?php

namespace App\Services\Security;

use App\Models\AccountLoginEvent;
use App\Models\AccountSecurityConfirmation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Single-use, time-limited "was this you?" action tokens.
 *
 * Only a SHA-256 hash of the token is stored. The token is bound to one account
 * and one login event, expires quickly and cannot be replayed. Redeeming it
 * never creates an authenticated session.
 */
class SecurityConfirmationService
{
    /**
     * @return array{public_id:string, token:string}
     */
    public function issue(Model $account, AccountLoginEvent $event, Request $request): array
    {
        $publicId = (string) Str::uuid();
        $token = bin2hex(random_bytes(32));
        $minutes = max(5, (int) config('login-security.confirmations.expire_minutes', 60));

        AccountSecurityConfirmation::create([
            'public_id' => $publicId,
            'token_hash' => hash('sha256', $token),
            'authenticatable_type' => $account->getMorphClass(),
            'authenticatable_id' => $account->getKey(),
            'account_login_event_id' => $event->getKey(),
            'purpose' => AccountSecurityConfirmation::PURPOSE_LOGIN_CONFIRMATION,
            'expires_at' => now()->addMinutes($minutes),
            'ip_address' => $request->ip(),
        ]);

        return ['public_id' => $publicId, 'token' => $token];
    }

    /** Resolve a usable confirmation, or null when it is wrong, used or expired. */
    public function resolve(string $publicId, string $token): ?AccountSecurityConfirmation
    {
        if ($publicId === '' || $token === '') {
            return null;
        }

        $confirmation = AccountSecurityConfirmation::query()->where('public_id', $publicId)->first();

        if ($confirmation === null) {
            return null;
        }

        if (! hash_equals((string) $confirmation->token_hash, hash('sha256', $token))) {
            return null;
        }

        return $confirmation->isUsable() ? $confirmation : null;
    }

    public function consume(AccountSecurityConfirmation $confirmation, string $action, Request $request): void
    {
        $confirmation->forceFill([
            'used_at' => now(),
            'action' => $action,
            'ip_address' => $request->ip(),
        ])->save();
    }
}

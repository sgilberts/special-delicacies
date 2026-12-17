<?php

namespace App\Services\Security;

use App\Models\AccountSecurityEvent;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Append a login-security action to the existing account security event stream.
 *
 * The stream is the same one the two-factor and passkey features write to, so
 * one account's security history is complete and the existing audit views keep
 * working. No secret is ever written here.
 */
class SecurityAuditService
{
    /** @param array<string,mixed>|null $metadata */
    public function record(
        Model $account,
        string $event,
        Request $request,
        ?User $actor = null,
        ?string $reason = null,
        ?array $metadata = null,
    ): AccountSecurityEvent {
        return AccountSecurityEvent::query()->create([
            'customer_id' => $account instanceof Customer ? $account->id : null,
            'user_id' => $account instanceof User ? $account->id : null,
            'event' => $event,
            'reason' => $reason,
            'metadata' => $metadata,
            'actor_user_id' => $actor?->id,
            'channel' => 'login_devices',
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'created_at' => now(),
        ]);
    }
}

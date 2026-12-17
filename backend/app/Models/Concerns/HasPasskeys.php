<?php

namespace App\Models\Concerns;

use App\Models\Customer;
use App\Models\WebAuthnCredential;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Passkey ownership for a customer or staff account.
 *
 * Every credential belongs to exactly one account through a polymorphic
 * relation, and the account's guard ('staff' or 'customer') is stored beside it
 * so a credential can never be presented on the other surface.
 */
trait HasPasskeys
{
    public function passkeys(): MorphMany
    {
        return $this->morphMany(WebAuthnCredential::class, 'authenticatable');
    }

    public function activePasskeys(): MorphMany
    {
        return $this->passkeys()->whereNull('revoked_at');
    }

    public function passkeyGuard(): string
    {
        return $this instanceof Customer ? 'customer' : 'staff';
    }

    public function hasPasskeys(): bool
    {
        return $this->activePasskeys()->exists();
    }

    /**
     * Stable, unguessable WebAuthn user handle. It is generated once and stored
     * so a passkey keeps resolving to this account across restarts, and it is
     * never derived from the account id, e-mail address or phone number.
     */
    public function passkeyUserHandle(): string
    {
        $handle = (string) ($this->getAttribute('passkey_user_handle') ?? '');

        if ($handle === '') {
            $handle = bin2hex(random_bytes(32));
            $this->forceFill(['passkey_user_handle' => $handle])->save();
        }

        return $handle;
    }
}

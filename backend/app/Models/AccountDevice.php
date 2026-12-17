<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A device an account has signed in from.
 *
 * The recognition identifier is stored only as a hash, so the record cannot be
 * replayed as a credential. The row is retained after revocation or blocking so
 * the account's security history stays intact.
 */
#[Fillable([
    'authenticatable_type', 'authenticatable_id', 'device_key', 'label', 'device_category',
    'os_family', 'os_version', 'browser_family', 'browser_version', 'browser_engine',
    'client_type', 'app_name', 'app_version', 'user_agent', 'first_seen_at', 'last_seen_at',
    'recognized_at', 'revoked_at', 'revoke_reason',
])]
class AccountDevice extends Model
{
    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'recognized_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function account(): MorphTo
    {
        return $this->morphTo('account', 'authenticatable_type', 'authenticatable_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(AccountLoginSession::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AccountLoginEvent::class);
    }

    public function blocks(): HasMany
    {
        return $this->hasMany(AccountBlockedDevice::class);
    }

    public function isRecognized(): bool
    {
        return $this->recognized_at !== null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}

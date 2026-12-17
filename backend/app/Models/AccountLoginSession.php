<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One authentication session: the account, the device and the Sanctum token
 * that actually authorises requests. Revoking the session deletes the token,
 * which the backend enforces on the next request.
 */
#[Fillable([
    'public_id', 'authenticatable_type', 'authenticatable_id', 'account_device_id',
    'personal_access_token_id', 'auth_method', 'mfa_satisfied', 'remember_me', 'passkey_used',
    'authenticated_at', 'last_activity_at', 'expires_at', 'ip_address',
    'geo_country_code', 'geo_country', 'geo_region', 'geo_city', 'geo_latitude', 'geo_longitude',
    'geo_confidence', 'geo_provider', 'risk_level', 'risk_signals',
    'revoked_at', 'revoke_reason', 'revoked_by_user_id',
])]
class AccountLoginSession extends Model
{
    protected function casts(): array
    {
        return [
            'mfa_satisfied' => 'boolean',
            'remember_me' => 'boolean',
            'passkey_used' => 'boolean',
            'authenticated_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'geo_latitude' => 'float',
            'geo_longitude' => 'float',
            'risk_signals' => 'array',
        ];
    }

    public function account(): MorphTo
    {
        return $this->morphTo('account', 'authenticatable_type', 'authenticatable_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AccountDevice::class, 'account_device_id');
    }

    public function loginEvent(): HasOne
    {
        return $this->hasOne(AccountLoginEvent::class, 'account_login_session_id');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->hasExpired();
    }
}

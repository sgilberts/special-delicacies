<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single-use, time-limited action token from a security email.
 *
 * Only the hash is stored. The token is bound to one account and one login
 * event, and redeeming it never creates an authenticated session.
 */
#[Fillable([
    'public_id', 'token_hash', 'authenticatable_type', 'authenticatable_id',
    'account_login_event_id', 'purpose', 'expires_at', 'used_at', 'action', 'ip_address',
])]
class AccountSecurityConfirmation extends Model
{
    public const PURPOSE_LOGIN_CONFIRMATION = 'login_confirmation';

    public const ACTION_CONFIRMED = 'confirmed';

    public const ACTION_REPORTED = 'reported';

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(AccountLoginEvent::class, 'account_login_event_id');
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * A pending WebAuthn ceremony. The options (including the server-generated
 * challenge) are stored server-side; the browser receives a copy and the
 * opaque token that lets it redeem this one ceremony exactly once.
 */
#[Fillable([
    'public_id',
    'token_hash',
    'guard',
    'purpose',
    'authenticatable_type',
    'authenticatable_id',
    'options',
    'user_handle',
    'failed_attempts',
    'expires_at',
    'consumed_at',
    'ip_address',
    'user_agent',
])]
#[Hidden(['token_hash', 'options'])]
class WebAuthnChallenge extends Model
{
    public const PURPOSE_REGISTRATION = 'registration';

    public const PURPOSE_AUTHENTICATION = 'authentication';

    protected $table = 'webauthn_challenges';

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'consumed_at' => 'datetime'];
    }

    public function isUsable(): bool
    {
        return $this->consumed_at === null
            && $this->expires_at->isFuture()
            && (int) $this->failed_attempts < (int) config('webauthn.max_attempts', 5);
    }
}

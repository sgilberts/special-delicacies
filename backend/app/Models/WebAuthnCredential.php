<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A passkey registered to one customer or staff account.
 *
 * The row holds the WebAuthn public key material and its metadata. The private
 * key stays inside the user's authenticator; no biometric data is ever stored.
 */
#[Fillable([
    'public_id',
    'guard',
    'authenticatable_type',
    'authenticatable_id',
    'credential_id',
    'user_handle',
    'credential_record',
    'attestation_type',
    'aaguid',
    'transports',
    'backup_eligible',
    'backup_status',
    'signature_counter',
    'label',
    'created_ip',
    'last_used_at',
    'revoked_at',
    'revoked_reason',
])]
#[Hidden(['credential_record', 'user_handle'])]
class WebAuthnCredential extends Model
{
    protected $table = 'webauthn_credentials';

    protected function casts(): array
    {
        return [
            'transports' => 'array',
            'backup_eligible' => 'boolean',
            'backup_status' => 'boolean',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function account(): MorphTo
    {
        return $this->morphTo('authenticatable');
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    /**
     * Public representation for the account security page. It never exposes the
     * stored public key, the user handle or any authenticator internals.
     *
     * @return array<string, mixed>
     */
    public function devicePayload(): array
    {
        return [
            'id' => $this->public_id,
            'label' => $this->label ?: (string) config('webauthn.default_label', 'Passkey'),
            'status' => $this->isActive() ? 'active' : 'revoked',
            'created_at' => $this->created_at?->toIso8601String(),
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            // Neutral label: the platform does not reliably report which
            // biometric the authenticator used, so it is never claimed.
            'type' => 'passkey',
            'backup_eligible' => $this->backup_eligible,
            'backup_status' => $this->backup_status,
            'transports' => $this->transports ?? [],
        ];
    }
}

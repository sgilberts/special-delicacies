<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One append-only marketing consent event.
 *
 * Current consent is the latest event per customer and channel; no event means
 * no consent. This is completely separate from `notification_preferences`, which
 * is transactional.
 */
#[Fillable([
    'customer_id', 'channel', 'state', 'source', 'lawful_basis_note',
    'recorded_by', 'recorded_at', 'ip_address',
])]
class MarketingConsentEvent extends Model
{
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_SMS = 'sms';

    public const STATE_GRANTED = 'granted';
    public const STATE_WITHDRAWN = 'withdrawn';

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

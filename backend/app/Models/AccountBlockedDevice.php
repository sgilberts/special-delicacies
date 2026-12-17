<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An account-scoped device block. One row per block so the block and unblock
 * history survives; an active block is one whose unblocked_at is null.
 */
#[Fillable([
    'authenticatable_type', 'authenticatable_id', 'account_device_id', 'reason',
    'blocked_by_type', 'blocked_by_user_id', 'blocked_at',
    'unblocked_at', 'unblocked_by_user_id', 'unblock_reason',
])]
class AccountBlockedDevice extends Model
{
    public const BLOCKED_BY_ACCOUNT = 'account';

    public const BLOCKED_BY_ADMINISTRATOR = 'administrator';

    protected function casts(): array
    {
        return [
            'blocked_at' => 'datetime',
            'unblocked_at' => 'datetime',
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

    public function isActive(): bool
    {
        return $this->unblocked_at === null;
    }
}

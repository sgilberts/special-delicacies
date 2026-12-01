<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 18 — one delivery attempt for a recorded notification. */
#[Fillable(['customer_notification_id', 'channel', 'status', 'detail', 'created_at'])]
class NotificationDelivery extends Model
{
    public const CHANNEL_IN_APP = 'in_app';
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_SMS = 'sms';

    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(CustomerNotification::class, 'customer_notification_id');
    }
}

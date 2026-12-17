<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A security alert raised for one account: a new device, a suspicious sign-in,
 * an impossible-travel indication, a blocked-device attempt or a reported
 * (unauthorised) login. Alerts are the account owner's record and the security
 * team's investigation queue.
 */
#[Fillable([
    'authenticatable_type', 'authenticatable_id', 'account_login_event_id', 'account_device_id',
    'type', 'risk_level', 'title', 'message', 'status', 'notified_at', 'notification_error',
    'reviewed_at', 'reviewed_by_user_id', 'review_notes',
])]
class AccountSecurityAlert extends Model
{
    public const TYPE_NEW_DEVICE = 'new_device';

    public const TYPE_SUSPICIOUS_LOGIN = 'suspicious_login';

    public const TYPE_IMPOSSIBLE_TRAVEL = 'impossible_travel';

    public const TYPE_BLOCKED_DEVICE_ATTEMPT = 'blocked_device_attempt';

    public const TYPE_LOGIN_REPORTED = 'login_reported';

    public const TYPE_SESSION_REVOKED = 'session_revoked';

    public const TYPE_DEVICE_BLOCKED = 'device_blocked';

    public const STATUS_OPEN = 'open';

    public const STATUS_ACKNOWLEDGED = 'acknowledged';

    public const STATUS_REVIEWED = 'reviewed';

    protected function casts(): array
    {
        return [
            'notified_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function account(): MorphTo
    {
        return $this->morphTo('account', 'authenticatable_type', 'authenticatable_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(AccountLoginEvent::class, 'account_login_event_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AccountDevice::class, 'account_device_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}

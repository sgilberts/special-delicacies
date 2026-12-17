<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A single login attempt, successful or failed, with the client detail, the
 * approximate location and the risk classification that was applied.
 */
#[Fillable([
    'authenticatable_type', 'authenticatable_id', 'account_device_id', 'account_login_session_id',
    'attempted_identifier', 'result', 'failure_reason', 'auth_method',
    'device_category', 'os_family', 'browser_family', 'client_type', 'ip_address',
    'geo_country_code', 'geo_country', 'geo_region', 'geo_city', 'geo_latitude', 'geo_longitude',
    'geo_confidence', 'geo_provider', 'is_new_device', 'risk_level', 'risk_signals',
    'confirmation_status', 'confirmed_at', 'confirmation_method', 'occurred_at',
])]
class AccountLoginEvent extends Model
{
    public const RESULT_SUCCESS = 'success';

    public const RESULT_FAILURE = 'failure';

    public const CONFIRMATION_PENDING = 'pending';

    public const CONFIRMATION_CONFIRMED = 'confirmed';

    public const CONFIRMATION_REPORTED = 'reported';

    protected function casts(): array
    {
        return [
            'is_new_device' => 'boolean',
            'occurred_at' => 'datetime',
            'confirmed_at' => 'datetime',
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

    public function session(): BelongsTo
    {
        return $this->belongsTo(AccountLoginSession::class, 'account_login_session_id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(AccountSecurityAlert::class);
    }
}

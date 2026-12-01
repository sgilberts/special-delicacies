<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 18 — a customer's opt-out for the external notification channels.
 *
 * In-application notifications are always recorded because they are the
 * customer's own history; email and SMS are optional and can be switched off.
 */
#[Fillable(['customer_id', 'email_enabled', 'sms_enabled'])]
class NotificationPreference extends Model
{
    protected function casts(): array
    {
        return [
            'email_enabled' => 'boolean',
            'sms_enabled' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public static function forCustomer(int $customerId): self
    {
        return self::query()->firstOrCreate(
            ['customer_id' => $customerId],
            ['email_enabled' => true, 'sms_enabled' => true],
        );
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A record of one email/SMS delivery attempt. It never contains the OTP or the
 * full recipient — only a SHA-256 recipient hash for correlation.
 */
#[Fillable(['channel', 'provider', 'purpose', 'recipient_hash', 'status', 'failure_category', 'provider_reference', 'meta', 'created_at'])]
class CommunicationDelivery extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }
}

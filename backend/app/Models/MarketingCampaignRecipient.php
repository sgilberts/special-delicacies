<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'marketing_campaign_id', 'customer_id', 'channel', 'consent_state_at_queue',
    'status', 'provider_message_id', 'failure_detail', 'queued_at', 'sent_at',
])]
class MarketingCampaignRecipient extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED_NO_CONSENT = 'skipped_no_consent';
    public const STATUS_SKIPPED_INVALID_CHANNEL = 'skipped_invalid_channel';

    protected function casts(): array
    {
        return [
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaign::class, 'marketing_campaign_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}

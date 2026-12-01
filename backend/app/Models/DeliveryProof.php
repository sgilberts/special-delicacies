<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 24 — proof recorded for a completed delivery.
 *
 * Default approved policy: recipient confirmation (name) with the recording
 * driver, method and timestamp. Photographs and signatures stay off until the
 * owner approves them; the `method` column already accommodates them.
 */
#[Fillable([
    'production_job_id', 'method', 'recipient_name', 'confirmation_code_hash',
    'notes', 'recorded_by', 'recorded_at', 'meta',
])]
class DeliveryProof extends Model
{
    public const METHOD_RECIPIENT = 'recipient_confirmation';
    public const METHOD_CODE = 'confirmation_code';

    public const METHODS = [self::METHOD_RECIPIENT, self::METHOD_CODE];

    public const METHOD_LABELS = [
        self::METHOD_RECIPIENT => 'Recipient confirmation',
        self::METHOD_CODE => 'Delivery confirmation code',
    ];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'meta' => 'array'];
    }

    public function productionJob(): BelongsTo
    {
        return $this->belongsTo(ProductionJob::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

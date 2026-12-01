<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 26 — append-only occurrence history, including every quantity change.
 * A previously confirmed quantity is never overwritten without a new event.
 */
#[Fillable([
    'recurring_service_occurrence_id', 'actor_type', 'user_id', 'customer_id',
    'action', 'from_status', 'to_status', 'metadata', 'reason',
])]
class RecurringServiceOccurrenceEvent extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(RecurringServiceOccurrence::class, 'recurring_service_occurrence_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}

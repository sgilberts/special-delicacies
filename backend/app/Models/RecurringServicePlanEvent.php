<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 26 — append-only recurring-plan activity history. */
#[Fillable([
    'recurring_service_plan_id', 'actor_type', 'user_id', 'customer_id', 'action',
    'from_status', 'to_status', 'metadata', 'reason',
])]
class RecurringServicePlanEvent extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RecurringServicePlan::class, 'recurring_service_plan_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

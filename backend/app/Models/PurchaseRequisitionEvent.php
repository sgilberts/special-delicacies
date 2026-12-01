<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 21 — the audit trail of a requisition's workflow (created, submitted,
 * approved, rejected, cancelled). The actor is always recorded.
 */
#[Fillable(['purchase_requisition_id', 'actor_id', 'action', 'notes'])]
class PurchaseRequisitionEvent extends Model
{
    public const UPDATED_AT = null;

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequisition::class, 'purchase_requisition_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}

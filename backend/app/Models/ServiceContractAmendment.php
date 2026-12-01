<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 26 — a controlled contract amendment. The changes take effect from
 * `effective_date`; already generated occurrences and issued invoices keep the
 * snapshot they were created with.
 */
#[Fillable([
    'service_contract_id', 'version', 'status', 'summary', 'changes', 'effective_date',
    'proposed_by', 'proposed_at', 'approved_by', 'approved_at',
    'rejected_by', 'rejected_at', 'decision_reason',
])]
class ServiceContractAmendment extends Model
{
    public const STATUS_PROPOSED = 'proposed';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'effective_date' => 'date',
            'proposed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(ServiceContract::class, 'service_contract_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}

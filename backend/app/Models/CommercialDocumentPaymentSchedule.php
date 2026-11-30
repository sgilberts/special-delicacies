<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A planned instalment on a commercial document. Schedule rows are planning
 * data only: paid amounts are always derived from real payment allocations and
 * applied customer credit, never written here.
 */
#[Fillable(['commercial_document_id', 'position', 'kind', 'due_date', 'percentage', 'amount', 'notes', 'created_by'])]
class CommercialDocumentPaymentSchedule extends Model
{
    public const KIND_DEPOSIT = 'deposit';
    public const KIND_INSTALMENT = 'instalment';
    public const KIND_BALANCE = 'balance';

    public const KINDS = [self::KIND_DEPOSIT, self::KIND_INSTALMENT, self::KIND_BALANCE];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'percentage' => 'decimal:4',
            'amount' => 'decimal:2',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(CommercialDocument::class, 'commercial_document_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

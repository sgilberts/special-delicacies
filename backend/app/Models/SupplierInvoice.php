<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 21 — a recorded supplier invoice (P7).
 *
 * A record of a supplier claim only. It has no paid status, no payment
 * transaction and is never stored as a customer commercial document. Supplier
 * payment and accounts-payable settlement belong to Phase 25.
 */
#[Fillable([
    'reference',
    'supplier_id',
    'invoice_number',
    'normalized_invoice_number',
    'invoice_date',
    'due_date',
    'currency',
    'amount',
    'purchase_order_id',
    'goods_receipt_id',
    'document_reference',
    'notes',
    'recorded_by',
])]
class SupplierInvoice extends Model
{
    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'due_date' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * Normalise a supplier invoice number for duplicate detection: trim,
     * collapse internal whitespace and lower-case. The supplied value is stored
     * unchanged alongside this key.
     */
    public static function normalizeNumber(string $number): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($number)) ?? trim($number));
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

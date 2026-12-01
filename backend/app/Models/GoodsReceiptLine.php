<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 21 — the quantities recorded on one receipt line.
 *
 * P6: delivered = accepted + rejected + damaged, and only the accepted quantity
 * reaches the stock ledger.
 */
#[Fillable([
    'goods_receipt_id',
    'purchase_order_line_id',
    'stock_item_id',
    'delivered_quantity',
    'accepted_quantity',
    'rejected_quantity',
    'damaged_quantity',
    'unit_id',
    'batch_reference',
    'expiry_date',
    'rejection_reason',
    'stock_batch_id',
])]
class GoodsReceiptLine extends Model
{
    protected function casts(): array
    {
        return [
            'delivered_quantity' => 'decimal:3',
            'accepted_quantity' => 'decimal:3',
            'rejected_quantity' => 'decimal:3',
            'damaged_quantity' => 'decimal:3',
            'expiry_date' => 'date',
        ];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(StockItem::class, 'stock_item_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(StockUnit::class, 'unit_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }
}

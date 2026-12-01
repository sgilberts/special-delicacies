<?php

namespace App\Services\Procurement;

use App\Events\Procurement\ProcurementUpdated;
use App\Exceptions\InventoryRuleException;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\StockBatch;
use App\Models\StockItem;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\StockUnit;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\ReferenceGenerator;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 (P4/P5/P6, owner approved) — goods receiving.
 *
 * Partial deliveries are allowed; a delivery above the approved remaining
 * quantity is rejected; delivered = accepted + rejected + damaged; and only the
 * accepted quantity creates a stock movement. The receipt, its lines, the stock
 * movements and the purchase-order progress all commit in one transaction.
 */
class GoodsReceiptService
{
    public function __construct(
        private readonly StockLedgerService $ledger,
        private readonly PurchaseOrderService $orders,
        private readonly AuditService $audit,
    ) {}

    public function receive(PurchaseOrder $order, StockLocation $location, array $data, User $actor): GoodsReceipt
    {
        if (filled($data['idempotency_key'] ?? null)) {
            $existing = GoodsReceipt::query()->where('idempotency_key', $data['idempotency_key'])->first();

            if ($existing) {
                return $existing->load('lines.item.baseUnit', 'lines.unit', 'purchaseOrder');
            }
        }

        if (! $location->is_active) {
            throw new InventoryRuleException('The receiving location is inactive.');
        }

        try {
            return DB::transaction(function () use ($order, $location, $data, $actor): GoodsReceipt {
                // Serialise receipts for this order so two concurrent submissions
                // cannot both consume the same remaining quantity.
                /** @var PurchaseOrder $locked */
                $locked = PurchaseOrder::query()->lockForUpdate()->findOrFail($order->id);

                if (! $locked->isReceivable()) {
                    throw new InventoryRuleException('Only an approved or partially received purchase order can receive goods.');
                }

                $entries = $data['lines'] ?? [];

                if (count($entries) === 0) {
                    throw new InventoryRuleException('A goods receipt needs at least one line.');
                }

                $receipt = GoodsReceipt::create([
                    'reference' => ReferenceGenerator::make('GRN'),
                    'purchase_order_id' => $locked->id,
                    'received_by' => $actor->id,
                    'received_at' => $data['received_at'] ?? now(),
                    'notes' => $data['notes'] ?? null,
                    'idempotency_key' => $data['idempotency_key'] ?? null,
                ]);

                foreach ($entries as $entry) {
                    /** @var PurchaseOrderLine|null $line */
                    $line = PurchaseOrderLine::query()
                        ->where('purchase_order_id', $locked->id)
                        ->lockForUpdate()
                        ->find($entry['purchase_order_line_id'] ?? null);

                    if (! $line) {
                        throw new InventoryRuleException('A receipt line does not belong to this purchase order.');
                    }

                    $accepted = Decimal::quantity(Decimal::of($entry['accepted_quantity'] ?? 0));
                    $rejected = Decimal::quantity(Decimal::of($entry['rejected_quantity'] ?? 0));
                    $damaged = Decimal::quantity(Decimal::of($entry['damaged_quantity'] ?? 0));
                    $delivered = Decimal::quantity(Decimal::of($entry['delivered_quantity'] ?? 0));

                    foreach ([$accepted, $rejected, $damaged, $delivered] as $value) {
                        if (Decimal::isNegative($value)) {
                            throw new InventoryRuleException('A received quantity cannot be negative.');
                        }
                    }

                    $sum = Decimal::add(Decimal::add($accepted, $rejected, 3), $damaged, 3);

                    if (Decimal::compare($sum, $delivered) !== 0) {
                        throw new InventoryRuleException(
                            'Delivered quantity must equal accepted + rejected + damaged on every line.'
                        );
                    }

                    $remaining = Decimal::quantity(Decimal::sub($line->quantity, $line->received_quantity, 3));

                    if (Decimal::compare($accepted, $remaining) > 0) {
                        throw new InventoryRuleException(
                            "Accepted quantity exceeds the remaining approved quantity for {$line->item->name}: "
                            ."remaining {$remaining}, accepted {$accepted}."
                        );
                    }

                    /** @var StockItem $item */
                    $item = $line->item;

                    if (! $item->isEligibleAt((int) $location->id)) {
                        throw new InventoryRuleException("{$item->name} is not accepted at {$location->name}.");
                    }

                    $batch = null;

                    if (Decimal::compare($accepted, '0') > 0) {
                        if ($item->tracks_batches && blank($entry['batch_reference'] ?? null)) {
                            throw new InventoryRuleException("{$item->name} is batch tracked. Record the batch reference received.");
                        }

                        if ($item->tracks_expiry && blank($entry['expiry_date'] ?? null)) {
                            throw new InventoryRuleException("{$item->name} is expiry tracked. Record the expiry date received.");
                        }

                        if ($item->tracks_batches) {
                            $batch = StockBatch::query()->firstOrCreate(
                                [
                                    'stock_item_id' => $item->id,
                                    'stock_location_id' => $location->id,
                                    'batch_reference' => trim((string) $entry['batch_reference']),
                                ],
                                [
                                    'supplier_id' => $locked->supplier_id,
                                    'goods_receipt_id' => $receipt->id,
                                    'received_quantity' => 0,
                                    'remaining_quantity' => 0,
                                    'received_at' => now()->toDateString(),
                                    'expiry_date' => $entry['expiry_date'] ?? null,
                                    'status' => StockBatch::STATUS_ACCEPTED,
                                    'created_by' => $actor->id,
                                ]
                            );

                            $batch->forceFill([
                                'received_quantity' => Decimal::add($batch->received_quantity, $accepted, 3),
                                'expiry_date' => $entry['expiry_date'] ?? $batch->expiry_date,
                            ])->save();
                        }
                    }

                    $receiptLine = GoodsReceiptLine::create([
                        'goods_receipt_id' => $receipt->id,
                        'purchase_order_line_id' => $line->id,
                        'stock_item_id' => $item->id,
                        'delivered_quantity' => $delivered,
                        'accepted_quantity' => $accepted,
                        'rejected_quantity' => $rejected,
                        'damaged_quantity' => $damaged,
                        'unit_id' => $line->unit_id,
                        'batch_reference' => $entry['batch_reference'] ?? null,
                        'expiry_date' => $entry['expiry_date'] ?? null,
                        'rejection_reason' => $entry['rejection_reason'] ?? null,
                        'stock_batch_id' => $batch?->id,
                    ]);

                    if (Decimal::compare($accepted, '0') > 0) {
                        /** @var StockUnit $unit */
                        $unit = $line->unit;

                        $this->ledger->postWithinTransaction([
                            'item_id' => $item->id,
                            'location_id' => $location->id,
                            'batch_id' => $batch?->id,
                            'movement_type' => StockMovement::TYPE_GOODS_RECEIPT,
                            'quantity' => $accepted,
                            'unit_id' => $unit->id,
                            'reason' => "Goods receipt {$receipt->reference} for purchase order {$locked->reference}",
                            'source_type' => 'goods_receipt',
                            'source_id' => $receipt->id,
                            'source_reference' => $receipt->reference,
                            'unit_cost' => $line->unit_price,
                            'idempotency_key' => "goods-receipt:{$receipt->id}:line:{$receiptLine->id}",
                        ], $actor);

                        $line->forceFill([
                            'received_quantity' => Decimal::add($line->received_quantity, $accepted, 3),
                        ])->save();
                    }
                }

                $this->orders->refreshReceiptStatus($locked->fresh());

                $this->audit->log($actor, 'procurement.goods_receipt_recorded', "Recorded goods receipt {$receipt->reference} for {$locked->reference}", $receipt, null, [
                    'purchase_order' => $locked->reference,
                    'location' => $location->name,
                ]);

                ProcurementUpdated::dispatch('goods_receipt', $receipt->reference, 'received', $receipt->id);

                return $receipt->load('lines.item.baseUnit', 'lines.unit', 'purchaseOrder.supplier:id,name');
            });
        } catch (QueryException $exception) {
            if (filled($data['idempotency_key'] ?? null) && $this->isDuplicateKey($exception)) {
                return GoodsReceipt::query()->where('idempotency_key', $data['idempotency_key'])->firstOrFail()
                    ->load('lines.item.baseUnit', 'lines.unit', 'purchaseOrder');
            }

            throw $exception;
        }
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'Duplicate entry') || str_contains($message, 'UNIQUE constraint failed');
    }
}

<?php

namespace App\Services\Procurement;

use App\Events\Procurement\ProcurementUpdated;
use App\Exceptions\InventoryRuleException;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequisition;
use App\Models\StockItem;
use App\Models\StockUnit;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\ReferenceGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 (P3, owner approved) — purchase orders.
 *
 * An approved order is immutable. A change is a cancellation plus a replacement
 * order that points at the cancelled one; no approved price, quantity, supplier
 * or term is ever rewritten in place.
 */
class PurchaseOrderService
{
    public function __construct(private readonly AuditService $audit) {}

    public function create(User $actor, array $data, ?PurchaseOrder $replaces = null): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $data, $replaces): PurchaseOrder {
            $supplier = Supplier::query()->find($data['supplier_id'] ?? null);

            if (! $supplier || ! $supplier->is_active) {
                throw new InventoryRuleException('Select an active supplier for the purchase order.');
            }

            $requisitionId = $data['purchase_requisition_id'] ?? null;

            if ($requisitionId !== null) {
                $requisition = PurchaseRequisition::query()->find($requisitionId);

                if (! $requisition || $requisition->status !== PurchaseRequisition::STATUS_APPROVED) {
                    throw new InventoryRuleException('A purchase order can only reference an approved requisition.');
                }
            }

            if ($replaces !== null && $replaces->status !== PurchaseOrder::STATUS_CANCELLED) {
                throw new InventoryRuleException('Only a cancelled purchase order can be replaced.');
            }

            $order = PurchaseOrder::create([
                'reference' => ReferenceGenerator::make('PO'),
                'supplier_id' => $supplier->id,
                'purchase_requisition_id' => $requisitionId,
                'status' => PurchaseOrder::STATUS_DRAFT,
                'currency' => strtoupper((string) ($data['currency'] ?? 'GHS')),
                'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'replaces_purchase_order_id' => $replaces?->id,
            ]);

            $this->replaceLines($order, $data['lines'] ?? []);

            $this->audit->log($actor, 'procurement.purchase_order_created', "Created purchase order {$order->reference}", $order, null, [
                'supplier' => $supplier->name,
                'total_amount' => (string) $order->total_amount,
                'replaces' => $replaces?->reference,
            ]);

            return $order->load('lines.item.baseUnit', 'lines.unit', 'supplier:id,name,code');
        });
    }

    public function update(PurchaseOrder $order, User $actor, array $data): PurchaseOrder
    {
        $this->assertEditable($order);

        return DB::transaction(function () use ($order, $actor, $data): PurchaseOrder {
            if (isset($data['supplier_id'])) {
                $supplier = Supplier::query()->find($data['supplier_id']);

                if (! $supplier || ! $supplier->is_active) {
                    throw new InventoryRuleException('Select an active supplier for the purchase order.');
                }

                $order->supplier_id = $supplier->id;
            }

            $order->fill([
                'currency' => isset($data['currency']) ? strtoupper((string) $data['currency']) : $order->currency,
                'expected_delivery_date' => $data['expected_delivery_date'] ?? $order->expected_delivery_date,
                'notes' => $data['notes'] ?? $order->notes,
            ])->save();

            if (isset($data['lines'])) {
                $order->lines()->delete();
                $this->replaceLines($order, $data['lines']);
            }

            return $order->fresh(['lines.item.baseUnit', 'lines.unit', 'supplier:id,name,code']);
        });
    }

    public function submit(PurchaseOrder $order, User $actor): PurchaseOrder
    {
        if ($order->status !== PurchaseOrder::STATUS_DRAFT) {
            throw new InventoryRuleException('Only a draft purchase order can be submitted.');
        }

        if ($order->lines()->count() === 0) {
            throw new InventoryRuleException('A purchase order needs at least one line.');
        }

        $order->forceFill(['status' => PurchaseOrder::STATUS_SUBMITTED])->save();

        $this->audit->log($actor, 'procurement.purchase_order_submitted', "Submitted purchase order {$order->reference}", $order);
        ProcurementUpdated::dispatch('purchase_order', $order->reference, $order->status, $order->id);

        return $order->fresh(['lines.item.baseUnit', 'lines.unit', 'supplier:id,name,code']);
    }

    public function approve(PurchaseOrder $order, User $actor): PurchaseOrder
    {
        if ($order->status !== PurchaseOrder::STATUS_SUBMITTED) {
            throw new InventoryRuleException('Only a submitted purchase order can be approved.');
        }

        $order->forceFill([
            'status' => PurchaseOrder::STATUS_APPROVED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ])->save();

        $this->audit->log($actor, 'procurement.purchase_order_approved', "Approved purchase order {$order->reference}", $order);
        ProcurementUpdated::dispatch('purchase_order', $order->reference, $order->status, $order->id);

        return $order->fresh(['lines.item.baseUnit', 'lines.unit', 'supplier:id,name,code', 'approver:id,name']);
    }

    public function cancel(PurchaseOrder $order, User $actor, string $reason): PurchaseOrder
    {
        if (in_array($order->status, [PurchaseOrder::STATUS_CANCELLED, PurchaseOrder::STATUS_FULLY_RECEIVED], true)) {
            throw new InventoryRuleException('This purchase order can no longer be cancelled.');
        }

        if ($order->receipts()->exists() && $order->status === PurchaseOrder::STATUS_APPROVED) {
            // Stock already arrived against it; the receipts stay untouched.
        }

        $order->forceFill([
            'status' => PurchaseOrder::STATUS_CANCELLED,
            'cancelled_by' => $actor->id,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
        ])->save();

        $this->audit->log($actor, 'procurement.purchase_order_cancelled', "Cancelled purchase order {$order->reference}", $order, null, ['reason' => $reason]);
        ProcurementUpdated::dispatch('purchase_order', $order->reference, $order->status, $order->id);

        return $order->fresh(['lines.item.baseUnit', 'lines.unit', 'supplier:id,name,code']);
    }

    /**
     * Recalculate the order status from its lines after a receipt.
     * Only approved/partially received orders move; a cancelled order stays
     * cancelled and is never silently reopened.
     */
    public function refreshReceiptStatus(PurchaseOrder $order): PurchaseOrder
    {
        if (! $order->isReceivable()) {
            return $order;
        }

        $lines = $order->lines()->get();
        $fullyReceived = $lines->every(fn (PurchaseOrderLine $line) => Decimal::compare($line->received_quantity, $line->quantity) >= 0);
        $anyReceived = $lines->contains(fn (PurchaseOrderLine $line) => Decimal::compare($line->received_quantity, '0') > 0);

        $order->forceFill([
            'status' => $fullyReceived
                ? PurchaseOrder::STATUS_FULLY_RECEIVED
                : ($anyReceived ? PurchaseOrder::STATUS_PARTIALLY_RECEIVED : PurchaseOrder::STATUS_APPROVED),
        ])->save();

        return $order;
    }

    private function assertEditable(PurchaseOrder $order): void
    {
        if (! in_array($order->status, [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_SUBMITTED], true)) {
            throw new InventoryRuleException(
                'An approved purchase order cannot be edited. Cancel it and create a replacement order.'
            );
        }
    }

    private function replaceLines(PurchaseOrder $order, array $lines): void
    {
        if (count($lines) === 0) {
            throw new InventoryRuleException('A purchase order needs at least one line.');
        }

        $total = '0';

        foreach ($lines as $line) {
            $item = StockItem::query()->find($line['stock_item_id'] ?? null);

            if (! $item || ! $item->is_active) {
                throw new InventoryRuleException('Every purchase order line needs an active stock item.');
            }

            $unit = StockUnit::query()->find($line['unit_id'] ?? null);

            if (! $unit) {
                throw new InventoryRuleException('Every purchase order line needs a unit.');
            }

            $quantity = Decimal::of($line['quantity'] ?? 0);

            if (Decimal::compare($quantity, '0') <= 0) {
                throw new InventoryRuleException('A purchase order quantity must be greater than zero.');
            }

            if (! array_key_exists('unit_price', $line) || $line['unit_price'] === '' || $line['unit_price'] === null) {
                throw new InventoryRuleException('Every line needs the unit purchase price supplied by the supplier.');
            }

            $price = Decimal::of($line['unit_price']);

            if (Decimal::isNegative($price)) {
                throw new InventoryRuleException('A unit price cannot be negative.');
            }

            $lineTotal = Decimal::money(Decimal::mul($quantity, $price, 6));

            PurchaseOrderLine::create([
                'purchase_order_id' => $order->id,
                'stock_item_id' => $item->id,
                'quantity' => Decimal::quantity($quantity),
                'unit_id' => $unit->id,
                'unit_price' => Decimal::round($price, 4),
                'line_total' => $lineTotal,
                'notes' => $line['notes'] ?? null,
            ]);

            $total = Decimal::add($total, $lineTotal, 2);
        }

        $order->forceFill(['total_amount' => Decimal::money($total)])->save();
    }
}

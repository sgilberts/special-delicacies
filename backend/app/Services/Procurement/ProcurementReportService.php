<?php

namespace App\Services\Procurement;

use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 (R1/P9, owner approved) — operational procurement reporting.
 *
 * Supplier figures are raw counts and recorded dates. No score, rating, stock
 * valuation or payable settlement is calculated, and a supplier invoice is never
 * labelled paid.
 */
class ProcurementReportService
{
    public function requisitions(array $filters = []): array
    {
        $query = PurchaseRequisition::query()
            ->with(['requester:id,name', 'reviewer:id,name', 'location:id,name'])
            ->withCount('lines');

        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }

        $page = $this->applySort($query, $filters, [
            'reference' => 'reference',
            'status' => 'status',
            'lines_count' => 'lines_count',
            'submitted_at' => 'submitted_at',
        ])->paginate($this->perPage($filters));

        return [
            'data' => collect($page->items())->map(fn (PurchaseRequisition $requisition) => [
                'id' => $requisition->id,
                'reference' => $requisition->reference,
                'status' => $requisition->status,
                'requester' => $requisition->requester?->name,
                'reviewer' => $requisition->reviewer?->name,
                'location' => $requisition->location?->name,
                'reason' => $requisition->reason,
                'required_date' => $requisition->required_date?->toDateString(),
                'lines_count' => $requisition->lines_count,
                'submitted_at' => $requisition->submitted_at?->toIso8601String(),
                'reviewed_at' => $requisition->reviewed_at?->toIso8601String(),
                'review_notes' => $requisition->review_notes,
            ])->all(),
            'meta' => $this->meta($page),
        ];
    }

    public function purchaseOrders(array $filters = []): array
    {
        $query = PurchaseOrder::query()
            ->with(['supplier:id,name,code', 'creator:id,name', 'approver:id,name'])
            ->withCount(['lines', 'receipts']);

        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }

        if (filled($filters['supplier_id'] ?? null)) {
            $query->where('supplier_id', $filters['supplier_id']);
        }

        $page = $this->applySort($query, $filters, [
            'reference' => 'reference',
            'status' => 'status',
            'total_amount' => 'total_amount',
            'expected_delivery_date' => 'expected_delivery_date',
        ])->paginate($this->perPage($filters));

        return [
            'data' => collect($page->items())->map(function (PurchaseOrder $order) {
                $lines = $order->lines()->get();
                $ordered = $lines->reduce(fn (string $carry, $line) => \App\Services\Inventory\Decimal::add($carry, $line->quantity, 3), '0');
                $received = $lines->reduce(fn (string $carry, $line) => \App\Services\Inventory\Decimal::add($carry, $line->received_quantity, 3), '0');

                return [
                    'id' => $order->id,
                    'reference' => $order->reference,
                    'supplier' => $order->supplier?->name,
                    'status' => $order->status,
                    'status_label' => PurchaseOrder::LABELS[$order->status] ?? $order->status,
                    'currency' => $order->currency,
                    'total_amount' => (string) $order->total_amount,
                    'lines_count' => $order->lines_count,
                    'receipts_count' => $order->receipts_count,
                    'ordered_quantity' => $ordered,
                    'received_quantity' => $received,
                    'progress' => \App\Services\Inventory\Decimal::compare($ordered, '0') > 0
                        ? round(((float) $received / (float) $ordered) * 100, 1)
                        : 0.0,
                    'expected_delivery_date' => $order->expected_delivery_date?->toDateString(),
                    'approved_by' => $order->approver?->name,
                    'approved_at' => $order->approved_at?->toIso8601String(),
                ];
            })->all(),
            'meta' => $this->meta($page),
        ];
    }

    public function receipts(array $filters = []): array
    {
        $query = GoodsReceipt::query()->with(['purchaseOrder:id,reference,supplier_id', 'purchaseOrder.supplier:id,name', 'receiver:id,name', 'lines.item:id,sku,name', 'lines.unit:id,code']);

        if (filled($filters['purchase_order_id'] ?? null)) {
            $query->where('purchase_order_id', $filters['purchase_order_id']);
        }

        $page = $this->applySort($query, $filters, [
            'reference' => 'reference',
            'received_at' => 'received_at',
        ])->paginate($this->perPage($filters));

        return [
            'data' => collect($page->items())->map(fn (GoodsReceipt $receipt) => [
                'id' => $receipt->id,
                'reference' => $receipt->reference,
                'purchase_order' => $receipt->purchaseOrder?->reference,
                'supplier' => $receipt->purchaseOrder?->supplier?->name,
                'received_by' => $receipt->receiver?->name,
                'received_at' => $receipt->received_at?->toIso8601String(),
                'notes' => $receipt->notes,
                'lines' => $receipt->lines->map(fn ($line) => [
                    'item' => $line->item?->name,
                    'sku' => $line->item?->sku,
                    'delivered_quantity' => (string) $line->delivered_quantity,
                    'accepted_quantity' => (string) $line->accepted_quantity,
                    'rejected_quantity' => (string) $line->rejected_quantity,
                    'damaged_quantity' => (string) $line->damaged_quantity,
                    'unit' => $line->unit?->code,
                    'batch_reference' => $line->batch_reference,
                    'expiry_date' => $line->expiry_date?->toDateString(),
                    'rejection_reason' => $line->rejection_reason,
                ])->all(),
            ])->all(),
            'meta' => $this->meta($page),
        ];
    }

    public function invoices(array $filters = []): array
    {
        $query = SupplierInvoice::query()->with(['supplier:id,name,code', 'purchaseOrder:id,reference', 'goodsReceipt:id,reference', 'recorder:id,name']);

        if (filled($filters['supplier_id'] ?? null)) {
            $query->where('supplier_id', $filters['supplier_id']);
        }

        if (filled($filters['due'] ?? null) && $filters['due'] === 'overdue') {
            $query->whereNotNull('due_date')->whereDate('due_date', '<', now()->toDateString());
        }

        $page = $this->applySort($query, $filters, [
            'reference' => 'reference',
            'invoice_number' => 'invoice_number',
            'invoice_date' => 'invoice_date',
            'due_date' => 'due_date',
            'amount' => 'amount',
        ])->paginate($this->perPage($filters));

        $outstanding = (string) SupplierInvoice::query()
            ->when(filled($filters['supplier_id'] ?? null), fn ($inner) => $inner->where('supplier_id', $filters['supplier_id']))
            ->sum('amount');

        return [
            'data' => collect($page->items())->map(fn (SupplierInvoice $invoice) => [
                'id' => $invoice->id,
                'reference' => $invoice->reference,
                'supplier' => $invoice->supplier?->name,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date?->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'currency' => $invoice->currency,
                'amount' => (string) $invoice->amount,
                'purchase_order' => $invoice->purchaseOrder?->reference,
                'goods_receipt' => $invoice->goodsReceipt?->reference,
                'document_reference' => $invoice->document_reference,
                'recorded_by' => $invoice->recorder?->name,
                'recorded_at' => $invoice->created_at?->toIso8601String(),
                // P7: this is a recorded amount, not a settled payable.
                'status' => 'recorded',
            ])->all(),
            'outstanding_recorded_amount' => \App\Services\Inventory\Decimal::money($outstanding),
            'meta' => $this->meta($page),
        ];
    }

    public function suppliers(array $filters = []): array
    {
        $query = Supplier::query()->with('categories:id,name');

        if (filled($filters['search'] ?? null)) {
            $term = '%'.trim((string) $filters['search']).'%';
            $query->where(fn ($inner) => $inner->where('name', 'like', $term)->orWhere('code', 'like', $term));
        }

        if (($filters['active_only'] ?? null) === '1') {
            $query->where('is_active', true);
        }

        $page = $this->applySort($query, $filters, [
            'name' => 'name',
        ], ['name' => 'asc', 'id' => 'asc'])->paginate($this->perPage($filters));

        return [
            'data' => collect($page->items())->map(function (Supplier $supplier) {
                $orders = PurchaseOrder::query()->where('supplier_id', $supplier->id);
                $receipts = GoodsReceipt::query()->whereIn('purchase_order_id', (clone $orders)->select('id'));

                return [
                    'id' => $supplier->id,
                    'code' => $supplier->code,
                    'name' => $supplier->name,
                    'contact_person' => $supplier->contact_person,
                    'email' => $supplier->email,
                    'phone' => $supplier->phone,
                    'is_active' => $supplier->is_active,
                    'categories' => $supplier->categories->pluck('name')->all(),
                    // P9: raw operational counts only.
                    'purchase_order_count' => (clone $orders)->count(),
                    'receipt_count' => (clone $receipts)->count(),
                    'last_delivery_date' => (clone $receipts)->max('received_at'),
                    'rejected_or_damaged_lines' => DB::table('goods_receipt_lines')
                        ->whereIn('goods_receipt_id', (clone $receipts)->select('id'))
                        ->where(fn ($inner) => $inner->where('rejected_quantity', '>', 0)->orWhere('damaged_quantity', '>', 0))
                        ->count(),
                ];
            })->all(),
            'meta' => $this->meta($page),
        ];
    }

    /**
     * Order a listing by one of the whitelisted columns. The request may only
     * name a key of `$columns`; anything else keeps the report's default order.
     * The primary key breaks ties so rows never move between pages.
     *
     * @param  array<string, string>  $columns  request sort key => database column or select alias
     * @param  array<string, string>  $default  column => direction
     * @param  array<int, string>  $tieBreakers
     */
    private function applySort($query, array $filters, array $columns, array $default = ['id' => 'desc'], array $tieBreakers = ['id'])
    {
        $key = $filters['sort'] ?? null;
        $column = is_string($key) ? ($columns[$key] ?? null) : null;

        if ($column === null) {
            foreach ($default as $defaultColumn => $defaultDirection) {
                $query->orderBy($defaultColumn, $defaultDirection);
            }

            return $query;
        }

        $requested = $filters['direction'] ?? null;
        $direction = is_string($requested) && strtolower($requested) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($column, $direction);

        foreach ($tieBreakers as $tieBreaker) {
            $query->orderBy($tieBreaker, $direction);
        }

        return $query;
    }

    private function perPage(array $filters): int
    {
        return max(1, min((int) ($filters['per_page'] ?? 25), 200));
    }

    private function meta($page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }
}

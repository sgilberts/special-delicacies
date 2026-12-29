<?php

namespace App\Http\Controllers\Api\V1\Admin\Procurement;

use App\Http\Controllers\Concerns\SortsListings;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SupplierInvoice;
use App\Services\Inventory\Decimal;
use App\Services\Procurement\PurchaseOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 21 (P3/P4/P5) — purchase orders. An approved order cannot be edited; the
 * replacement endpoint creates a new order pointing at the cancelled one.
 */
class PurchaseOrderController extends Controller
{
    use SortsListings;

    public function __construct(private readonly PurchaseOrderService $orders) {}

    public function index(Request $request): JsonResponse
    {
        $query = PurchaseOrder::query()
            ->with(['supplier:id,name,code', 'approver:id,name', 'lines.item:id,sku,name', 'lines.unit:id,code'])
            ->withCount(['lines', 'receipts']);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->integer('supplier_id'));
        }

        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->query('search')).'%';
            $query->where('reference', 'like', $term);
        }

        $this->applySort($query, $request, [
            'reference' => 'reference',
            'status' => 'status',
            'total' => 'total_amount',
            'expected' => 'expected_delivery_date',
        ], 'id');

        $page = $query->paginate(max(1, min($request->integer('per_page', 25), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (PurchaseOrder $order) => $this->present($order))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateOrder($request);
        $order = $this->orders->create($request->user(), $validated);

        return response()->json(['success' => true, 'message' => 'Purchase order created as a draft.', 'data' => $this->present($order)], 201);
    }

    public function show(int $id): JsonResponse
    {
        $order = PurchaseOrder::query()
            ->with([
                'supplier:id,name,code,contact_person,email,phone',
                'creator:id,name',
                'approver:id,name',
                'requisition:id,reference,status',
                'lines.item:id,sku,name,base_unit_id',
                'lines.unit:id,code',
                'lines.receiptLines',
                'receipts' => fn ($query) => $query->with(['lines.item:id,sku,name', 'lines.unit:id,code', 'receiver:id,name'])->orderByDesc('id'),
                'invoices',
            ])
            ->withCount(['lines', 'receipts'])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->present($order) + [
                'supplier_detail' => $order->supplier ? [
                    'id' => $order->supplier->id,
                    'name' => $order->supplier->name,
                    'code' => $order->supplier->code,
                    'contact_person' => $order->supplier->contact_person,
                    'email' => $order->supplier->email,
                    'phone' => $order->supplier->phone,
                ] : null,
                'requisition_reference' => $order->requisition?->reference,
                'notes' => $order->notes,
                'cancellation_reason' => $order->cancellation_reason,
                'receipts' => $order->receipts->map(fn (GoodsReceipt $receipt) => [
                    'id' => $receipt->id,
                    'reference' => $receipt->reference,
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
                'invoices' => $order->invoices->map(fn (SupplierInvoice $invoice) => [
                    'reference' => $invoice->reference,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_date' => $invoice->invoice_date?->toDateString(),
                    'due_date' => $invoice->due_date?->toDateString(),
                    'amount' => (string) $invoice->amount,
                    'currency' => $invoice->currency,
                ])->all(),
            ],
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $order = PurchaseOrder::query()->findOrFail($id);
        $validated = $this->validateOrder($request, true);
        $order = $this->orders->update($order, $request->user(), $validated);

        return response()->json(['success' => true, 'message' => 'Purchase order updated.', 'data' => $this->present($order)]);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        $order = $this->orders->submit(PurchaseOrder::query()->findOrFail($id), $request->user());

        return response()->json(['success' => true, 'message' => 'Purchase order submitted for approval.', 'data' => $this->present($order)]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $order = $this->orders->approve(PurchaseOrder::query()->findOrFail($id), $request->user());

        return response()->json(['success' => true, 'message' => 'Purchase order approved. It can no longer be edited.', 'data' => $this->present($order)]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        $order = $this->orders->cancel(PurchaseOrder::query()->findOrFail($id), $request->user(), $validated['reason']);

        return response()->json(['success' => true, 'message' => 'Purchase order cancelled. Its history is preserved.', 'data' => $this->present($order)]);
    }

    public function replacement(Request $request, int $id): JsonResponse
    {
        $original = PurchaseOrder::query()->findOrFail($id);
        $validated = $this->validateOrder($request, true);

        if (! isset($validated['supplier_id'])) {
            $validated['supplier_id'] = $original->supplier_id;
        }

        $order = $this->orders->create($request->user(), $validated, $original);

        return response()->json([
            'success' => true,
            'message' => 'Replacement purchase order created as a draft.',
            'data' => $this->present($order),
        ], 201);
    }

    private function validateOrder(Request $request, bool $partial = false): array
    {
        return $request->validate([
            'supplier_id' => [$partial ? 'sometimes' : 'required', 'exists:suppliers,id'],
            'purchase_requisition_id' => ['nullable', 'exists:purchase_requisitions,id'],
            'currency' => ['nullable', 'string', 'size:3'],
            'expected_delivery_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'lines' => [$partial ? 'sometimes' : 'required', 'array', 'min:1'],
            'lines.*.stock_item_id' => ['required_with:lines', 'exists:stock_items,id'],
            'lines.*.quantity' => ['required_with:lines', 'numeric', 'gt:0'],
            'lines.*.unit_id' => ['required_with:lines', 'exists:stock_units,id'],
            'lines.*.unit_price' => ['required_with:lines', 'numeric', 'min:0'],
            'lines.*.notes' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function present(PurchaseOrder $order): array
    {
        $lines = $order->relationLoaded('lines') ? $order->lines : collect();
        $ordered = $lines->reduce(fn (string $carry, PurchaseOrderLine $line) => Decimal::add($carry, $line->quantity, 3), '0');
        $received = $lines->reduce(fn (string $carry, PurchaseOrderLine $line) => Decimal::add($carry, $line->received_quantity, 3), '0');

        return [
            'id' => $order->id,
            'reference' => $order->reference,
            'status' => $order->status,
            'status_label' => PurchaseOrder::LABELS[$order->status] ?? $order->status,
            'supplier_id' => $order->supplier_id,
            'supplier' => $order->supplier?->name,
            'currency' => $order->currency,
            'total_amount' => (string) $order->total_amount,
            'expected_delivery_date' => $order->expected_delivery_date?->toDateString(),
            'created_at' => $order->created_at?->toIso8601String(),
            'approved_at' => $order->approved_at?->toIso8601String(),
            'approved_by' => $order->approver?->name,
            'creator' => $order->creator?->name,
            'receipts_count' => $order->receipts_count ?? null,
            'lines_count' => $order->lines_count ?? $lines->count(),
            'ordered_quantity' => $ordered,
            'received_quantity' => $received,
            'remaining_quantity' => Decimal::sub($ordered, $received, 3),
            'replaces_purchase_order_id' => $order->replaces_purchase_order_id,
            'can_receive' => $order->isReceivable(),
            'lines' => $lines->map(fn (PurchaseOrderLine $line) => [
                'id' => $line->id,
                'stock_item_id' => $line->stock_item_id,
                'item' => $line->item?->name,
                'sku' => $line->item?->sku,
                'quantity' => (string) $line->quantity,
                'received_quantity' => (string) $line->received_quantity,
                'remaining_quantity' => Decimal::sub($line->quantity, $line->received_quantity, 3),
                'unit_id' => $line->unit_id,
                'unit' => $line->unit?->code,
                'unit_price' => (string) $line->unit_price,
                'line_total' => (string) $line->line_total,
                'notes' => $line->notes,
            ])->all(),
        ];
    }
}

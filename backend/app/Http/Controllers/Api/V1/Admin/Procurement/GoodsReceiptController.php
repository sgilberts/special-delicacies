<?php

namespace App\Http\Controllers\Api\V1\Admin\Procurement;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\StockLocation;
use App\Services\Procurement\GoodsReceiptService;
use App\Services\Procurement\ProcurementReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 21 (P4/P5/P6) — goods receiving against an approved purchase order.
 */
class GoodsReceiptController extends Controller
{
    public function __construct(
        private readonly GoodsReceiptService $receipts,
        private readonly ProcurementReportService $reports,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->receipts($request->query()));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'purchase_order_id' => ['required', 'exists:purchase_orders,id'],
            'stock_location_id' => ['required', 'exists:stock_locations,id'],
            'received_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => ['required', 'integer'],
            'lines.*.delivered_quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.accepted_quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.rejected_quantity' => ['nullable', 'numeric', 'min:0'],
            'lines.*.damaged_quantity' => ['nullable', 'numeric', 'min:0'],
            'lines.*.batch_reference' => ['nullable', 'string', 'max:80'],
            'lines.*.expiry_date' => ['nullable', 'date'],
            'lines.*.rejection_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $receipt = $this->receipts->receive(
            PurchaseOrder::query()->findOrFail($validated['purchase_order_id']),
            StockLocation::query()->findOrFail($validated['stock_location_id']),
            $validated,
            $request->user(),
        );

        return response()->json([
            'success' => true,
            'message' => 'Goods receipt recorded. Only accepted quantities entered stock.',
            'data' => [
                'id' => $receipt->id,
                'reference' => $receipt->reference,
                'purchase_order' => $receipt->purchaseOrder?->reference,
                'received_at' => $receipt->received_at?->toIso8601String(),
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
                ])->all(),
            ],
        ], 201);
    }
}

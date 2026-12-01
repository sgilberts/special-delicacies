<?php

namespace App\Http\Controllers\Api\V1\Admin\Inventory;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\Inventory\InventoryReportService;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 21 (R1) — operational inventory reports. Quantities only; no valuation,
 * asset value, accounting journal or financial statement.
 */
class InventoryReportController extends Controller
{
    public function __construct(
        private readonly InventoryReportService $reports,
        private readonly StockLedgerService $ledger,
        private readonly AuditService $audit,
    ) {}

    /** Dashboard counters for the inventory landing page. */
    public function summary(): JsonResponse
    {
        $lowStock = $this->reports->lowStock(['per_page' => 200])['data'];
        $expiring = $this->reports->batches(['status' => 'expiring', 'per_page' => 200])['data'];
        $expired = $this->reports->batches(['status' => 'expired', 'per_page' => 200])['data'];

        return response()->json([
            'success' => true,
            'data' => [
                'active_items' => \App\Models\StockItem::query()->where('is_active', true)->count(),
                'active_locations' => \App\Models\StockLocation::query()->where('is_active', true)->count(),
                'low_stock_items' => count($lowStock),
                'expiring_batches' => count($expiring),
                'expired_batches' => count($expired),
                'pending_counts' => \App\Models\StockCountSession::query()
                    ->whereIn('status', ['counting', 'submitted'])->count(),
                'movements_today' => \App\Models\StockMovement::query()
                    ->whereDate('occurred_at', now()->toDateString())->count(),
            ],
        ]);
    }

    public function stockOnHand(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->stockOnHand($request->query()));
    }

    public function lowStock(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'policy' => 'Low stock is measured against the configured minimum threshold. '
                .'No reorder quantity or purchase suggestion is generated.',
        ] + $this->reports->lowStock($request->query()));
    }

    public function movements(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->movements($request->query()));
    }

    public function batches(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'note' => 'The expiring window is an operational filter, not an approved business policy.',
        ] + $this->reports->batches($request->query()));
    }

    public function wastage(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->wastage($request->query()));
    }

    public function stockCounts(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->stockCounts($request->query()));
    }

    /** Compare every derived balance with the ledger. */
    public function balanceCheck(): JsonResponse
    {
        $mismatches = $this->ledger->verifyAll();

        return response()->json([
            'success' => true,
            'data' => [
                'consistent' => $mismatches === [],
                'mismatches' => $mismatches,
            ],
        ]);
    }

    /** Controlled rebuild of one derived balance from the ledger. */
    public function rebuildBalance(Request $request, int $itemId, int $locationId): JsonResponse
    {
        $validated = $request->validate(['stock_batch_id' => ['nullable', 'integer', 'exists:stock_batches,id']]);

        $quantity = $this->ledger->rebuildBalance($itemId, $locationId, $validated['stock_batch_id'] ?? null);

        $this->audit->log($request->user(), 'inventory.balance_rebuilt', "Rebuilt derived balance for item {$itemId} at location {$locationId}", null, null, [
            'ledger_quantity' => $quantity,
        ]);

        return response()->json(['success' => true, 'message' => 'Derived balance rebuilt from the ledger.', 'data' => ['quantity' => $quantity]]);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Admin\Procurement;

use App\Http\Controllers\Controller;
use App\Services\Procurement\DemandPlanningService;
use App\Services\Procurement\ProcurementReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 21 (R1) — operational procurement reports and read-only demand visibility.
 */
class ProcurementReportController extends Controller
{
    public function __construct(
        private readonly ProcurementReportService $reports,
        private readonly DemandPlanningService $demand,
    ) {}

    public function requisitions(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->requisitions($request->query()));
    }

    public function purchaseOrders(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->purchaseOrders($request->query()));
    }

    public function receipts(Request $request): JsonResponse
    {
        return response()->json(['success' => true] + $this->reports->receipts($request->query()));
    }

    public function invoices(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'policy' => 'Recorded supplier invoice amounts only. No paid status, payment or settlement exists.',
        ] + $this->reports->invoices($request->query()));
    }

    public function suppliers(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'policy' => 'Raw operational counts only. No supplier score or rating is calculated.',
        ] + $this->reports->suppliers($request->query()));
    }

    public function demand(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->demand->summary(),
        ]);
    }
}

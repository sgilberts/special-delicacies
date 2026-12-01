<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence;

use App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns\IntelligenceResponses;
use App\Http\Controllers\Controller;
use App\Services\Intelligence\SalesProfitabilityInsightService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 27 — sales and profitability insight.
 *
 * The two sections have separate permissions, so each endpoint returns only the
 * figures its own permission covers.
 */
class SalesInsightController extends Controller
{
    use IntelligenceResponses;

    public function sales(Request $request, SalesProfitabilityInsightService $service): JsonResponse
    {
        $result = $service->build($this->periodInput($request));

        return $this->ok([
            'generated_at' => $result['generated_at'],
            'period' => $result['period'],
            'currency' => $result['currency'],
            'sales' => $result['sales'],
            'commercial_documents' => $result['commercial_documents'],
            'cash' => $result['cash'],
            'top_items' => $result['top_items'],
            'warnings' => $result['warnings'],
            'definitions' => $result['definitions'],
            'privacy' => $result['privacy'],
        ]);
    }

    public function profitability(Request $request, SalesProfitabilityInsightService $service): JsonResponse
    {
        $result = $service->build($this->periodInput($request));

        return $this->ok([
            'generated_at' => $result['generated_at'],
            'period' => $result['period'],
            'currency' => $result['currency'],
            'profitability' => $result['profitability'],
            'warnings' => $result['warnings'],
            'definitions' => $result['definitions'],
        ]);
    }
}

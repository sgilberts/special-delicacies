<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence;

use App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns\IntelligenceResponses;
use App\Http\Controllers\Controller;
use App\Models\IntelligenceForecastRun;
use App\Services\Intelligence\IngredientDemandForecastService;
use App\Services\Intelligence\ProductionWorkloadForecastService;
use App\Services\Intelligence\PurchasingSuggestionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 27 — ingredient, production and purchasing forecasts plus forecast
 * history and authorised exports.
 */
class ForecastController extends Controller
{
    use IntelligenceResponses;

    public function ingredient(Request $request, IngredientDemandForecastService $service): JsonResponse
    {
        return $this->ok($service->generate($request->user(), $this->forecastInput($request)));
    }

    public function production(Request $request, ProductionWorkloadForecastService $service): JsonResponse
    {
        return $this->ok($service->generate($request->user(), $this->forecastInput($request)));
    }

    public function purchasing(Request $request, PurchasingSuggestionService $service): JsonResponse
    {
        return $this->ok($service->generate($request->user(), $this->forecastInput($request)));
    }

    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'domain' => ['nullable', 'in:ingredient,production,purchasing,event'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = IntelligenceForecastRun::query()->with('generator:id,name')->orderByDesc('id');

        if (isset($validated['domain'])) {
            $query->where('domain', $validated['domain']);
        }

        $paginator = $query->paginate(
            (int) ($validated['per_page'] ?? 20),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        return $this->ok([
            'rows' => $paginator->getCollection()->map(fn (IntelligenceForecastRun $run): array => [
                'id' => $run->id,
                'reference' => $run->reference,
                'domain' => $run->domain,
                'method' => $run->method,
                'horizon_days' => $run->horizon_days,
                'generated_by' => $run->generator?->name,
                'summary' => $run->summary,
                'accuracy' => $run->accuracy,
                'created_at' => $run->created_at?->toDateTimeString(),
            ])->all(),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => max(1, $paginator->lastPage()),
            ],
        ]);
    }

    public function showRun(IntelligenceForecastRun $run): JsonResponse
    {
        return $this->ok([
            'id' => $run->id,
            'reference' => $run->reference,
            'domain' => $run->domain,
            'method' => $run->method,
            'horizon_days' => $run->horizon_days,
            'parameters' => $run->parameters,
            'summary' => $run->summary,
            'warnings' => $run->warnings,
            'accuracy' => $run->accuracy,
            'data_freshness' => $run->data_freshness,
            'created_at' => $run->created_at?->toDateTimeString(),
        ]);
    }

    public function accuracy(Request $request): JsonResponse
    {
        $validated = $request->validate(['domain' => ['nullable', 'in:ingredient,production,purchasing,event']]);

        $query = IntelligenceForecastRun::query()->whereNotNull('accuracy')->orderByDesc('id');
        if (isset($validated['domain'])) {
            $query->where('domain', $validated['domain']);
        }

        $runs = $query->limit(10)->get(['id', 'reference', 'domain', 'method', 'accuracy', 'created_at']);

        return $this->ok([
            'runs' => $runs->map(fn (IntelligenceForecastRun $run): array => [
                'reference' => $run->reference,
                'domain' => $run->domain,
                'method' => $run->method,
                'accuracy' => $run->accuracy,
                'created_at' => $run->created_at?->toDateTimeString(),
            ])->all(),
            'note' => 'Accuracy is measured on held-out periods against a naive baseline. It is not a guarantee of future performance.',
        ]);
    }

    public function exportIngredient(Request $request, IngredientDemandForecastService $service): StreamedResponse
    {
        $result = $service->build($this->forecastInput($request));

        $rows = array_map(fn (array $row): array => [
            $row['name'],
            $row['sku'],
            (string) $row['base_unit'],
            $row['confirmed_requirement'],
            $row['expected_requirement'],
            $row['forecast_only_requirement'],
            $row['gross_requirement'],
            $row['available_stock'],
            $row['committed_stock'],
            $row['incoming_stock'],
            $row['purchasing_requirement'],
            (string) $row['minimum_stock'],
            implode(' | ', array_column($row['recipe_references'], 'reference')),
        ], $result['ingredients']);

        return $this->csv(
            'ingredient-forecast-'.$result['window']['from'].'-to-'.$result['window']['to'].'.csv',
            ['Ingredient', 'SKU', 'Base unit', 'Confirmed requirement', 'Expected commitment', 'Forecast-only', 'Gross requirement', 'Available stock', 'Committed stock', 'Incoming stock', 'Purchasing requirement', 'Minimum stock', 'Recipes'],
            $rows,
        );
    }

    public function exportProduction(Request $request, ProductionWorkloadForecastService $service): StreamedResponse
    {
        $result = $service->build($this->forecastInput($request));

        $rows = array_map(fn (array $row): array => [
            $row['station'],
            $row['historical_meals'],
            (string) $row['minutes_per_meal'],
            $row['forecast_meals'],
            (string) $row['forecast_minutes'],
            (string) $row['forecast_hours'],
        ], $result['stations']);

        return $this->csv(
            'production-forecast-'.$result['window']['from'].'-to-'.$result['window']['to'].'.csv',
            ['Station', 'Historical meals', 'Minutes per meal', 'Forecast meals', 'Forecast minutes', 'Forecast hours'],
            $rows,
        );
    }

    public function exportPurchasing(Request $request, PurchasingSuggestionService $service): StreamedResponse
    {
        $result = $service->build($this->forecastInput($request));

        $rows = array_map(fn (array $row): array => [
            $row['name'],
            $row['sku'],
            (string) $row['base_unit'],
            $row['expected_requirement'],
            $row['available_stock'],
            $row['committed_stock'],
            $row['incoming_stock'],
            $row['minimum_stock'] ?? '',
            $row['suggested_quantity'],
        ], $result['suggestions']);

        return $this->csv(
            'purchasing-suggestions-'.$result['window']['from'].'-to-'.$result['window']['to'].'.csv',
            ['Ingredient', 'SKU', 'Base unit', 'Expected requirement', 'Available stock', 'Committed stock', 'Incoming stock', 'Minimum stock', 'Suggested quantity'],
            $rows,
        );
    }
}

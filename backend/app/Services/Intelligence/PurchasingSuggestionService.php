<?php

namespace App\Services\Intelligence;

use App\Models\IntelligenceForecastRun;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Intelligence\Support\IntelligenceSupport;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\ReferenceGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 27 — advisory purchasing suggestions.
 *
 * Built from the ingredient forecast and the real stock position. The
 * suggestion never creates a requisition, never creates or approves a purchase
 * order, never contacts a supplier, never changes a price and never receives
 * stock. An authorised user starts the normal Phase 21 workflow themselves.
 */
class PurchasingSuggestionService
{
    public function __construct(
        private readonly IngredientDemandForecastService $ingredientForecast,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function generate(User $actor, array $input): array
    {
        $result = $this->build($input);

        $run = IntelligenceForecastRun::create([
            'reference' => ReferenceGenerator::make('INT'),
            'domain' => IntelligenceForecastRun::DOMAIN_PURCHASING,
            'method' => $result['source_forecast']['method'],
            'horizon_days' => $result['window']['horizon_days'],
            'generated_by' => $actor->id,
            'parameters' => [
                'location_id' => $result['window']['location_id'],
                'forecast_run' => $result['source_forecast']['reference'] ?? null,
            ],
            'summary' => [
                'suggestions' => count($result['suggestions']),
                'below_minimum' => $result['summary']['below_minimum'],
            ],
            'warnings' => $result['warnings'],
            'accuracy' => null,
            'data_freshness' => $result['data_freshness'],
        ]);

        $this->audit->log(
            $actor,
            'intelligence.purchasing_suggestions_generated',
            "Generated advisory purchasing suggestions {$run->reference}",
            $run,
            null,
            ['reference' => $run->reference, 'suggestions' => count($result['suggestions'])],
        );

        $result['run'] = [
            'id' => $run->id,
            'reference' => $run->reference,
            'created_at' => $run->created_at?->toDateTimeString(),
        ];

        return $result;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function build(array $input): array
    {
        $forecast = $this->ingredientForecast->build($input);
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $usageFrom = CarbonImmutable::now($timezone)->startOfDay()->subDays(28);

        $itemIds = array_column($forecast['ingredients'], 'stock_item_id');
        $items = StockItem::query()
            ->whereIn('id', $itemIds)
            ->with(['category'])
            ->get()
            ->keyBy('id');

        $usage = StockMovement::query()
            ->whereIn('stock_item_id', $itemIds)
            ->where('direction', StockMovement::DIRECTION_OUT)
            ->where('occurred_at', '>=', $usageFrom->toDateTimeString())
            ->select('stock_item_id', DB::raw('SUM(base_quantity) as quantity'))
            ->groupBy('stock_item_id')
            ->pluck('quantity', 'stock_item_id');

        $suppliers = $this->suppliersByCategory($items->pluck('stock_category_id')->unique()->filter()->all());

        $suggestions = [];
        $belowMinimum = 0;

        foreach ($forecast['ingredients'] as $row) {
            $purchasing = (float) $row['purchasing_requirement'];
            $item = $items->get($row['stock_item_id']);
            $minimum = $row['minimum_stock'] !== null ? (float) $row['minimum_stock'] : null;
            $available = (float) $row['available_stock'];
            $incoming = (float) $row['incoming_stock'];

            $topUp = 0.0;
            if ($minimum !== null) {
                $topUp = max(0.0, $minimum - $available - $incoming);
            }

            $suggested = max($purchasing, $topUp);

            if ($suggested <= 0 && ! $row['below_minimum']) {
                continue;
            }

            if ($row['below_minimum']) {
                $belowMinimum++;
            }

            $dailyUsage = isset($usage[$row['stock_item_id']]) ? (float) $usage[$row['stock_item_id']] / 28 : null;
            $daysOfCover = $dailyUsage !== null && $dailyUsage > 0
                ? round($available / $dailyUsage, 1)
                : null;

            $categorySuppliers = $item && $item->category
                ? ($suppliers[$item->category->id] ?? [])
                : [];

            $suggestions[] = [
                'stock_item_id' => $row['stock_item_id'],
                'name' => $row['name'],
                'sku' => $row['sku'],
                'base_unit' => $row['base_unit'],
                'expected_requirement' => $row['gross_requirement'],
                'confirmed_requirement' => $row['confirmed_requirement'],
                'expected_commitment' => $row['expected_requirement'],
                'forecast_only_requirement' => $row['forecast_only_requirement'],
                'available_stock' => $row['available_stock'],
                'committed_stock' => $row['committed_stock'],
                'incoming_stock' => $row['incoming_stock'],
                'incoming_beyond_window' => $row['incoming_beyond_window'],
                'minimum_stock' => $row['minimum_stock'],
                'below_minimum' => $row['below_minimum'],
                'suggested_quantity' => Decimal::quantity($suggested),
                'daily_usage_average' => $dailyUsage === null ? null : number_format($dailyUsage, 3, '.', ''),
                'days_of_cover' => $daysOfCover,
                'suppliers' => $categorySuppliers,
                'supplier_lead_time' => [
                    'status' => 'not_recorded',
                    'message' => 'Supplier lead times are not recorded in the accepted procurement data, so the suggestion does not assume a delivery date.',
                ],
                'explanation' => [
                    'Expected requirement: '.$row['gross_requirement'].' '.($row['base_unit'] ?? ''),
                    'Available usable stock: '.$row['available_stock'],
                    'Already committed by confirmed demand (included in the requirement): '.$row['committed_stock'],
                    'Expected incoming purchases: '.$row['incoming_stock'],
                    'Additional requirement: '.Decimal::quantity(max(0.0, $purchasing)),
                    $minimum !== null ? 'Minimum stock threshold: '.$row['minimum_stock'] : 'No minimum stock threshold is configured',
                    $topUp > 0 ? 'Top-up to reach minimum stock: '.Decimal::quantity($topUp) : null,
                ],
                'advisory' => 'Advisory only. Review and start the normal requisition or purchase-order workflow if you agree.',
                'warnings' => $row['warnings'],
            ];
        }

        usort($suggestions, fn (array $a, array $b): int => Decimal::compare($b['suggested_quantity'], $a['suggested_quantity']));

        return [
            'generated_at' => CarbonImmutable::now($timezone)->toDateTimeString(),
            'window' => $forecast['window'],
            'source_forecast' => [
                'method' => $forecast['forecast']['method'],
                'method_label' => $forecast['forecast']['method_label'],
                'reliability' => $forecast['forecast']['reliability'],
                'reference' => null,
            ],
            'suggestions' => $suggestions,
            'summary' => [
                'suggestions' => count($suggestions),
                'below_minimum' => $belowMinimum,
                'excluded' => 'Items with no requirement, no minimum shortfall and no purchasing need are omitted.',
            ],
            'warnings' => $forecast['warnings'],
            'data_freshness' => $forecast['data_freshness'],
            'definitions' => [
                ['key' => 'suggested_quantity', 'definition' => 'max(additional requirement, minimum-stock top-up). Advisory only.'],
                ['key' => 'committed_stock', 'definition' => 'Already part of the requirement and never deducted from available stock a second time.'],
                ['key' => 'days_of_cover', 'definition' => 'Available stock divided by the average daily recorded issue over the last 28 days.'],
            ],
            'safeguards' => [
                'No purchase requisition, purchase order or supplier order is created.',
                'No price, approval or receipt is changed.',
                'Phase 21 approval and audit controls remain in force.',
            ],
        ];
    }

    /**
     * @param  array<int, int>  $categoryIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function suppliersByCategory(array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        $result = [];

        Supplier::query()
            ->where('is_active', true)
            ->whereHas('categories', fn ($query) => $query->whereIn('stock_categories.id', $categoryIds))
            ->with(['categories:id,name'])
            ->get()
            ->each(function (Supplier $supplier) use (&$result): void {
                foreach ($supplier->categories as $category) {
                    $result[$category->id][] = [
                        'id' => $supplier->id,
                        'name' => $supplier->name,
                        'code' => $supplier->code,
                    ];
                }
            });

        return $result;
    }
}

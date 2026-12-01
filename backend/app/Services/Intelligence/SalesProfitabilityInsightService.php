<?php

namespace App\Services\Intelligence;

use App\Models\CommercialDocument;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentTransaction;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\RefundRequest;
use App\Services\Finance\ReceivablesService;
use App\Services\Intelligence\Support\IntelligenceSupport;
use App\Services\Inventory\Decimal;
use App\Services\Recipes\RecipeCostingService;
use App\Services\Reporting\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 27 — sales and profitability analysis.
 *
 * Extends the Phase 19 and Phase 25 records; it never creates a second
 * financial ledger. Order value, quotation value, invoiced value, successful
 * receipts, refunds and credit notes are reported separately and never
 * described as one another. Gross margin is an estimate from approved recipe
 * cost and menu price. Net profit is not calculated because complete operating
 * expense data is not part of the accepted financial records.
 */
class SalesProfitabilityInsightService
{
    public function __construct(
        private readonly RecipeCostingService $costing,
        private readonly ReceivablesService $receivables,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function build(array $input): array
    {
        $period = ReportPeriod::fromRequest($input);
        $timezone = (string) config('app.timezone', 'Africa/Accra');

        $orders = Order::query()
            ->whereIn('status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->whereBetween('created_at', [$period->startDateTime(), $period->endDateTime()]);

        $orderCount = (clone $orders)->count();
        $orderValue = Decimal::money((clone $orders)->sum('grand_total'));
        $averageOrderValue = $orderCount > 0
            ? Decimal::money(Decimal::div($orderValue, (string) $orderCount, 6))
            : '0.00';

        $byType = (clone $orders)
            ->select('order_type', DB::raw('COUNT(*) as orders'), DB::raw('SUM(grand_total) as value'))
            ->groupBy('order_type')
            ->get()
            ->map(fn ($row): array => [
                'order_type' => (string) $row->order_type,
                'orders' => (int) $row->orders,
                'value' => Decimal::money($row->value),
            ])->all();

        // Programme attribution is derived in PHP so the query behaves the same
        // on MySQL and on the SQLite test connection.
        $programmeRows = (clone $orders)
            ->get(['id', 'grand_total', 'catering_request_id', 'corporate_meal_order_id', 'school_meal_order_id', 'organisation_id']);

        $programmeBuckets = [];
        foreach ($programmeRows as $orderRow) {
            $key = $orderRow->catering_request_id !== null ? 'catering'
                : ($orderRow->corporate_meal_order_id !== null ? 'corporate'
                : ($orderRow->school_meal_order_id !== null ? 'school'
                : ($orderRow->organisation_id !== null ? 'organisation' : 'restaurant')));

            $programmeBuckets[$key] ??= ['orders' => 0, 'value' => '0'];
            $programmeBuckets[$key]['orders']++;
            $programmeBuckets[$key]['value'] = Decimal::add($programmeBuckets[$key]['value'], $orderRow->grand_total, 6);
        }

        $programme = [];
        foreach ($programmeBuckets as $key => $bucket) {
            $programme[] = [
                'programme' => $key,
                'orders' => $bucket['orders'],
                'value' => Decimal::money($bucket['value']),
            ];
        }

        $quotations = CommercialDocument::query()
            ->where('document_type', CommercialDocument::TYPE_QUOTATION)
            ->whereIn('status', [CommercialDocument::STATUS_ISSUED, CommercialDocument::STATUS_ACCEPTED, CommercialDocument::STATUS_DECLINED])
            ->whereBetween('created_at', [$period->startDateTime(), $period->endDateTime()]);

        $invoices = CommercialDocument::query()
            ->where('document_type', CommercialDocument::TYPE_INVOICE)
            ->whereIn('status', [CommercialDocument::STATUS_ISSUED, CommercialDocument::STATUS_ACCEPTED])
            ->whereBetween('created_at', [$period->startDateTime(), $period->endDateTime()]);

        $receipts = PaymentTransaction::query()
            ->where('status', 'succeeded')
            ->whereBetween(DB::raw('COALESCE(received_at, created_at)'), [$period->startDateTime(), $period->endDateTime()]);

        $refunds = RefundRequest::query()
            ->where('status', RefundRequest::STATUS_CONFIRMED)
            ->whereBetween('confirmed_at', [$period->startDateTime(), $period->endDateTime()]);

        $creditNotes = CommercialDocument::query()
            ->where('document_type', CommercialDocument::TYPE_CREDIT_NOTE)
            ->whereIn('status', [CommercialDocument::STATUS_ISSUED, CommercialDocument::STATUS_ACCEPTED])
            ->whereBetween('created_at', [$period->startDateTime(), $period->endDateTime()]);

        $topItems = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->whereBetween('orders.created_at', [$period->startDateTime(), $period->endDateTime()])
            ->select('order_items.item_name', DB::raw('SUM(order_items.quantity) as quantity'), DB::raw('SUM(order_items.line_total) as revenue'))
            ->groupBy('order_items.item_name')
            ->orderByDesc('quantity')
            ->limit(10)
            ->get()
            ->map(fn ($row): array => [
                'name' => (string) $row->item_name,
                'quantity' => (int) $row->quantity,
                'revenue' => Decimal::money($row->revenue),
            ])->all();

        $cost = $this->estimatedFoodCost($period);

        $grossMargin = null;
        $grossMarginPercentage = null;
        if ($cost['estimated_cost'] !== null && Decimal::compare($orderValue, '0') > 0) {
            $grossMargin = Decimal::money(Decimal::sub($orderValue, $cost['estimated_cost'], 6));
            $grossMarginPercentage = Decimal::round(
                Decimal::mul(Decimal::div($grossMargin, $orderValue, 8), '100', 8),
                2,
            );
        }

        $warnings = [];
        if ($cost['coverage_percentage'] !== null && (float) $cost['coverage_percentage'] < 100) {
            $warnings[] = 'incomplete_recipe_cost';
        }
        $warnings[] = 'no_expense_data';

        $receivables = $this->receivables->summary([]);

        return [
            'generated_at' => CarbonImmutable::now($timezone)->toDateTimeString(),
            'period' => $period->meta(),
            'currency' => 'GHS',
            'sales' => [
                'orders' => $orderCount,
                'order_value' => $orderValue,
                'average_order_value' => $averageOrderValue,
                'by_order_type' => $byType,
                'by_programme' => $programme,
                'definition' => 'Order value is the grand total of delivered and completed orders. It is not cash received.',
            ],
            'commercial_documents' => [
                'quotations' => [
                    'count' => (clone $quotations)->count(),
                    'value' => Decimal::money((clone $quotations)->sum('total')),
                    'definition' => 'Quotation value is a proposal and is never revenue.',
                ],
                'invoices' => [
                    'count' => (clone $invoices)->count(),
                    'value' => Decimal::money((clone $invoices)->sum('total')),
                    'definition' => 'Invoiced value is a receivable. It is not cash received.',
                ],
                'credit_notes' => [
                    'count' => (clone $creditNotes)->count(),
                    'value' => Decimal::money((clone $creditNotes)->sum('total')),
                    'definition' => 'Issued credit notes reduce amounts owed; they are not a payment.',
                ],
            ],
            'cash' => [
                'receipts' => [
                    'count' => (clone $receipts)->count(),
                    'value' => Decimal::money((clone $receipts)->sum('amount')),
                    'definition' => 'Successful payment transactions in the period. Allocation detail remains in Phase 16/25.',
                ],
                'refunds' => [
                    'count' => (clone $refunds)->count(),
                    'value' => Decimal::money((clone $refunds)->sum('amount')),
                    'definition' => 'Confirmed refunds in the period.',
                ],
                'outstanding_receivables' => $receivables['currencies'],
                'outstanding_definition' => 'Outstanding invoice balances as at today, from the Phase 25 receivables service.',
            ],
            'profitability' => [
                'order_value' => $orderValue,
                'estimated_food_cost' => $cost['estimated_cost'],
                'estimated_gross_margin' => $grossMargin,
                'estimated_gross_margin_percentage' => $grossMarginPercentage,
                'cost_coverage_percentage' => $cost['coverage_percentage'],
                'costed_portions' => $cost['costed_portions'],
                'total_portions' => $cost['total_portions'],
                'missing_cost_items' => $cost['missing_items'],
                'net_profit' => null,
                'net_profit_reason' => 'Complete operating expense data is not part of the accepted records, so net profit is not calculated.',
                'definition' => 'Estimated gross margin = order value − estimated recipe food cost. It is an estimate, not an accounting result.',
            ],
            'top_items' => $topItems,
            'warnings' => IntelligenceSupport::warnings($warnings),
            'definitions' => [
                ['key' => 'order_value', 'definition' => 'Grand total of delivered and completed orders.'],
                ['key' => 'quotation_value', 'definition' => 'Issued, accepted or declined quotations. Never revenue.'],
                ['key' => 'invoice_value', 'definition' => 'Issued or accepted invoices. A receivable, not cash.'],
                ['key' => 'receipts', 'definition' => 'Successful payment transactions received in the period.'],
                ['key' => 'gross_margin', 'definition' => 'Order value less estimated recipe food cost, where recipe cost is complete.'],
                ['key' => 'net_profit', 'definition' => 'Not calculated: complete operating expense data is unavailable.'],
            ],
            'privacy' => 'Aggregated figures only. No customer contact detail or individual payment credential is returned.',
        ];
    }

    /**
     * Estimate the food cost of delivered and completed order lines.
     *
     * @return array{estimated_cost:?string,coverage_percentage:?string,costed_portions:int,total_portions:int,missing_items:list<array<string,mixed>>}
     */
    private function estimatedFoodCost(ReportPeriod $period): array
    {
        $lines = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED])
            ->whereBetween('orders.created_at', [$period->startDateTime(), $period->endDateTime()])
            ->whereNotNull('order_items.menu_item_id')
            ->select('order_items.menu_item_id', DB::raw('SUM(order_items.quantity) as quantity'))
            ->groupBy('order_items.menu_item_id')
            ->get();

        $totalPortions = (int) $lines->sum('quantity');

        if ($lines->isEmpty()) {
            return [
                'estimated_cost' => null,
                'coverage_percentage' => null,
                'costed_portions' => 0,
                'total_portions' => 0,
                'missing_items' => [],
            ];
        }

        $recipes = Recipe::query()
            ->whereIn('menu_item_id', $lines->pluck('menu_item_id')->all())
            ->whereNotNull('current_version_id')
            ->where('status', '!=', Recipe::STATUS_ARCHIVED)
            ->with(['currentVersion.ingredients.item.baseUnit', 'currentVersion.ingredients.unit'])
            ->get()
            ->keyBy('menu_item_id');

        $total = '0';
        $costedPortions = 0;
        $missing = [];

        foreach ($lines as $line) {
            $recipe = $recipes->get((int) $line->menu_item_id);
            $quantity = (int) $line->quantity;

            if (! $recipe || ! $recipe->currentVersion || $recipe->currentVersion->status !== RecipeVersion::STATUS_APPROVED) {
                $missing[] = ['menu_item_id' => (int) $line->menu_item_id, 'reason' => 'No approved recipe'];
                continue;
            }

            $estimate = $this->costing->estimate($recipe->currentVersion);

            if ($estimate['status'] !== 'complete' || $estimate['cost_per_portion'] === null) {
                $missing[] = ['menu_item_id' => (int) $line->menu_item_id, 'reason' => 'Recipe cost is incomplete'];
                continue;
            }

            $total = Decimal::add($total, Decimal::mul($estimate['cost_per_portion'], (string) $quantity, 6), 6);
            $costedPortions += $quantity;
        }

        return [
            'estimated_cost' => $costedPortions > 0 ? Decimal::money($total) : null,
            'coverage_percentage' => $totalPortions > 0
                ? number_format(($costedPortions / $totalPortions) * 100, 2, '.', '')
                : null,
            'costed_portions' => $costedPortions,
            'total_portions' => $totalPortions,
            'missing_items' => $missing,
        ];
    }
}

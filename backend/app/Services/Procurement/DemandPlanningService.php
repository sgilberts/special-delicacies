<?php

namespace App\Services\Procurement;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductionJob;
use App\Models\ProductionJobItem;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 — read-only operational demand visibility.
 *
 * Only confirmed orders and approved production jobs are counted. Quotations,
 * draft, pending and cancelled orders and unapproved (queued) production are
 * excluded. Nothing here reserves stock, deducts stock, calculates a recipe or
 * generates a purchase order.
 */
class DemandPlanningService
{
    /** Order statuses that represent confirmed demand still to be fulfilled. */
    public const CONFIRMED_ORDER_STATUSES = [
        Order::STATUS_CONFIRMED,
        Order::STATUS_PREPARING,
        Order::STATUS_READY,
        Order::STATUS_OUT_FOR_DELIVERY,
    ];

    /** Production statuses that mean the job has been accepted by the kitchen. */
    public const APPROVED_PRODUCTION_STATUSES = [
        ProductionJob::STATUS_ACCEPTED,
        ProductionJob::STATUS_PREPARING,
        ProductionJob::STATUS_PREPARATION_COMPLETED,
        ProductionJob::STATUS_QUALITY_CHECK,
        ProductionJob::STATUS_READY_FOR_PACKAGING,
        ProductionJob::STATUS_PACKAGED,
        ProductionJob::STATUS_READY_FOR_COLLECTION,
        ProductionJob::STATUS_READY_FOR_DISPATCH,
    ];

    public function summary(): array
    {
        $orders = Order::query()->whereIn('status', self::CONFIRMED_ORDER_STATUSES);

        $orderCount = (clone $orders)->count();

        $orderLines = OrderItem::query()
            ->whereIn('order_id', (clone $orders)->select('id'))
            ->select('menu_item_id', 'item_name', DB::raw('SUM(quantity) as quantity'), DB::raw('COUNT(DISTINCT order_id) as orders'))
            ->groupBy('menu_item_id', 'item_name')
            ->with('menuItem:id,name')
            ->orderByDesc('quantity')
            ->limit(50)
            ->get()
            ->map(fn (OrderItem $line) => [
                'menu_item_id' => $line->menu_item_id,
                // The item name frozen on the order line is the operational name.
                'name' => $line->item_name ?: ($line->menuItem?->name ?? 'Unknown menu item'),
                'quantity' => (int) $line->quantity,
                'orders' => (int) $line->orders,
            ])->all();

        $jobs = ProductionJob::query()->whereIn('status', self::APPROVED_PRODUCTION_STATUSES);

        $productionCount = (clone $jobs)->count();

        $productionLines = ProductionJobItem::query()
            ->whereIn('production_job_id', (clone $jobs)->select('id'))
            ->select('item_name', DB::raw('SUM(quantity) as quantity'), DB::raw('COUNT(DISTINCT production_job_id) as jobs'))
            ->groupBy('item_name')
            ->orderByDesc('quantity')
            ->limit(50)
            ->get()
            ->map(fn (ProductionJobItem $line) => [
                'name' => $line->item_name,
                'quantity' => (int) $line->quantity,
                'jobs' => (int) $line->jobs,
            ])->all();

        return [
            'confirmed_orders' => [
                'count' => $orderCount,
                'statuses' => self::CONFIRMED_ORDER_STATUSES,
                'items' => $orderLines,
            ],
            'approved_production' => [
                'count' => $productionCount,
                'statuses' => self::APPROVED_PRODUCTION_STATUSES,
                'items' => $productionLines,
            ],
            'excluded' => [
                'quotations',
                'draft orders',
                'unconfirmed (pending) orders',
                'cancelled orders',
                'unapproved (queued) production jobs',
            ],
            'ingredient_demand' => [
                'available' => false,
                'message' => 'Ingredient-level demand planning is not available in Phase 21. '
                    .'Recipes and ingredient relationships are defined by Phase 22; no ingredient requirement, '
                    .'reservation or deduction is calculated here.',
            ],
        ];
    }
}

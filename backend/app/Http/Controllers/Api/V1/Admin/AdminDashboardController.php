<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RestaurantTable;
use App\Models\StockItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminDashboardController extends Controller
{
    /**
     * Get central restaurant operational dashboard statistics.
     */
    public function stats(Request $request): JsonResponse
    {
        $period = $request->query('period', 'today');
        $queryDate = Order::query();

        // Apply date range
        $now = Carbon::now();
        switch ($period) {
            case 'today':
                $queryDate->whereDate('created_at', $now->toDateString());
                $dateRange = ['from' => $now->copy()->startOfDay()->toDateTimeString(), 'to' => $now->copy()->endOfDay()->toDateTimeString()];
                break;
            case 'this_week':
                $startOfWeek = $now->copy()->startOfWeek();
                $queryDate->where('created_at', '>=', $startOfWeek);
                $dateRange = ['from' => $startOfWeek->toDateTimeString(), 'to' => $now->toDateTimeString()];
                break;
            case 'this_month':
                $startOfMonth = $now->copy()->startOfMonth();
                $queryDate->where('created_at', '>=', $startOfMonth);
                $dateRange = ['from' => $startOfMonth->toDateTimeString(), 'to' => $now->toDateTimeString()];
                break;
            case 'custom':
                if ($request->has('from_date') && $request->has('to_date')) {
                    $from = Carbon::parse($request->query('from_date'))->startOfDay();
                    $to = Carbon::parse($request->query('to_date'))->endOfDay();
                    $queryDate->whereBetween('created_at', [$from, $to]);
                    $dateRange = ['from' => $from->toDateTimeString(), 'to' => $to->toDateTimeString()];
                } else {
                    $dateRange = ['from' => null, 'to' => null];
                }
                break;
            case 'all_time':
            default:
                $dateRange = ['from' => null, 'to' => null];
                break;
        }

        // Clone base query for aggregations
        $baseQuery = clone $queryDate;

        // Order counts by status
        $statusCounts = (clone $baseQuery)
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $totalOrders = (clone $baseQuery)->count();
        $pendingOrders = $statusCounts[Order::STATUS_PENDING] ?? 0;
        $confirmedOrders = $statusCounts[Order::STATUS_CONFIRMED] ?? 0;
        $preparingOrders = $statusCounts[Order::STATUS_PREPARING] ?? 0;
        $readyOrders = $statusCounts[Order::STATUS_READY] ?? 0;
        $outForDeliveryOrders = $statusCounts[Order::STATUS_OUT_FOR_DELIVERY] ?? 0;
        $deliveredOrders = $statusCounts[Order::STATUS_DELIVERED] ?? 0;
        $completedOrders = $statusCounts[Order::STATUS_COMPLETED] ?? 0;
        $cancelledOrders = $statusCounts[Order::STATUS_CANCELLED] ?? 0;

        // Total sales: strictly based on orders confirmed as paid, excluding cancelled orders
        $totalSales = (clone $baseQuery)
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->where('payment_status', Order::PAYMENT_STATUS_PAID)
            ->sum('total');

        // Cash payments awaiting confirmation (delivered orders with pending payment)
        $cashAwaitingConfirmationOrders = (clone $baseQuery)
            ->where('status', Order::STATUS_DELIVERED)
            ->where('payment_status', Order::PAYMENT_STATUS_PENDING);

        $cashAwaitingConfirmationCount = (clone $cashAwaitingConfirmationOrders)->count();
        $cashAwaitingConfirmationAmount = (clone $cashAwaitingConfirmationOrders)->sum('total');

        // Operational resource counts
        $activeMenuItems = MenuItem::where('is_available', true)->count();
        $totalMenuItems = MenuItem::count();

        $activeTables = RestaurantTable::where('is_active', true)->count();
        $totalTables = RestaurantTable::count();

        $activeStaff = User::where('is_active', true)->count();
        $totalStaff = User::count();

        // Delivery specific metrics
        $deliveryOrdersQuery = (clone $baseQuery)->where('order_type', Order::TYPE_DELIVERY);
        $totalDeliveryOrders = (clone $deliveryOrdersQuery)->count();
        $activeDeliveryOrders = (clone $deliveryOrdersQuery)
            ->whereIn('status', [Order::STATUS_CONFIRMED, Order::STATUS_PREPARING, Order::STATUS_READY, Order::STATUS_OUT_FOR_DELIVERY])
            ->count();

        // Dine-in specific metrics
        $dineInOrdersQuery = (clone $baseQuery)->where('order_type', Order::TYPE_DINE_IN);
        $totalDineInOrders = (clone $dineInOrdersQuery)->count();
        $activeDineInOrders = (clone $dineInOrdersQuery)
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_CONFIRMED, Order::STATUS_PREPARING, Order::STATUS_READY, Order::STATUS_DELIVERED])
            ->count();

        // Recent orders
        $recentOrders = (clone $baseQuery)
            ->with(['table', 'deliveryZone', 'paymentGateway:id,display_name,provider'])
            ->latest('created_at')
            ->limit(10)
            ->get();
        $recentOrders->each(function (Order $order) {
            $order->setAttribute('payment_details', $order->paymentDetails());
        });
        $canViewFinancials = $request->user()?->hasPermission('financials.view') ?? false;
        if (! $canViewFinancials) {
            $recentOrders->each(function (Order $order) {
                $order->setAttribute('payment_details', ['method' => $order->payment_method, 'status' => $order->payment_status]);
                $order->makeHidden(['subtotal', 'delivery_fee', 'total', 'payment_reference', 'gateway_checkout_url']);
            });
        }

        return response()->json([
            'success' => true,
            'data' => [
                'period' => $period,
                'date_range' => $dateRange,
                'orders' => [
                    'total' => $totalOrders,
                    'pending' => $pendingOrders,
                    'confirmed' => $confirmedOrders,
                    'preparing' => $preparingOrders,
                    'ready' => $readyOrders,
                    'out_for_delivery' => $outForDeliveryOrders,
                    'delivered' => $deliveredOrders,
                    'completed' => $completedOrders,
                    'cancelled' => $cancelledOrders,
                    'active_total' => $pendingOrders + $confirmedOrders + $preparingOrders + $readyOrders + $outForDeliveryOrders + $deliveredOrders,
                ],
                'financials' => $canViewFinancials ? [
                    'total_sales' => $this->money($totalSales),
                    'currency' => 'GHS',
                    'currency_symbol' => 'GH₵',
                    'cash_awaiting_confirmation_count' => $cashAwaitingConfirmationCount,
                    'cash_awaiting_confirmation_amount' => $this->money($cashAwaitingConfirmationAmount),
                ] : null,
                'resources' => [
                    'active_menu_items' => $activeMenuItems,
                    'total_menu_items' => $totalMenuItems,
                    'active_tables' => $activeTables,
                    'total_tables' => $totalTables,
                    'active_staff' => $activeStaff,
                    'total_staff' => $totalStaff,
                ],
                'breakdown' => [
                    'delivery' => [
                        'total' => $totalDeliveryOrders,
                        'active' => $activeDeliveryOrders,
                    ],
                    'dine_in' => [
                        'total' => $totalDineInOrders,
                        'active' => $activeDineInOrders,
                    ],
                ],
                'recent_orders' => $recentOrders,
            ],
        ]);
    }

    /**
     * Chart series for the operational dashboard.
     *
     * Every series is aggregated from committed application records in the
     * database. Monetary series are omitted unless the viewer holds the
     * existing `financials.view` permission; nothing is calculated in React.
     */
    public function analytics(Request $request): JsonResponse
    {
        $days = max(7, min(90, (int) $request->query('days', 14)));
        $from = Carbon::now()->subDays($days - 1)->startOfDay();
        $to = Carbon::now()->endOfDay();
        $canViewFinancials = $request->user()?->hasPermission('financials.view') ?? false;

        $orderScope = Order::query()->whereBetween('created_at', [$from, $to]);
        $salesScope = (clone $orderScope)->where('status', '!=', Order::STATUS_CANCELLED);

        $statusRows = (clone $orderScope)
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        $typeRows = (clone $orderScope)
            ->select('order_type', DB::raw('count(*) as count'))
            ->groupBy('order_type')
            ->pluck('count', 'order_type');

        $dailyRows = (clone $salesScope)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as orders, COALESCE(SUM(total), 0) as revenue')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $salesTrend = [];
        for ($offset = 0; $offset < $days; $offset++) {
            $date = $from->copy()->addDays($offset)->toDateString();
            $row = $dailyRows->get($date);
            $salesTrend[] = [
                'date' => $date,
                'orders' => (int) ($row->orders ?? 0),
                'revenue' => $canViewFinancials ? $this->money($row->revenue ?? 0) : null,
            ];
        }

        $statusLabels = [
            Order::STATUS_PENDING => 'Pending',
            Order::STATUS_CONFIRMED => 'Confirmed',
            Order::STATUS_PREPARING => 'Preparing',
            Order::STATUS_READY => 'Ready',
            Order::STATUS_OUT_FOR_DELIVERY => 'Out for delivery',
            Order::STATUS_DELIVERED => 'Delivered',
            Order::STATUS_COMPLETED => 'Completed',
            Order::STATUS_CANCELLED => 'Cancelled',
        ];
        $statusDistribution = collect($statusLabels)
            ->map(fn (string $label, string $status) => [
                'status' => $status,
                'label' => $label,
                'count' => (int) ($statusRows[$status] ?? 0),
            ])
            ->values();

        $orderTypes = collect($typeRows)->map(fn ($count, $type) => [
            'type' => $type,
            'label' => ucfirst(str_replace('_', ' ', (string) $type)),
            'count' => (int) $count,
        ])->values();

        $paymentMethods = (clone $salesScope)
            ->select('payment_method', DB::raw('count(*) as count'), DB::raw('COALESCE(SUM(total), 0) as revenue'))
            ->groupBy('payment_method')
            ->get()
            ->map(fn ($row) => [
                'method' => $row->payment_method ?: 'unspecified',
                'label' => ucfirst((string) ($row->payment_method ?: 'unspecified')),
                'count' => (int) $row->count,
                'revenue' => $canViewFinancials ? $this->money($row->revenue) : null,
            ])
            ->values();

        $topItems = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            // Select the stored snapshot under its own name: OrderItem exposes
            // `name` through an accessor that reads `item_name`, so aliasing the
            // column as `name` would hide `item_name` and return null.
            ->selectRaw('order_items.item_name as item_name, SUM(order_items.quantity) as quantity, COALESCE(SUM(order_items.line_total), 0) as revenue')
            ->groupBy('order_items.item_name')
            ->orderByDesc('quantity')
            ->limit(8)
            ->get()
            ->map(fn ($row) => [
                'name' => $row->item_name,
                'quantity' => (int) $row->quantity,
                'revenue' => $canViewFinancials ? $this->money($row->revenue) : null,
            ])
            ->values();

        $categorySales = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('menu_items', 'menu_items.id', '=', 'order_items.menu_item_id')
            ->leftJoin('menu_categories', 'menu_categories.id', '=', 'menu_items.category_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            ->selectRaw("COALESCE(menu_categories.name, 'Retired items') as category, SUM(order_items.quantity) as quantity, COALESCE(SUM(order_items.line_total), 0) as revenue")
            ->groupBy('category')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($row) => [
                'category' => $row->category,
                'quantity' => (int) $row->quantity,
                'revenue' => $canViewFinancials ? $this->money($row->revenue) : null,
            ])
            ->values();

        $lowStock = StockItem::query()
            ->where('is_active', true)
            ->where('minimum_stock_quantity', '>', 0)
            ->withSum('balances as on_hand', 'quantity')
            ->get()
            ->filter(fn (StockItem $item) => (float) ($item->on_hand ?? 0) <= (float) $item->minimum_stock_quantity)
            ->map(fn (StockItem $item) => [
                'name' => $item->name,
                'on_hand' => (float) ($item->on_hand ?? 0),
                'minimum' => (float) $item->minimum_stock_quantity,
            ])
            ->sortBy('on_hand')
            ->take(10)
            ->values();

        $totalOrders = (clone $orderScope)->count();
        $paidOrders = (clone $salesScope)->where('payment_status', Order::PAYMENT_STATUS_PAID)->count();
        $paidRevenue = $canViewFinancials
            ? (clone $salesScope)->where('payment_status', Order::PAYMENT_STATUS_PAID)->sum('total')
            : null;

        return response()->json([
            'success' => true,
            'data' => [
                'range' => [
                    'days' => $days,
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                ],
                'permissions' => ['financials' => $canViewFinancials],
                'kpis' => [
                    'total_orders' => $totalOrders,
                    'paid_orders' => $paidOrders,
                    'paid_revenue' => $paidRevenue === null ? null : $this->money($paidRevenue),
                    'average_order_value' => $canViewFinancials && $totalOrders > 0 ? $this->money((float) $paidRevenue / $totalOrders) : null,
                    'active_orders' => (int) ($statusRows[Order::STATUS_PENDING] ?? 0)
                        + (int) ($statusRows[Order::STATUS_CONFIRMED] ?? 0)
                        + (int) ($statusRows[Order::STATUS_PREPARING] ?? 0)
                        + (int) ($statusRows[Order::STATUS_READY] ?? 0)
                        + (int) ($statusRows[Order::STATUS_OUT_FOR_DELIVERY] ?? 0),
                    'cancelled_orders' => (int) ($statusRows[Order::STATUS_CANCELLED] ?? 0),
                    'currency' => 'GHS',
                    'currency_symbol' => 'GH₵',
                ],
                'sales_trend' => $salesTrend,
                'status_distribution' => $statusDistribution,
                'order_types' => $orderTypes,
                'payment_methods' => $paymentMethods,
                'top_items' => $topItems,
                'category_sales' => $categorySales,
                'low_stock' => $lowStock,
            ],
        ]);
    }

    private function money(mixed $amount): string
    {
        $value = (string) $amount;
        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $value, $parts)) return '0.00';
        return $parts[1].(ltrim($parts[2], '0') ?: '0').'.'.str_pad(substr($parts[3] ?? '', 0, 2), 2, '0');
    }
}

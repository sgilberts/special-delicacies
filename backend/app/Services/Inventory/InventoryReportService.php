<?php

namespace App\Services\Inventory;

use App\Models\StockBatch;
use App\Models\StockCountSession;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 (R1, owner approved) — operational inventory reports only.
 *
 * Every figure is a quantity read from the ledger or a derived balance. No stock
 * valuation, inventory asset value, accounting journal or financial statement is
 * produced here.
 */
class InventoryReportService
{
    private const BATCH_SORTS = [
        'batch_reference' => 'batch_reference',
        'received_at' => 'received_at',
        'expiry_date' => 'expiry_date',
        'remaining_quantity' => 'remaining_quantity',
    ];

    public function stockOnHand(array $filters = []): array
    {
        $query = $this->onHandQuery($filters);

        if (($filters['low_stock'] ?? null) === '1' || ($filters['low_stock'] ?? null) === true) {
            $query->havingRaw('SUM(stock_balances.quantity) <= minimum_quantity');
        }

        $page = $this->sortOnHand($query, $filters)->paginate($this->perPage($filters));

        return [
            'data' => collect($page->items())->map(fn ($row) => $this->presentOnHandRow($row))->all(),
            'meta' => $this->meta($page),
        ];
    }

    public function lowStock(array $filters = []): array
    {
        $query = $this->onHandQuery($filters)
            ->havingRaw('SUM(stock_balances.quantity) <= minimum_quantity');

        $rows = $this->sortOnHand($query, $filters)->paginate($this->perPage($filters));

        return [
            'data' => collect($rows->items())->map(fn ($row) => $this->presentOnHandRow($row))->all(),
            'meta' => $this->meta($rows),
        ];
    }

    public function movements(array $filters = []): array
    {
        $query = StockMovement::query()
            ->with(['item:id,sku,name', 'location:id,name', 'batch:id,batch_reference', 'unit:id,code', 'actor:id,name']);

        if (filled($filters['item_id'] ?? null)) {
            $query->where('stock_item_id', $filters['item_id']);
        }

        if (filled($filters['location_id'] ?? null)) {
            $query->where('stock_location_id', $filters['location_id']);
        }

        if (filled($filters['movement_type'] ?? null)) {
            $query->where('movement_type', $filters['movement_type']);
        }

        if (filled($filters['from'] ?? null)) {
            $query->where('occurred_at', '>=', $filters['from'].' 00:00:00');
        }

        if (filled($filters['to'] ?? null)) {
            $query->where('occurred_at', '<=', $filters['to'].' 23:59:59');
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.trim((string) $filters['search']).'%';
            $query->where(fn ($inner) => $inner
                ->where('reference', 'like', $term)
                ->orWhere('source_reference', 'like', $term)
                ->orWhereHas('item', fn ($item) => $item->where('sku', 'like', $term)->orWhere('name', 'like', $term)));
        }

        $page = $this->applySort($query, $filters, [
            'occurred_at' => 'occurred_at',
            'reference' => 'reference',
            'movement_type' => 'movement_type',
            'quantity' => 'quantity',
        ])->paginate($this->perPage($filters));

        return [
            'data' => collect($page->items())->map(fn (StockMovement $movement) => [
                'id' => $movement->id,
                'reference' => $movement->reference,
                'item' => $movement->item ? ['id' => $movement->item->id, 'sku' => $movement->item->sku, 'name' => $movement->item->name] : null,
                'location' => $movement->location?->name,
                'batch' => $movement->batch?->batch_reference,
                'movement_type' => $movement->movement_type,
                'movement_label' => StockMovement::LABELS[$movement->movement_type] ?? $movement->movement_type,
                'direction' => $movement->direction,
                'quantity' => (string) $movement->quantity,
                'base_quantity' => (string) $movement->base_quantity,
                'unit' => $movement->unit?->code,
                'source_reference' => $movement->source_reference,
                'reason' => $movement->reason,
                'actor' => $movement->actor?->name,
                'occurred_at' => $movement->occurred_at?->toIso8601String(),
            ])->all(),
            'meta' => $this->meta($page),
        ];
    }

    public function batches(array $filters = []): array
    {
        $query = StockBatch::query()->with(['item:id,sku,name', 'location:id,name']);

        if (filled($filters['item_id'] ?? null)) {
            $query->where('stock_item_id', $filters['item_id']);
        }

        if (filled($filters['location_id'] ?? null)) {
            $query->where('stock_location_id', $filters['location_id']);
        }

        $today = now()->toDateString();
        // "Expiring soon" is an operational filter, not an approved policy.
        $days = max(1, min((int) ($filters['expiring_days'] ?? 30), 365));

        $status = (string) ($filters['status'] ?? 'all');

        if ($status === 'expired') {
            $query->whereNotNull('expiry_date')->whereDate('expiry_date', '<', $today);
        } elseif ($status === 'expiring') {
            $query->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '>=', $today)
                ->whereDate('expiry_date', '<=', now()->addDays($days)->toDateString());
        }

        // The default order lists dated batches first, soonest expiry on top.
        if (! $this->isSortable($filters, self::BATCH_SORTS)) {
            $query->orderByRaw('expiry_date IS NULL');
        }

        $page = $this->applySort($query, $filters, self::BATCH_SORTS, ['expiry_date' => 'asc', 'id' => 'asc'])
            ->paginate($this->perPage($filters));

        return [
            'data' => collect($page->items())->map(function (StockBatch $batch) use ($today, $days) {
                $expiry = $batch->expiry_date?->toDateString();
                $expired = $expiry !== null && $expiry < $today;
                $expiring = $expiry !== null && ! $expired && $expiry <= now()->addDays($days)->toDateString();

                return [
                    'id' => $batch->id,
                    'batch_reference' => $batch->batch_reference,
                    'item' => $batch->item ? ['id' => $batch->item->id, 'sku' => $batch->item->sku, 'name' => $batch->item->name] : null,
                    'location' => $batch->location?->name,
                    'received_quantity' => (string) $batch->received_quantity,
                    'remaining_quantity' => (string) $batch->remaining_quantity,
                    'received_at' => $batch->received_at?->toDateString(),
                    'expiry_date' => $expiry,
                    'status' => $expired ? 'expired' : ($expiring ? 'expiring' : 'valid'),
                ];
            })->all(),
            'meta' => $this->meta($page),
            'expiring_days' => $days,
        ];
    }

    public function wastage(array $filters = []): array
    {
        $query = StockMovement::query()
            ->with(['item:id,sku,name', 'location:id,name', 'batch:id,batch_reference', 'unit:id,code', 'actor:id,name'])
            ->whereIn('movement_type', [StockMovement::TYPE_WASTAGE, StockMovement::TYPE_SPOILAGE]);

        if (filled($filters['from'] ?? null)) {
            $query->where('occurred_at', '>=', $filters['from'].' 00:00:00');
        }

        if (filled($filters['to'] ?? null)) {
            $query->where('occurred_at', '<=', $filters['to'].' 23:59:59');
        }

        if (filled($filters['location_id'] ?? null)) {
            $query->where('stock_location_id', $filters['location_id']);
        }

        // The totals describe every matching movement, not just the page shown.
        $totals = [];
        $sums = (clone $query)->toBase()
            ->leftJoin('stock_items', 'stock_items.id', '=', 'stock_movements.stock_item_id')
            ->groupBy('stock_items.sku')
            ->orderBy('stock_items.sku')
            ->selectRaw('stock_items.sku as sku, SUM(stock_movements.base_quantity) as total')
            ->get();
        foreach ($sums as $sum) {
            $totals[$sum->sku ?? 'unknown'] = Decimal::quantity($sum->total);
        }

        $page = $this->applySort($query, $filters, [
            'occurred_at' => 'occurred_at',
            'reference' => 'reference',
            'movement_type' => 'movement_type',
            'quantity' => 'quantity',
            'reason' => 'reason',
        ])->paginate($this->perPage($filters));

        return [
            'data' => collect($page->items())->map(fn (StockMovement $movement) => [
                'id' => $movement->id,
                'reference' => $movement->reference,
                'item' => $movement->item ? ['sku' => $movement->item->sku, 'name' => $movement->item->name] : null,
                'location' => $movement->location?->name,
                'batch' => $movement->batch?->batch_reference,
                'movement_type' => $movement->movement_type,
                'quantity' => (string) $movement->quantity,
                'unit' => $movement->unit?->code,
                'base_quantity' => (string) $movement->base_quantity,
                'reason' => $movement->reason,
                'actor' => $movement->actor?->name,
                'occurred_at' => $movement->occurred_at?->toIso8601String(),
            ])->all(),
            'totals_by_item' => $totals,
            'meta' => $this->meta($page),
        ];
    }

    public function stockCounts(array $filters = []): array
    {
        $query = StockCountSession::query()
            ->with(['location:id,name', 'creator:id,name', 'submitter:id,name', 'reviewer:id,name'])
            ->withCount('lines');

        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }

        if (filled($filters['location_id'] ?? null)) {
            $query->where('stock_location_id', $filters['location_id']);
        }

        $page = $this->applySort($query, $filters, [
            'reference' => 'reference',
            'status' => 'status',
            'lines_count' => 'lines_count',
            'snapshot_at' => 'snapshot_at',
        ])->paginate($this->perPage($filters));

        return [
            'data' => collect($page->items())->map(fn (StockCountSession $session) => [
                'id' => $session->id,
                'reference' => $session->reference,
                'location' => $session->location?->name,
                'status' => $session->status,
                'snapshot_at' => $session->snapshot_at?->toIso8601String(),
                'lines_count' => $session->lines_count,
                'counter' => $session->submitter?->name ?? $session->creator?->name,
                'reviewer' => $session->reviewer?->name,
                'reviewed_at' => $session->reviewed_at?->toIso8601String(),
                'review_notes' => $session->review_notes,
            ])->all(),
            'meta' => $this->meta($page),
        ];
    }

    private function onHandQuery(array $filters)
    {
        $query = DB::table('stock_balances')
            ->join('stock_items', 'stock_items.id', '=', 'stock_balances.stock_item_id')
            ->join('stock_categories', 'stock_categories.id', '=', 'stock_items.stock_category_id')
            ->join('stock_locations', 'stock_locations.id', '=', 'stock_balances.stock_location_id')
            ->join('stock_units', 'stock_units.id', '=', 'stock_items.base_unit_id')
            ->leftJoin('stock_item_location', function ($join): void {
                $join->on('stock_item_location.stock_item_id', '=', 'stock_items.id')
                    ->on('stock_item_location.stock_location_id', '=', 'stock_balances.stock_location_id');
            })
            ->select(
                'stock_items.id as item_id',
                'stock_items.sku',
                'stock_items.name as item_name',
                'stock_categories.name as category',
                'stock_locations.id as location_id',
                'stock_locations.name as location',
                'stock_units.code as unit',
                DB::raw('SUM(stock_balances.quantity) as quantity'),
                DB::raw('MAX(stock_balances.last_movement_at) as last_movement_at'),
                DB::raw('COALESCE(stock_item_location.minimum_stock_quantity, stock_items.minimum_stock_quantity) as minimum_quantity')
            )
            ->groupBy(
                'stock_items.id', 'stock_items.sku', 'stock_items.name', 'stock_categories.name',
                'stock_locations.id', 'stock_locations.name', 'stock_units.code',
                'stock_item_location.minimum_stock_quantity', 'stock_items.minimum_stock_quantity'
            );

        if (filled($filters['location_id'] ?? null)) {
            $query->where('stock_balances.stock_location_id', $filters['location_id']);
        }

        if (filled($filters['category_id'] ?? null)) {
            $query->where('stock_items.stock_category_id', $filters['category_id']);
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.trim((string) $filters['search']).'%';
            $query->where(fn ($inner) => $inner->where('stock_items.name', 'like', $term)->orWhere('stock_items.sku', 'like', $term));
        }

        return $query;
    }

    /** Rows are grouped by item and location, so both ids are needed to break ties. */
    private function sortOnHand($query, array $filters)
    {
        return $this->applySort($query, $filters, [
            'item' => 'stock_items.name',
            'category' => 'stock_categories.name',
            'location' => 'stock_locations.name',
            'quantity' => 'quantity',
            'minimum' => 'minimum_quantity',
            'last_movement_at' => 'last_movement_at',
        ], ['stock_items.name' => 'asc', 'stock_items.id' => 'asc', 'stock_locations.id' => 'asc'], ['stock_items.id', 'stock_locations.id']);
    }

    private function presentOnHandRow(object $row): array
    {
        $quantity = Decimal::quantity($row->quantity);
        $minimum = $row->minimum_quantity === null ? null : Decimal::quantity($row->minimum_quantity);

        return [
            'item_id' => (int) $row->item_id,
            'sku' => $row->sku,
            'item' => $row->item_name,
            'category' => $row->category,
            'location_id' => (int) $row->location_id,
            'location' => $row->location,
            'unit' => $row->unit,
            'quantity' => $quantity,
            'minimum' => $minimum,
            'low_stock' => $minimum !== null && Decimal::compare($quantity, $minimum) <= 0,
            'last_movement_at' => $row->last_movement_at,
        ];
    }

    /** @param  array<string, string>  $columns */
    private function isSortable(array $filters, array $columns): bool
    {
        $key = $filters['sort'] ?? null;

        return is_string($key) && isset($columns[$key]);
    }

    /**
     * Order a listing by one of the whitelisted columns. The request may only
     * name a key of `$columns`; anything else keeps the report's default order.
     * The primary key breaks ties so rows never move between pages.
     *
     * @param  array<string, string>  $columns  request sort key => database column or select alias
     * @param  array<string, string>  $default  column => direction
     * @param  array<int, string>  $tieBreakers
     */
    private function applySort($query, array $filters, array $columns, array $default = ['id' => 'desc'], array $tieBreakers = ['id'])
    {
        $key = $filters['sort'] ?? null;
        $column = $this->isSortable($filters, $columns) ? $columns[$key] : null;

        if ($column === null) {
            foreach ($default as $defaultColumn => $defaultDirection) {
                $query->orderBy($defaultColumn, $defaultDirection);
            }

            return $query;
        }

        $requested = $filters['direction'] ?? null;
        $direction = is_string($requested) && strtolower($requested) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($column, $direction);

        foreach ($tieBreakers as $tieBreaker) {
            $query->orderBy($tieBreaker, $direction);
        }

        return $query;
    }

    private function perPage(array $filters): int
    {
        return max(1, min((int) ($filters['per_page'] ?? 25), 200));
    }

    private function meta($page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }
}

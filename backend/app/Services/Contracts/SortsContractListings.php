<?php

namespace App\Services\Contracts;

use Illuminate\Database\Eloquent\Builder;

/** Phase 26 — whitelisted sorting for the contract, plan and occurrence registers. */
trait SortsContractListings
{
    /**
     * Order a register by one of the whitelisted columns. Returns false when the
     * request names no recognised key, so the caller keeps its own default order.
     * The primary key breaks ties so rows never move between pages.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $columns  request sort key => database column
     */
    private function applyRequestedSort(Builder $query, array $filters, array $columns): bool
    {
        $key = $filters['sort'] ?? null;
        $column = is_string($key) ? ($columns[$key] ?? null) : null;

        if ($column === null) {
            return false;
        }

        $requested = $filters['direction'] ?? null;
        $direction = is_string($requested) && strtolower($requested) === 'desc' ? 'desc' : 'asc';

        $query->orderBy($column, $direction)
            ->orderBy($query->getModel()->getQualifiedKeyName(), $direction);

        return true;
    }
}

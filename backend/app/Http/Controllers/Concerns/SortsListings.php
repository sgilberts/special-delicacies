<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;

/**
 * Server-side sorting for paginated admin listings.
 *
 * A request may only name one of the columns the endpoint offers: the whitelist
 * is the map passed in, so an arbitrary SQL column can never reach the query.
 * An unknown key falls back to the endpoint's own default order, and the
 * direction is validated to `asc` or `desc`.
 */
trait SortsListings
{
    /** The page sizes every admin table offers; matches PAGE_SIZE_OPTIONS in the frontend. */
    public const PAGE_SIZES = [5, 10, 20, 25, 50, 100];

    /**
     * The direction only applies to a recognised sort key; otherwise the
     * endpoint keeps its own default order. The primary key breaks ties, because
     * rows that share a status or a date would otherwise move between pages.
     *
     * @param  array<string, string>  $columns  request sort key => database column
     */
    protected function applySort(Builder $query, Request $request, array $columns, string $defaultColumn, string $defaultDirection = 'desc'): void
    {
        $key = $request->query('sort');
        $column = is_string($key) ? ($columns[$key] ?? null) : null;
        $requested = $request->query('direction');
        $direction = $column !== null && is_string($requested) && in_array(strtolower($requested), ['asc', 'desc'], true)
            ? strtolower($requested)
            : ($column !== null ? 'asc' : $defaultDirection);

        $query->orderBy($column ?? $defaultColumn, $direction);

        if ($query instanceof EloquentBuilder) {
            $query->orderBy($query->getModel()->getQualifiedKeyName(), $direction);
        }
    }

    /** A bounded page size: an absent value uses the default, anything else stays within 1–100. */
    protected function listingPageSize(Request $request, int $default = 10): int
    {
        return max(1, min($request->integer('per_page', $default), 100));
    }
}

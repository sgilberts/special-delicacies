<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Contracts\Database\Query\Builder;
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
    /**
     * @param  array<string, string>  $columns  request sort key => database column
     */
    protected function applySort(Builder $query, Request $request, array $columns, string $defaultColumn, string $defaultDirection = 'desc'): void
    {
        $direction = $this->validatedSortDirection($request, array_keys($columns));
        $column = $columns[$this->validatedSortKey($request, array_keys($columns))] ?? $defaultColumn;

        $query->orderBy($column, $direction ?? $defaultDirection);
    }

    /** @param array<int, string> $allowed */
    private function validatedSortKey(Request $request, array $allowed): string
    {
        $key = (string) $request->query('sort', '');

        return in_array($key, $allowed, true) ? $key : '';
    }

    /** @param array<int, string> $allowed */
    private function validatedSortDirection(Request $request, array $allowed): ?string
    {
        $direction = strtolower((string) $request->query('direction', ''));

        return in_array($direction, ['asc', 'desc'], true) ? $direction : null;
    }
}

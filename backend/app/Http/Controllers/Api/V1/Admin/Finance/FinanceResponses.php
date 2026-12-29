<?php

namespace App\Http\Controllers\Api\V1\Admin\Finance;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 25 — shared paginated response shape for the financial management
 * endpoints. It matches the shape the existing administrative screens already
 * consume (`{ success, data, meta }`).
 */
trait FinanceResponses
{
    /** @param array<string, mixed> $extra */
    protected function paginated(LengthAwarePaginator $page, array $extra = []): JsonResponse
    {
        return response()->json([
            'success' => true,
        ] + $extra + [
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * The whitelisted sort a list request asked for, or null to keep the
     * endpoint's own default order. Only an expression from `$columns` can reach
     * the query, and the direction is always `asc` or `desc`.
     *
     * @param  array<string, string>  $columns  request sort key => SQL expression
     * @return array{column: string, direction: string}|null
     */
    protected function requestedSort(Request $request, array $columns): ?array
    {
        $key = $request->query('sort');
        $column = is_string($key) ? ($columns[$key] ?? null) : null;
        if ($column === null) {
            return null;
        }

        $direction = $request->query('direction');

        return ['column' => $column, 'direction' => is_string($direction) && strtolower($direction) === 'desc' ? 'desc' : 'asc'];
    }

    /** @param array<string, mixed> $data */
    protected function ok(array $data = []): JsonResponse
    {
        return response()->json(['success' => true] + $data);
    }

    /** Neutralise spreadsheet formula injection in exported text cells. */
    protected function csvSafe(mixed $value): string
    {
        $text = (string) ($value ?? '');

        return $text !== '' && str_contains('=+-@', $text[0]) ? "'".$text : $text;
    }
}

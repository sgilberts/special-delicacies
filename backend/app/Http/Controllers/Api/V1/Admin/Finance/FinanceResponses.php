<?php

namespace App\Http\Controllers\Api\V1\Admin\Finance;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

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

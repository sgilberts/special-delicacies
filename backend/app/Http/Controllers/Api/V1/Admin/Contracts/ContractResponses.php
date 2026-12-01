<?php

namespace App\Http\Controllers\Api\V1\Admin\Contracts;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/** Phase 26 — shared response shape for the contract and recurring-service endpoints. */
trait ContractResponses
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
}

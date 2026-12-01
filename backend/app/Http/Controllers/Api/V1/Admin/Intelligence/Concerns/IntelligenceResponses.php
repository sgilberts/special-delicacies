<?php

namespace App\Http\Controllers\Api\V1\Admin\Intelligence\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 27 — shared response helpers for the intelligence endpoints.
 */
trait IntelligenceResponses
{
    protected function ok(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data]);
    }

    /** @return array<string, mixed> */
    protected function forecastInput(Request $request): array
    {
        return $request->validate([
            'horizon_days' => ['nullable', 'integer', 'min:1', 'max:56'],
            'location_id' => ['nullable', 'integer', 'min:1', 'exists:stock_locations,id'],
        ]);
    }

    /** @return array<string, mixed> */
    protected function periodInput(Request $request, array $extra = []): array
    {
        return $request->validate(array_merge([
            'preset' => ['nullable', 'in:today,this_week,this_month,this_quarter,custom'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'horizon_days' => ['nullable', 'integer', 'min:1', 'max:56'],
        ], $extra));
    }

    /**
     * @param  list<string>  $headings
     * @param  iterable<array<int, string>>  $rows
     */
    protected function csv(string $filename, array $headings, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headings, $rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headings);

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($value): string => $this->csvSafe((string) $value), $row));
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    protected function csvSafe(string $value): string
    {
        if (preg_match('/^-?\d+(\.\d+)?$/', $value) === 1) {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}

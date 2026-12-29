<?php

namespace App\Services\Reporting;

/**
 * Phase 19 — shared reporting helpers.
 *
 * Report services aggregate in SQL, paginate on the server and expose the same
 * filtered query to the CSV export so a download can never disagree with the
 * screen.
 */
abstract class BaseReportService
{
    /**
     * Apply the requested on-screen sort, or keep the report's own order when the
     * key is not one the report offers. Only a value of `$columns` can reach the
     * query. The CSV export never calls this, so its order does not change.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $columns  request sort key => column or select alias
     */
    protected function sorted(mixed $query, array $filters, array $columns, string $primaryKey): mixed
    {
        $column = $columns[$filters['sort'] ?? ''] ?? null;
        if ($column === null) {
            return $query;
        }

        $direction = strtolower((string) ($filters['direction'] ?? '')) === 'desc' ? 'desc' : 'asc';

        return $query->reorder()->orderByRaw($column.' '.$direction)->orderBy($primaryKey, $direction);
    }

    /**
     * @return array{rows: list<array<string, mixed>>, pagination: array<string, int>}
     */
    protected function paginated(mixed $query, int $page, int $perPage): array
    {
        $paginator = $query->paginate($perPage, ['*'], 'page', max(1, $page));

        return [
            'rows' => array_map(
                fn ($row): array => (array) $row,
                $paginator->items(),
            ),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => max(1, $paginator->lastPage()),
            ],
        ];
    }

    /** Two-decimal money string, matching the existing financial precision. */
    protected function money(mixed $amount): string
    {
        $value = (string) $amount;
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $value, $parts) !== 1) {
            return '0.00';
        }

        $fraction = str_pad(substr($parts[3] ?? '', 0, 2), 2, '0');

        return $parts[1].(ltrim($parts[2], '0') ?: '0').'.'.$fraction;
    }

    /** @param array<string, mixed> $row */
    protected function moneyRow(array $row, string $amountKey, string $currencyKey = 'currency'): array
    {
        $row[$amountKey] = $this->money($row[$amountKey] ?? 0);
        $row[$currencyKey] = $row[$currencyKey] ?? 'GHS';

        return $row;
    }

    protected function likeSearch(?string $search): ?string
    {
        $search = trim((string) $search);

        return $search === '' ? null : '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
    }
}

<?php

namespace App\Services\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Phase 26 — sequential human-readable references (CTR-0001, RSP-0001, OCC-0001). */
class ReferenceSequence
{
    /** @param  class-string<Model>  $model */
    public static function next(string $model, string $column, string $prefix, int $pad = 4): string
    {
        return DB::transaction(function () use ($model, $column, $prefix, $pad): string {
            $numbers = $model::query()
                ->where($column, 'like', $prefix.'%')
                ->pluck($column)
                ->map(fn (string $reference): int => (int) substr($reference, strlen($prefix)))
                ->filter(fn (int $number): bool => $number > 0);

            return $prefix.str_pad((string) (($numbers->max() ?? 0) + 1), $pad, '0', STR_PAD_LEFT);
        });
    }
}

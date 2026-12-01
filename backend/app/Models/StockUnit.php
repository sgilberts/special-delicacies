<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 21 — a unit of measure.
 *
 * `factor_to_base` is the size of the unit in its dimension's base unit (g, ml,
 * piece). Package units leave it null because their size is item-specific (S3).
 */
#[Fillable(['code', 'name', 'dimension', 'factor_to_base', 'is_active'])]
class StockUnit extends Model
{
    public const DIMENSION_MASS = 'mass';
    public const DIMENSION_VOLUME = 'volume';
    public const DIMENSION_COUNT = 'count';
    public const DIMENSION_PACKAGE = 'package';

    public const DIMENSIONS = [
        self::DIMENSION_MASS,
        self::DIMENSION_VOLUME,
        self::DIMENSION_COUNT,
        self::DIMENSION_PACKAGE,
    ];

    protected function casts(): array
    {
        return [
            'factor_to_base' => 'decimal:6',
            'is_active' => 'boolean',
        ];
    }

    public function conversionsFrom(): HasMany
    {
        return $this->hasMany(StockUnitConversion::class, 'from_unit_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockItem::class, 'base_unit_id');
    }
}

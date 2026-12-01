<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 22 — an immutable estimated ingredient cost (R8/R10/R16).
 *
 * This is an operational estimate, never a stock valuation or an accounting
 * figure, and it never writes a menu price.
 */
#[Fillable([
    'recipe_version_id',
    'reason',
    'currency',
    'status',
    'batch_cost',
    'portion_count',
    'cost_per_portion',
    'menu_price',
    'margin_amount',
    'margin_percentage',
    'food_cost_percentage',
    'lines',
    'missing_items',
    'created_by',
])]
class RecipeCostSnapshot extends Model
{
    public const REASON_APPROVAL = 'approval';
    public const REASON_RECALCULATION = 'recalculation';

    public const STATUS_COMPLETE = 'complete';
    public const STATUS_INCOMPLETE = 'incomplete';

    protected function casts(): array
    {
        return [
            'batch_cost' => 'decimal:2',
            'portion_count' => 'integer',
            'cost_per_portion' => 'decimal:2',
            'menu_price' => 'decimal:2',
            'margin_amount' => 'decimal:2',
            'margin_percentage' => 'decimal:2',
            'food_cost_percentage' => 'decimal:2',
            'lines' => 'array',
            'missing_items' => 'array',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'recipe_version_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

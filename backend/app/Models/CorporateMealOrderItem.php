<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 13 — an immutable price/quantity snapshot for one menu item on one
 * service date. The recipient columns are optional: an employee never needs a
 * customer account to receive a meal.
 */
#[Fillable([
    'corporate_meal_order_day_id', 'weekly_menu_item_id', 'menu_item_id', 'item_name', 'unit_price',
    'quantity', 'line_total', 'recipient_name', 'recipient_phone', 'notes', 'position',
])]
class CorporateMealOrderItem extends Model
{
    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'quantity' => 'integer',
        ];
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(CorporateMealOrderDay::class, 'corporate_meal_order_day_id');
    }

    public function weeklyMenuItem(): BelongsTo
    {
        return $this->belongsTo(WeeklyMenuItem::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A classification of a customer account (C1: several per customer, and
 * `individual` is stored explicitly rather than implied).
 */
#[Fillable(['slug', 'name', 'description', 'is_active', 'sort_order'])]
class CustomerCategory extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(CustomerCategoryAssignment::class);
    }
}

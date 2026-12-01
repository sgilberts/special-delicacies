<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 25 — an owner-defined income or expense category.
 *
 * Categories classify financial activity for reporting. They are never linked
 * to historical transactions automatically and are never hard deleted: a
 * category that has been used is deactivated so its classification history is
 * preserved.
 */
#[Fillable([
    'category_type',
    'code',
    'name',
    'description',
    'is_active',
    'is_system',
    'created_by',
    'updated_by',
])]
class FinancialCategory extends Model
{
    public const TYPE_INCOME = 'income';
    public const TYPE_EXPENSE = 'expense';

    public const TYPES = [self::TYPE_INCOME, self::TYPE_EXPENSE];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_system' => 'boolean',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(FinancialCategoryEvent::class)->orderBy('created_at')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

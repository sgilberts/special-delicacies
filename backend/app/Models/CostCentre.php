<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 25 — a configurable cost centre.
 *
 * Phase 25 seeds none of these: the business structure is the owner's decision
 * (D25-12). A cost centre is never hard deleted, so any future attribution
 * history stays readable.
 */
#[Fillable([
    'code',
    'name',
    'description',
    'is_active',
    'created_by',
    'updated_by',
])]
class CostCentre extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(CostCentreEvent::class)->orderBy('created_at')->orderBy('id');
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

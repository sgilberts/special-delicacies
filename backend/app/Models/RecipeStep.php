<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 22 — one ordered preparation step of a recipe version. */
#[Fillable(['recipe_version_id', 'step_number', 'instruction'])]
class RecipeStep extends Model
{
    protected function casts(): array
    {
        return ['step_number' => 'integer'];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'recipe_version_id');
    }
}

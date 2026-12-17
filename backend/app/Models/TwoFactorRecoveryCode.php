<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['two_factor_setting_id', 'code_hash', 'used_at'])]
class TwoFactorRecoveryCode extends Model
{
    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }

    public function setting(): BelongsTo
    {
        return $this->belongsTo(TwoFactorSetting::class, 'two_factor_setting_id');
    }
}

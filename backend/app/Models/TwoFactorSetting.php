<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['authenticatable_type', 'authenticatable_id', 'secret', 'confirmed_at', 'last_used_at', 'last_used_counter'])]
#[Hidden(['secret'])]
class TwoFactorSetting extends Model
{
    protected function casts(): array
    {
        return [
            // The authenticator secret is never stored or serialised in plaintext.
            'secret' => 'encrypted',
            'confirmed_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function account(): MorphTo
    {
        return $this->morphTo('authenticatable');
    }

    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(TwoFactorRecoveryCode::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }
}

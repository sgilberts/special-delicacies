<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['authenticatable_type', 'authenticatable_id', 'selector', 'token_hash', 'label', 'user_agent', 'ip_address', 'last_used_at', 'expires_at'])]
#[Hidden(['token_hash'])]
class TwoFactorTrustedDevice extends Model
{
    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function isUsable(): bool
    {
        return $this->expires_at->isFuture();
    }
}

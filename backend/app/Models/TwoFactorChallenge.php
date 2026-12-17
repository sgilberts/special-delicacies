<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['public_id', 'token_hash', 'authenticatable_type', 'authenticatable_id', 'purpose', 'failed_attempts', 'expires_at', 'consumed_at', 'ip_address', 'user_agent'])]
#[Hidden(['token_hash'])]
class TwoFactorChallenge extends Model
{
    public const PURPOSE_LOGIN = 'login';

    public const PURPOSE_ENROLLMENT = 'enrollment';

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'consumed_at' => 'datetime'];
    }

    public function account(): MorphTo
    {
        return $this->morphTo('authenticatable');
    }

    public function isUsable(): bool
    {
        return $this->consumed_at === null
            && $this->expires_at->isFuture()
            && (int) $this->failed_attempts < (int) config('two-factor.max_attempts', 5);
    }
}

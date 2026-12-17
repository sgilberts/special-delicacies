<?php

namespace App\Models\Concerns;

use App\Models\TwoFactorSetting;
use Illuminate\Database\Eloquent\Relations\MorphOne;

trait HasTwoFactorAuthentication
{
    public function twoFactorSetting(): MorphOne
    {
        return $this->morphOne(TwoFactorSetting::class, 'authenticatable');
    }

    /** Only a confirmed enrollment counts as active protection. */
    public function hasEnabledTwoFactor(): bool
    {
        return $this->twoFactorSetting()->whereNotNull('confirmed_at')->exists();
    }

    /** Staff accounts must always complete a second factor; customers opt in. */
    public function twoFactorRequired(): bool
    {
        return $this instanceof \App\Models\User || $this->hasEnabledTwoFactor();
    }
}

<?php

namespace App\Models;

use App\Services\MailBranding;
use App\Services\RestaurantBranding;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Throwable;

#[Fillable(['key', 'value', 'group'])]
class RestaurantSetting extends Model
{
    use HasFactory;

    /**
     * Setting keys that hold a provider credential. They are encrypted at rest
     * and never returned to the browser in cleartext.
     */
    public const SECRET_KEYS = [
        'smtp_password',
        'arkesel_api_key',
        'hubtel_client_id',
        'hubtel_client_secret',
    ];

    /** Branding is memoised per request; any saved or removed setting makes that copy stale. */
    protected static function booted(): void
    {
        $forgetBranding = static function (): void {
            app()->forgetInstance(MailBranding::class);
            app()->forgetInstance(RestaurantBranding::class);
        };

        static::saved($forgetBranding);
        static::deleted($forgetBranding);
    }

    public static function isSecret(string $key): bool
    {
        return in_array($key, self::SECRET_KEYS, true);
    }

    /**
     * Get a setting value by key. Secret values are decrypted transparently.
     */
    public static function getValue(string $key, ?string $default = null): ?string
    {
        $setting = static::where('key', $key)->first();
        if (! $setting) {
            return $default;
        }

        return self::isSecret($key) ? self::decrypt($setting->value) : $setting->value;
    }

    /**
     * Set a setting value by key. Secret values are encrypted before storage.
     */
    public static function setValue(string $key, ?string $value, string $group = 'general'): self
    {
        $stored = self::isSecret($key) && $value !== null && $value !== ''
            ? Crypt::encryptString($value)
            : $value;

        return static::updateOrCreate(
            ['key' => $key],
            ['value' => $stored, 'group' => $group]
        );
    }

    private static function decrypt(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            // A value written before encryption was introduced stays readable.
            return $value;
        }
    }

    /**
     * Scope settings by group.
     */
    public function scopeGroup(Builder $query, string $group): Builder
    {
        return $query->where('group', $group);
    }
}

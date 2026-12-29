<?php

namespace App\Services;

use App\Models\RestaurantSetting;
use Throwable;

/**
 * The single authoritative source of the restaurant's own identity.
 *
 * Every outbound message (e-mail, SMS, test deliveries) and the public branding
 * broadcast read the name here, so the value an administrator saves in
 * Restaurant Settings is the one customers see — no template, mailable, SMS
 * body or sender name keeps its own copy.
 *
 * `DEFAULT_NAME` is only a fallback for the two cases where the database cannot
 * answer: the settings table does not exist yet (first install, before
 * migrations) and an administrator saved an empty name. It is never written to
 * the database and never overrides a stored value.
 */
class RestaurantBranding
{
    public const DEFAULT_NAME = 'Special Delicacies';

    public const SETTING_KEY = 'restaurant_name';

    private ?string $name = null;

    /** The configured name, falling back only when the database has none. */
    public function name(): string
    {
        if ($this->name !== null) {
            return $this->name;
        }

        try {
            $stored = trim((string) RestaurantSetting::getValue(self::SETTING_KEY));
        } catch (Throwable) {
            // Settings are unavailable before the table exists.
            return self::DEFAULT_NAME;
        }

        return $this->name = $stored !== '' ? $stored : self::DEFAULT_NAME;
    }

    /**
     * Tell every open browser that the branding changed. Clients then re-read
     * `/content` through their normal path, so nothing but the fingerprint and
     * the new name travels over the wire.
     */
    public function announce(string $version = ''): void
    {
        try {
            event(new \App\Events\RestaurantBrandingUpdated($this->name(), $version));
        } catch (Throwable) {
            // A broadcast outage must never fail the save that triggered it.
        }
    }
}

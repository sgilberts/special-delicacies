<?php

namespace App\Services;

use App\Models\RestaurantSetting;

/**
 * The single source of restaurant branding for outbound e-mail.
 *
 * It reads the same RestaurantSetting rows the public website, the customer
 * portal and the staff workspaces read, so a logo or brand colour replaced in
 * Restaurant Settings is used by the next e-mail without a redeploy. The logo
 * is resolved to an absolute public URL because an e-mail client has no page
 * origin to resolve a relative path against.
 */
class MailBranding
{
    public const DEFAULT_ACCENT = '#BD7048';

    /**
     * The restaurant's own brand mark, shipped with the application and served
     * from the public directory. It is used whenever no logo has been uploaded,
     * so a customer e-mail is never left without the restaurant's branding.
     */
    public const DEFAULT_LOGO_PATH = 'branding/special-delicacies-mark.png';

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    public function __construct(private readonly RestaurantBranding $branding) {}

    /** @return array<string, mixed> */
    public function data(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $uploadedLogo = $this->absoluteAssetUrl(RestaurantSetting::getValue('restaurant_logo'));

        return $this->data = [
            // The name always comes from the one branding service, so an e-mail
            // subject and the website header can never disagree.
            'name' => $this->branding->name(),
            'logo_url' => $uploadedLogo ?? $this->absoluteAssetUrl(self::DEFAULT_LOGO_PATH),
            // The default mark is an icon, so the layout prints the restaurant
            // name beside it; an uploaded logo is assumed to carry its wordmark.
            'logo_shows_name' => $uploadedLogo === null,
            'favicon_url' => $this->absoluteAssetUrl(RestaurantSetting::getValue('favicon_url')),
            'accent' => $this->accent(RestaurantSetting::getValue('theme_accent_color')),
            'on_accent' => '#1F1916',
            'phone' => RestaurantSetting::getValue('restaurant_phone'),
            'email' => RestaurantSetting::getValue('restaurant_email'),
            'address' => RestaurantSetting::getValue('restaurant_address'),
            'city' => RestaurantSetting::getValue('restaurant_city'),
            'website' => rtrim((string) config('app.frontend_url', config('app.url')), '/'),
        ];
    }

    /** Accept only a plain 3- or 6-digit hex colour; anything else uses the shipped brand. */
    public function accent(?string $value): string
    {
        $value = trim((string) $value);

        if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', $value) !== 1) {
            return self::DEFAULT_ACCENT;
        }

        return '#'.strtolower(ltrim($value, '#'));
    }

    /**
     * Turn a stored asset path into the absolute URL an e-mail client can load.
     *
     * Uploaded files live on the API host, so a stored absolute URL that points
     * at a stale host is rebuilt from APP_URL. Data URLs cannot load in most
     * mail clients and are dropped.
     */
    public function absoluteAssetUrl(?string $path): ?string
    {
        $path = trim((string) $path);

        if ($path === '' || preg_match('#^data:#i', $path) === 1) {
            return null;
        }

        $appUrl = rtrim((string) config('app.url'), '/');

        if (preg_match('#^https?://#i', $path) === 1) {
            $parsed = parse_url($path);
            $pathname = (string) ($parsed['path'] ?? '');

            return str_starts_with($pathname, '/storage/') ? $appUrl.$pathname : $path;
        }

        return $appUrl.'/'.ltrim($path, '/');
    }
}

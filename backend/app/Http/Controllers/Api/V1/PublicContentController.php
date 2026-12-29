<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\RestaurantBranding;
use App\Http\Controllers\Controller;
use App\Models\RestaurantSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class PublicContentController extends Controller
{
    /** Return public-facing restaurant content and published gallery images. */
    public function index(): JsonResponse
    {
        $settings = RestaurantSetting::query()->pluck('value', 'key')->all();
        $decoded = json_decode((string) ($settings['gallery_items'] ?? '[]'), true);
        $sourceItems = is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
        $galleryItems = [];

        foreach ($sourceItems as $position => $item) {
            if (! filter_var($item['is_published'] ?? true, FILTER_VALIDATE_BOOLEAN)) continue;
            $imageUrl = $this->publicImageUrl((string) ($item['image_url'] ?? ''));
            if (! $imageUrl) continue;
            $item['image_url'] = $imageUrl;
            $item['display_order'] = (int) ($item['display_order'] ?? $position);
            $item['is_published'] = true;
            $galleryItems[] = $item;
        }

        usort($galleryItems, fn (array $a, array $b) =>
            [$a['display_order'], (int) ($a['id'] ?? 0)] <=> [$b['display_order'], (int) ($b['id'] ?? 0)]
        );
        $heroItems = array_values(array_filter($galleryItems, fn (array $item) =>
            filter_var($item['show_in_hero'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && filter_var($item['hero_active'] ?? true, FILTER_VALIDATE_BOOLEAN)
        ));
        usort($heroItems, fn (array $a, array $b) =>
            [(int) ($a['hero_sort_order'] ?? $a['display_order']), (int) ($a['id'] ?? 0)]
            <=> [(int) ($b['hero_sort_order'] ?? $b['display_order']), (int) ($b['id'] ?? 0)]
        );

        $restaurantName = app(RestaurantBranding::class)->name();

        $publicData = [
            'restaurant_name' => $restaurantName,
            'restaurant_phone' => $settings['restaurant_phone'] ?? '+233 30 123 4567',
            'restaurant_email' => $settings['restaurant_email'] ?? 'contact@special-delicacies.local',
            'restaurant_address' => $settings['restaurant_address'] ?? '100 Gourmet Boulevard, Culinary Quarter',
            'currency' => $settings['currency'] ?? 'GHS',
            'currency_symbol' => $settings['currency_symbol'] ?? 'GH₵',
            'operating_hours' => $settings['operating_hours'] ?? '11:00 - 22:00',
            'opening_hours_days' => $settings['opening_hours_days'] ?? 'Monday - Sunday: 11:00 AM - 10:00 PM',
            'dine_in_enabled' => filter_var($settings['dine_in_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'delivery_enabled' => filter_var($settings['delivery_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'restaurant_logo' => $settings['restaurant_logo'] ?? null,
            'favicon_url' => $settings['favicon_url'] ?? null,
            'hero_title' => $settings['hero_title'] ?? $restaurantName,
            'hero_subtitle' => $settings['hero_subtitle'] ?? 'Fine Dining & Takeaway Experience',
            'hero_announcement' => $settings['hero_announcement'] ?? 'Authentic culinary craftsmanship, served daily',
            'about_story' => $settings['about_story'] ?? $restaurantName.' was founded with a singular conviction: that exceptional food brings communities together. What began as a humble dream has grown into a destination where guests can delight in authentic, thoughtfully prepared meals made from the freshest ingredients.',
            'about_mission' => $settings['about_mission'] ?? 'Quality Food, Community First, Excellence Always',
            'social_facebook' => $settings['social_facebook'] ?? null,
            'social_instagram' => $settings['social_instagram'] ?? null,
            'social_tiktok' => $settings['social_tiktok'] ?? null,
            'social_x' => $settings['social_x'] ?? null,
            'footer_description' => $settings['footer_description'] ?? null,
            'footer_copyright' => $settings['footer_copyright'] ?? null,
            'catering_intro' => $settings['catering_intro'] ?? null,
            'reservations_intro' => $settings['reservations_intro'] ?? null,
            'location_description' => $settings['location_description'] ?? null,
            'location_map_url' => $settings['location_map_url'] ?? null,
            'location_latitude' => $settings['location_latitude'] ?? null,
            'location_longitude' => $settings['location_longitude'] ?? null,
            'location_directions_url' => $settings['location_directions_url'] ?? null,
            // Brand defaults an administrator controls. The public website and
            // every authenticated surface read them from this one payload, so a
            // saved change reaches visitors without a second theme system.
            'theme_accent' => $this->accent((string) ($settings['theme_accent_color'] ?? '')),
            'theme_color_mode' => $this->colorMode((string) ($settings['theme_color_mode'] ?? '')),
            'theme_gradient' => $this->gradient((string) ($settings['theme_gradient_colors'] ?? '')),
            'page_loader_enabled' => filter_var($settings['page_loader_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'restaurant_city' => $settings['restaurant_city'] ?? null,
            'restaurant_country' => $settings['restaurant_country'] ?? null,
            'gallery_items' => $galleryItems,
            'hero_items' => $heroItems,
        ];

        // A stable fingerprint of the configured brand. The browser caches the
        // last-known branding and uses this value to validate it and to version
        // the logo / favicon URLs, so a replaced logo is never served stale.
        $publicData['branding_version'] = substr(hash('sha256', implode('|', [
            (string) ($publicData['restaurant_logo'] ?? ''),
            (string) ($publicData['favicon_url'] ?? ''),
            (string) ($publicData['restaurant_name'] ?? ''),
            (string) ($publicData['theme_accent'] ?? ''),
        ])), 0, 16);

        $etag = '"'.hash('sha256', json_encode($publicData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)).'"';
        $response = response()->json(['success' => true, 'data' => $publicData])
            ->setEtag($etag)
            ->header('Cache-Control', 'public, max-age=0, must-revalidate');
        $response->isNotModified(request());

        return $response;
    }

    /** Accept only a plain 3- or 6-digit hex colour; anything else falls back to the shipped brand. */
    private function accent(string $value): ?string
    {
        $value = trim($value);

        if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', $value) !== 1) {
            return null;
        }

        return '#'.strtolower(ltrim($value, '#'));
    }

    /** `solid` or `gradient`; anything else leaves the shipped default in place. */
    private function colorMode(string $value): ?string
    {
        $value = strtolower(trim($value));

        return in_array($value, ['solid', 'gradient'], true) ? $value : null;
    }

    /** @return list<string> the administrator's gradient stops, in order */
    private function gradient(string $value): array
    {
        $colors = [];
        foreach (explode(',', $value) as $candidate) {
            $color = $this->accent($candidate);
            if ($color !== null) {
                $colors[] = $color;
            }
        }

        return count($colors) >= 2 ? $colors : [];
    }

    private function publicImageUrl(string $imageUrl): ?string
    {
        $path = parse_url($imageUrl, PHP_URL_PATH) ?: $imageUrl;
        $path = ltrim($path, '/');
        if (str_starts_with($path, 'storage/')) $path = substr($path, strlen('storage/'));
        if (! str_starts_with($path, 'gallery/') || str_contains($path, '..')) return null;
        if (! Storage::disk('public')->exists($path)) return null;

        return Storage::disk('public')->url($path);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\RestaurantSetting;
use App\Services\AuditService;
use App\Services\RestaurantBranding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AdminWebsiteContentController extends Controller
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Get website content settings.
     */
    public function index(): JsonResponse
    {
        $settings = RestaurantSetting::where('group', 'content')
            ->orWhereIn('key', [
                'restaurant_name', 'restaurant_phone', 'restaurant_email', 'restaurant_address',
                'operating_hours', 'restaurant_logo', 'social_facebook', 'social_instagram',
                'social_tiktok', 'social_x',
            ])
            ->pluck('value', 'key')
            ->all();

        $galleryItems = [];
        if (! empty($settings['gallery_items'])) {
            $decoded = json_decode($settings['gallery_items'], true);
            if (is_array($decoded)) {
                $galleryItems = $decoded;
            }
        }

        return response()->json([
            'success' => true,
            'data'    => [
                'hero_title'         => $settings['hero_title'] ?? app(RestaurantBranding::class)->name(),
                'hero_subtitle'      => $settings['hero_subtitle'] ?? 'Fine Dining & Takeaway Experience',
                'hero_announcement'  => $settings['hero_announcement'] ?? 'Authentic culinary craftsmanship, served daily',
                'about_story'        => $settings['about_story'] ?? '',
                'about_mission'      => $settings['about_mission'] ?? '',
                'opening_hours_days' => $settings['opening_hours_days'] ?? 'Monday - Sunday: 11:00 AM - 10:00 PM',
                'restaurant_name'    => app(RestaurantBranding::class)->name(),
                'restaurant_phone'   => $settings['restaurant_phone'] ?? '',
                'restaurant_email'   => $settings['restaurant_email'] ?? '',
                'restaurant_address' => $settings['restaurant_address'] ?? '',
                'restaurant_logo'    => $settings['restaurant_logo'] ?? null,
                'favicon_url'        => RestaurantSetting::getValue('favicon_url'),
                'social_facebook'    => $settings['social_facebook'] ?? null,
                'social_instagram'   => $settings['social_instagram'] ?? null,
                'social_tiktok'      => $settings['social_tiktok'] ?? null,
                'social_x'           => $settings['social_x'] ?? null,
                'footer_description' => $settings['footer_description'] ?? null,
                'footer_copyright'   => $settings['footer_copyright'] ?? null,
                'catering_intro'     => $settings['catering_intro'] ?? null,
                'reservations_intro' => $settings['reservations_intro'] ?? null,
                'location_description' => $settings['location_description'] ?? null,
                'location_map_url'   => $settings['location_map_url'] ?? null,
                'location_latitude'  => $settings['location_latitude'] ?? null,
                'location_longitude' => $settings['location_longitude'] ?? null,
                'location_directions_url' => $settings['location_directions_url'] ?? null,
                'gallery_items'      => $galleryItems,
            ],
        ]);
    }

    /**
     * Update website content settings.
     */
    public function update(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        $validated = $request->validate([
            'hero_title'         => ['required', 'string', 'max:255'],
            'hero_subtitle'      => ['required', 'string', 'max:255'],
            'hero_announcement'  => ['nullable', 'string', 'max:500'],
            'about_story'        => ['nullable', 'string', 'max:5000'],
            'about_mission'      => ['nullable', 'string', 'max:5000'],
            'opening_hours_days' => ['nullable', 'string', 'max:255'],
            'restaurant_name'    => ['nullable', 'string', 'max:150'],
            'restaurant_phone'   => ['nullable', 'string', 'max:50'],
            'restaurant_email'   => ['nullable', 'email', 'max:255'],
            'restaurant_address' => ['nullable', 'string', 'max:500'],
            'social_facebook'    => ['nullable', 'url', 'max:255'],
            'social_instagram'   => ['nullable', 'url', 'max:255'],
            'social_tiktok'      => ['nullable', 'url', 'max:255'],
            'social_x'           => ['nullable', 'url', 'max:255'],
            'footer_description' => ['nullable', 'string', 'max:600'],
            'footer_copyright'   => ['nullable', 'string', 'max:200'],
            'catering_intro'     => ['nullable', 'string', 'max:2000'],
            'reservations_intro' => ['nullable', 'string', 'max:2000'],
            'location_description' => ['nullable', 'string', 'max:600'],
            'location_map_url'   => ['nullable', 'url', 'max:1000'],
            'location_latitude'  => ['nullable', 'numeric', 'between:-90,90'],
            'location_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'location_directions_url' => ['nullable', 'url', 'max:1000'],
            'gallery_items'      => ['nullable', 'array'],
            'gallery_items.*.id'          => ['nullable', 'numeric'],
            'gallery_items.*.category'    => ['required', 'string', 'in:Food,Restaurant,Events'],
            'gallery_items.*.title'       => ['required', 'string', 'max:150'],
            'gallery_items.*.description' => ['required', 'string', 'max:500'],
            'gallery_items.*.image_url'   => ['nullable', 'string', 'max:500'],
            'gallery_items.*.tint'        => ['nullable', 'string', 'max:50'],
            'gallery_items.*.display_order' => ['sometimes', 'integer', 'min:0'],
            'gallery_items.*.is_published' => ['sometimes', 'boolean'],
            'gallery_items.*.show_in_hero' => ['sometimes', 'boolean'],
            'gallery_items.*.hero_active' => ['sometimes', 'boolean'],
            'gallery_items.*.hero_sort_order' => ['sometimes', 'integer', 'min:0'],
            'gallery_items.*.hero_cta_text' => ['nullable', 'string', 'max:60'],
            'gallery_items.*.hero_cta_url' => ['nullable', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== null && (! is_string($value) || ! str_starts_with($value, '/') || str_starts_with($value, '//'))) {
                    $fail('Hero button destination must be a path on this website.');
                }
            }],
        ]);

        if (isset($validated['gallery_items'])) {
            $validated['gallery_items'] = array_values(array_map(function (array $item, int $index): array {
                $item['display_order'] = $index;
                $item['is_published'] = filter_var($item['is_published'] ?? true, FILTER_VALIDATE_BOOLEAN);
                $item['show_in_hero'] = filter_var($item['show_in_hero'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $item['hero_active'] = filter_var($item['hero_active'] ?? true, FILTER_VALIDATE_BOOLEAN);
                $item['hero_sort_order'] = (int) ($item['hero_sort_order'] ?? $index);
                return $item;
            }, $validated['gallery_items'], array_keys($validated['gallery_items'])));
        }

        $oldContent = RestaurantSetting::where('group', 'content')->pluck('value', 'key')->all();
        $previousName = (string) RestaurantSetting::getValue('restaurant_name');

        DB::transaction(function () use ($validated, $currentUser, $oldContent, $request) {
            $updates = [
                'hero_title'         => $validated['hero_title'],
                'hero_subtitle'      => $validated['hero_subtitle'],
                'hero_announcement'  => $validated['hero_announcement'] ?? null,
                'about_story'        => $validated['about_story'] ?? null,
                'about_mission'      => $validated['about_mission'] ?? null,
                'opening_hours_days' => $validated['opening_hours_days'] ?? null,
                'footer_description' => $validated['footer_description'] ?? null,
                'footer_copyright'   => $validated['footer_copyright'] ?? null,
                'catering_intro'     => $validated['catering_intro'] ?? null,
                'reservations_intro' => $validated['reservations_intro'] ?? null,
                'location_description' => $validated['location_description'] ?? null,
                'location_map_url'   => $validated['location_map_url'] ?? null,
                'location_latitude'  => isset($validated['location_latitude']) ? (string) $validated['location_latitude'] : null,
                'location_longitude' => isset($validated['location_longitude']) ? (string) $validated['location_longitude'] : null,
                'location_directions_url' => $validated['location_directions_url'] ?? null,
                'gallery_items'      => isset($validated['gallery_items']) ? json_encode($validated['gallery_items']) : null,
            ];

            foreach ($updates as $key => $value) {
                RestaurantSetting::setValue($key, $value, 'content');
            }

            $generalUpdates = [
                'restaurant_name'    => $validated['restaurant_name'] ?? null,
                'restaurant_phone'   => $validated['restaurant_phone'] ?? null,
                'restaurant_email'   => $validated['restaurant_email'] ?? null,
                'restaurant_address' => $validated['restaurant_address'] ?? null,
                'social_facebook'    => $validated['social_facebook'] ?? null,
                'social_instagram'   => $validated['social_instagram'] ?? null,
                'social_tiktok'      => $validated['social_tiktok'] ?? null,
                'social_x'           => $validated['social_x'] ?? null,
            ];

            foreach ($generalUpdates as $key => $value) {
                RestaurantSetting::setValue($key, $value, 'general');
            }

            $this->auditService->log(
                $currentUser,
                'website_content.update',
                'Updated public website copy and configuration.',
                null,
                $oldContent,
                $updates,
                $request
            );
        });

        // A rename must reach sessions that are already open, so every browser
        // is told to re-read the branding instead of waiting for a rebuild.
        $branding = app(RestaurantBranding::class);
        if ($branding->name() !== trim($previousName)) {
            $branding->announce();
        }

        return response()->json([
            'success' => true,
            'message' => 'Website content updated successfully.',
            'data'    => $this->index()->getData(true)['data'],
        ]);
    }

    /**
     * Upload an image for the public gallery.
     */
    public function uploadGalleryImage(Request $request): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'image', 'mimes:jpeg,png,jpg,webp', 'max:2048'],
        ]);

        $file = $request->file('image');
        $filename = 'gallery_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $file->getClientOriginalExtension();
        $path = $file->storeAs('gallery', $filename, 'public');

        $url = Storage::disk('public')->url($path);

        $this->auditService->log(
            $request->user(),
            'gallery.upload_image',
            "Uploaded gallery image {$filename}.",
            null,
            null,
            ['image_url' => $url],
            $request
        );

        return response()->json([
            'success' => true,
            'message' => 'Gallery image uploaded successfully.',
            'data'    => [
                'image_url' => $url,
                'path'      => $path,
            ],
        ]);
    }

    /**
     * Upload restaurant logo.
     */
    public function uploadLogo(Request $request): JsonResponse
    {
        $request->validate([
            'logo' => ['required', 'image', 'mimes:jpeg,png,jpg,webp,svg', 'max:2048'],
        ]);

        $file = $request->file('logo');
        $filename = 'logo_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $file->getClientOriginalExtension();
        $path = $file->storeAs('branding', $filename, 'public');

        $url = asset('storage/' . $path);

        $oldLogo = RestaurantSetting::getValue('restaurant_logo');
        RestaurantSetting::setValue('restaurant_logo', $url, 'general');

        $this->auditService->log(
            $request->user(),
            'settings.upload_logo',
            'Uploaded new restaurant branding logo.',
            null,
            ['restaurant_logo' => $oldLogo],
            ['restaurant_logo' => $url],
            $request
        );

        return response()->json([
            'success' => true,
            'message' => 'Restaurant logo uploaded successfully.',
            'data'    => [
                'logo_url' => $url,
            ],
        ]);
    }

    /** Upload the public website favicon. */
    public function uploadFavicon(Request $request): JsonResponse
    {
        $request->validate([
            'favicon' => [
                'required',
                'file',
                'max:1024',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! $value instanceof \Illuminate\Http\UploadedFile || ! $value->isValid()) {
                        $fail('The favicon field must be a file of type: ico, png, svg.');
                        return;
                    }

                    $ext = strtolower((string) $value->getClientOriginalExtension());
                    $mime = strtolower((string) ($value->getMimeType() ?: $value->getClientMimeType() ?: ''));

                    $pngMimes = ['image/png', 'image/apng', 'image/vnd.mozilla.apng', 'image/x-png'];
                    $icoMimes = ['application/ico', 'image/ico', 'image/icon', 'image/vnd.microsoft.icon', 'image/x-ico', 'image/x-icon', 'text/ico'];
                    $svgMimes = ['image/svg+xml', 'image/svg'];

                    $isPng = in_array($mime, $pngMimes, true);
                    $isIco = in_array($mime, $icoMimes, true)
                        || ($ext === 'ico' && $mime === 'application/octet-stream');
                    $isSvg = in_array($mime, $svgMimes, true)
                        || ($ext === 'svg' && in_array($mime, ['text/plain', 'text/xml', 'application/xml', 'text/html'], true)
                            && str_contains(strtolower((string) @file_get_contents($value->getRealPath())), '<svg'));

                    if (! $isPng && ! $isIco && ! $isSvg) {
                        $fail('The favicon field must be a file of type: ico, png, svg.');
                        return;
                    }

                    if ($ext !== '' && ! in_array($ext, ['ico', 'png', 'svg', 'apng'], true)) {
                        $fail('The favicon field must be a file of type: ico, png, svg.');
                    }
                },
            ],
        ]);

        $file = $request->file('favicon');
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, ['ico', 'png', 'svg'], true)) {
            $mime = strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: ''));
            $ext = match (true) {
                str_contains($mime, 'svg') => 'svg',
                str_contains($mime, 'ico') || $mime === 'application/octet-stream' => 'ico',
                default => 'png',
            };
        }
        $filename = 'favicon_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        $path = $file->storeAs('branding', $filename, 'public');
        $url = asset('storage/' . $path);

        $oldFavicon = RestaurantSetting::getValue('favicon_url');
        RestaurantSetting::setValue('favicon_url', $url, 'general');
        $this->auditService->log($request->user(), 'settings.upload_favicon', 'Uploaded website favicon.', null,
            ['favicon_url' => $oldFavicon], ['favicon_url' => $url], $request);

        return response()->json(['success' => true, 'message' => 'Favicon uploaded successfully.', 'data' => ['favicon_url' => $url]]);
    }
}

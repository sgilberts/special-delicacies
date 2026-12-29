<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\RestaurantSetting;
use App\Services\AuditService;
use App\Services\RestaurantBranding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RestaurantSettingController extends Controller
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Display restaurant settings, optionally filtered by group or organized by groups.
     */
    public function index(Request $request): JsonResponse
    {
        $query = RestaurantSetting::query();

        if ($request->has('group')) {
            $query->where('group', $request->input('group'));
        }

        $settings = $query->get();

        // Also build a structured dictionary grouped by group
        $grouped = [];
        foreach ($settings as $setting) {
            $grouped[$setting->group][$setting->key] = $setting->value;
        }

        return response()->json([
            'success' => true,
            'data'    => $settings,
            'grouped' => $grouped,
        ]);
    }

    /**
     * Update restaurant settings.
     */
    public function update(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        $validated = $request->validate([
            'settings'          => ['required', 'array'],
            'settings.*.key'    => ['required', 'string'],
            'settings.*.value'  => ['nullable', 'string'],
            'settings.*.group'  => ['nullable', 'string'],
        ]);

        $oldValues = RestaurantSetting::all()->pluck('value', 'key')->all();
        $previousName = (string) ($oldValues['restaurant_name'] ?? '');

        DB::transaction(function () use ($validated, $currentUser, $oldValues, $request) {
            $newValues = [];

            foreach ($validated['settings'] as $item) {
                $key = $item['key'];
                $val = $item['value'] ?? null;
                $grp = $item['group'] ?? 'general';

                // Security constraint: Currency remains GHS and GH₵
                if ($key === 'currency') {
                    $val = 'GHS';
                }
                if ($key === 'currency_symbol') {
                    $val = 'GH₵';
                }

                // The brand accent becomes a CSS custom property in the browser,
                // so only a plain hex value is ever stored.
                if ($key === 'theme_accent_color') {
                    $candidate = trim((string) $val);
                    $val = preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', $candidate) === 1
                        ? '#'.strtolower(ltrim($candidate, '#'))
                        : null;
                }

                // Solid fills use the accent colour; gradient fills use the
                // administrator's own colour ramp (at least two stops).
                if ($key === 'theme_color_mode') {
                    $mode = strtolower(trim((string) $val));
                    $val = in_array($mode, ['solid', 'gradient'], true) ? $mode : 'solid';
                }

                if ($key === 'theme_gradient_colors') {
                    $colors = [];
                    foreach (explode(',', (string) $val) as $candidate) {
                        $candidate = trim($candidate);
                        if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', $candidate) === 1) {
                            $colors[] = '#'.strtolower(ltrim($candidate, '#'));
                        }
                    }

                    $val = count($colors) >= 2 ? implode(',', array_slice($colors, 0, 6)) : null;
                }

                RestaurantSetting::setValue($key, $val, $grp);
                $newValues[$key] = $val;
            }

            $this->auditService->log(
                $currentUser,
                'settings.update',
                'Updated restaurant operational and system settings.',
                null,
                $oldValues,
                $newValues,
                $request
            );
        });

        // Saving the restaurant name through this generic endpoint must refresh
        // open sessions exactly like the website-content save does.
        $branding = app(RestaurantBranding::class);
        if ($branding->name() !== trim($previousName)) {
            $branding->announce();
        }

        $refreshed = RestaurantSetting::all();
        $grouped = [];
        foreach ($refreshed as $setting) {
            $grouped[$setting->group][$setting->key] = $setting->value;
        }

        return response()->json([
            'success' => true,
            'message' => 'Settings updated successfully.',
            'data'    => $refreshed,
            'grouped' => $grouped,
        ]);
    }
}

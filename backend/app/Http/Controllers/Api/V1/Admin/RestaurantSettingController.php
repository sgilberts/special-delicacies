<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\RestaurantSetting;
use App\Services\AuditService;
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

                // Brand colours are the global defaults every surface derives
                // its tokens from. Store a normalised hex value or clear it.
                if (in_array($key, ['brand_primary_color', 'brand_accent_color'], true)) {
                    $val = $this->normaliseHex($val);
                }

                // The branded loader is a boolean setting, stored as text.
                if ($key === 'page_loader_enabled') {
                    $val = filter_var($val, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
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

    /**
     * Accept `#abc`, `abc` or `#aabbcc` and return `#aabbcc`, otherwise null.
     */
    private function normaliseHex(?string $value): ?string
    {
        $raw = strtolower(trim((string) $value));

        if ($raw === '') {
            return null;
        }

        $raw = ltrim($raw, '#');

        if (preg_match('/^[0-9a-f]{3}$/', $raw) === 1) {
            return '#'.$raw[0].$raw[0].$raw[1].$raw[1].$raw[2].$raw[2];
        }

        return preg_match('/^[0-9a-f]{6}$/', $raw) === 1 ? '#'.$raw : null;
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReservationCategory;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 15 (P15.6) — category deposit defaults and pricing mode.
 *
 * Changing a category default never rewrites existing reservations: each
 * booking keeps the percentage and deposit snapshotted when it was created.
 */
class ReservationCategoryController extends Controller
{
    public function __construct(private readonly AuditService $audit) {}

    public function index(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ReservationCategory::query()
            ->orderBy('display_order')->orderBy('name')->get()
            ->map(fn (ReservationCategory $category) => $this->present($category))->values()]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $category = ReservationCategory::find($id);
        if (! $category) {
            return response()->json(['success' => false, 'message' => 'Reservation category not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'pricing_mode' => ['sometimes', 'string', 'in:per_guest,quote'],
            'price_per_guest' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'deposit_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'requires_approval' => ['sometimes', 'boolean'],
            'hold_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'buffer_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'is_active' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);

        $mode = $validated['pricing_mode'] ?? $category->pricing_mode;
        if ($mode === ReservationCategory::PRICING_PER_GUEST && ! array_key_exists('price_per_guest', $validated) && $category->price_per_guest === null) {
            return response()->json(['success' => false, 'message' => 'A per-guest price is required for per-guest pricing.'], 422);
        }
        if ($mode === ReservationCategory::PRICING_QUOTE) {
            $validated['price_per_guest'] = null;
        }

        $old = $category->only(array_keys($validated));
        $category->update($validated);
        $this->audit->log($request->user(), 'reservation_category.updated', 'Reservation category updated', $category, $old, $category->only(array_keys($validated)), $request);

        return response()->json(['success' => true, 'message' => 'Reservation category updated.', 'data' => $this->present($category->fresh())]);
    }

    private function present(ReservationCategory $category): array
    {
        return [
            'id' => $category->id,
            'code' => $category->code,
            'name' => $category->name,
            'description' => $category->description,
            'pricing_mode' => $category->pricing_mode,
            'price_per_guest' => $category->price_per_guest,
            'deposit_percentage' => (string) $category->deposit_percentage,
            'requires_approval' => $category->requires_approval,
            'hold_minutes' => $category->hold_minutes,
            'buffer_minutes' => $category->buffer_minutes,
            'is_active' => $category->is_active,
            'display_order' => $category->display_order,
        ];
    }
}

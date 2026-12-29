<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\StaffNotification;
use App\Services\ServiceAccess;
use App\Services\ServiceFinancials;
use App\Services\ServiceOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Dashboard sections for reservations, venue bookings and kitchen bulk orders. */
class ServiceOverviewController extends Controller
{
    public function __construct(private readonly ServiceOverviewService $services) {}

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['success' => true, 'data' => [
            'sections' => $this->services->summary($user),
            'recent_payments' => StaffNotification::query()
                ->where('user_id', $user->id)
                ->whereNotNull('details')
                ->latest('id')->limit(20)->get()
                // Re-check access: a permission may have been withdrawn since.
                ->filter(fn (StaffNotification $notification) => $user->hasPermission('financials.view')
                    || ServiceAccess::canViewMoney($user, (string) ($notification->details['source'] ?? 'reservation')))
                ->take(5)
                ->map(fn (StaffNotification $notification) => [
                    'id' => $notification->id,
                    'title' => $notification->title,
                    'body' => $notification->body,
                    'read' => $notification->read_at !== null,
                    'created_at' => $notification->created_at?->toIso8601String(),
                ])->values(),
        ]]);
    }

    public function index(Request $request, string $kind): JsonResponse
    {
        $filters = $request->validate([
            'state' => ['nullable', Rule::in(ServiceOverviewService::STATES)],
            'financial_status' => ['nullable', Rule::in(array_keys(ServiceFinancials::LABELS))],
            'outstanding' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            // The service whitelists the key; an unknown one keeps the default order.
            'sort' => ['nullable', 'string', 'max:60'],
            'direction' => ['nullable', 'string', 'max:10'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $this->services->listing($request->user(), $kind, $filters);

        return response()->json(['success' => true, 'data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]]);
    }

    public function payments(Request $request, string $source, int $record): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->services->payments($request->user(), $source, $record)]);
    }
}

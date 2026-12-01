<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Services\Crm\CustomerCategoryService;
use App\Services\Crm\CustomerHistoryService;
use App\Services\Crm\CustomerProfileService;
use App\Services\Crm\CustomerSegmentService;
use App\Services\CustomerManagementService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 20 — the customer CRM surface.
 *
 * Every endpoint is guarded by its own `crm.*` permission in routes/api.php, so
 * a direct API call cannot bypass the interface. Financial rows in the history
 * additionally require a financial grant, and customer value (C4) is not exposed
 * at all because its basis is unapproved.
 */
class CrmCustomerController extends Controller
{
    public function __construct(
        private readonly CustomerManagementService $customers,
        private readonly CustomerProfileService $profile,
        private readonly CustomerHistoryService $history,
        private readonly CustomerCategoryService $categories,
        private readonly CustomerSegmentService $segments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:40'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Customer::query()
            ->with(['categoryAssignments.category:id,slug,name', 'loyaltyAccount:id,customer_id,points_balance'])
            ->whereNull('archived_at')
            ->orderByDesc('updated_at')->orderByDesc('id');

        if (filled($validated['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $validated['search']).'%';
            $query->where(fn ($where) => $where->where('name', 'like', $term)
                ->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term));
        }

        if (filled($validated['category'] ?? null)) {
            $slug = (string) $validated['category'];
            $query->whereHas('categoryAssignments.category', fn ($category) => $category->where('slug', $slug));
        }

        $page = $query->paginate(max(1, min((int) ($validated['per_page'] ?? 20), 100)));

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (Customer $customer) => [
                'id' => $customer->id,
                'reference' => $this->customers->reference($customer),
                'name' => $customer->name,
                'email' => $customer->email,
                'phone' => $customer->phone,
                'status' => $this->customers->status($customer),
                'categories' => $customer->categoryAssignments
                    ->map(fn ($assignment) => $assignment->category?->slug)->filter()->values()->all(),
                'points_balance' => $request->user()->hasPermission('loyalty.view')
                    ? (int) ($customer->loyaltyAccount?->points_balance ?? 0) : null,
                'last_activity_at' => $customer->updated_at,
            ])->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $customer = $this->customers->findOrFail($id);
        $actor = $request->user();

        return response()->json(['success' => true, 'data' => [
            'customer' => $this->profile->profile(
                $customer,
                includeLoyalty: $actor->hasPermission('loyalty.view'),
                includeConsent: $actor->hasPermission('marketing.view'),
            ),
            'notes' => $this->profile->notes($customer),
            'activity' => $this->customers->activity($customer),
            'customer_value' => [
                'available' => false,
                'reason' => 'Customer lifetime value is unavailable pending an approved metric basis (decision C4).',
            ],
        ]]);
    }

    public function history(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'source' => ['nullable', 'string', 'in:'.implode(',', CustomerHistoryService::SOURCES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $customer = $this->customers->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->history->history($customer, $validated, $this->maySeeFinancials($request->user())),
        ]);
    }

    public function categories(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->categories->categories()]);
    }

    public function assignCategory(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'category' => ['required', 'string', 'max:40'],
        ]);

        $customer = $this->customers->findOrFail($id);

        try {
            $customer = $this->categories->add($customer, $validated['category'], $request->user(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Customer category assigned.',
            'data' => $this->categories->forCustomer($customer),
        ]);
    }

    public function removeCategory(Request $request, int $id, string $category): JsonResponse
    {
        $customer = $this->customers->findOrFail($id);

        try {
            $customer = $this->categories->remove($customer, $category, $request->user(), $request);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Customer category removed.',
            'data' => $this->categories->forCustomer($customer),
        ]);
    }

    public function segments(Request $request): JsonResponse
    {
        $actor = $request->user();

        return response()->json([
            'success' => true,
            'data' => $this->segments->counts($this->permissionSlugs($actor), $actor->hasRole('super-admin')),
        ]);
    }

    public function notes(int $id): JsonResponse
    {
        $customer = $this->customers->findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->profile->notes($customer)]);
    }

    public function storeNote(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'is_pinned' => ['nullable', 'boolean'],
        ]);

        $customer = $this->customers->findOrFail($id);
        $note = $this->profile->addNote($customer, trim($validated['body']), (bool) ($validated['is_pinned'] ?? false), $request->user(), $request);

        return response()->json([
            'success' => true,
            'message' => 'Internal note recorded.',
            'data' => ['id' => $note->id, 'body' => $note->body, 'is_pinned' => $note->is_pinned, 'created_at' => $note->created_at],
        ], 201);
    }

    /** @return list<string> */
    private function permissionSlugs(User $user): array
    {
        if ($user->hasRole('super-admin')) {
            return ['*'];
        }

        return $user->roles()->with('permissions')->get()
            ->flatMap(fn ($role) => $role->permissions->pluck('slug'))
            ->unique()->values()->all();
    }

    private function maySeeFinancials(User $user): bool
    {
        if ($user->hasRole('super-admin') || $user->hasPermission('customers.view_financials')) {
            return true;
        }

        foreach ($this->permissionSlugs($user) as $slug) {
            if (str_starts_with($slug, 'financials.')) {
                return true;
            }
        }

        return false;
    }
}

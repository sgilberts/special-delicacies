<?php

namespace App\Services\Crm;

use App\Models\AdminAuditLog;
use App\Models\Customer;
use App\Models\CustomerAuditLog;
use App\Models\CustomerCategory;
use App\Models\CustomerCategoryAssignment;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer categories (decision C1 — owner approved).
 *
 * A category classifies a customer *account*. It is never derived from
 * `organisations.type`, so one person can be a corporate contact and a VIP
 * diner at the same time. Several categories may be held at once, and
 * `individual` is a stored assignment rather than an implied fallback: removing
 * a customer's last category is refused.
 */
class CustomerCategoryService
{
    public function __construct(private readonly AuditService $audit) {}

    /** @return Collection<int, CustomerCategory> */
    public function categories(): Collection
    {
        return CustomerCategory::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
    }

    /** @return list<array<string, mixed>> */
    public function forCustomer(Customer $customer): array
    {
        return $customer->categoryAssignments()
            ->with('category:id,slug,name', 'assigner:id,name')
            ->orderBy('assigned_at')
            ->get()
            ->map(fn (CustomerCategoryAssignment $assignment) => [
                'slug' => $assignment->category?->slug,
                'name' => $assignment->category?->name,
                'source' => $assignment->source,
                'assigned_at' => $assignment->assigned_at,
                'assigned_by' => $assignment->assigner?->name,
            ])
            ->filter(fn (array $row) => $row['slug'] !== null)
            ->values()->all();
    }

    /**
     * Record the explicit `individual` classification for a newly created
     * customer account. Called from registration and administrative creation so
     * no account is ever left uncategorised.
     */
    public function assignIndividualOnCreation(Customer $customer, ?User $actor = null): void
    {
        $category = CustomerCategory::query()->where('slug', 'individual')->first();
        if (! $category) {
            return;
        }

        CustomerCategoryAssignment::firstOrCreate(
            ['customer_id' => $customer->id, 'customer_category_id' => $category->id],
            [
                'assigned_by' => $actor?->id,
                'source' => $actor ? CustomerCategoryAssignment::SOURCE_STAFF : CustomerCategoryAssignment::SOURCE_REGISTRATION,
                'assigned_at' => now(),
            ],
        );
    }

    public function add(Customer $customer, string $slug, User $actor, Request $request): Customer
    {
        $category = $this->categoryOrFail($slug);

        DB::transaction(function () use ($customer, $category, $actor, $request): void {
            $existing = CustomerCategoryAssignment::query()
                ->where('customer_id', $customer->id)
                ->where('customer_category_id', $category->id)
                ->first();

            if ($existing) {
                return;
            }

            CustomerCategoryAssignment::create([
                'customer_id' => $customer->id,
                'customer_category_id' => $category->id,
                'assigned_by' => $actor->id,
                'source' => CustomerCategoryAssignment::SOURCE_STAFF,
                'assigned_at' => now(),
            ]);

            $this->record($customer, $actor, 'customer.category.assigned', 'Assigned customer category '.$category->slug, $request, null, ['category' => $category->slug]);
        });

        return $customer->refresh();
    }

    public function remove(Customer $customer, string $slug, User $actor, Request $request): Customer
    {
        $category = $this->categoryOrFail($slug);

        DB::transaction(function () use ($customer, $category, $actor, $request): void {
            $assignment = CustomerCategoryAssignment::query()
                ->where('customer_id', $customer->id)
                ->where('customer_category_id', $category->id)
                ->first();

            if (! $assignment) {
                throw new DomainException('This customer does not hold that category.');
            }

            // C1: `individual` (or any single remaining category) must stay
            // stored explicitly, so the last category cannot be removed.
            $remaining = CustomerCategoryAssignment::query()->where('customer_id', $customer->id)->count();
            if ($remaining <= 1) {
                throw new DomainException('A customer must keep at least one category. Assign another category before removing this one.');
            }

            $assignment->delete();

            $this->record($customer, $actor, 'customer.category.removed', 'Removed customer category '.$category->slug, $request, ['category' => $category->slug], null);
        });

        return $customer->refresh();
    }

    private function categoryOrFail(string $slug): CustomerCategory
    {
        $category = CustomerCategory::query()->where('slug', $slug)->where('is_active', true)->first();

        if (! $category) {
            throw ValidationException::withMessages(['category' => ['Unknown or inactive customer category.']]);
        }

        return $category;
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    private function record(Customer $customer, User $actor, string $action, string $description, Request $request, ?array $old, ?array $new): void
    {
        CustomerAuditLog::create([
            'customer_id' => $customer->id,
            'action' => $action,
            'entity_type' => Customer::class,
            'entity_id' => (string) $customer->id,
            'changed_fields' => array_keys($new ?? $old ?? []),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);

        $this->audit->log($actor, $action, $description, $customer, $old, $new, $request);
    }
}

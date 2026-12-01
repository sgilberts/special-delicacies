<?php

namespace App\Services\Crm;

use App\Models\Customer;
use App\Models\CustomerFeedback;
use App\Models\CustomerNote;
use App\Models\LoyaltyAccount;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CustomerManagementService;
use App\Services\Marketing\MarketingConsentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The unified CRM profile.
 *
 * A read aggregation over the existing customer tables plus the Phase 20
 * records. It never becomes a second customer record and never copies a
 * financial transaction: money stays on the screens that own it.
 */
class CustomerProfileService
{
    public function __construct(
        private readonly CustomerManagementService $customers,
        private readonly CustomerCategoryService $categories,
        private readonly MarketingConsentService $consent,
        private readonly AuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public function profile(Customer $customer, bool $includeLoyalty = false, bool $includeConsent = false): array
    {
        $base = $this->customers->detail($customer);

        $counts = [
            'orders' => $customer->orders()->count(),
            'catering_requests' => $customer->cateringRequests()->count(),
            'reservations' => $customer->reservations()->count(),
            'feedback' => $customer->feedback()->count(),
        ];

        $payload = $base + [
            'categories' => $this->categories->forCustomer($customer),
            'activity_counts' => $counts,
            'last_feedback_at' => $customer->feedback()->max('submitted_at'),
        ];

        if ($includeLoyalty) {
            $account = LoyaltyAccount::query()->where('customer_id', $customer->id)->first();
            $payload['loyalty'] = [
                'enrolled' => $account !== null,
                'points_balance' => $account?->points_balance ?? 0,
                'lifetime_earned' => $account?->lifetime_earned ?? 0,
                'lifetime_reversed' => $account?->lifetime_reversed ?? 0,
                'status' => $account?->status,
            ];
        }

        if ($includeConsent) {
            $payload['marketing_consent'] = $this->consent->summary($customer);
        }

        return $payload;
    }

    /** @return array<int, array<string, mixed>> */
    public function notes(Customer $customer): array
    {
        return CustomerNote::query()
            ->with('author:id,name')
            ->where('customer_id', $customer->id)
            ->orderByDesc('is_pinned')->latest('created_at')->latest('id')
            ->limit(50)->get()
            ->map(fn (CustomerNote $note) => [
                'id' => $note->id,
                'body' => $note->body,
                'is_pinned' => $note->is_pinned,
                'author' => $note->author?->name,
                'created_at' => $note->created_at,
            ])->all();
    }

    public function addNote(Customer $customer, string $body, bool $pinned, User $actor, Request $request): CustomerNote
    {
        return DB::transaction(function () use ($customer, $body, $pinned, $actor, $request): CustomerNote {
            $note = CustomerNote::create([
                'customer_id' => $customer->id,
                'body' => $body,
                'is_pinned' => $pinned,
                'created_by' => $actor->id,
            ]);

            $this->audit->log($actor, 'crm.customer.note_added', 'Added an internal note to customer '.$customer->name.'.', $customer, null, ['note_id' => $note->id], $request);

            return $note;
        });
    }

    /** @return array<string, int> */
    public function feedbackStatusCounts(): array
    {
        $counts = CustomerFeedback::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')->pluck('total', 'status')->all();

        return [
            'pending' => (int) ($counts[CustomerFeedback::STATUS_PENDING] ?? 0),
            'approved' => (int) ($counts[CustomerFeedback::STATUS_APPROVED] ?? 0),
            'rejected' => (int) ($counts[CustomerFeedback::STATUS_REJECTED] ?? 0),
            'hidden' => (int) ($counts[CustomerFeedback::STATUS_HIDDEN] ?? 0),
        ];
    }
}

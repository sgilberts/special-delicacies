<?php

namespace App\Services\Finance;

use App\Exceptions\FinanceRuleException;
use App\Models\Customer;
use App\Models\CustomerCreditLimit;
use App\Models\CustomerCreditLimitEvent;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CustomerCreditService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 25 — customer and organisation credit limits.
 *
 * A credit limit is an approved ceiling on outstanding exposure. It is not
 * prepaid credit: prepaid credit is money the customer already holds and lives
 * in the append-only customer credit ledger. The two are reported side by side
 * and are never netted.
 *
 * Lifecycle: pending → approved | rejected; approved → suspended → approved |
 * removed; suspended → removed. The proposer can never approve their own
 * proposal, and that rule is enforced here, not in the interface.
 *
 * Enforcement of the ceiling against new orders or invoices is disabled until
 * the owner approves the policy (D25-06). See `enforcement()`.
 */
class CustomerCreditLimitService
{
    /**
     * List sort key => SQL expression. Exposure and available credit are worked out
     * after the page is read, so they cannot be sorted on.
     */
    public const SORTS = [
        'payer' => "COALESCE((SELECT o.name FROM organisations o WHERE o.id = customer_credit_limits.organisation_id), (SELECT c.name FROM customers c WHERE c.id = customer_credit_limits.customer_id))",
        'payer_type' => "CASE WHEN customer_credit_limits.organisation_id IS NOT NULL THEN 'organisation' ELSE 'customer' END",
        'limit_amount' => 'customer_credit_limits.limit_amount',
        'status' => 'customer_credit_limits.status',
        'proposed_by' => '(SELECT u.name FROM users u WHERE u.id = customer_credit_limits.proposed_by)',
    ];

    public function __construct(
        private readonly ReceivablesService $receivables,
        private readonly CustomerCreditService $credit,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{column: string, direction: string}|null  $sort  a whitelisted sort, or null for the default order
     */
    public function list(array $filters = [], ?array $sort = null): LengthAwarePaginator
    {
        $query = CustomerCreditLimit::query()
            ->with(['customer:id,name,email', 'organisation:id,name,reference', 'proposer:id,name', 'decider:id,name']);

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        if (filled($filters['currency'] ?? null)) {
            $query->where('currency', strtoupper((string) $filters['currency']));
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->where(function ($search) use ($term): void {
                $search->whereHas('customer', fn ($customer) => $customer->where('name', 'like', $term)->orWhere('email', 'like', $term))
                    ->orWhereHas('organisation', fn ($organisation) => $organisation->where('name', 'like', $term)->orWhere('reference', 'like', $term));
            });
        }

        if ($sort !== null) {
            $query->orderByRaw($sort['column'].' '.$sort['direction'])->orderBy('id', $sort['direction']);
        } else {
            $query->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('updated_at');
        }

        $paginator = $query
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)));

        $currencies = $paginator->getCollection()->pluck('currency')->unique()->values()->all();
        $customerIds = $paginator->getCollection()->pluck('customer_id')->filter()->unique()->values()->all();
        $organisationIds = $paginator->getCollection()->pluck('organisation_id')->filter()->unique()->values()->all();

        $exposure = [];
        foreach ($currencies as $currency) {
            $exposure[$currency] = $this->receivables->exposureByPayer((string) $currency, $customerIds, $organisationIds);
        }

        return $paginator->through(function (CustomerCreditLimit $limit) use ($exposure): array {
            $minor = $this->exposureFor($limit, $exposure[$limit->currency] ?? ['customer' => [], 'organisation' => []]);

            return $this->present($limit, $minor);
        });
    }

    /** The presented record for a single limit, including live exposure. */
    public function presentOne(CustomerCreditLimit $limit): array
    {
        $limit->load(['customer:id,name,email', 'organisation:id,name,reference', 'proposer:id,name', 'decider:id,name']);

        return $this->present($limit, $this->exposureMinor($limit));
    }

    /** @return array<string, mixed> */
    public function show(CustomerCreditLimit $limit): array
    {
        $limit->load(['customer:id,name,email', 'organisation:id,name,reference', 'proposer:id,name', 'decider:id,name', 'events.user:id,name']);

        return [
            'limit' => $this->present($limit, $this->exposureMinor($limit)),
            'events' => $limit->events->map(fn (CustomerCreditLimitEvent $event): array => [
                'id' => $event->id,
                'action' => $event->action,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'limit_amount' => $event->limit_amount,
                'reason' => $event->reason,
                'user' => $event->user?->name,
                'created_at' => $event->created_at,
            ]),
            'prepaid_credit' => $this->prepaidCredit($limit),
            'enforcement' => $this->enforcement(),
            'definitions' => $this->definitions(),
        ];
    }

    public function propose(User $actor, array $data): CustomerCreditLimit
    {
        $customerId = isset($data['customer_id']) ? (int) $data['customer_id'] : null;
        $organisationId = isset($data['organisation_id']) ? (int) $data['organisation_id'] : null;

        if (($customerId === null) === ($organisationId === null)) {
            throw new FinanceRuleException('A credit limit must belong to exactly one customer or one organisation.');
        }

        $currency = strtoupper((string) ($data['currency'] ?? 'GHS'));

        return DB::transaction(function () use ($actor, $data, $customerId, $organisationId, $currency): CustomerCreditLimit {
            $payer = $customerId !== null
                ? Customer::query()->lockForUpdate()->findOrFail($customerId)
                : Organisation::query()->lockForUpdate()->findOrFail($organisationId);

            $pending = CustomerCreditLimit::query()
                ->where('currency', $currency)
                ->when($customerId !== null, fn ($query) => $query->where('customer_id', $customerId)->whereNull('organisation_id'))
                ->when($organisationId !== null, fn ($query) => $query->where('organisation_id', $organisationId)->whereNull('customer_id'))
                ->awaitingDecision()
                ->exists();

            if ($pending) {
                throw new FinanceRuleException('A credit limit for this payer is already awaiting a decision.');
            }

            $limit = CustomerCreditLimit::create([
                'customer_id' => $customerId,
                'organisation_id' => $organisationId,
                'currency' => $currency,
                'status' => CustomerCreditLimit::STATUS_PENDING,
                'limit_amount' => $data['limit_amount'],
                'effective_date' => filled($data['effective_date'] ?? null) ? $data['effective_date'] : Carbon::now(config('app.timezone'))->toDateString(),
                'expiry_date' => $data['expiry_date'] ?? null,
                'reason' => filled($data['reason'] ?? null) ? trim((string) $data['reason']) : null,
                'proposed_by' => $actor->id,
                'proposed_at' => now(),
            ]);

            $this->recordEvent($actor, $limit, 'proposed', null, CustomerCreditLimit::STATUS_PENDING, $limit->reason);

            return $limit->refresh();
        });
    }

    public function approve(User $actor, CustomerCreditLimit $limit, ?string $reason = null): CustomerCreditLimit
    {
        return DB::transaction(function () use ($actor, $limit, $reason): CustomerCreditLimit {
            $limit = CustomerCreditLimit::query()->lockForUpdate()->findOrFail($limit->id);

            if ($limit->status !== CustomerCreditLimit::STATUS_PENDING) {
                throw new FinanceRuleException('Only a pending credit limit can be approved.');
            }

            if ((int) $limit->proposed_by === (int) $actor->id) {
                throw new FinanceRuleException('A credit limit must be approved by someone other than the person who proposed it.');
            }

            // One live ceiling per payer scope: an approval replaces the current one.
            $live = CustomerCreditLimit::query()
                ->where('id', '!=', $limit->id)
                ->where('currency', $limit->currency)
                ->whereIn('status', [CustomerCreditLimit::STATUS_APPROVED, CustomerCreditLimit::STATUS_SUSPENDED])
                ->when($limit->customer_id !== null, fn ($query) => $query->where('customer_id', $limit->customer_id)->whereNull('organisation_id'))
                ->when($limit->organisation_id !== null, fn ($query) => $query->where('organisation_id', $limit->organisation_id)->whereNull('customer_id'))
                ->lockForUpdate()
                ->get();

            foreach ($live as $previous) {
                $this->transition($actor, $previous, CustomerCreditLimit::STATUS_REMOVED, 'Replaced by an approved credit limit.');
            }

            $this->transition($actor, $limit, CustomerCreditLimit::STATUS_APPROVED, $reason, [
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_reason' => $reason,
            ]);

            return $limit->refresh();
        });
    }

    public function reject(User $actor, CustomerCreditLimit $limit, ?string $reason = null): CustomerCreditLimit
    {
        return DB::transaction(function () use ($actor, $limit, $reason): CustomerCreditLimit {
            $limit = CustomerCreditLimit::query()->lockForUpdate()->findOrFail($limit->id);

            if ($limit->status !== CustomerCreditLimit::STATUS_PENDING) {
                throw new FinanceRuleException('Only a pending credit limit can be rejected.');
            }

            if ((int) $limit->proposed_by === (int) $actor->id) {
                throw new FinanceRuleException('A credit limit must be decided by someone other than the person who proposed it.');
            }

            $this->transition($actor, $limit, CustomerCreditLimit::STATUS_REJECTED, $reason, [
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_reason' => $reason,
            ]);

            return $limit->refresh();
        });
    }

    public function suspend(User $actor, CustomerCreditLimit $limit, ?string $reason = null): CustomerCreditLimit
    {
        return DB::transaction(function () use ($actor, $limit, $reason): CustomerCreditLimit {
            $limit = CustomerCreditLimit::query()->lockForUpdate()->findOrFail($limit->id);

            if ($limit->status !== CustomerCreditLimit::STATUS_APPROVED) {
                throw new FinanceRuleException('Only an approved credit limit can be suspended.');
            }

            $this->transition($actor, $limit, CustomerCreditLimit::STATUS_SUSPENDED, $reason);

            return $limit->refresh();
        });
    }

    public function remove(User $actor, CustomerCreditLimit $limit, ?string $reason = null): CustomerCreditLimit
    {
        return DB::transaction(function () use ($actor, $limit, $reason): CustomerCreditLimit {
            $limit = CustomerCreditLimit::query()->lockForUpdate()->findOrFail($limit->id);

            if (! in_array($limit->status, [CustomerCreditLimit::STATUS_APPROVED, CustomerCreditLimit::STATUS_SUSPENDED], true)) {
                throw new FinanceRuleException('Only an approved or suspended credit limit can be removed.');
            }

            $this->transition($actor, $limit, CustomerCreditLimit::STATUS_REMOVED, $reason);

            return $limit->refresh();
        });
    }

    /** @return array{enabled: bool, policy: string} */
    public function enforcement(): array
    {
        $enabled = (bool) config('financials.credit_limit_enforcement');

        return [
            'enabled' => $enabled,
            'policy' => $enabled
                ? 'Credit limits are enforced on new exposure.'
                : 'Credit limits are recorded and reported only. Enforcement awaits owner approval (decision D25-06), so no order or invoice is blocked by a limit.',
        ];
    }

    /** @return array<string, string> */
    public function definitions(): array
    {
        return [
            'credit_limit' => 'An approved ceiling on the outstanding exposure permitted for this payer. It is not money held on the customer’s behalf.',
            'exposure' => 'Sum of outstanding balances of this payer’s issued invoices in the same currency, using the canonical invoice balance rule.',
            'available_credit' => 'Approved limit minus exposure, never below zero. Shown for information while enforcement is disabled.',
            'prepaid_credit' => 'Money the customer already holds in the customer credit ledger. Reported separately and never netted against a limit or an invoice balance.',
        ];
    }

    private function transition(User $actor, CustomerCreditLimit $limit, string $to, ?string $reason = null, array $extra = []): void
    {
        $from = $limit->status;
        $limit->forceFill($extra + ['status' => $to])->save();

        $this->recordEvent($actor, $limit, $to === CustomerCreditLimit::STATUS_REMOVED ? 'removed' : $to, $from, $to, $reason);
    }

    private function recordEvent(User $actor, CustomerCreditLimit $limit, string $action, ?string $from, ?string $to, ?string $reason): void
    {
        CustomerCreditLimitEvent::create([
            'customer_credit_limit_id' => $limit->id,
            'user_id' => $actor->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'limit_amount' => $limit->limit_amount,
            'reason' => $reason,
        ]);

        $this->audit->log(
            $actor,
            'customer_credit_limit.'.$action,
            "Credit limit {$limit->id} for ".$this->payerLabel($limit)." changed from ".($from ?? 'none')." to {$to}.",
            $limit,
            $from ? ['status' => $from] : null,
            ['status' => $to, 'limit_amount' => (string) $limit->limit_amount],
        );
    }

    private function exposureMinor(CustomerCreditLimit $limit): int
    {
        return $this->receivables->exposureMinor($limit->customer_id, $limit->organisation_id, $limit->currency);
    }

    private function exposureFor(CustomerCreditLimit $limit, array $map): int
    {
        return $limit->organisation_id !== null
            ? (int) ($map['organisation'][(int) $limit->organisation_id] ?? 0)
            : (int) ($map['customer'][(int) $limit->customer_id] ?? 0);
    }

    /** @return array<string, mixed>|null */
    private function prepaidCredit(CustomerCreditLimit $limit): ?array
    {
        $payer = $limit->customer_id !== null
            ? Customer::query()->find($limit->customer_id)
            : Organisation::query()->find($limit->organisation_id);

        if (! $payer) {
            return null;
        }

        return [
            'amount' => Money::format($this->credit->balanceMinor($payer, $limit->currency)),
            'currency' => $limit->currency,
        ];
    }

    /** @return array<string, mixed> */
    private function present(CustomerCreditLimit $limit, int $exposureMinor): array
    {
        $limitMinor = Money::minor($limit->limit_amount);
        $available = max(0, $limitMinor - $exposureMinor);

        return [
            'id' => $limit->id,
            'payer_type' => $limit->organisation_id !== null ? 'organisation' : 'customer',
            'payer' => $limit->organisation?->name ?? $limit->customer?->name,
            'customer_id' => $limit->customer_id,
            'organisation_id' => $limit->organisation_id,
            'currency' => $limit->currency,
            'status' => $limit->status,
            'limit_amount' => Money::format($limitMinor),
            'exposure' => Money::format($exposureMinor),
            // Available credit is only meaningful once the limit is live; a
            // pending proposal confers no permission.
            'available_credit' => $limit->status === CustomerCreditLimit::STATUS_APPROVED ? Money::format($available) : null,
            'effective_date' => $limit->effective_date?->toDateString(),
            'expiry_date' => $limit->expiry_date?->toDateString(),
            'reason' => $limit->reason,
            'proposed_by' => $limit->proposer?->name,
            'proposed_at' => $limit->proposed_at,
            'decided_by' => $limit->decider?->name,
            'decided_at' => $limit->decided_at,
            'decision_reason' => $limit->decision_reason,
            'enforcement' => $this->enforcement(),
        ];
    }

    private function payerLabel(CustomerCreditLimit $limit): string
    {
        return $limit->organisation_id !== null
            ? 'organisation #'.$limit->organisation_id
            : 'customer #'.$limit->customer_id;
    }
}

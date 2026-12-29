<?php

namespace App\Services\Contracts;

use App\Exceptions\ContractRuleException;
use App\Models\CommercialDocument;
use App\Models\Organisation;
use App\Models\RecurringServiceOccurrence;
use App\Models\ServiceContract;
use App\Models\ServiceContractAmendment;
use App\Models\ServiceContractEvent;
use App\Models\ServiceContractLocation;
use App\Models\User;
use App\Services\AuditService;
use App\Services\PaymentAllocationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 26 — contract register and lifecycle.
 *
 * The service owns every contract state change. A controller never writes a
 * status directly: transitions are validated here, recorded as an event and
 * mirrored into the administrative audit log.
 */
class ServiceContractService
{
    use SortsContractListings;

    public function __construct(
        private readonly AuditService $audit,
        private readonly PaymentAllocationService $allocations,
    ) {}

    /** @param array<string, mixed> $filters */
    public function list(array $filters = []): LengthAwarePaginator
    {
        $query = ServiceContract::query()
            ->with(['organisation:id,name,reference,type'])
            ->withCount('plans');

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        if (filled($filters['type'] ?? null)) {
            $query->where('contract_type', (string) $filters['type']);
        }

        if (filled($filters['organisation_id'] ?? null)) {
            $query->where('organisation_id', (int) $filters['organisation_id']);
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->where(function ($search) use ($term): void {
                $search->where('reference', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhere('contract_type', 'like', $term)
                    ->orWhere('status', 'like', $term)
                    ->orWhereHas('organisation', fn ($organisation) => $organisation
                        ->where('name', 'like', $term)
                        ->orWhere('reference', 'like', $term));
            });
        }

        if (filled($filters['from'] ?? null)) {
            $query->whereDate('start_date', '>=', (string) $filters['from']);
        }

        if (filled($filters['to'] ?? null)) {
            $query->where(function ($range) use ($filters): void {
                $range->whereDate('start_date', '<=', (string) $filters['to'])
                    ->orWhereNull('end_date')
                    ->orWhereDate('end_date', '>=', (string) $filters['from'] ?? $filters['to']);
            });
        }

        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), 100));

        if (! $this->applyRequestedSort($query, $filters, [
            'contract' => 'title',
            'type' => 'contract_type',
            'duration' => 'start_date',
            'status' => 'status',
            'billing' => 'billing_frequency',
            'value' => 'contract_value',
        ])) {
            $query->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'approved' THEN 1 WHEN 'submitted' THEN 2 ELSE 3 END")
                ->orderByDesc('start_date')
                ->orderByDesc('id');
        }

        return $query
            ->paginate($perPage)
            ->through(fn (ServiceContract $contract): array => $this->presentRow($contract));
    }

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): ServiceContract
    {
        $organisation = Organisation::query()->findOrFail((int) $data['organisation_id']);
        $this->assertOrganisationMatchesType($organisation, (string) $data['contract_type']);
        $this->assertDateRange($data['start_date'], $data['end_date'] ?? null);

        return DB::transaction(function () use ($actor, $data, $organisation): ServiceContract {
            $contract = ServiceContract::create([
                'reference' => ReferenceSequence::next(ServiceContract::class, 'reference', 'CTR-'),
                'title' => trim((string) $data['title']),
                'contract_type' => (string) $data['contract_type'],
                'organisation_id' => $organisation->id,
                'status' => ServiceContract::STATUS_DRAFT,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'] ?? null,
                'billing_frequency' => (string) ($data['billing_frequency'] ?? ServiceContract::BILLING_MONTHLY),
                'price_basis' => (string) ($data['price_basis'] ?? ServiceContract::PRICE_PER_MEAL),
                'currency' => strtoupper((string) ($data['currency'] ?? 'GHS')),
                'contract_value' => $data['contract_value'] ?? null,
                'payment_terms_days' => $data['payment_terms_days'] ?? null,
                'payment_terms' => $this->clean($data['payment_terms'] ?? null),
                'description' => $this->clean($data['description'] ?? null),
                'service_scope' => $this->clean($data['service_scope'] ?? null),
                'dietary_requirements' => $this->clean($data['dietary_requirements'] ?? null),
                'service_level_commitments' => $this->clean($data['service_level_commitments'] ?? null),
                'auto_renew' => (bool) ($data['auto_renew'] ?? false),
                'renewal_notice_days' => $data['renewal_notice_days'] ?? null,
                'primary_contact_name' => trim((string) $data['primary_contact_name']),
                'primary_contact_phone' => trim((string) $data['primary_contact_phone']),
                'primary_contact_email' => isset($data['primary_contact_email']) ? mb_strtolower(trim((string) $data['primary_contact_email'])) : null,
                'created_by' => $actor->id,
            ]);

            $this->syncLocations($contract, $data['locations'] ?? []);

            $this->recordEvent($actor, $contract, 'created', null, ServiceContract::STATUS_DRAFT, null, [
                'title' => $contract->title,
                'contract_type' => $contract->contract_type,
            ]);

            return $contract->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, ServiceContract $contract, array $data): ServiceContract
    {
        if (! in_array($contract->status, [ServiceContract::STATUS_DRAFT, ServiceContract::STATUS_SUBMITTED], true)) {
            throw new ContractRuleException('Only a draft or submitted contract can be edited. Use an amendment for an approved contract.');
        }

        if (array_key_exists('organisation_id', $data) && (int) $data['organisation_id'] !== (int) $contract->organisation_id) {
            throw new ContractRuleException('A contract cannot be moved to a different organisation.');
        }

        $start = $data['start_date'] ?? $contract->start_date?->toDateString();
        $end = array_key_exists('end_date', $data) ? $data['end_date'] : $contract->end_date?->toDateString();
        $this->assertDateRange($start, $end);

        if (array_key_exists('contract_type', $data)) {
            $this->assertOrganisationMatchesType($contract->organisation, (string) $data['contract_type']);
        }

        return DB::transaction(function () use ($actor, $contract, $data, $start, $end): ServiceContract {
            $before = $this->snapshot($contract);
            $changes = [];

            foreach (['title', 'contract_type', 'billing_frequency', 'price_basis', 'currency',
                'primary_contact_name', 'primary_contact_phone'] as $field) {
                if (array_key_exists($field, $data) && $data[$field] !== null) {
                    $changes[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                }
            }

            foreach (['payment_terms', 'description', 'service_scope', 'dietary_requirements', 'service_level_commitments'] as $field) {
                if (array_key_exists($field, $data)) {
                    $changes[$field] = $this->clean($data[$field]);
                }
            }

            if (array_key_exists('primary_contact_email', $data)) {
                $changes['primary_contact_email'] = $data['primary_contact_email'] !== null
                    ? mb_strtolower(trim((string) $data['primary_contact_email']))
                    : null;
            }

            foreach (['contract_value', 'payment_terms_days', 'renewal_notice_days'] as $field) {
                if (array_key_exists($field, $data)) {
                    $changes[$field] = $data[$field];
                }
            }

            if (array_key_exists('auto_renew', $data)) {
                $changes['auto_renew'] = (bool) $data['auto_renew'];
            }

            $changes['start_date'] = $start;
            $changes['end_date'] = $end;

            if ($changes === []) {
                throw new ContractRuleException('No supported contract field was supplied.');
            }

            $contract->fill($changes)->save();

            if (array_key_exists('locations', $data)) {
                $this->syncLocations($contract, $data['locations']);
            }

            $this->recordEvent($actor, $contract, 'updated', $contract->status, $contract->status, null, [
                'before' => $before,
                'after' => $this->snapshot($contract),
            ]);

            return $contract->refresh();
        });
    }

    /**
     * Apply an approved lifecycle transition. Every guard lives here so a direct
     * API call cannot skip approval, activation or a termination reason.
     *
     * @param  array<string, mixed>  $context
     */
    public function transition(User $actor, ServiceContract $contract, string $target, array $context = []): ServiceContract
    {
        if (! $contract->canTransitionTo($target)) {
            throw new ContractRuleException("A {$contract->status} contract cannot become {$target}.");
        }

        return DB::transaction(function () use ($actor, $contract, $target, $context): ServiceContract {
            $from = $contract->status;
            $changes = ['status' => $target];

            switch ($target) {
                case ServiceContract::STATUS_SUBMITTED:
                    $changes['submitted_by'] = $actor->id;
                    $changes['submitted_at'] = now();
                    $this->assertHasServiceScope($contract);
                    break;

                case ServiceContract::STATUS_APPROVED:
                    // D26-02 safe default: the approver must not be the submitter.
                    if ((int) $contract->submitted_by === (int) $actor->id && ! $actor->hasRole('super-admin')) {
                        throw new ContractRuleException('A contract must be approved by someone other than the person who submitted it.');
                    }
                    $changes['approved_by'] = $actor->id;
                    $changes['approved_at'] = now();
                    break;

                case ServiceContract::STATUS_ACTIVE:
                    $this->assertNoOverlappingContract($contract);
                    $changes['activated_at'] = now();
                    break;

                case ServiceContract::STATUS_SUSPENDED:
                    $reason = $this->clean($context['reason'] ?? null);
                    if (! $reason) {
                        throw new ContractRuleException('A suspension reason is required.');
                    }
                    $changes['suspended_at'] = now();
                    $changes['suspension_reason'] = $reason;
                    break;

                case ServiceContract::STATUS_EXPIRED:
                    $changes['expired_at'] = now();
                    break;

                case ServiceContract::STATUS_TERMINATED:
                    $reason = $this->clean($context['reason'] ?? null);
                    if (! $reason) {
                        throw new ContractRuleException('A termination reason is required.');
                    }
                    $changes['terminated_at'] = now();
                    $changes['termination_reason'] = $reason;
                    break;
            }

            $contract->forceFill($changes)->save();

            $this->recordEvent($actor, $contract, 'status_'.$target, $from, $target, $context['reason'] ?? null, [
                'reason' => $context['reason'] ?? null,
            ]);

            return $contract->refresh();
        });
    }

    /**
     * D26-11 — a renewal is explicit. It creates a new draft contract that keeps
     * the previous one untouched as history.
     *
     * @param  array<string, mixed>  $data
     */
    public function renew(User $actor, ServiceContract $contract, array $data): ServiceContract
    {
        if (! in_array($contract->status, [ServiceContract::STATUS_ACTIVE, ServiceContract::STATUS_EXPIRED], true)) {
            throw new ContractRuleException('Only an active or expired contract can be renewed.');
        }

        $start = (string) $data['start_date'];
        $end = $data['end_date'] ?? null;
        $this->assertDateRange($start, $end);

        return DB::transaction(function () use ($actor, $contract, $data, $start, $end): ServiceContract {
            $renewal = $contract->replicate([
                'reference', 'status', 'submitted_by', 'submitted_at', 'approved_by', 'approved_at',
                'activated_at', 'suspended_at', 'suspension_reason', 'expired_at',
                'terminated_at', 'termination_reason',
            ]);

            $renewal->forceFill([
                'reference' => ReferenceSequence::next(ServiceContract::class, 'reference', 'CTR-'),
                'renewed_from_contract_id' => $contract->id,
                'status' => ServiceContract::STATUS_DRAFT,
                'start_date' => $start,
                'end_date' => $end,
                'contract_value' => $data['contract_value'] ?? $contract->contract_value,
                'created_by' => $actor->id,
            ])->save();

            foreach ($contract->locations as $location) {
                $renewal->locations()->create($location->only([
                    'label', 'address', 'contact_name', 'contact_phone',
                    'delivery_zone_id', 'school_delivery_location_id', 'is_primary', 'is_active',
                ]));
            }

            $this->recordEvent($actor, $renewal, 'renewed_from', null, ServiceContract::STATUS_DRAFT, null, [
                'previous_contract_id' => $contract->id,
                'previous_reference' => $contract->reference,
            ]);

            $this->recordEvent($actor, $contract, 'renewal_created', $contract->status, $contract->status, null, [
                'renewal_contract_id' => $renewal->id,
                'renewal_reference' => $renewal->reference,
            ]);

            return $renewal->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    public function proposeAmendment(User $actor, ServiceContract $contract, array $data): ServiceContractAmendment
    {
        if (in_array($contract->status, [ServiceContract::STATUS_TERMINATED, ServiceContract::STATUS_EXPIRED], true)) {
            throw new ContractRuleException('A closed contract cannot be amended.');
        }

        $changes = $this->normaliseAmendmentChanges($contract, $data['changes']);

        return DB::transaction(function () use ($actor, $contract, $data, $changes): ServiceContractAmendment {
            $version = (int) $contract->amendments()->max('version') + 1;

            $amendment = $contract->amendments()->create([
                'version' => $version,
                'status' => ServiceContractAmendment::STATUS_PROPOSED,
                'summary' => trim((string) $data['summary']),
                'changes' => $changes,
                'effective_date' => (string) $data['effective_date'],
                'proposed_by' => $actor->id,
                'proposed_at' => now(),
            ]);

            $this->recordEvent($actor, $contract, 'amendment_proposed', $contract->status, $contract->status, null, [
                'amendment_id' => $amendment->id,
                'version' => $version,
                'effective_date' => $amendment->effective_date?->toDateString(),
            ]);

            return $amendment;
        });
    }

    public function decideAmendment(
        User $actor,
        ServiceContract $contract,
        ServiceContractAmendment $amendment,
        bool $approve,
        ?string $reason = null,
    ): ServiceContractAmendment {
        if ((int) $amendment->service_contract_id !== (int) $contract->id) {
            throw new ContractRuleException('That amendment does not belong to this contract.');
        }

        if ($amendment->status !== ServiceContractAmendment::STATUS_PROPOSED) {
            throw new ContractRuleException('This amendment has already been decided.');
        }

        if ((int) $amendment->proposed_by === (int) $actor->id && ! $actor->hasRole('super-admin')) {
            throw new ContractRuleException('An amendment must be decided by someone other than the person who proposed it.');
        }

        return DB::transaction(function () use ($actor, $contract, $amendment, $approve, $reason): ServiceContractAmendment {
            if (! $approve) {
                $amendment->forceFill([
                    'status' => ServiceContractAmendment::STATUS_REJECTED,
                    'rejected_by' => $actor->id,
                    'rejected_at' => now(),
                    'decision_reason' => $this->clean($reason),
                ])->save();

                $this->recordEvent($actor, $contract, 'amendment_rejected', $contract->status, $contract->status, $reason, [
                    'amendment_id' => $amendment->id,
                ]);

                return $amendment->refresh();
            }

            $this->applyAmendment($contract, $amendment);

            $amendment->forceFill([
                'status' => ServiceContractAmendment::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'decision_reason' => $this->clean($reason),
            ])->save();

            $this->recordEvent($actor, $contract, 'amendment_approved', $contract->status, $contract->status, $reason, [
                'amendment_id' => $amendment->id,
                'effective_date' => $amendment->effective_date?->toDateString(),
            ]);

            return $amendment->refresh();
        });
    }

    /**
     * Full contract detail. Financial figures are included only when the caller
     * holds the receivables permission; every figure comes from the canonical
     * allocation engine.
     *
     * @return array<string, mixed>
     */
    public function detail(ServiceContract $contract, bool $includeFinancials = false): array
    {
        $contract->load([
            'organisation:id,reference,name,type,status,business_email,business_phone,address,owner_customer_id',
            'organisation.owner:id,name,email,phone',
            'locations.deliveryZone:id,name',
            'plans.location:id,label',
            'plans.menuItem:id,name',
            'amendments' => fn ($query) => $query->orderByDesc('version'),
            'events' => fn ($query) => $query->with('user:id,name')->orderByDesc('id')->limit(50),
        ]);

        $occurrences = $contract->occurrences()
            ->with(['location:id,label', 'order:id,order_number,status,payment_status,total'])
            ->orderBy('service_date')
            ->limit(60)
            ->get();

        $nextOccurrence = $occurrences->first(fn (RecurringServiceOccurrence $occurrence) => $occurrence->service_date?->gte(today()));

        return [
            'contract' => $this->presentRow($contract),
            'organisation' => [
                'id' => $contract->organisation?->id,
                'reference' => $contract->organisation?->reference,
                'name' => $contract->organisation?->name,
                'type' => $contract->organisation?->type,
                'status' => $contract->organisation?->status,
                'business_email' => $contract->organisation?->business_email,
                'business_phone' => $contract->organisation?->business_phone,
                'address' => $contract->organisation?->address,
                'owner' => $contract->organisation?->owner?->name,
            ],
            'contacts' => [
                'name' => $contract->primary_contact_name,
                'phone' => $contract->primary_contact_phone,
                'email' => $contract->primary_contact_email,
            ],
            'locations' => $contract->locations->map(fn (ServiceContractLocation $location): array => [
                'id' => $location->id,
                'label' => $location->label,
                'address' => $location->address,
                'contact_name' => $location->contact_name,
                'contact_phone' => $location->contact_phone,
                'delivery_zone' => $location->deliveryZone?->name,
                'is_primary' => $location->is_primary,
                'is_active' => $location->is_active,
            ])->values(),
            'duration' => [
                'start_date' => $contract->start_date?->toDateString(),
                'end_date' => $contract->end_date?->toDateString(),
                'open_ended' => $contract->end_date === null,
                'auto_renew' => $contract->auto_renew,
                'renewal_notice_days' => $contract->renewal_notice_days,
            ],
            'plans' => $contract->plans->map(fn ($plan): array => $this->presentPlan($plan))->values(),
            'occurrences' => $occurrences->map(fn (RecurringServiceOccurrence $occurrence): array => $this->presentOccurrence($occurrence))->values(),
            'next_scheduled_service' => $nextOccurrence?->service_date?->toDateString(),
            'billing' => [
                'frequency' => $contract->billing_frequency,
                'price_basis' => $contract->price_basis,
                'currency' => $contract->currency,
                'payment_terms_days' => $contract->payment_terms_days,
                'payment_terms' => $contract->payment_terms,
                'contract_value' => $contract->contract_value,
                'invoices' => $includeFinancials ? $this->invoiceHistory($contract) : [],
                'outstanding_balance' => $includeFinancials ? $this->outstandingBalance($contract) : null,
            ],
            'dietary' => [
                'contract_requirements' => $contract->dietary_requirements,
                'plans' => $contract->plans->map(fn ($plan): array => [
                    'plan' => $plan->reference,
                    'notes' => $plan->dietary_notes,
                ])->values(),
            ],
            'service_levels' => $contract->service_level_commitments,
            'documents' => [],
            'amendments' => $contract->amendments->map(fn (ServiceContractAmendment $amendment): array => [
                'id' => $amendment->id,
                'version' => $amendment->version,
                'status' => $amendment->status,
                'summary' => $amendment->summary,
                'changes' => $amendment->changes,
                'effective_date' => $amendment->effective_date?->toDateString(),
                'proposed_at' => $amendment->proposed_at,
                'approved_at' => $amendment->approved_at,
                'decision_reason' => $amendment->decision_reason,
            ])->values(),
            'activity' => $contract->events->map(fn (ServiceContractEvent $event): array => [
                'id' => $event->id,
                'action' => $event->action,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'reason' => $event->reason,
                'actor' => $event->user?->name ?? ($event->actor_type === 'customer' ? 'Organisation representative' : 'System'),
                'metadata' => $event->metadata,
                'created_at' => $event->created_at,
            ])->values(),
            'definitions' => [
                'outstanding_balance' => 'The sum of unpaid invoice balances linked to this contract\'s generated service orders, calculated by the canonical payment-allocation engine.',
                'documents' => 'Signed-document storage and electronic signatures are not part of the approved Phase 26 scope (D26-18).',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function presentRow(ServiceContract $contract): array
    {
        $contract->loadMissing(['organisation:id,name,reference,type']);

        return [
            'id' => $contract->id,
            'reference' => $contract->reference,
            'title' => $contract->title,
            'contract_type' => $contract->contract_type,
            'status' => $contract->status,
            'organisation' => [
                'id' => $contract->organisation?->id,
                'name' => $contract->organisation?->name,
                'reference' => $contract->organisation?->reference,
                'type' => $contract->organisation?->type,
            ],
            'start_date' => $contract->start_date?->toDateString(),
            'end_date' => $contract->end_date?->toDateString(),
            'billing_frequency' => $contract->billing_frequency,
            'price_basis' => $contract->price_basis,
            'currency' => $contract->currency,
            'contract_value' => $contract->contract_value,
            'plan_count' => $contract->plans_count ?? $contract->plans()->count(),
            'next_scheduled_service' => $this->nextServiceDate($contract),
            'created_at' => $contract->created_at,
            'submitted_at' => $contract->submitted_at,
            'approved_at' => $contract->approved_at,
        ];
    }

    private function nextServiceDate(ServiceContract $contract): ?string
    {
        $next = $contract->occurrences()
            ->whereDate('service_date', '>=', today())
            ->whereNotIn('operational_status', [
                RecurringServiceOccurrence::OPERATIONAL_CANCELLED,
                RecurringServiceOccurrence::OPERATIONAL_MISSED,
            ])
            ->min('service_date');

        return $next !== null ? Carbon::parse((string) $next)->toDateString() : null;
    }

    /** @return array<int, array<string, mixed>> */
    private function invoiceHistory(ServiceContract $contract): array
    {
        return $contract->occurrences()
            ->whereNotNull('commercial_document_id')
            ->with('order.commercialDocument')
            ->get()
            ->map(function (RecurringServiceOccurrence $occurrence): ?array {
                $document = $occurrence->order?->commercialDocument;
                if (! $document instanceof CommercialDocument) {
                    return null;
                }

                return [
                    'occurrence' => $occurrence->reference,
                    'document_id' => $document->id,
                    'document_number' => $document->document_number,
                    'issue_date' => $document->issue_date?->toDateString(),
                    'currency' => $document->currency,
                    'total' => $document->total,
                    'outstanding' => PaymentAllocationService::formatMinorUnits($this->allocations->invoiceOutstandingMinor($document)),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function outstandingBalance(ServiceContract $contract): ?string
    {
        $documents = $contract->occurrences()
            ->whereNotNull('commercial_document_id')
            ->with('order.commercialDocument')
            ->get()
            ->map(fn (RecurringServiceOccurrence $occurrence) => $occurrence->order?->commercialDocument)
            ->filter(fn ($document) => $document instanceof CommercialDocument)
            ->unique('id');

        if ($documents->isEmpty()) {
            return null;
        }

        $minor = $documents->sum(fn (CommercialDocument $document) => $this->allocations->invoiceOutstandingMinor($document));

        return PaymentAllocationService::formatMinorUnits($minor);
    }

    /** @param array<int, array<string, mixed>> $locations */
    private function syncLocations(ServiceContract $contract, array $locations): void
    {
        if ($locations === []) {
            return;
        }

        $seen = [];
        $primaryAssigned = $contract->locations()->where('is_primary', true)->exists();

        foreach ($locations as $row) {
            $label = trim((string) ($row['label'] ?? ''));
            if ($label === '' || isset($seen[$label])) {
                continue;
            }
            $seen[$label] = true;

            $contract->locations()->updateOrCreate(
                ['label' => $label],
                [
                    'address' => $this->clean($row['address'] ?? null),
                    'contact_name' => $this->clean($row['contact_name'] ?? null),
                    'contact_phone' => $this->clean($row['contact_phone'] ?? null),
                    'delivery_zone_id' => $row['delivery_zone_id'] ?? null,
                    'school_delivery_location_id' => $row['school_delivery_location_id'] ?? null,
                    'is_primary' => (bool) ($row['is_primary'] ?? false) && ! $primaryAssigned,
                ],
            );
        }
    }

    /** @param array<string, mixed> $changes */
    private function applyAmendment(ServiceContract $contract, ServiceContractAmendment $amendment): void
    {
        $changes = $amendment->changes;

        $contractFields = [];
        foreach (['title', 'end_date', 'payment_terms_days', 'payment_terms', 'contract_value', 'service_scope', 'dietary_requirements', 'service_level_commitments', 'billing_frequency'] as $field) {
            if (array_key_exists($field, $changes)) {
                $contractFields[$field] = $changes[$field];
            }
        }

        if ($contractFields !== []) {
            $contract->fill($contractFields)->save();
        }

        foreach ($changes['plans'] ?? [] as $planChange) {
            $plan = $contract->plans()->whereKey((int) ($planChange['plan_id'] ?? 0))->first();
            if (! $plan) {
                continue;
            }

            $updates = [];
            foreach (['unit_price', 'default_quantity', 'min_quantity', 'max_quantity', 'service_days', 'menu_name', 'dietary_notes'] as $field) {
                if (array_key_exists($field, $planChange)) {
                    $updates[$field] = $planChange[$field];
                }
            }

            if ($updates !== []) {
                $updates['version'] = (int) $plan->version + 1;
                $plan->fill($updates)->save();

                $plan->events()->create([
                    'actor_type' => 'staff',
                    'user_id' => $amendment->approved_by,
                    'action' => 'amended',
                    'from_status' => $plan->status,
                    'to_status' => $plan->status,
                    'metadata' => ['amendment_id' => $amendment->id, 'changes' => $updates],
                    'reason' => $amendment->summary,
                ]);
            }
        }
    }

    /**
     * Only supported amendment fields are accepted, and a plan change must
     * belong to this contract.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function normaliseAmendmentChanges(ServiceContract $contract, array $changes): array
    {
        $allowed = ['title', 'end_date', 'payment_terms_days', 'payment_terms', 'contract_value',
            'service_scope', 'dietary_requirements', 'service_level_commitments', 'billing_frequency', 'plans'];

        $filtered = array_intersect_key($changes, array_flip($allowed));

        if ($filtered === []) {
            throw new ContractRuleException('An amendment must change at least one supported contract term.');
        }

        if (isset($filtered['plans'])) {
            $planIds = $contract->plans()->pluck('id')->all();
            foreach ($filtered['plans'] as $planChange) {
                if (! in_array((int) ($planChange['plan_id'] ?? 0), $planIds, true)) {
                    throw new ContractRuleException('An amendment can only change a plan that belongs to this contract.');
                }
            }
        }

        return $filtered;
    }

    private function assertHasServiceScope(ServiceContract $contract): void
    {
        if ($contract->plans()->count() === 0) {
            throw new ContractRuleException('A contract needs at least one recurring service plan before it can be submitted.');
        }
    }

    private function assertOrganisationMatchesType(Organisation $organisation, string $type): void
    {
        if ($organisation->status !== Organisation::STATUS_ACTIVE) {
            throw new ContractRuleException('Contracts can only be created for an active organisation.');
        }

        if ($type === ServiceContract::TYPE_SCHOOL && ! $organisation->isSchool()) {
            throw new ContractRuleException('A school meal-service agreement requires a school organisation.');
        }

        if ($type === ServiceContract::TYPE_CORPORATE && $organisation->isSchool()) {
            throw new ContractRuleException('A corporate agreement requires a corporate organisation.');
        }
    }

    private function assertDateRange(mixed $start, mixed $end): void
    {
        if (! $start) {
            throw new ContractRuleException('A contract start date is required.');
        }

        if ($end && Carbon::parse((string) $end)->lt(Carbon::parse((string) $start))) {
            throw new ContractRuleException('The contract end date cannot be before its start date.');
        }
    }

    /**
     * D26-03 safe default: one active agreement of a type per organisation for
     * the same period. Overlap is checked at activation, never at drafting.
     */
    private function assertNoOverlappingContract(ServiceContract $contract): void
    {
        $start = $contract->start_date;
        $end = $contract->end_date;

        $overlap = ServiceContract::query()
            ->whereKeyNot($contract->id)
            ->where('organisation_id', $contract->organisation_id)
            ->where('contract_type', $contract->contract_type)
            ->whereIn('status', [ServiceContract::STATUS_ACTIVE, ServiceContract::STATUS_APPROVED])
            ->where(function ($query) use ($start): void {
                $query->whereNull('end_date')->orWhereDate('end_date', '>=', $start->toDateString());
            })
            ->when($end !== null, fn ($query) => $query->whereDate('start_date', '<=', $end->toDateString()))
            ->first();

        if ($overlap) {
            throw new ContractRuleException("{$overlap->reference} already covers this organisation for an overlapping period.");
        }
    }

    /** @param array<string, mixed>|null $metadata */
    private function recordEvent(
        User $actor,
        ServiceContract $contract,
        string $action,
        ?string $from,
        ?string $to,
        ?string $reason,
        ?array $metadata = null,
    ): void {
        $contract->events()->create([
            'actor_type' => 'staff',
            'user_id' => $actor->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'metadata' => $metadata,
            'reason' => $this->clean($reason),
        ]);

        $this->audit->log(
            $actor,
            'service_contract.'.$action,
            "Service contract {$contract->reference} {$action}.",
            $contract,
            $from !== null ? ['status' => $from] : null,
            ['status' => $to] + ($metadata ?? []),
        );
    }

    /** @return array<string, mixed> */
    private function snapshot(ServiceContract $contract): array
    {
        return [
            'title' => $contract->title,
            'contract_type' => $contract->contract_type,
            'status' => $contract->status,
            'start_date' => $contract->start_date?->toDateString(),
            'end_date' => $contract->end_date?->toDateString(),
            'billing_frequency' => $contract->billing_frequency,
            'price_basis' => $contract->price_basis,
            'contract_value' => $contract->contract_value,
            'payment_terms_days' => $contract->payment_terms_days,
        ];
    }

    /** @return array<string, mixed> */
    private function presentPlan($plan): array
    {
        return [
            'id' => $plan->id,
            'reference' => $plan->reference,
            'name' => $plan->name,
            'meal_type' => $plan->meal_type,
            'menu_name' => $plan->menu_name,
            'menu_item_id' => $plan->menu_item_id,
            'location' => $plan->location?->label,
            'unit_price' => $plan->unit_price,
            'default_quantity' => $plan->default_quantity,
            'frequency' => $plan->frequency,
            'service_days' => $plan->service_days,
            'start_date' => $plan->start_date?->toDateString(),
            'end_date' => $plan->end_date?->toDateString(),
            'status' => $plan->status,
            'version' => $plan->version,
        ];
    }

    /** @return array<string, mixed> */
    private function presentOccurrence(RecurringServiceOccurrence $occurrence): array
    {
        return [
            'id' => $occurrence->id,
            'reference' => $occurrence->reference,
            'service_date' => $occurrence->service_date?->toDateString(),
            'meal_type' => $occurrence->meal_type,
            'menu_name' => $occurrence->menu_name,
            'location' => $occurrence->location?->label,
            'planned_quantity' => $occurrence->planned_quantity,
            'confirmed_quantity' => $occurrence->confirmed_quantity,
            'confirmation_status' => $occurrence->confirmation_status,
            'operational_status' => $occurrence->operational_status,
            'unit_price' => $occurrence->unit_price,
            'order' => $occurrence->order ? [
                'id' => $occurrence->order->id,
                'order_number' => $occurrence->order->order_number,
                'status' => $occurrence->order->status,
            ] : null,
        ];
    }

    private function clean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}

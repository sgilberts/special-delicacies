<?php

namespace App\Services;

use App\Events\ProductionJobCreated;
use App\Models\CateringOrderDetail;
use App\Models\CateringRequest;
use App\Models\CateringRequestItem;
use App\Models\CorporateMealOrder;
use App\Models\CorporateMealOrderDay;
use App\Models\CorporateMealOrderItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductionJob;
use App\Models\ProductionJobDietaryWarning;
use App\Models\ProductionJobItem;
use App\Models\SchoolMealOrder;
use App\Models\SchoolMealOrderDay;
use App\Models\SchoolMealOrderItem;
use App\Models\SchoolMealOrderItemDietaryInstruction;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Phase 17 (P17.3) — idempotent production-job generation.
 *
 * Eligibility is decided by the existing rules of each module: the order must
 * have been accepted (confirmed or later) and, where the order is a gateway
 * order, already paid — the same rule `OrderService::updateStatus()` enforces
 * before preparation. Production never invents a deposit, threshold or credit
 * rule.
 *
 * Generation is transaction-safe and idempotent: the source row is locked for
 * update and a unique `(source_type, source_id, occurrence_key)` index makes a
 * second job impossible even under concurrent requests.
 */
class ProductionJobService
{
    /** Order statuses that make ordinary production work eligible. */
    private const ELIGIBLE_ORDER_STATUSES = [
        Order::STATUS_CONFIRMED, Order::STATUS_PREPARING, Order::STATUS_READY, Order::STATUS_OUT_FOR_DELIVERY,
    ];

    public function __construct(private readonly AuditService $audit) {}

    // ---------------------------------------------------------------------
    // Eligibility
    // ---------------------------------------------------------------------

    public function orderIsEligible(Order $order): bool
    {
        // A catering, corporate or school order is produced through its own
        // source record (one job per delivery occurrence). Its linked `orders`
        // row must not generate a second, duplicate production job.
        if ($order->catering_request_id || $order->corporate_meal_order_id || $order->school_meal_order_id) {
            return false;
        }

        if (! in_array($order->status, self::ELIGIBLE_ORDER_STATUSES, true)) {
            return false;
        }

        // Reuse the existing approved payment rule: a gateway order must be paid
        // before it can be prepared or dispatched.
        if ($order->payment_method === Order::PAYMENT_METHOD_GATEWAY
            && $order->payment_status !== Order::PAYMENT_STATUS_PAID) {
            return false;
        }

        return true;
    }

    public function cateringIsEligible(CateringRequest $request): bool
    {
        return in_array($request->status, [CateringRequest::STATUS_CONFIRMED, CateringRequest::STATUS_IN_PROGRESS], true)
            && $request->order_id !== null;
    }

    public function corporateIsEligible(CorporateMealOrder $order): bool
    {
        return $order->status === CorporateMealOrder::STATUS_APPROVED && $order->order_id !== null;
    }

    public function schoolIsEligible(SchoolMealOrder $order): bool
    {
        return $order->status === SchoolMealOrder::STATUS_APPROVED && $order->order_id !== null;
    }

    // ---------------------------------------------------------------------
    // Generation entry points
    // ---------------------------------------------------------------------

    public function generateForOrder(int|Order $order, ?User $actor = null): ?ProductionJob
    {
        return $this->generate(ProductionJob::SOURCE_ORDER, $order instanceof Order ? $order->id : $order, $actor);
    }

    public function generateForCatering(int|CateringRequest $request, ?User $actor = null): ?ProductionJob
    {
        return $this->generate(ProductionJob::SOURCE_CATERING, $request instanceof CateringRequest ? $request->id : $request, $actor);
    }

    /** One job per delivery occurrence, never one collapsed job per order. */
    public function generateForCorporate(int|CorporateMealOrder $order, ?User $actor = null): array
    {
        return $this->generate(ProductionJob::SOURCE_CORPORATE, $order instanceof CorporateMealOrder ? $order->id : $order, $actor, true);
    }

    /** One job per delivery occurrence, never one collapsed job per order. */
    public function generateForSchool(int|SchoolMealOrder $order, ?User $actor = null): array
    {
        return $this->generate(ProductionJob::SOURCE_SCHOOL, $order instanceof SchoolMealOrder ? $order->id : $order, $actor, true);
    }

    /**
     * Backfill every currently eligible source. Returns a summary of what was
     * created and what was skipped, never a silent no-op.
     *
     * @return array{created:int, skipped:int, by_source:array<string,int>}
     */
    public function generateEligible(?User $actor = null, ?string $date = null): array
    {
        $created = 0;
        $skipped = 0;
        $bySource = [];

        Order::query()
            ->whereIn('status', self::ELIGIBLE_ORDER_STATUSES)
            ->whereNull('catering_request_id')
            ->whereNull('corporate_meal_order_id')
            ->whereNull('school_meal_order_id')
            ->when($date, fn ($query) => $query->whereDate('created_at', $date))
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($actor, &$created, &$skipped, &$bySource): void {
                foreach ($orders as $order) {
                    $job = $this->generateForOrder($order, $actor);
                    $job ? $created++ : $skipped++;
                    if ($job) {
                        $bySource[ProductionJob::SOURCE_ORDER] = ($bySource[ProductionJob::SOURCE_ORDER] ?? 0) + 1;
                    }
                }
            });

        CateringRequest::query()
            ->whereIn('status', [CateringRequest::STATUS_CONFIRMED, CateringRequest::STATUS_IN_PROGRESS])
            ->orderBy('id')
            ->chunkById(100, function ($requests) use ($actor, &$created, &$skipped, &$bySource): void {
                foreach ($requests as $request) {
                    $job = $this->generateForCatering($request, $actor);
                    $job ? $created++ : $skipped++;
                    if ($job) {
                        $bySource[ProductionJob::SOURCE_CATERING] = ($bySource[ProductionJob::SOURCE_CATERING] ?? 0) + 1;
                    }
                }
            });

        CorporateMealOrder::query()
            ->where('status', CorporateMealOrder::STATUS_APPROVED)
            ->whereNotNull('order_id')
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($actor, &$created, &$skipped, &$bySource): void {
                foreach ($orders as $order) {
                    foreach ($this->generateForCorporate($order, $actor) as $job) {
                        $job ? $created++ : $skipped++;
                        if ($job) {
                            $bySource[ProductionJob::SOURCE_CORPORATE] = ($bySource[ProductionJob::SOURCE_CORPORATE] ?? 0) + 1;
                        }
                    }
                }
            });

        SchoolMealOrder::query()
            ->where('status', SchoolMealOrder::STATUS_APPROVED)
            ->whereNotNull('order_id')
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($actor, &$created, &$skipped, &$bySource): void {
                foreach ($orders as $order) {
                    foreach ($this->generateForSchool($order, $actor) as $job) {
                        $job ? $created++ : $skipped++;
                        if ($job) {
                            $bySource[ProductionJob::SOURCE_SCHOOL] = ($bySource[ProductionJob::SOURCE_SCHOOL] ?? 0) + 1;
                        }
                    }
                }
            });

        return ['created' => $created, 'skipped' => $skipped, 'by_source' => $bySource];
    }

    // ---------------------------------------------------------------------
    // Core generation
    // ---------------------------------------------------------------------

    /**
     * @return ProductionJob|array<int, ProductionJob>|null
     */
    private function generate(string $sourceType, int $sourceId, ?User $actor, bool $perOccurrence = false): ProductionJob|array|null
    {
        return match ($sourceType) {
            ProductionJob::SOURCE_ORDER => $this->generateOrderJob($sourceId, $actor),
            ProductionJob::SOURCE_CATERING => $this->generateCateringJob($sourceId, $actor),
            ProductionJob::SOURCE_CORPORATE => $this->generateCorporateJobs($sourceId, $actor),
            ProductionJob::SOURCE_SCHOOL => $this->generateSchoolJobs($sourceId, $actor),
            default => $perOccurrence ? [] : null,
        };
    }

    private function generateOrderJob(int $orderId, ?User $actor): ?ProductionJob
    {
        return DB::transaction(function () use ($orderId, $actor): ?ProductionJob {
            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->with(['items', 'organisation', 'deliveryZone'])->findOrFail($orderId);

            if (! $this->orderIsEligible($order)) {
                return null;
            }

            $existing = ProductionJob::query()
                ->where('source_type', ProductionJob::SOURCE_ORDER)
                ->where('source_id', $order->id)
                ->where('occurrence_key', 'single')
                ->first();
            if ($existing) {
                return $existing;
            }

            [$status, $timestamps] = $this->orderStatusMapping($order);

            $items = $order->items->map(fn (OrderItem $item, int $index) => [
                'source_item_type' => 'order_item',
                'source_item_id' => $item->id,
                'position' => $index + 1,
                'item_name' => $item->item_name,
                'quantity' => (int) $item->quantity,
                'notes' => $item->special_instructions,
            ])->all();

            return $this->createJob([
                'source_type' => ProductionJob::SOURCE_ORDER,
                'source_id' => $order->id,
                'source_order_id' => $order->id,
                'source_reference' => $order->order_number,
                'organisation_id' => $order->organisation_id,
                'occurrence_key' => 'single',
                'fulfilment_method' => $this->orderFulfilment($order),
                'fulfilment_date' => $order->created_at?->toDateString(),
                'required_ready_at' => null,
                'location_label' => $order->deliveryZone?->name,
                'delivery_address' => $order->delivery_address,
                'delivery_zone_id' => $order->delivery_zone_id,
                'delivery_instructions' => null,
                'customer_label' => $order->customer_name,
                'subject_label' => $order->organisation?->name,
                'preparation_notes' => $order->customer_notes,
                'status' => $status,
                'dispatch_status' => $this->initialDispatchStatus($status, $this->orderFulfilment($order)),
                'snapshot' => [
                    'captured_at' => now()->toIso8601String(),
                    'order_type' => $order->order_type,
                    'order_status_at_capture' => $order->status,
                ],
            ], $items, [], $timestamps, $actor);
        });
    }

    private function generateCateringJob(int $requestId, ?User $actor): ?ProductionJob
    {
        return DB::transaction(function () use ($requestId, $actor): ?ProductionJob {
            /** @var CateringRequest $request */
            $request = CateringRequest::query()->lockForUpdate()
                ->with(['items', 'organisation', 'detail'])
                ->findOrFail($requestId);

            if (! $this->cateringIsEligible($request) || ! $request->detail) {
                return null;
            }

            $existing = ProductionJob::query()
                ->where('source_type', ProductionJob::SOURCE_CATERING)
                ->where('source_id', $request->id)
                ->where('occurrence_key', 'single')
                ->first();
            if ($existing) {
                return $existing;
            }

            $fulfilment = $request->fulfilment_method === CateringRequest::FULFILMENT_DELIVERY
                ? ProductionJob::FULFILMENT_DELIVERY
                : ProductionJob::FULFILMENT_COLLECTION;

            [$status, $timestamps] = $this->cateringStageMapping($request->detail);

            $items = $request->items->map(fn (CateringRequestItem $item, int $index) => [
                'source_item_type' => 'catering_request_item',
                'source_item_id' => $item->id,
                'position' => $index + 1,
                'item_name' => $item->description,
                'quantity' => (int) $item->quantity,
                'notes' => $item->special_instructions ?: $item->notes,
            ])->all();

            $eventDate = $request->event_date ? Carbon::parse($request->event_date) : null;

            return $this->createJob([
                'source_type' => ProductionJob::SOURCE_CATERING,
                'source_id' => $request->id,
                'source_order_id' => $request->order_id,
                'source_reference' => $request->reference,
                'organisation_id' => $request->organisation_id,
                'occurrence_key' => 'single',
                'fulfilment_method' => $fulfilment,
                'fulfilment_date' => $eventDate?->toDateString(),
                'required_ready_at' => $eventDate && $request->service_time
                    ? $eventDate->copy()->setTimeFromTimeString($request->service_time)
                    : null,
                'service_time' => $request->service_time,
                'location_label' => $request->venue_name,
                'delivery_address' => $request->venue_address,
                'delivery_zone_id' => $request->delivery_zone_id,
                'delivery_instructions' => $request->additional_info,
                'customer_label' => $request->contact_name,
                'subject_label' => $request->organisation?->name ?? $request->event_name,
                'preparation_notes' => $request->special_instructions,
                'status' => $status,
                'dispatch_status' => $this->initialDispatchStatus($status, $fulfilment),
                'snapshot' => [
                    'captured_at' => now()->toIso8601String(),
                    'event_name' => $request->event_name,
                    'event_type' => $request->event_type,
                    'guest_count' => $request->guest_count,
                    'catering_stage_at_capture' => $request->detail->stage,
                ],
            ], $items, [], $timestamps, $actor);
        });
    }

    /** @return array<int, ProductionJob|null> */
    private function generateCorporateJobs(int $orderId, ?User $actor): array
    {
        return DB::transaction(function () use ($orderId, $actor): array {
            /** @var CorporateMealOrder $order */
            $order = CorporateMealOrder::query()->lockForUpdate()
                ->with(['days.items', 'organisation', 'order'])
                ->findOrFail($orderId);

            if (! $this->corporateIsEligible($order)) {
                return [];
            }

            $jobs = [];
            foreach ($order->days as $day) {
                $jobs[] = $this->createCorporateOccurrenceJob($order, $day, $actor);
            }

            return $jobs;
        });
    }

    private function createCorporateOccurrenceJob(CorporateMealOrder $order, CorporateMealOrderDay $day, ?User $actor): ?ProductionJob
    {
        $occurrenceKey = 'day-'.$day->id;
        $existing = ProductionJob::query()
            ->where('source_type', ProductionJob::SOURCE_CORPORATE)
            ->where('source_id', $order->id)
            ->where('occurrence_key', $occurrenceKey)
            ->first();
        if ($existing) {
            return $existing;
        }

        $fulfilment = $day->fulfilment_method === CorporateMealOrder::FULFILMENT_DELIVERY
            ? ProductionJob::FULFILMENT_DELIVERY
            : ProductionJob::FULFILMENT_COLLECTION;

        $status = $this->occurrenceStatusMapping($order->order?->status);

        $items = $day->items->map(fn (CorporateMealOrderItem $item, int $index) => [
            'source_item_type' => 'corporate_meal_order_item',
            'source_item_id' => $item->id,
            'position' => $index + 1,
            'item_name' => $item->item_name,
            'quantity' => (int) $item->quantity,
            'student_label' => null,
            'meal_group_label' => $item->recipient_name,
            'notes' => $item->notes,
        ])->all();

        return $this->createJob([
            'source_type' => ProductionJob::SOURCE_CORPORATE,
            'source_id' => $order->id,
            'source_order_id' => $order->order_id,
            'source_reference' => $order->reference,
            'organisation_id' => $order->organisation_id,
            'occurrence_key' => $occurrenceKey,
            'fulfilment_method' => $fulfilment,
            'fulfilment_date' => $day->service_date?->toDateString(),
            'required_ready_at' => null,
            'location_label' => $day->deliveryZone?->name,
            'delivery_address' => $day->delivery_address,
            'delivery_zone_id' => $day->delivery_zone_id,
            'delivery_instructions' => null,
            'customer_label' => $order->contact_name,
            'subject_label' => $order->organisation?->name,
            'preparation_notes' => $order->notes,
            'status' => $status,
            'dispatch_status' => $this->initialDispatchStatus($status, $fulfilment),
            'snapshot' => [
                'captured_at' => now()->toIso8601String(),
                'service_date' => $day->service_date?->toDateString(),
                'occurrence_key' => $day->occurrence_key,
            ],
        ], $items, [], [], $actor);
    }

    /** @return array<int, ProductionJob|null> */
    private function generateSchoolJobs(int $orderId, ?User $actor): array
    {
        return DB::transaction(function () use ($orderId, $actor): array {
            /** @var SchoolMealOrder $order */
            $order = SchoolMealOrder::query()->lockForUpdate()
                ->with([
                    'days.items.dietaryInstructions.student', 'days.items.student', 'days.items.mealGroup',
                    'days.deliveryLocation', 'days.deliveryZone', 'organisation.schoolProfile', 'order',
                ])
                ->findOrFail($orderId);

            if (! $this->schoolIsEligible($order)) {
                return [];
            }

            $jobs = [];
            foreach ($order->days as $day) {
                $jobs[] = $this->createSchoolOccurrenceJob($order, $day, $actor);
            }

            return $jobs;
        });
    }

    private function createSchoolOccurrenceJob(SchoolMealOrder $order, SchoolMealOrderDay $day, ?User $actor): ?ProductionJob
    {
        $occurrenceKey = 'day-'.$day->id;
        $existing = ProductionJob::query()
            ->where('source_type', ProductionJob::SOURCE_SCHOOL)
            ->where('source_id', $order->id)
            ->where('occurrence_key', $occurrenceKey)
            ->first();
        if ($existing) {
            return $existing;
        }

        $fulfilment = $day->fulfilment_method === SchoolMealOrder::FULFILMENT_DELIVERY
            ? ProductionJob::FULFILMENT_DELIVERY
            : ProductionJob::FULFILMENT_COLLECTION;

        $status = $this->occurrenceStatusMapping($order->order?->status);

        $items = [];
        $warnings = [];
        $critical = 0;

        foreach ($day->items as $index => $item) {
            /** @var SchoolMealOrderItem $item */
            $items[] = [
                'source_item_type' => 'school_meal_order_item',
                'source_item_id' => $item->id,
                'position' => $index + 1,
                'item_name' => $item->item_name,
                'meal_type' => $item->meal_type,
                'quantity' => (int) $item->quantity,
                'student_label' => $this->studentLabel($item),
                'meal_group_label' => $item->mealGroup?->label,
                'dietary_profile' => $item->dietary_profile,
                'notes' => $item->notes,
            ];

            foreach ($item->dietaryInstructions as $instruction) {
                /** @var SchoolMealOrderItemDietaryInstruction $instruction */
                if ($instruction->severity === SchoolMealOrderItemDietaryInstruction::SEVERITY_SAFETY_CRITICAL) {
                    $critical++;
                }
                $warnings[] = [
                    'source_item_id' => $item->id,
                    'source_type' => $instruction->source_type,
                    'source_id' => $instruction->source_id,
                    'subject_label' => $instruction->subject_label
                        ?? $instruction->student?->display_label
                        ?? $instruction->student?->school_reference,
                    'restriction_type' => $instruction->restriction_type,
                    'allergen' => $instruction->allergen,
                    'severity' => $instruction->severity,
                    'ingredients_to_avoid' => $instruction->ingredients_to_avoid,
                    'preparation_instructions' => $instruction->preparation_instructions,
                    'packaging_instructions' => $instruction->packaging_instructions,
                    'cross_contact_instructions' => $instruction->cross_contact_instructions,
                    'notes' => $instruction->notes,
                ];
            }
        }

        return $this->createJob([
            'source_type' => ProductionJob::SOURCE_SCHOOL,
            'source_id' => $order->id,
            'source_order_id' => $order->order_id,
            'source_reference' => $order->reference,
            'organisation_id' => $order->organisation_id,
            'occurrence_key' => $occurrenceKey,
            'fulfilment_method' => $fulfilment,
            'fulfilment_date' => $day->service_date?->toDateString(),
            'required_ready_at' => null,
            'location_label' => $day->deliveryLocation?->label,
            'delivery_address' => $day->delivery_address,
            'delivery_zone_id' => $day->delivery_zone_id,
            'delivery_instructions' => $day->delivery_instructions,
            'customer_label' => $order->contact_name,
            'subject_label' => $order->organisation?->name,
            'preparation_notes' => $order->organisation?->schoolProfile?->packaging_instructions,
            'status' => $status,
            'dispatch_status' => $this->initialDispatchStatus($status, $fulfilment),
            'has_safety_warnings' => $warnings !== [],
            'safety_critical_count' => $critical,
            'snapshot' => [
                'captured_at' => now()->toIso8601String(),
                'service_date' => $day->service_date?->toDateString(),
                'occurrence_key' => $day->occurrence_key,
                'school_reference' => $order->reference,
            ],
        ], $items, $warnings, [], $actor);
    }

    // ---------------------------------------------------------------------
    // Shared creation
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array<string, mixed>>  $warnings
     * @param  array<string, mixed>  $timestamps
     */
    private function createJob(array $attributes, array $items, array $warnings, array $timestamps, ?User $actor): ProductionJob
    {
        $job = $this->withUniqueReference(fn (string $reference) => ProductionJob::create([
            ...$attributes,
            ...$timestamps,
            'reference' => $reference,
            'generated_by' => $actor?->id,
            'has_safety_warnings' => $attributes['has_safety_warnings'] ?? ($warnings !== []),
            'safety_critical_count' => $attributes['safety_critical_count']
                ?? count(array_filter($warnings, fn ($w) => ($w['severity'] ?? null) === ProductionJobDietaryWarning::SEVERITY_SAFETY_CRITICAL)),
        ]));

        $bySourceItem = [];
        foreach ($items as $item) {
            $created = ProductionJobItem::create([...$item, 'production_job_id' => $job->id]);
            if (isset($item['source_item_id'])) {
                $bySourceItem[$item['source_item_id']] = $created->id;
            }
        }

        foreach ($warnings as $warning) {
            $sourceItemId = $warning['source_item_id'] ?? null;
            unset($warning['source_item_id']);
            ProductionJobDietaryWarning::create([
                ...$warning,
                'production_job_id' => $job->id,
                'production_job_item_id' => $sourceItemId ? ($bySourceItem[$sourceItemId] ?? null) : null,
            ]);
        }

        $this->recordEvent($job, 'created', null, $job->status, $actor, 'Production work created from '.$job->source_type.' source.', [
            'source_reference' => $job->source_reference,
            'items' => count($items),
            'safety_warnings' => count($warnings),
        ]);

        $this->audit->log($actor, 'production.job.created', 'Generated production job '.$job->reference, $job, null, [
            'source_type' => $job->source_type,
            'source_id' => $job->source_id,
            'status' => $job->status,
        ]);

        ProductionJobCreated::dispatch($job);

        return $job->fresh(['items', 'warnings']);
    }

    /** Retry once on the reference unique index under concurrent generation. */
    private function withUniqueReference(callable $callback): ProductionJob
    {
        $attempts = 0;
        while (true) {
            try {
                return $callback($this->nextReference());
            } catch (UniqueConstraintViolationException $exception) {
                if (++$attempts >= 5) {
                    throw $exception;
                }
            }
        }
    }

    public function nextReference(): string
    {
        $day = now()->format('Ymd');
        $sequence = ProductionJob::query()->where('reference', 'like', 'PRD-'.$day.'-%')->count() + 1;

        return sprintf('PRD-%s-%05d', $day, $sequence);
    }

    public function recordEvent(
        ProductionJob $job,
        string $eventType,
        ?string $previousStatus,
        ?string $newStatus,
        ?User $actor,
        ?string $note = null,
        array $metadata = [],
    ): void {
        DB::table('production_job_events')->insert([
            'production_job_id' => $job->id,
            'event_type' => $eventType,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'actor_type' => $actor ? 'staff' : 'system',
            'actor_id' => $actor?->id,
            'actor_label' => $actor?->name,
            'note' => $note,
            'metadata' => $metadata === [] ? null : json_encode($metadata),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ---------------------------------------------------------------------
    // Status mapping helpers
    // ---------------------------------------------------------------------

    /** @return array{0:string, 1:array<string, mixed>} */
    private function orderStatusMapping(Order $order): array
    {
        return match ($order->status) {
            Order::STATUS_PREPARING => [ProductionJob::STATUS_PREPARING, ['preparation_started_at' => now()]],
            Order::STATUS_READY => $this->orderFulfilment($order) === ProductionJob::FULFILMENT_DELIVERY
                ? [ProductionJob::STATUS_READY_FOR_DISPATCH, ['ready_at' => now()]]
                : [ProductionJob::STATUS_READY_FOR_COLLECTION, ['ready_at' => now()]],
            Order::STATUS_OUT_FOR_DELIVERY => [ProductionJob::STATUS_READY_FOR_DISPATCH, ['ready_at' => now(), 'dispatched_at' => now()]],
            default => [ProductionJob::STATUS_QUEUED, []],
        };
    }

    /** @return array{0:string, 1:array<string, mixed>} */
    private function cateringStageMapping(CateringOrderDetail $detail): array
    {
        return match ($detail->stage) {
            CateringOrderDetail::STAGE_PREPARING => [ProductionJob::STATUS_PREPARING, ['preparation_started_at' => now()]],
            CateringOrderDetail::STAGE_QUALITY_CHECK => [ProductionJob::STATUS_QUALITY_CHECK, ['preparation_completed_at' => now()]],
            CateringOrderDetail::STAGE_PACKED => [ProductionJob::STATUS_PACKAGED, ['packaged_at' => now()]],
            CateringOrderDetail::STAGE_READY_COLLECTION => [ProductionJob::STATUS_READY_FOR_COLLECTION, ['ready_at' => now()]],
            CateringOrderDetail::STAGE_READY_DISPATCH => [ProductionJob::STATUS_READY_FOR_DISPATCH, ['ready_at' => now()]],
            CateringOrderDetail::STAGE_DISPATCHED => [ProductionJob::STATUS_READY_FOR_DISPATCH, ['ready_at' => now(), 'dispatched_at' => now()]],
            CateringOrderDetail::STAGE_DELIVERED,
            CateringOrderDetail::STAGE_COLLECTED,
            CateringOrderDetail::STAGE_COMPLETED => [ProductionJob::STATUS_COMPLETED, ['completed_at' => now()]],
            default => [ProductionJob::STATUS_QUEUED, []],
        };
    }

    /**
     * Corporate and school occurrences have no per-occurrence stage of their own,
     * so they follow the linked order but never skip packaging: a batch that the
     * kitchen must label and check cannot jump straight to "packaged".
     */
    private function occurrenceStatusMapping(?string $orderStatus): string
    {
        return match ($orderStatus) {
            Order::STATUS_PREPARING => ProductionJob::STATUS_PREPARING,
            Order::STATUS_READY, Order::STATUS_OUT_FOR_DELIVERY,
            Order::STATUS_DELIVERED, Order::STATUS_COMPLETED => ProductionJob::STATUS_READY_FOR_PACKAGING,
            default => ProductionJob::STATUS_QUEUED,
        };
    }

    private function orderFulfilment(Order $order): string
    {
        return match ($order->order_type) {
            Order::TYPE_DELIVERY => ProductionJob::FULFILMENT_DELIVERY,
            Order::TYPE_PICKUP => ProductionJob::FULFILMENT_PICKUP,
            default => ProductionJob::FULFILMENT_SERVICE,
        };
    }

    private function initialDispatchStatus(string $status, string $fulfilment): ?string
    {
        if ($fulfilment !== ProductionJob::FULFILMENT_DELIVERY) {
            return null;
        }

        return match ($status) {
            ProductionJob::STATUS_PACKAGED, ProductionJob::STATUS_READY_FOR_DISPATCH => ProductionJob::DISPATCH_AWAITING,
            default => null,
        };
    }

    private function studentLabel(SchoolMealOrderItem $item): ?string
    {
        if (! $item->student) {
            return null;
        }

        return $item->student->display_label ?: $item->student->school_reference;
    }

    /**
     * Record a dietary change reported after production began: a new warning row
     * flagged for review. Existing acknowledged rows are never rewritten.
     */
    public function flagDietaryChange(ProductionJob $job, array $payload, ?User $actor): ProductionJobDietaryWarning
    {
        return DB::transaction(function () use ($job, $payload, $actor): ProductionJobDietaryWarning {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);
            if ($locked->isTerminal()) {
                throw new \DomainException('A completed or cancelled production job cannot receive a new dietary instruction.');
            }

            $warning = ProductionJobDietaryWarning::create([
                'production_job_id' => $locked->id,
                'source_type' => 'amendment',
                'subject_label' => $payload['subject_label'] ?? null,
                'restriction_type' => $payload['restriction_type'] ?? null,
                'allergen' => $payload['allergen'] ?? null,
                'severity' => $payload['severity'] ?? ProductionJobDietaryWarning::SEVERITY_ADVISORY,
                'ingredients_to_avoid' => $payload['ingredients_to_avoid'] ?? null,
                'preparation_instructions' => $payload['preparation_instructions'] ?? null,
                'packaging_instructions' => $payload['packaging_instructions'] ?? null,
                'cross_contact_instructions' => $payload['cross_contact_instructions'] ?? null,
                'notes' => $payload['notes'] ?? null,
                'requires_review' => true,
            ]);

            $previousStatus = $locked->status;
            $locked->forceFill([
                'requires_review' => true,
                'review_reason' => $payload['reason'] ?? 'Dietary requirement changed after production began.',
                'has_safety_warnings' => true,
                'safety_critical_count' => $locked->warnings()->where('severity', ProductionJobDietaryWarning::SEVERITY_SAFETY_CRITICAL)->count(),
            ])->save();

            $this->recordEvent($locked, 'dietary_change_recorded', $previousStatus, $locked->status, $actor,
                $payload['reason'] ?? 'Dietary requirement changed after production began.',
                ['warning_id' => $warning->id, 'severity' => $warning->severity]);

            return $warning;
        });
    }

    /**
     * Safe for callers that must not fail their own transaction: production
     * generation is a follow-on action, never a reason to reject a valid order.
     */
    public function attemptGeneration(string $sourceType, int $sourceId, ?User $actor = null): void
    {
        try {
            $this->generate($sourceType, $sourceId, $actor);
        } catch (Throwable $exception) {
            report($exception);
            if (app()->bound('log')) {
                app('log')->warning('Production job generation failed', [
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    // ---------------------------------------------------------------------
    // Forward-only reconciliation from the source modules
    // ---------------------------------------------------------------------

    /**
     * Called after an ordinary order status change. Generates the job when the
     * order has just become eligible, then reconciles an existing job forward.
     * Never fails the caller: a production problem must not reject a valid order.
     */
    public function attemptSyncFromOrder(Order $order, ?User $actor = null): void
    {
        try {
            $job = $this->generateForOrder($order->id, $actor);
            if (! $job) {
                return;
            }

            if ($order->status === Order::STATUS_CANCELLED) {
                $this->reconcile($job, ProductionJob::STATUS_CANCELLED, $actor, 'Source order cancelled.');

                return;
            }

            $target = match ($order->status) {
                Order::STATUS_PREPARING => ProductionJob::STATUS_PREPARING,
                Order::STATUS_READY => $job->isDelivery()
                    ? ProductionJob::STATUS_READY_FOR_DISPATCH
                    : ProductionJob::STATUS_READY_FOR_COLLECTION,
                Order::STATUS_OUT_FOR_DELIVERY => ProductionJob::STATUS_READY_FOR_DISPATCH,
                Order::STATUS_DELIVERED, Order::STATUS_COMPLETED => ProductionJob::STATUS_COMPLETED,
                default => null,
            };

            if ($target !== null) {
                $this->reconcile($job, $target, $actor, 'Reconciled from order status '.$order->status.'.');
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Called after a catering stage advance. */
    public function attemptSyncFromCatering(CateringRequest $request, ?User $actor = null): void
    {
        try {
            $job = $this->generateForCatering($request->id, $actor);
            if (! $job) {
                return;
            }

            $request->refresh()->load('detail');
            if (! $request->detail) {
                return;
            }

            [$target] = $this->cateringStageMapping($request->detail);
            $this->reconcile($job, $target, $actor, 'Reconciled from catering stage '.$request->detail->stage.'.');
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Called after a school delivery occurrence status change. */
    public function attemptSyncFromSchoolDay(SchoolMealOrderDay $day, ?User $actor = null): void
    {
        try {
            $job = ProductionJob::query()
                ->where('source_type', ProductionJob::SOURCE_SCHOOL)
                ->where('source_id', $day->school_meal_order_id)
                ->where('occurrence_key', 'day-'.$day->id)
                ->first();
            if (! $job) {
                return;
            }

            if ($day->status === SchoolMealOrderDay::STATUS_COMPLETED) {
                $this->reconcile($job, ProductionJob::STATUS_COMPLETED, $actor, 'Reconciled from school occurrence completion.');
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Forward-only reconciliation: a source module may push a job further, never
     * back. Records an audit event and notifies the customer milestone.
     */
    private function reconcile(ProductionJob $job, string $targetStatus, ?User $actor, string $note): void
    {
        $current = array_search($job->status, ProductionJob::STATUSES, true);
        $target = array_search($targetStatus, ProductionJob::STATUSES, true);

        if ($current === false || $target === false || $job->isTerminal()) {
            return;
        }

        if ($targetStatus === ProductionJob::STATUS_CANCELLED) {
            if ($job->status === ProductionJob::STATUS_CANCELLED) {
                return;
            }
            $previous = $job->status;
            $job->forceFill([
                'status' => ProductionJob::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_reason' => $note,
            ])->save();
            $this->recordEvent($job, 'cancelled', $previous, ProductionJob::STATUS_CANCELLED, $actor, $note);
            $this->broadcastProgress($job);

            return;
        }

        if ($target <= $current) {
            return;
        }

        $previous = $job->status;
        $attributes = ['status' => $targetStatus];
        if ($targetStatus === ProductionJob::STATUS_READY_FOR_DISPATCH && $job->isDelivery()) {
            $attributes['dispatch_status'] = $job->dispatch_status ?? ProductionJob::DISPATCH_AWAITING;
        }
        if ($targetStatus === ProductionJob::STATUS_COMPLETED) {
            $attributes['completed_at'] = now();
        }

        $job->forceFill($attributes)->save();
        $this->recordEvent($job, 'source_status_synced', $previous, $targetStatus, $actor, $note);
        $this->broadcastProgress($job);
    }

    /** Customer-safe milestone on the existing capability-addressed channel. */
    public function broadcastProgress(ProductionJob $job): void
    {
        $order = $job->sourceOrder ?: ($job->source_order_id ? Order::query()->find($job->source_order_id) : null);
        if ($order) {
            \App\Events\ProductionProgressUpdated::dispatch($job, $order);
        }
    }

    /** Stable, non-guessable label code for a production item. */
    public static function labelCode(ProductionJob $job, ProductionJobItem $item): string
    {
        return 'LBL-'.$job->reference.'-'.str_pad((string) $item->position, 3, '0', STR_PAD_LEFT);
    }

    /** Convenience for tests and presenters. */
    public static function shortHash(string $value): string
    {
        return strtoupper(substr(hash('sha256', $value), 0, 10));
    }

    public static function uuidSuffix(): string
    {
        return strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 8));
    }
}

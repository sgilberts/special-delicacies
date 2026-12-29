<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Organisation;
use App\Models\SchoolDeliveryLocation;
use App\Models\SchoolMealGroup;
use App\Models\SchoolMealOrder;
use App\Models\SchoolMealOrderDay;
use App\Models\SchoolMealOrderEvent;
use App\Models\SchoolMealOrderItem;
use App\Models\SchoolStudent;
use App\Models\User;
use App\Models\WeeklyMenu;
use App\Models\WeeklyMenuItem;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 14 (P14.5–P14.7) — school weekly meal ordering, approval and commercial
 * linking.
 *
 * All prices, totals, service dates and delivery fees are resolved and
 * recalculated here from canonical records. The school record never becomes a
 * second order engine: an approved record creates an ordinary `orders` row, and
 * invoices, payments and credit stay in the existing commercial-document and
 * payment-allocation architecture.
 *
 * Nothing is priced by this phase. A meal price comes from the published weekly
 * menu's snapshot; a delivery fee comes from the existing delivery zone the
 * school's delivery location is assigned to. No minimum quantity, lead time,
 * payment term or deposit percentage is invented.
 */
class SchoolMealOrderService
{
    public function __construct(
        private readonly OrganisationOrderService $organisationOrders,
        private readonly OrganisationAuthorization $authorization,
        private readonly PaymentAllocationService $allocations,
        private readonly CommercialDocumentService $documents,
        private readonly SchoolDietaryResolver $dietary,
        private readonly AuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'weekly_menu_id' => ['required', 'integer', 'exists:weekly_menus,id'],
            'contact_name' => ['required', 'string', 'min:2', 'max:120'],
            'contact_phone' => ['required', 'string', 'min:5', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'contact_email' => ['nullable', 'email', 'max:180'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
            'days' => ['required', 'array', 'min:1', 'max:28'],
            'days.*.service_date' => ['required', 'date_format:Y-m-d'],
            'days.*.fulfilment_method' => ['required', 'in:delivery,collection'],
            'days.*.school_delivery_location_id' => ['nullable', 'integer', 'exists:school_delivery_locations,id'],
            'days.*.delivery_zone_id' => ['nullable', 'integer', 'exists:delivery_zones,id'],
            'days.*.delivery_instructions' => ['nullable', 'string', 'max:1000'],
            'days.*.items' => ['required', 'array', 'min:1', 'max:100'],
            'days.*.items.*.weekly_menu_item_id' => ['required', 'integer', 'exists:weekly_menu_items,id'],
            'days.*.items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'days.*.items.*.meal_group_id' => ['nullable', 'integer', 'exists:school_meal_groups,id'],
            'days.*.items.*.student_id' => ['nullable', 'integer', 'exists:school_students,id'],
            'days.*.items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Create a school weekly meal order for the authenticated representative.
     */
    public function create(Customer $customer, int $organisationId, array $data, Request $request): SchoolMealOrder
    {
        $organisation = $this->organisationOrders->resolveForOrder($organisationId, $customer->id);
        if (! $organisation || ! $organisation->isSchool()) {
            throw new DomainException('Select the school this order is for.');
        }
        if ($organisation->status !== Organisation::STATUS_ACTIVE) {
            throw new DomainException('This school account is suspended and cannot place orders.');
        }

        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));
        if ($idempotencyKey !== '') {
            $existing = SchoolMealOrder::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                if ((int) $existing->organisation_id !== $organisationId) {
                    throw new DomainException('This submission reference is already in use.');
                }

                return $existing->fresh($this->relations());
            }
        }

        try {
            return $this->submit($customer, $organisation, $data, $request, $idempotencyKey);
        } catch (UniqueConstraintViolationException $exception) {
            // Two simultaneous submissions of the same reference: the unique
            // index lets exactly one through, and the other receives the
            // already-created order instead of a duplicate or a server error.
            if ($idempotencyKey === '') {
                throw $exception;
            }

            $existing = SchoolMealOrder::query()->where('idempotency_key', $idempotencyKey)->first();
            if (! $existing || (int) $existing->organisation_id !== $organisationId) {
                throw $exception;
            }

            return $existing->fresh($this->relations());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function submit(Customer $customer, Organisation $school, array $data, Request $request, string $idempotencyKey): SchoolMealOrder
    {
        return DB::transaction(function () use ($customer, $school, $data, $request, $idempotencyKey): SchoolMealOrder {
            /** @var WeeklyMenu|null $menu */
            $menu = WeeklyMenu::query()->lockForUpdate()->find((int) $data['weekly_menu_id']);
            if (! $menu || $menu->programme !== WeeklyMenu::PROGRAMME_SCHOOL || ! $menu->isAvailableTo($school)) {
                throw new DomainException('This school menu is not available to your school.');
            }
            if ($menu->cutoffPassed()) {
                throw new DomainException('Ordering for this weekly menu has closed.');
            }

            // Re-checked after the menu lock so a simultaneous duplicate
            // submission returns the order created by the winning request.
            if ($idempotencyKey !== '') {
                $existing = SchoolMealOrder::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing->fresh($this->relations());
                }
            }

            $itemsById = WeeklyMenuItem::query()
                ->with('category')
                ->where('weekly_menu_id', $menu->id)
                ->get()
                ->keyBy('id');

            $preparedDays = $this->prepareDays($school, $data, $menu, $itemsById);

            $subtotalMinor = 0;
            $deliveryMinor = 0;
            foreach ($preparedDays as $day) {
                $subtotalMinor += $day['subtotal_minor'];
                $deliveryMinor += $day['delivery_fee_minor'];
            }
            $totalMinor = $subtotalMinor + $deliveryMinor;

            $approvalRequired = (bool) $school->requires_order_approval;

            $order = SchoolMealOrder::create([
                'reference' => $this->uniqueReference(),
                'organisation_id' => $school->id,
                'weekly_menu_id' => $menu->id,
                'submitted_by_customer_id' => $customer->id,
                'status' => $approvalRequired ? SchoolMealOrder::STATUS_PENDING_APPROVAL : SchoolMealOrder::STATUS_APPROVED,
                'approval_required' => $approvalRequired,
                'contact_name' => trim((string) $data['contact_name']),
                'contact_phone' => trim((string) $data['contact_phone']),
                'contact_email' => isset($data['contact_email']) ? mb_strtolower(trim((string) $data['contact_email'])) : null,
                'notes' => $data['notes'] ?? null,
                'subtotal' => PaymentAllocationService::formatMinorUnits($subtotalMinor),
                'delivery_fee' => PaymentAllocationService::formatMinorUnits($deliveryMinor),
                'total' => PaymentAllocationService::formatMinorUnits($totalMinor),
                'currency' => 'GHS',
                'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                'submitted_at' => now(),
                'approved_at' => $approvalRequired ? null : now(),
            ]);

            foreach ($preparedDays as $index => $day) {
                $dayModel = $order->days()->create([
                    'service_date' => $day['service_date'],
                    'fulfilment_method' => $day['fulfilment_method'],
                    'school_delivery_location_id' => $day['school_delivery_location_id'],
                    'delivery_zone_id' => $day['delivery_zone_id'],
                    'delivery_address' => $day['delivery_address'],
                    'delivery_fee' => PaymentAllocationService::formatMinorUnits($day['delivery_fee_minor']),
                    'delivery_instructions' => $day['delivery_instructions'],
                    'position' => $index,
                    'occurrence_key' => $day['occurrence_key'],
                ]);

                foreach ($day['items'] as $position => $item) {
                    $line = $dayModel->items()->create([
                        'weekly_menu_item_id' => $item['weekly_menu_item_id'],
                        'menu_item_id' => $item['menu_item_id'],
                        'meal_group_id' => $item['meal_group_id'],
                        'student_id' => $item['student_id'],
                        'item_name' => $item['item_name'],
                        'meal_type' => $item['meal_type'],
                        'unit_price' => PaymentAllocationService::formatMinorUnits($item['unit_price_minor']),
                        'quantity' => $item['quantity'],
                        'line_total' => PaymentAllocationService::formatMinorUnits($item['line_total_minor']),
                        'dietary_profile' => $item['dietary_profile'],
                        'notes' => $item['notes'],
                        'position' => $position,
                    ]);

                    foreach ($item['dietary_instructions'] as $instruction) {
                        $line->dietaryInstructions()->create($instruction);
                    }
                }
            }

            $this->recordEvent($order, 'customer', $customer, null, 'submitted', null, $order->status, [
                'total' => $order->total,
                'service_dates' => collect($preparedDays)->pluck('service_date')->unique()->count(),
                'delivery_occurrences' => collect($preparedDays)->where('fulfilment_method', SchoolMealOrder::FULFILMENT_DELIVERY)->count(),
                'approval_required' => $approvalRequired,
            ]);

            if (! $approvalRequired) {
                $this->createOrder($order, null, $customer);
                $this->recordEvent($order, 'customer', $customer, null, 'auto_approved', SchoolMealOrder::STATUS_PENDING_APPROVAL, SchoolMealOrder::STATUS_APPROVED, [
                    'reason' => 'The school does not require internal approval.',
                ]);
            }

            return $order->fresh($this->relations());
        });
    }

    /** An authorised representative approves a pending school order. */
    public function approve(Customer $approver, SchoolMealOrder $schoolOrder, Request $request): SchoolMealOrder
    {
        return DB::transaction(function () use ($approver, $schoolOrder): SchoolMealOrder {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->findOrFail($schoolOrder->id);
            $this->assertCanDecide($approver, $locked);

            if (! $locked->isPendingApproval()) {
                throw new DomainException('Only an order awaiting approval can be approved.');
            }

            $this->createOrder($locked, null, $approver);

            $old = $locked->status;
            $locked->forceFill([
                'status' => SchoolMealOrder::STATUS_APPROVED,
                'approved_by_customer_id' => $approver->id,
                'approved_at' => now(),
            ])->save();

            $this->recordEvent($locked, 'customer', $approver, null, 'approved', $old, $locked->status, [
                'order_id' => $locked->order_id,
                'total' => $locked->total,
            ]);

            return $locked->fresh($this->relations());
        });
    }

    public function reject(Customer $approver, SchoolMealOrder $schoolOrder, string $reason, Request $request): SchoolMealOrder
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new DomainException('Record a reason for rejecting this order.');
        }

        return DB::transaction(function () use ($approver, $schoolOrder, $reason): SchoolMealOrder {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->findOrFail($schoolOrder->id);
            $this->assertCanDecide($approver, $locked);

            if (! $locked->isPendingApproval()) {
                throw new DomainException('Only an order awaiting approval can be rejected.');
            }

            $old = $locked->status;
            $locked->forceFill([
                'status' => SchoolMealOrder::STATUS_REJECTED,
                'rejected_by_customer_id' => $approver->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ])->save();

            $this->recordEvent($locked, 'customer', $approver, null, 'rejected', $old, $locked->status, ['reason' => $reason]);

            return $locked->fresh($this->relations());
        });
    }

    /**
     * Cancel an order that has not been paid or accepted. After payment the
     * controlled amendment process applies instead.
     */
    public function cancel(Customer $customer, SchoolMealOrder $schoolOrder, Request $request): SchoolMealOrder
    {
        return DB::transaction(function () use ($customer, $schoolOrder): SchoolMealOrder {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->with('order')->findOrFail($schoolOrder->id);

            $isSubmitter = (int) $locked->submitted_by_customer_id === (int) $customer->id;
            $isApprover = $this->authorization->allows($customer, $locked->organisation, 'orders.approve');
            if (! $isSubmitter && ! $isApprover) {
                throw new DomainException('You do not have permission to cancel this order.');
            }
            if (! $locked->isOpen()) {
                throw new DomainException('This order can no longer be cancelled.');
            }

            if ($locked->order) {
                // Locked: the kitchen or a payment may be changing it right now.
                $order = Order::query()->lockForUpdate()->findOrFail($locked->order_id);
                if ($order->payment_status !== Order::PAYMENT_STATUS_PENDING || $order->status !== Order::STATUS_PENDING) {
                    throw new DomainException('This order has already been accepted or paid. Use the controlled amendment process.');
                }
                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'previous_status' => $order->status,
                    'new_status' => Order::STATUS_CANCELLED,
                    'changed_by' => null,
                    'note' => 'School meal order cancelled before acceptance.',
                ]);
                $order->forceFill(['status' => Order::STATUS_CANCELLED])->save();
            }

            $old = $locked->status;
            $locked->forceFill([
                'status' => SchoolMealOrder::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();

            $this->recordEvent($locked, 'customer', $customer, null, 'cancelled', $old, $locked->status, []);

            return $locked->fresh($this->relations());
        });
    }

    /** Staff: update internal planning fields that are never shown to schools. */
    public function updateInternal(User $actor, SchoolMealOrder $schoolOrder, array $payload, Request $request): SchoolMealOrder
    {
        return DB::transaction(function () use ($actor, $schoolOrder, $payload, $request): SchoolMealOrder {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->findOrFail($schoolOrder->id);
            $changed = [];

            if (array_key_exists('internal_notes', $payload)) {
                $locked->internal_notes = $payload['internal_notes'];
                $changed[] = 'internal_notes';
            }
            if (array_key_exists('assigned_staff_id', $payload)) {
                $staffId = $payload['assigned_staff_id'];
                if ($staffId !== null && ! User::query()->whereKey($staffId)->where('is_active', true)->exists()) {
                    throw new DomainException('Select an active staff member.');
                }
                $locked->assigned_staff_id = $staffId;
                $changed[] = 'assigned_staff_id';
            }
            $locked->save();

            $this->recordEvent($locked, 'staff', null, $actor, 'internal_updated', $locked->status, $locked->status, ['fields' => $changed]);
            $this->audit->log($actor, 'school_order.internal_updated', 'Updated school order planning', $locked, null, ['fields' => $changed], $request);

            return $locked->fresh($this->relations());
        });
    }

    /** Staff: record a production or dispatch status on one delivery occurrence. */
    public function updateOccurrenceStatus(User $actor, SchoolMealOrder $schoolOrder, int $dayId, string $status, Request $request): SchoolMealOrderDay
    {
        if (! in_array($status, SchoolMealOrderDay::STATUSES, true)) {
            throw new DomainException('Unsupported delivery status.');
        }

        $day = DB::transaction(function () use ($actor, $schoolOrder, $dayId, $status, $request): SchoolMealOrderDay {
            /** @var SchoolMealOrderDay $day */
            $day = SchoolMealOrderDay::query()
                ->where('school_meal_order_id', $schoolOrder->id)
                ->lockForUpdate()
                ->findOrFail($dayId);

            $old = $day->status;
            if ($old !== $status) {
                $day->forceFill([
                    'status' => $status,
                    'dispatched_at' => $status === SchoolMealOrderDay::STATUS_DISPATCHED ? ($day->dispatched_at ?? now()) : $day->dispatched_at,
                    'completed_at' => $status === SchoolMealOrderDay::STATUS_COMPLETED ? now() : $day->completed_at,
                ])->save();

                $this->recordEvent($schoolOrder, 'staff', null, $actor, 'occurrence_'.$status, $schoolOrder->status, $schoolOrder->status, [
                    'day_id' => $day->id,
                    'from' => $old,
                    'to' => $status,
                ]);
                $this->audit->log($actor, 'school_order.occurrence_'.$status, 'Updated a school delivery occurrence', $day, ['status' => $old], ['status' => $status], $request);
            }

            return $day->fresh(['items.dietaryInstructions', 'deliveryLocation', 'deliveryZone']);
        });

        // Phase 17: reconcile the unified production job with the occurrence status.
        app(ProductionJobService::class)->attemptSyncFromSchoolDay($day, $actor);

        return $day;
    }


    /** Staff: issue the school invoice through the existing document service. */
    public function issueInvoice(User $actor, SchoolMealOrder $schoolOrder, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $schoolOrder, $request): CommercialDocument {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->with(['days.items', 'invoice'])->findOrFail($schoolOrder->id);

            if (! $locked->order) {
                throw new DomainException('Approve the school order before issuing an invoice.');
            }
            if ($locked->invoice) {
                throw new DomainException('This school order already has an invoice.');
            }
            if ($locked->quotation_id !== null && $locked->quotation
                && ! in_array($locked->quotation->status, [CommercialDocument::STATUS_CANCELLED, CommercialDocument::STATUS_VOIDED], true)) {
                throw new DomainException('This school order is being quoted. Promote the accepted quotation into an invoice instead.');
            }

            $document = $this->documents->create($actor, [
                'document_type' => CommercialDocument::TYPE_INVOICE,
                'customer_id' => $locked->submitted_by_customer_id,
                'organisation_id' => $locked->organisation_id,
                'notes' => 'School weekly meal order '.$locked->reference,
                'lines' => $this->invoiceLines($locked),
            ], $request);

            $document->forceFill(['school_meal_order_id' => $locked->id])->save();
            $document = $this->documents->issue($actor, $document, $request);

            $locked->forceFill(['invoice_id' => $document->id])->save();
            $locked->order->forceFill(['commercial_document_id' => $document->id])->save();

            $this->recordEvent($locked, 'staff', null, $actor, 'invoice_issued', $locked->status, $locked->status, [
                'invoice_id' => $document->id,
                'invoice_number' => $document->document_number,
                'total' => $document->total,
            ]);
            $this->audit->log($actor, 'school_order.invoice_issued', 'Issued a school order invoice', $document, null, [
                'school_reference' => $locked->reference, 'total' => $document->total,
            ], $request);

            return $document->fresh(['lines', 'paymentSchedules']);
        });
    }

    /**
     * Re-derive the order payment status from the canonical invoice balance.
     * Never trusts a browser-submitted figure.
     */
    public function syncPaymentStatus(SchoolMealOrder $schoolOrder): SchoolMealOrder
    {
        return DB::transaction(function () use ($schoolOrder): SchoolMealOrder {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->with(['invoice', 'order'])->findOrFail($schoolOrder->id);
            if (! $locked->invoice || ! $locked->order) {
                return $locked;
            }

            $balance = $this->allocations->balance($locked->invoice);
            $settled = PaymentAllocationService::toMinorUnits((string) $balance['settled_amount']);
            $outstanding = PaymentAllocationService::toMinorUnits((string) $balance['outstanding_balance']);

            $locked->order->forceFill([
                'payment_status' => ($settled > 0 && $outstanding === 0) ? Order::PAYMENT_STATUS_PAID : Order::PAYMENT_STATUS_PENDING,
            ])->save();

            return $locked->fresh($this->relations());
        });
    }

    /** Build the ordinary order that fulfils an approved school meal order. */
    private function createOrder(SchoolMealOrder $schoolOrder, ?User $staff, ?Customer $customer): Order
    {
        $schoolOrder->loadMissing(['days.items']);

        if ($schoolOrder->order_id !== null) {
            throw new DomainException('This school order already has an order.');
        }

        $anyDelivery = $schoolOrder->days->contains(fn (SchoolMealOrderDay $day) => $day->fulfilment_method === SchoolMealOrder::FULFILMENT_DELIVERY);
        $zoneIds = $schoolOrder->days->where('fulfilment_method', SchoolMealOrder::FULFILMENT_DELIVERY)->pluck('delivery_zone_id')->filter()->unique();
        $addresses = $schoolOrder->days->where('fulfilment_method', SchoolMealOrder::FULFILMENT_DELIVERY)->pluck('delivery_address')->filter()->unique();

        $order = Order::create([
            'order_number' => OrderService::generateOrderNumber(),
            'customer_id' => $schoolOrder->submitted_by_customer_id,
            'organisation_id' => $schoolOrder->organisation_id,
            'school_meal_order_id' => $schoolOrder->id,
            'order_type' => $anyDelivery ? Order::TYPE_DELIVERY : Order::TYPE_PICKUP,
            'delivery_zone_id' => $zoneIds->count() === 1 ? (int) $zoneIds->first() : null,
            'customer_name' => $schoolOrder->contact_name,
            'customer_phone' => $schoolOrder->contact_phone,
            'customer_email' => $schoolOrder->contact_email,
            'delivery_address' => $addresses->isNotEmpty() ? $addresses->implode(' | ') : null,
            'customer_notes' => $schoolOrder->notes,
            'status' => Order::STATUS_PENDING,
            'subtotal' => $schoolOrder->subtotal,
            'delivery_fee' => $schoolOrder->delivery_fee,
            'total' => $schoolOrder->total,
            'grand_total' => $schoolOrder->total,
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        foreach ($this->aggregatedOrderItems($schoolOrder) as $item) {
            OrderItem::create([
                'order_id' => $order->id,
                'menu_item_id' => $item['menu_item_id'],
                'item_name' => $item['item_name'],
                'unit_price' => PaymentAllocationService::formatMinorUnits($item['unit_price_minor']),
                'quantity' => $item['quantity'],
                'special_instructions' => $item['instructions'],
                'line_total' => PaymentAllocationService::formatMinorUnits($item['line_total_minor']),
            ]);
        }

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'previous_status' => null,
            'new_status' => Order::STATUS_PENDING,
            'changed_by' => $staff?->id,
            'note' => 'School weekly meal order '.$schoolOrder->reference.' submitted',
        ]);

        $schoolOrder->forceFill([
            'order_id' => $order->id,
            'order_created_at' => now(),
        ])->save();

        $this->recordEvent($schoolOrder, $staff ? 'staff' : 'customer', $customer, $staff, 'order_created', $schoolOrder->status, $schoolOrder->status, [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'total' => $schoolOrder->total,
        ]);

        return $order;
    }

    /**
     * Aggregate every service-date line into the order's item rows. The kitchen
     * keeps the per-date, per-allocation breakdown in the school tables; the
     * order row carries the financial totals the existing order engine expects.
     *
     * @return array<int, array<string, mixed>>
     */
    public function aggregatedOrderItems(SchoolMealOrder $schoolOrder): array
    {
        $schoolOrder->loadMissing(['days.items']);
        $aggregated = [];
        foreach ($schoolOrder->days as $day) {
            foreach ($day->items as $item) {
                $key = $item->item_name.'|'.$item->unit_price;
                $aggregated[$key] ??= [
                    'menu_item_id' => $item->menu_item_id,
                    'item_name' => $item->item_name,
                    'unit_price_minor' => PaymentAllocationService::toMinorUnits((string) $item->unit_price),
                    'quantity' => 0,
                    'line_total_minor' => 0,
                    'dates' => [],
                ];
                $aggregated[$key]['quantity'] += (int) $item->quantity;
                $aggregated[$key]['line_total_minor'] += PaymentAllocationService::toMinorUnits((string) $item->line_total);
                $aggregated[$key]['dates'][] = $day->service_date->toDateString().' x'.$item->quantity;
            }
        }

        return array_values(array_map(function (array $row): array {
            $row['instructions'] = 'Service dates: '.implode('; ', $row['dates']);
            unset($row['dates']);

            return $row;
        }, $aggregated));
    }

    /** @return array<int, array<string, mixed>> */
    public function invoiceLines(SchoolMealOrder $schoolOrder): array
    {
        $lines = [];
        foreach ($this->aggregatedOrderItems($schoolOrder) as $item) {
            $lines[] = [
                'menu_item_id' => $item['menu_item_id'],
                'description' => $item['item_name'],
                'detail' => $item['instructions'],
                'quantity' => $item['quantity'],
                'unit_price' => PaymentAllocationService::formatMinorUnits($item['unit_price_minor']),
            ];
        }

        // One delivery charge per actual delivery occurrence: each delivered
        // service date at its own location is a separate delivery, while any
        // number of classes or students at the same location share one charge.
        foreach (self::deliveryBreakdown($schoolOrder) as $delivery) {
            $feeMinor = PaymentAllocationService::toMinorUnits((string) $delivery['delivery_fee']);
            if ($feeMinor <= 0) {
                continue;
            }
            $lines[] = [
                'description' => 'Delivery — '.$delivery['service_date'].($delivery['delivery_zone'] ? ' — '.$delivery['delivery_zone'] : ''),
                'detail' => trim(($delivery['delivery_location'] ?? $delivery['delivery_address'] ?? 'Delivery').' · occurrence #'.$delivery['id']),
                'quantity' => 1,
                'unit_price' => PaymentAllocationService::formatMinorUnits($feeMinor),
            ];
        }

        return $lines;
    }

    /**
     * The delivery occurrences of a school order, broken down by service date
     * and delivery location. This is the single source of truth for the delivery
     * charge: one existing delivery-zone fee per occurrence. Collection
     * occurrences are never charged.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function deliveryBreakdown(SchoolMealOrder $schoolOrder): array
    {
        $schoolOrder->loadMissing(['days.deliveryZone', 'days.deliveryLocation']);

        return $schoolOrder->days
            ->filter(fn (SchoolMealOrderDay $day) => $day->fulfilment_method === SchoolMealOrder::FULFILMENT_DELIVERY)
            ->map(fn (SchoolMealOrderDay $day) => [
                'id' => $day->id,
                'occurrence' => $day->occurrence_key,
                'service_date' => $day->service_date?->toDateString(),
                'delivery_location_id' => $day->school_delivery_location_id,
                'delivery_location' => $day->deliveryLocation?->label,
                'delivery_zone_id' => $day->delivery_zone_id,
                'delivery_zone' => $day->deliveryZone?->name,
                'delivery_address' => $day->delivery_address,
                'delivery_fee' => (string) $day->delivery_fee,
                'status' => $day->status,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  \Illuminate\Support\Collection<int, WeeklyMenuItem>  $itemsById
     * @return array<int, array<string, mixed>>
     */
    private function prepareDays(Organisation $school, array $data, WeeklyMenu $menu, $itemsById): array
    {
        $prepared = [];
        $seenOccurrences = [];
        $capacityUsed = [];

        foreach (array_values($data['days'] ?? []) as $dayRow) {
            $date = Carbon::parse((string) $dayRow['service_date'])->startOfDay();
            $key = $date->toDateString();

            if ($date->lt(today())) {
                throw new DomainException('Service dates must be on or after today.');
            }
            if ($date->lt($menu->week_start->copy()->startOfDay()) || $date->gt($menu->week_end->copy()->endOfDay())) {
                throw new DomainException("{$key} is outside the published weekly menu ({$menu->week_start->toDateString()} – {$menu->week_end->toDateString()}).");
            }
            if (! $menu->servesDate($key)) {
                throw new DomainException("This menu is not served on {$key}.");
            }

            $fulfilment = (string) $dayRow['fulfilment_method'];
            $location = null;
            $zone = null;
            $deliveryFeeMinor = 0;
            $address = null;

            if ($fulfilment === SchoolMealOrder::FULFILMENT_DELIVERY) {
                $location = $this->resolveLocation($school, $dayRow['school_delivery_location_id'] ?? null);
                if (! $location) {
                    throw new DomainException("Select a delivery location for {$key}.");
                }

                $zoneId = $dayRow['delivery_zone_id'] ?? $location->delivery_zone_id;
                $zone = $zoneId
                    ? DeliveryZone::query()->whereKey((int) $zoneId)->where('is_active', true)->first()
                    : null;
                if (! $zone) {
                    throw new DomainException("No active delivery zone is assigned for {$key}. Ask the restaurant to assign one to this location.");
                }
                $deliveryFeeMinor = PaymentAllocationService::toMinorUnits((string) $zone->delivery_fee);
                $address = $this->locationAddress($location);
            }

            // One row per actual delivery occurrence: the same service date may
            // be delivered to different locations, but never twice to the same
            // one (that would charge the delivery twice for one trip).
            $occurrenceKey = SchoolMealOrderDay::occurrenceKey($key, $fulfilment, $location?->id, $zone?->id, $address);
            if (isset($seenOccurrences[$occurrenceKey])) {
                throw new DomainException("{$key} already has a delivery to this location. Combine the meals for one location into a single delivery.");
            }
            $seenOccurrences[$occurrenceKey] = true;

            $items = [];
            $subtotalMinor = 0;
            foreach (array_values($dayRow['items'] ?? []) as $itemRow) {
                /** @var WeeklyMenuItem|null $menuItem */
                $menuItem = $itemsById->get((int) $itemRow['weekly_menu_item_id']);
                if (! $menuItem) {
                    throw new DomainException('One of the selected meals is not part of this weekly menu.');
                }
                if (! $menuItem->is_enabled) {
                    throw new DomainException("{$menuItem->name} is no longer available on this menu.");
                }
                if (! $menuItem->isAvailableOn($date->dayOfWeekIso)) {
                    throw new DomainException("{$menuItem->name} is not served on {$key}.");
                }

                $quantity = (int) $itemRow['quantity'];
                if ($quantity < 1) {
                    throw new DomainException('Every selected meal needs a quantity of at least one.');
                }

                if ($menuItem->capacity !== null) {
                    $capacityUsed[$menuItem->id] = ($capacityUsed[$menuItem->id] ?? 0) + $quantity;
                    if ($capacityUsed[$menuItem->id] > (int) $menuItem->capacity) {
                        throw new DomainException("{$menuItem->name} is limited to {$menuItem->capacity} portions for this order.");
                    }
                }

                $group = $this->resolveGroup($school, $itemRow['meal_group_id'] ?? null);
                $student = $this->resolveStudent($school, $itemRow['student_id'] ?? null, $group);

                $instructions = $this->dietary->instructionsFor($school, $group, $student);
                $unitMinor = PaymentAllocationService::toMinorUnits((string) $menuItem->unit_price);
                $lineMinor = $unitMinor * $quantity;
                $subtotalMinor += $lineMinor;

                $items[] = [
                    'weekly_menu_item_id' => $menuItem->id,
                    'menu_item_id' => $menuItem->menu_item_id,
                    'meal_group_id' => $group?->id,
                    'student_id' => $student?->id,
                    'item_name' => $menuItem->name,
                    'meal_type' => $menuItem->category?->name,
                    'unit_price_minor' => $unitMinor,
                    'quantity' => $quantity,
                    'line_total_minor' => $lineMinor,
                    'dietary_profile' => $this->dietary->profileFor($instructions),
                    'notes' => $itemRow['notes'] ?? null,
                    'dietary_instructions' => $instructions,
                ];
            }

            if ($items === []) {
                throw new DomainException("Select at least one meal for {$key}.");
            }

            $prepared[] = [
                'service_date' => $key,
                'fulfilment_method' => $fulfilment,
                'school_delivery_location_id' => $location?->id,
                'delivery_zone_id' => $zone?->id,
                'delivery_address' => $address,
                'delivery_fee_minor' => $deliveryFeeMinor,
                'delivery_instructions' => $dayRow['delivery_instructions'] ?? $location?->delivery_instructions,
                'subtotal_minor' => $subtotalMinor,
                'occurrence_key' => $occurrenceKey,
                'items' => $items,
            ];
        }

        if ($prepared === []) {
            throw new DomainException('Select at least one service date for this school order.');
        }

        return $prepared;
    }

    private function resolveLocation(Organisation $school, mixed $locationId): ?SchoolDeliveryLocation
    {
        if ($locationId === null || $locationId === '') {
            return null;
        }

        $location = SchoolDeliveryLocation::query()
            ->whereKey((int) $locationId)
            ->where('organisation_id', $school->id)
            ->where('is_active', true)
            ->first();

        if (! $location) {
            throw new DomainException('That delivery location does not belong to this school.');
        }

        return $location;
    }

    private function resolveGroup(Organisation $school, mixed $groupId): ?SchoolMealGroup
    {
        if ($groupId === null || $groupId === '') {
            return null;
        }

        $group = SchoolMealGroup::query()
            ->whereKey((int) $groupId)
            ->where('organisation_id', $school->id)
            ->where('is_active', true)
            ->first();

        if (! $group) {
            throw new DomainException('That meal group does not belong to this school.');
        }

        return $group;
    }

    private function resolveStudent(Organisation $school, mixed $studentId, ?SchoolMealGroup $group): ?SchoolStudent
    {
        if ($studentId === null || $studentId === '') {
            return null;
        }

        $student = SchoolStudent::query()
            ->whereKey((int) $studentId)
            ->where('organisation_id', $school->id)
            ->where('is_active', true)
            ->first();

        if (! $student) {
            throw new DomainException('That student does not belong to this school.');
        }
        if ($group && $student->meal_group_id !== null && (int) $student->meal_group_id !== (int) $group->id) {
            throw new DomainException('That student is not in the selected meal group.');
        }

        return $student;
    }

    private function locationAddress(SchoolDeliveryLocation $location): string
    {
        return collect([
            $location->label,
            $location->address_line,
            $location->area,
            $location->city,
            $location->region,
        ])->filter(fn ($part) => trim((string) $part) !== '')->implode(', ');
    }

    private function assertCanDecide(Customer $customer, SchoolMealOrder $schoolOrder): void
    {
        $organisation = Organisation::query()->find($schoolOrder->organisation_id);
        if (! $organisation || $organisation->status !== Organisation::STATUS_ACTIVE) {
            throw new DomainException('This school account is not active.');
        }
        if (! $this->authorization->allows($customer, $organisation, 'orders.approve')) {
            throw new DomainException('You do not have permission to approve school orders.');
        }
        if ((int) $schoolOrder->submitted_by_customer_id === (int) $customer->id) {
            throw new DomainException('The representative who submitted this order cannot approve or reject it.');
        }
    }

    /** @param array<int, string> $relations */
    private function relations(): array
    {
        return [
            'days.items.dietaryInstructions', 'days.deliveryZone', 'days.deliveryLocation',
            'organisation:id,name,reference,status,type,owner_customer_id', 'weeklyMenu:id,title,week_start,week_end',
            'submitter:id,name', 'approver:id,name', 'order', 'invoice', 'quotation', 'events',
        ];
    }

    /** @param array<string, mixed> $metadata */
    public function recordEvent(
        SchoolMealOrder $schoolOrder,
        string $actorType,
        ?Customer $customer,
        ?User $user,
        string $action,
        ?string $from,
        ?string $to,
        array $metadata = [],
    ): SchoolMealOrderEvent {
        $event = SchoolMealOrderEvent::create([
            'school_meal_order_id' => $schoolOrder->id,
            'actor_type' => $actorType,
            'customer_id' => $customer?->id,
            'user_id' => $user?->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now(),
        ]);

        // Phase 18: school representatives are notified of the milestone.
        app(LifecycleNotifier::class)->schoolEvent($schoolOrder, $action, $to, $event->id);

        return $event;
    }

    private function uniqueReference(): string
    {
        do {
            $reference = 'SCH-'.now()->format('Ymd').'-'.strtoupper(Str::random(10));
        } while (SchoolMealOrder::query()->where('reference', $reference)->exists());

        return $reference;
    }
}

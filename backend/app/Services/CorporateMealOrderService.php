<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\CorporateMealOrderDay;
use App\Models\CorporateMealOrderEvent;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Organisation;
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
 * Phase 13 — corporate weekly meal ordering, approval and commercial linking.
 *
 * All prices, totals, service dates and delivery fees are resolved and
 * recalculated here from canonical records. The corporate record never becomes
 * a second order engine: an approved record creates an ordinary `orders` row,
 * and invoices/payments stay in the existing commercial-document and
 * payment-allocation architecture.
 */
class CorporateMealOrderService
{
    public function __construct(
        private readonly OrganisationOrderService $organisationOrders,
        private readonly OrganisationAuthorization $authorization,
        private readonly PaymentAllocationService $allocations,
        private readonly CommercialDocumentService $documents,
        private readonly AuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'weekly_menu_id' => ['required', 'integer', 'exists:weekly_menus,id'],
            'fulfilment_method' => ['required', 'in:delivery,collection'],
            'delivery_zone_id' => ['nullable', 'integer', 'exists:delivery_zones,id'],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'contact_name' => ['required', 'string', 'min:2', 'max:120'],
            'contact_phone' => ['required', 'string', 'min:5', 'max:30', 'regex:/^[0-9+().\-\s]+$/'],
            'contact_email' => ['nullable', 'email', 'max:180'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
            // The same service date may appear more than once when the
            // organisation is served at different locations that day. Exact
            // duplicate occurrences are rejected by the service.
            'days' => ['required', 'array', 'min:1', 'max:28'],
            'days.*.service_date' => ['required', 'date_format:Y-m-d'],
            'days.*.fulfilment_method' => ['nullable', 'in:delivery,collection'],
            'days.*.delivery_zone_id' => ['nullable', 'integer', 'exists:delivery_zones,id'],
            'days.*.delivery_address' => ['nullable', 'string', 'max:500'],
            'days.*.items' => ['required', 'array', 'min:1', 'max:50'],
            'days.*.items.*.weekly_menu_item_id' => ['required', 'integer', 'exists:weekly_menu_items,id'],
            'days.*.items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'days.*.items.*.recipient_name' => ['nullable', 'string', 'max:120'],
            'days.*.items.*.recipient_phone' => ['nullable', 'string', 'max:30'],
            'days.*.items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Create a corporate weekly meal order for the authenticated representative.
     */
    public function create(Customer $customer, int $organisationId, array $data, Request $request): CorporateMealOrder
    {
        $organisation = $this->organisationOrders->resolveForOrder($organisationId, $customer->id);
        if (! $organisation) {
            throw new DomainException('Select the organisation this order is for.');
        }
        if ($organisation->status !== Organisation::STATUS_ACTIVE) {
            throw new DomainException('This organisation is suspended and cannot place orders.');
        }

        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));
        if ($idempotencyKey !== '') {
            $existing = CorporateMealOrder::query()->where('idempotency_key', $idempotencyKey)->first();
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

            $existing = CorporateMealOrder::query()->where('idempotency_key', $idempotencyKey)->first();
            if (! $existing || (int) $existing->organisation_id !== $organisationId) {
                throw $exception;
            }

            return $existing->fresh($this->relations());
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function submit(Customer $customer, Organisation $organisation, array $data, Request $request, string $idempotencyKey): CorporateMealOrder
    {
        return DB::transaction(function () use ($customer, $organisation, $data, $request, $idempotencyKey): CorporateMealOrder {
            /** @var WeeklyMenu|null $menu */
            $menu = WeeklyMenu::query()->lockForUpdate()->find((int) $data['weekly_menu_id']);
            if (! $menu || ! $menu->isAvailableTo($organisation)) {
                throw new DomainException('This weekly menu is not available to your organisation.');
            }
            if ($menu->cutoffPassed()) {
                throw new DomainException('Ordering for this weekly menu has closed.');
            }

            // Re-checked after the menu lock so a simultaneous duplicate
            // submission returns the order created by the winning request.
            if ($idempotencyKey !== '') {
                $existing = CorporateMealOrder::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing->fresh($this->relations());
                }
            }

            $itemsById = WeeklyMenuItem::query()
                ->where('weekly_menu_id', $menu->id)
                ->get()
                ->keyBy('id');

            $preparedDays = $this->prepareDays($data, $menu, $itemsById);

            $subtotalMinor = 0;
            $deliveryMinor = 0;
            foreach ($preparedDays as $day) {
                $subtotalMinor += $day['subtotal_minor'];
                $deliveryMinor += $day['delivery_fee_minor'];
            }
            $totalMinor = $subtotalMinor + $deliveryMinor;

            $approvalRequired = (bool) $organisation->requires_order_approval;
            $anyDelivery = collect($preparedDays)->contains(fn ($day) => $day['fulfilment_method'] === CorporateMealOrder::FULFILMENT_DELIVERY);
            $orderLevelDelivery = (string) $data['fulfilment_method'] === CorporateMealOrder::FULFILMENT_DELIVERY;
            $zone = null;
            if ($anyDelivery) {
                $zoneId = $data['delivery_zone_id'] ?? collect($preparedDays)->pluck('delivery_zone_id')->filter()->first();
                $zone = $zoneId ? DeliveryZone::query()->find((int) $zoneId) : null;
            }

            $corporate = CorporateMealOrder::create([
                'reference' => $this->uniqueReference(),
                'organisation_id' => $organisation->id,
                'weekly_menu_id' => $menu->id,
                'submitted_by_customer_id' => $customer->id,
                'status' => $approvalRequired ? CorporateMealOrder::STATUS_PENDING_APPROVAL : CorporateMealOrder::STATUS_APPROVED,
                'approval_required' => $approvalRequired,
                'fulfilment_method' => $orderLevelDelivery ? CorporateMealOrder::FULFILMENT_DELIVERY : CorporateMealOrder::FULFILMENT_COLLECTION,
                'delivery_zone_id' => $zone?->id,
                'delivery_address' => $data['delivery_address'] ?? null,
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
                $dayModel = $corporate->days()->create([
                    'service_date' => $day['service_date'],
                    'fulfilment_method' => $day['fulfilment_method'],
                    'delivery_zone_id' => $day['delivery_zone_id'],
                    'delivery_address' => $day['delivery_address'],
                    'delivery_fee' => PaymentAllocationService::formatMinorUnits($day['delivery_fee_minor']),
                    'position' => $index,
                    'occurrence_key' => $day['occurrence_key'],
                ]);

                foreach ($day['items'] as $position => $item) {
                    $dayModel->items()->create([
                        'weekly_menu_item_id' => $item['weekly_menu_item_id'],
                        'menu_item_id' => $item['menu_item_id'],
                        'item_name' => $item['item_name'],
                        'unit_price' => PaymentAllocationService::formatMinorUnits($item['unit_price_minor']),
                        'quantity' => $item['quantity'],
                        'line_total' => PaymentAllocationService::formatMinorUnits($item['line_total_minor']),
                        'recipient_name' => $item['recipient_name'],
                        'recipient_phone' => $item['recipient_phone'],
                        'notes' => $item['notes'],
                        'position' => $position,
                    ]);
                }
            }

            $this->recordEvent($corporate, 'customer', $customer, null, 'submitted', null, $corporate->status, [
                'total' => $corporate->total,
                'service_dates' => collect($preparedDays)->pluck('service_date')->unique()->count(),
                'delivery_occurrences' => collect($preparedDays)->where('fulfilment_method', CorporateMealOrder::FULFILMENT_DELIVERY)->count(),
                'approval_required' => $approvalRequired,
            ]);

            if (! $approvalRequired) {
                $this->createOrder($corporate, null, $customer);
                $this->recordEvent($corporate, 'customer', $customer, null, 'auto_approved', CorporateMealOrder::STATUS_PENDING_APPROVAL, CorporateMealOrder::STATUS_APPROVED, [
                    'reason' => 'The organisation does not require internal approval.',
                ]);
            }

            return $corporate->fresh($this->relations());
        });
    }

    /** An authorised representative approves a pending corporate order. */
    public function approve(Customer $approver, CorporateMealOrder $corporate, Request $request): CorporateMealOrder
    {
        return DB::transaction(function () use ($approver, $corporate): CorporateMealOrder {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->findOrFail($corporate->id);
            $this->assertCanDecide($approver, $locked);

            if (! $locked->isPendingApproval()) {
                throw new DomainException('Only an order awaiting approval can be approved.');
            }

            $this->createOrder($locked, null, $approver);

            $old = $locked->status;
            $locked->forceFill([
                'status' => CorporateMealOrder::STATUS_APPROVED,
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

    public function reject(Customer $approver, CorporateMealOrder $corporate, string $reason, Request $request): CorporateMealOrder
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new DomainException('Record a reason for rejecting this order.');
        }

        return DB::transaction(function () use ($approver, $corporate, $reason): CorporateMealOrder {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->findOrFail($corporate->id);
            $this->assertCanDecide($approver, $locked);

            if (! $locked->isPendingApproval()) {
                throw new DomainException('Only an order awaiting approval can be rejected.');
            }

            $old = $locked->status;
            $locked->forceFill([
                'status' => CorporateMealOrder::STATUS_REJECTED,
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
    public function cancel(Customer $customer, CorporateMealOrder $corporate, Request $request): CorporateMealOrder
    {
        return DB::transaction(function () use ($customer, $corporate): CorporateMealOrder {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->with('order')->findOrFail($corporate->id);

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
                    'note' => 'Corporate meal order cancelled before acceptance.',
                ]);
                $order->forceFill(['status' => Order::STATUS_CANCELLED])->save();
            }

            $old = $locked->status;
            $locked->forceFill([
                'status' => CorporateMealOrder::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();

            $this->recordEvent($locked, 'customer', $customer, null, 'cancelled', $old, $locked->status, []);

            return $locked->fresh($this->relations());
        });
    }

    /** Staff: update internal planning fields that are never shown to customers. */
    public function updateInternal(User $actor, CorporateMealOrder $corporate, array $payload, Request $request): CorporateMealOrder
    {
        return DB::transaction(function () use ($actor, $corporate, $payload, $request): CorporateMealOrder {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->findOrFail($corporate->id);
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
            $this->audit->log($actor, 'corporate_order.internal_updated', 'Updated corporate order planning', $locked, null, ['fields' => $changed], $request);

            return $locked->fresh($this->relations());
        });
    }

    /** Staff: issue the corporate invoice through the existing document service. */
    public function issueInvoice(User $actor, CorporateMealOrder $corporate, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $corporate, $request): CommercialDocument {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->with(['days.items', 'invoice'])->findOrFail($corporate->id);

            if (! $locked->order) {
                throw new DomainException('Approve the corporate order before issuing an invoice.');
            }
            if ($locked->invoice) {
                throw new DomainException('This corporate order already has an invoice.');
            }
            if ($locked->quotation_id !== null && $locked->quotation
                && ! in_array($locked->quotation->status, [CommercialDocument::STATUS_CANCELLED, CommercialDocument::STATUS_VOIDED], true)) {
                throw new DomainException('This corporate order is being quoted. Promote the accepted quotation into an invoice instead.');
            }

            $document = $this->documents->create($actor, [
                'document_type' => CommercialDocument::TYPE_INVOICE,
                'customer_id' => $locked->submitted_by_customer_id,
                'organisation_id' => $locked->organisation_id,
                'notes' => 'Corporate weekly meal order '.$locked->reference,
                'lines' => $this->invoiceLines($locked),
            ], $request);

            $document = $this->documents->issue($actor, $document, $request);

            $locked->forceFill(['invoice_id' => $document->id])->save();
            $locked->order->forceFill(['commercial_document_id' => $document->id])->save();

            $this->recordEvent($locked, 'staff', null, $actor, 'invoice_issued', $locked->status, $locked->status, [
                'invoice_id' => $document->id,
                'invoice_number' => $document->document_number,
                'total' => $document->total,
            ]);
            $this->audit->log($actor, 'corporate_order.invoice_issued', 'Issued a corporate order invoice', $document, null, [
                'corporate_reference' => $locked->reference, 'total' => $document->total,
            ], $request);

            return $document->fresh(['lines', 'paymentSchedules']);
        });
    }

    /**
     * Re-derive the order payment status from the canonical invoice balance.
     * Never trusts a browser-submitted figure.
     */
    public function syncPaymentStatus(CorporateMealOrder $corporate): CorporateMealOrder
    {
        return DB::transaction(function () use ($corporate): CorporateMealOrder {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->with(['invoice', 'order'])->findOrFail($corporate->id);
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

    /** Build the ordinary order that fulfils an approved corporate meal order. */
    private function createOrder(CorporateMealOrder $corporate, ?User $staff, ?Customer $customer): Order
    {
        $corporate->loadMissing(['days.items']);

        if ($corporate->order_id !== null) {
            throw new DomainException('This corporate order already has an order.');
        }

        $anyDelivery = $corporate->days->contains(fn (CorporateMealOrderDay $day) => $day->fulfilment_method === CorporateMealOrder::FULFILMENT_DELIVERY);
        $zoneIds = $corporate->days->where('fulfilment_method', CorporateMealOrder::FULFILMENT_DELIVERY)->pluck('delivery_zone_id')->filter()->unique();
        $addresses = $corporate->days->where('fulfilment_method', CorporateMealOrder::FULFILMENT_DELIVERY)->pluck('delivery_address')->filter()->unique();

        $order = Order::create([
            'order_number' => OrderService::generateOrderNumber(),
            'customer_id' => $corporate->submitted_by_customer_id,
            'organisation_id' => $corporate->organisation_id,
            'corporate_meal_order_id' => $corporate->id,
            'order_type' => $anyDelivery ? Order::TYPE_DELIVERY : Order::TYPE_PICKUP,
            'delivery_zone_id' => $zoneIds->count() === 1 ? (int) $zoneIds->first() : null,
            'customer_name' => $corporate->contact_name,
            'customer_phone' => $corporate->contact_phone,
            'customer_email' => $corporate->contact_email,
            'delivery_address' => $addresses->isNotEmpty() ? $addresses->implode(' | ') : null,
            'customer_notes' => $corporate->notes,
            'status' => Order::STATUS_PENDING,
            'subtotal' => $corporate->subtotal,
            'delivery_fee' => $corporate->delivery_fee,
            'total' => $corporate->total,
            'grand_total' => $corporate->total,
            'payment_method' => Order::PAYMENT_METHOD_CASH,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        foreach ($this->aggregatedOrderItems($corporate) as $item) {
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
            'note' => 'Corporate weekly meal order '.$corporate->reference.' submitted',
        ]);

        $corporate->forceFill([
            'order_id' => $order->id,
            'order_created_at' => now(),
        ])->save();

        $this->recordEvent($corporate, $staff ? 'staff' : 'customer', $customer, $staff, 'order_created', $corporate->status, $corporate->status, [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'total' => $corporate->total,
        ]);

        return $order;
    }

    /**
     * Aggregate every service-date line into the order's item rows. The kitchen
     * keeps the per-date breakdown in the corporate day/item tables; the order
     * row carries the financial totals the existing order engine expects.
     *
     * @return array<int, array<string, mixed>>
     */
    private function aggregatedOrderItems(CorporateMealOrder $corporate): array
    {
        $aggregated = [];
        foreach ($corporate->days as $day) {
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
    private function invoiceLines(CorporateMealOrder $corporate): array
    {
        $lines = [];
        foreach ($this->aggregatedOrderItems($corporate) as $item) {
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
        // number of recipients on the same date and location share one charge.
        foreach (self::deliveryBreakdown($corporate) as $delivery) {
            $feeMinor = PaymentAllocationService::toMinorUnits((string) $delivery['delivery_fee']);
            if ($feeMinor <= 0) {
                continue;
            }
            // The line keeps the identity of the delivery occurrence it charges,
            // so an invoice can always be traced back to one actual delivery.
            $lines[] = [
                'description' => 'Delivery — '.$delivery['service_date'].($delivery['delivery_zone'] ? ' — '.$delivery['delivery_zone'] : ''),
                'detail' => trim(($delivery['delivery_address'] ?? 'Delivery').' · occurrence #'.$delivery['id']),
                'quantity' => 1,
                'unit_price' => PaymentAllocationService::formatMinorUnits($feeMinor),
            ];
        }

        return $lines;
    }

    /**
     * The delivery occurrences of a corporate order, broken down by service
     * date and delivery location. This is the single source of truth for the
     * delivery charge: one existing delivery-zone fee per occurrence.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function deliveryBreakdown(CorporateMealOrder $corporate): array
    {
        $corporate->loadMissing('days.deliveryZone');

        return $corporate->days
            ->filter(fn (CorporateMealOrderDay $day) => $day->fulfilment_method === CorporateMealOrder::FULFILMENT_DELIVERY)
            ->map(fn (CorporateMealOrderDay $day) => [
                'id' => $day->id,
                'occurrence' => $day->occurrence_key,
                'service_date' => $day->service_date?->toDateString(),
                'delivery_zone_id' => $day->delivery_zone_id,
                'delivery_zone' => $day->deliveryZone?->name,
                'delivery_address' => $day->delivery_address,
                'delivery_fee' => (string) $day->delivery_fee,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  \Illuminate\Support\Collection<int, WeeklyMenuItem>  $itemsById
     * @return array<int, array<string, mixed>>
     */
    private function prepareDays(array $data, WeeklyMenu $menu, $itemsById): array
    {
        $prepared = [];
        $seenOccurrences = [];
        $defaultFulfilment = (string) $data['fulfilment_method'];

        foreach (array_values($data['days'] ?? []) as $dayRow) {
            $date = Carbon::parse((string) $dayRow['service_date'])->startOfDay();
            $key = $date->toDateString();

            if ($date->lt(today())) {
                throw new DomainException('Service dates must be on or after today.');
            }
            if ($date->lt($menu->week_start->copy()->startOfDay()) || $date->gt($menu->week_end->copy()->endOfDay())) {
                throw new DomainException("{$key} is outside the published weekly menu ({$menu->week_start->toDateString()} – {$menu->week_end->toDateString()}).");
            }

            $fulfilment = (string) ($dayRow['fulfilment_method'] ?? $defaultFulfilment);
            $zone = null;
            $deliveryFeeMinor = 0;
            $address = $dayRow['delivery_address'] ?? $data['delivery_address'] ?? null;

            if ($fulfilment === CorporateMealOrder::FULFILMENT_DELIVERY) {
                if (! $address || trim((string) $address) === '') {
                    throw new DomainException("A delivery address is required for {$key}.");
                }
                $zoneId = $dayRow['delivery_zone_id'] ?? $data['delivery_zone_id'] ?? null;
                $zone = $zoneId ? DeliveryZone::query()->whereKey((int) $zoneId)->where('is_active', true)->first() : null;
                if (! $zone) {
                    throw new DomainException("Select an active delivery zone for {$key}.");
                }
                $deliveryFeeMinor = PaymentAllocationService::toMinorUnits((string) $zone->delivery_fee);
                $address = trim((string) $address);
            } else {
                $address = null;
            }

            // One row per actual delivery occurrence: the same service date may
            // be delivered to different locations, but never twice to the same
            // one (that would charge the delivery twice for one trip).
            $occurrenceKey = CorporateMealOrderDay::occurrenceKey($key, $fulfilment, $zone?->id, $address);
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

                $unitMinor = PaymentAllocationService::toMinorUnits((string) $menuItem->unit_price);
                $lineMinor = $unitMinor * $quantity;
                $subtotalMinor += $lineMinor;

                $items[] = [
                    'weekly_menu_item_id' => $menuItem->id,
                    'menu_item_id' => $menuItem->menu_item_id,
                    'item_name' => $menuItem->name,
                    'unit_price_minor' => $unitMinor,
                    'quantity' => $quantity,
                    'line_total_minor' => $lineMinor,
                    'recipient_name' => $itemRow['recipient_name'] ?? null,
                    'recipient_phone' => $itemRow['recipient_phone'] ?? null,
                    'notes' => $itemRow['notes'] ?? null,
                ];
            }

            if ($items === []) {
                throw new DomainException("Select at least one meal for {$key}.");
            }

            $prepared[] = [
                'service_date' => $key,
                'fulfilment_method' => $fulfilment,
                'delivery_zone_id' => $zone?->id,
                'delivery_address' => $address,
                'delivery_fee_minor' => $deliveryFeeMinor,
                'subtotal_minor' => $subtotalMinor,
                'occurrence_key' => $occurrenceKey,
                'items' => $items,
            ];
        }

        if ($prepared === []) {
            throw new DomainException('Select at least one service date for this corporate order.');
        }

        return $prepared;
    }

    private function assertCanDecide(Customer $customer, CorporateMealOrder $corporate): void
    {
        $organisation = Organisation::query()->find($corporate->organisation_id);
        if (! $organisation || $organisation->status !== Organisation::STATUS_ACTIVE) {
            throw new DomainException('This organisation is not active.');
        }
        if (! $this->authorization->allows($customer, $organisation, 'orders.approve')) {
            throw new DomainException('You do not have permission to approve corporate orders.');
        }
        if ((int) $corporate->submitted_by_customer_id === (int) $customer->id) {
            throw new DomainException('The representative who submitted this order cannot approve or reject it.');
        }
    }

    /** @param array<int, string> $relations */
    private function relations(): array
    {
        return ['days.items', 'days.deliveryZone', 'organisation:id,name,reference,status,type,owner_customer_id', 'weeklyMenu:id,title,week_start,week_end', 'submitter:id,name', 'approver:id,name', 'order', 'invoice', 'quotation', 'events'];
    }

    /** @param array<string, mixed> $metadata */
    public function recordEvent(
        CorporateMealOrder $corporate,
        string $actorType,
        ?Customer $customer,
        ?User $user,
        string $action,
        ?string $from,
        ?string $to,
        array $metadata = [],
    ): CorporateMealOrderEvent {
        $event = CorporateMealOrderEvent::create([
            'corporate_meal_order_id' => $corporate->id,
            'actor_type' => $actorType,
            'customer_id' => $customer?->id,
            'user_id' => $user?->id,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'metadata' => $metadata === [] ? null : $metadata,
            'created_at' => now(),
        ]);

        // Phase 18: organisation representatives are notified of the milestone.
        app(LifecycleNotifier::class)->corporateEvent($corporate, $action, $to, $event->id);

        return $event;
    }

    private function uniqueReference(): string
    {
        do {
            $reference = 'COR-'.now()->format('Ymd').'-'.strtoupper(Str::random(10));
        } while (CorporateMealOrder::query()->where('reference', $reference)->exists());

        return $reference;
    }
}

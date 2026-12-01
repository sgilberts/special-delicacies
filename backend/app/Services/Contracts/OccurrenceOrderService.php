<?php

namespace App\Services\Contracts;

use App\Exceptions\ContractRuleException;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\RecurringServiceOccurrence;
use App\Models\User;
use App\Services\AuditService;
use App\Services\OrderService;
use App\Services\PaymentAllocationService;
use App\Services\ProductionJobService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 26 — converts a confirmed service occurrence into an ordinary order.
 *
 * This is deliberately not a second order engine: it writes one `orders` row
 * (plus its items and status history) exactly like the Phase 13 corporate and
 * Phase 14 school intake services, preserves the contract price snapshot, and
 * then hands the order to the existing production pipeline.
 */
class OccurrenceOrderService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly ProductionJobService $production,
    ) {}

    /**
     * @return array{order: Order, created: bool}
     */
    public function generateForOccurrence(User $actor, RecurringServiceOccurrence $occurrence): array
    {
        $result = DB::transaction(function () use ($actor, $occurrence): array {
            /** @var RecurringServiceOccurrence $locked */
            $locked = RecurringServiceOccurrence::query()->whereKey($occurrence->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing(['plan.contract', 'location', 'organisation']);

            if ($locked->order_id !== null) {
                return ['order' => Order::query()->findOrFail($locked->order_id), 'created' => false];
            }

            $existing = Order::query()->where('idempotency_key', $this->idempotencyKey($locked))->first();
            if ($existing) {
                $locked->forceFill([
                    'order_id' => $existing->id,
                    'order_generated_at' => $locked->order_generated_at ?? now(),
                    'operational_status' => RecurringServiceOccurrence::OPERATIONAL_ORDER_GENERATED,
                ])->save();

                return ['order' => $existing, 'created' => false];
            }

            $plan = $locked->plan;
            $contract = $plan?->contract;

            if (! $plan || ! $contract) {
                throw new ContractRuleException('This occurrence is not attached to an active plan.');
            }

            if (! $contract->isServiceable()) {
                throw new ContractRuleException('The contract is not active; no order can be generated.');
            }

            if ($plan->status !== $plan::STATUS_ACTIVE) {
                throw new ContractRuleException('The recurring plan is not active; no order can be generated.');
            }

            if (in_array($locked->operational_status, [
                RecurringServiceOccurrence::OPERATIONAL_CANCELLED,
                RecurringServiceOccurrence::OPERATIONAL_MISSED,
            ], true)) {
                throw new ContractRuleException('A cancelled or missed occurrence cannot generate an order.');
            }

            if (! $locked->isConfirmed() || (int) $locked->confirmed_quantity < 1) {
                throw new ContractRuleException('Confirm the meal quantity before generating the order.');
            }

            if ($locked->menu_item_id === null) {
                throw new ContractRuleException('This plan has no menu item, so no order can be generated. Attach a menu item to the plan.');
            }

            $menuItem = MenuItem::query()->find($locked->menu_item_id);
            if (! $menuItem) {
                throw new ContractRuleException('The plan menu item no longer exists.');
            }
            if (! $menuItem->is_available) {
                throw new ContractRuleException("Menu item '{$menuItem->name}' is currently unavailable.");
            }

            $quantity = (int) $locked->confirmed_quantity;
            $unitPrice = (string) $locked->unit_price;
            $lineTotal = PaymentAllocationService::formatMinorUnits(
                PaymentAllocationService::toMinorUnits($unitPrice) * $quantity
            );

            $location = $locked->location;
            $delivery = $location !== null && $location->delivery_zone_id !== null && filled($location->address);

            $order = Order::create([
                'order_number' => OrderService::generateOrderNumber(),
                'customer_id' => $locked->organisation?->owner_customer_id,
                'organisation_id' => $locked->organisation_id,
                'idempotency_key' => $this->idempotencyKey($locked),
                'order_type' => $delivery ? Order::TYPE_DELIVERY : Order::TYPE_PICKUP,
                'delivery_zone_id' => $delivery ? $location->delivery_zone_id : null,
                'customer_name' => $contract->primary_contact_name,
                'customer_phone' => $contract->primary_contact_phone,
                'customer_email' => $contract->primary_contact_email,
                'delivery_address' => $delivery ? $location->address : null,
                'customer_notes' => sprintf(
                    'Recurring service %s · plan %s · %s · occurrence %s',
                    $contract->reference,
                    $plan->reference,
                    $locked->service_date?->toDateString(),
                    $locked->reference,
                ),
                'status' => Order::STATUS_PENDING,
                'subtotal' => $lineTotal,
                'delivery_fee' => '0.00',
                'total' => $lineTotal,
                'grand_total' => $lineTotal,
                'delivery_fee_payment_method' => $delivery ? 'cash_on_delivery' : null,
                'delivery_fee_payment_status' => Order::DELIVERY_FEE_NOT_APPLICABLE,
                'payment_method' => Order::PAYMENT_METHOD_CASH,
                'payment_status' => Order::PAYMENT_STATUS_PENDING,
            ]);

            OrderItem::create([
                'order_id' => $order->id,
                'menu_item_id' => $locked->menu_item_id,
                'item_name' => $locked->menu_name,
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'special_instructions' => trim(implode(' · ', array_filter([
                    'Contract '.$contract->reference,
                    $plan->dietary_notes,
                ]))),
                'line_total' => $lineTotal,
            ]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'previous_status' => null,
                'new_status' => Order::STATUS_PENDING,
                'changed_by' => $actor->id,
                'note' => 'Generated from recurring service occurrence '.$locked->reference.'.',
            ]);

            $locked->forceFill([
                'order_id' => $order->id,
                'order_generated_at' => now(),
                'operational_status' => RecurringServiceOccurrence::OPERATIONAL_ORDER_GENERATED,
            ])->save();

            $locked->events()->create([
                'actor_type' => 'staff',
                'user_id' => $actor->id,
                'action' => 'order_generated',
                'from_status' => RecurringServiceOccurrence::OPERATIONAL_CONFIRMED,
                'to_status' => RecurringServiceOccurrence::OPERATIONAL_ORDER_GENERATED,
                'metadata' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'total' => $lineTotal,
                ],
            ]);

            $this->audit->log($actor, 'recurring_occurrence.order_generated', "Occurrence {$locked->reference} generated order {$order->order_number}.", $locked, null, [
                'order_id' => $order->id,
            ]);

            return ['order' => $order, 'created' => true];
        });

        // Hand the order to the existing kitchen/production pipeline outside the
        // transaction. The sync is idempotent and never throws.
        if ($result['created']) {
            $this->production->attemptSyncFromOrder($result['order'], $actor);
            $jobId = $result['order']->productionJobs()->latest('id')->value('id');
            if ($jobId) {
                RecurringServiceOccurrence::query()->whereKey($occurrence->id)->update(['production_job_id' => $jobId]);
            }
        }

        return ['order' => $result['order']->fresh(), 'created' => $result['created']];
    }

    /**
     * Generate orders for every confirmed occurrence on a service date.
     *
     * @return array{generated: int, existing: int, skipped: int}
     */
    public function generateForDate(User $actor, Carbon|string $date, ?int $contractId = null): array
    {
        $day = Carbon::parse((string) $date)->toDateString();

        $occurrences = RecurringServiceOccurrence::query()
            ->whereDate('service_date', $day)
            ->where('confirmation_status', RecurringServiceOccurrence::CONFIRMATION_CONFIRMED)
            ->whereNull('order_id')
            ->whereNotIn('operational_status', [
                RecurringServiceOccurrence::OPERATIONAL_CANCELLED,
                RecurringServiceOccurrence::OPERATIONAL_MISSED,
            ])
            ->when($contractId !== null, fn ($query) => $query->where('service_contract_id', $contractId))
            ->orderBy('id')
            ->get();

        $generated = 0;
        $existing = 0;
        $skipped = 0;

        foreach ($occurrences as $occurrence) {
            try {
                $result = $this->generateForOccurrence($actor, $occurrence);
                $result['created'] ? $generated++ : $existing++;
            } catch (ContractRuleException) {
                $skipped++;
            }
        }

        return ['generated' => $generated, 'existing' => $existing, 'skipped' => $skipped];
    }

    private function idempotencyKey(RecurringServiceOccurrence $occurrence): string
    {
        return 'occ-'.sha1($occurrence->occurrence_key);
    }
}

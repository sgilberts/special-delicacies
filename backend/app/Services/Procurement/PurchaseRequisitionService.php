<?php

namespace App\Services\Procurement;

use App\Events\Procurement\ProcurementUpdated;
use App\Exceptions\InventoryRuleException;
use App\Models\PurchaseRequisition;
use App\Models\PurchaseRequisitionEvent;
use App\Models\PurchaseRequisitionLine;
use App\Models\StockItem;
use App\Models\StockUnit;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Inventory\Decimal;
use App\Services\Inventory\ReferenceGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Phase 21 (P1/P2, owner approved) — purchase requisitions with one approval
 * level and enforced separation: the requester can never approve their own
 * requisition, whatever permission they hold.
 */
class PurchaseRequisitionService
{
    public function __construct(private readonly AuditService $audit) {}

    public function create(User $actor, array $data): PurchaseRequisition
    {
        return DB::transaction(function () use ($actor, $data): PurchaseRequisition {
            $requisition = PurchaseRequisition::create([
                'reference' => ReferenceGenerator::make('REQ'),
                'requesting_location_id' => $data['requesting_location_id'] ?? null,
                'requested_by' => $actor->id,
                'status' => PurchaseRequisition::STATUS_DRAFT,
                'reason' => $data['reason'],
                'required_date' => $data['required_date'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->replaceLines($requisition, $data['lines']);

            $this->recordEvent($requisition, $actor, 'created', null);
            $this->audit->log($actor, 'procurement.requisition_created', "Created requisition {$requisition->reference}", $requisition);

            return $requisition->load('lines.item.baseUnit', 'lines.unit', 'requester:id,name', 'location:id,name');
        });
    }

    public function update(PurchaseRequisition $requisition, User $actor, array $data): PurchaseRequisition
    {
        if (! $requisition->isEditable()) {
            throw new InventoryRuleException('Only a draft requisition can be edited. Preserve the submitted record.');
        }

        return DB::transaction(function () use ($requisition, $actor, $data): PurchaseRequisition {
            $requisition->fill([
                'requesting_location_id' => $data['requesting_location_id'] ?? $requisition->requesting_location_id,
                'reason' => $data['reason'] ?? $requisition->reason,
                'required_date' => $data['required_date'] ?? $requisition->required_date,
                'notes' => $data['notes'] ?? $requisition->notes,
            ])->save();

            if (isset($data['lines'])) {
                $requisition->lines()->delete();
                $this->replaceLines($requisition, $data['lines']);
            }

            $this->recordEvent($requisition, $actor, 'updated', null);

            return $requisition->fresh(['lines.item.baseUnit', 'lines.unit', 'requester:id,name', 'location:id,name']);
        });
    }

    public function submit(PurchaseRequisition $requisition, User $actor): PurchaseRequisition
    {
        if ($requisition->status !== PurchaseRequisition::STATUS_DRAFT) {
            throw new InventoryRuleException('Only a draft requisition can be submitted.');
        }

        if ($requisition->lines()->count() === 0) {
            throw new InventoryRuleException('Add at least one item before submitting the requisition.');
        }

        $requisition->forceFill([
            'status' => PurchaseRequisition::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ])->save();

        $this->recordEvent($requisition, $actor, 'submitted', null);
        $this->audit->log($actor, 'procurement.requisition_submitted', "Submitted requisition {$requisition->reference}", $requisition);
        ProcurementUpdated::dispatch('purchase_requisition', $requisition->reference, $requisition->status, $requisition->id);

        return $requisition->fresh(['lines.item.baseUnit', 'lines.unit', 'requester:id,name', 'reviewer:id,name']);
    }

    public function approve(PurchaseRequisition $requisition, User $actor, ?string $notes = null): PurchaseRequisition
    {
        $this->assertReviewable($requisition, $actor);

        $requisition->forceFill([
            'status' => PurchaseRequisition::STATUS_APPROVED,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_notes' => $notes,
        ])->save();

        $this->recordEvent($requisition, $actor, 'approved', $notes);
        $this->audit->log($actor, 'procurement.requisition_approved', "Approved requisition {$requisition->reference}", $requisition, null, ['notes' => $notes]);
        ProcurementUpdated::dispatch('purchase_requisition', $requisition->reference, $requisition->status, $requisition->id);

        return $requisition->fresh(['lines.item.baseUnit', 'lines.unit', 'requester:id,name', 'reviewer:id,name']);
    }

    public function reject(PurchaseRequisition $requisition, User $actor, string $notes): PurchaseRequisition
    {
        $this->assertReviewable($requisition, $actor);

        $requisition->forceFill([
            'status' => PurchaseRequisition::STATUS_REJECTED,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_notes' => $notes,
        ])->save();

        $this->recordEvent($requisition, $actor, 'rejected', $notes);
        $this->audit->log($actor, 'procurement.requisition_rejected', "Rejected requisition {$requisition->reference}", $requisition, null, ['notes' => $notes]);
        ProcurementUpdated::dispatch('purchase_requisition', $requisition->reference, $requisition->status, $requisition->id);

        return $requisition->fresh(['lines.item.baseUnit', 'lines.unit', 'requester:id,name', 'reviewer:id,name']);
    }

    public function cancel(PurchaseRequisition $requisition, User $actor, string $reason): PurchaseRequisition
    {
        if (! in_array($requisition->status, [PurchaseRequisition::STATUS_DRAFT, PurchaseRequisition::STATUS_SUBMITTED], true)) {
            throw new InventoryRuleException('Only a draft or submitted requisition can be cancelled.');
        }

        $requisition->forceFill([
            'status' => PurchaseRequisition::STATUS_CANCELLED,
            'review_notes' => $reason,
        ])->save();

        $this->recordEvent($requisition, $actor, 'cancelled', $reason);
        $this->audit->log($actor, 'procurement.requisition_cancelled', "Cancelled requisition {$requisition->reference}", $requisition, null, ['reason' => $reason]);

        return $requisition->fresh(['lines.item.baseUnit', 'lines.unit', 'requester:id,name']);
    }

    private function assertReviewable(PurchaseRequisition $requisition, User $actor): void
    {
        if ($requisition->status !== PurchaseRequisition::STATUS_SUBMITTED) {
            throw new InventoryRuleException('Only a submitted requisition can be reviewed.');
        }

        if ((int) $requisition->requested_by === (int) $actor->id) {
            throw new InventoryRuleException('The requester cannot approve or reject their own requisition.');
        }
    }

    private function replaceLines(PurchaseRequisition $requisition, array $lines): void
    {
        if (count($lines) === 0) {
            throw new InventoryRuleException('A requisition needs at least one item.');
        }

        foreach ($lines as $line) {
            $item = StockItem::query()->find($line['stock_item_id'] ?? null);

            if (! $item || ! $item->is_active) {
                throw new InventoryRuleException('Every requisition line needs an active stock item.');
            }

            $unit = StockUnit::query()->find($line['unit_id'] ?? null);

            if (! $unit) {
                throw new InventoryRuleException('Every requisition line needs a unit.');
            }

            $quantity = Decimal::of($line['quantity'] ?? 0);

            if (Decimal::compare($quantity, '0') <= 0) {
                throw new InventoryRuleException('A requisition quantity must be greater than zero.');
            }

            PurchaseRequisitionLine::create([
                'purchase_requisition_id' => $requisition->id,
                'stock_item_id' => $item->id,
                'quantity' => Decimal::quantity($quantity),
                'unit_id' => $unit->id,
                'preferred_supplier_id' => $line['preferred_supplier_id'] ?? null,
                'notes' => $line['notes'] ?? null,
            ]);
        }
    }

    private function recordEvent(PurchaseRequisition $requisition, User $actor, string $action, ?string $notes): void
    {
        PurchaseRequisitionEvent::create([
            'purchase_requisition_id' => $requisition->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'notes' => $notes,
        ]);
    }
}

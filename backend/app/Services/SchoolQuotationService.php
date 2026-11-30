<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\SchoolMealOrder;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 (P14.7) — optional quotations for school weekly meal orders.
 *
 * Quotations are ordinary `quotation` commercial documents linked to a school
 * order; invoices are promoted with the existing promotion service. There is no
 * second quotation or invoice system: snapshots, revision history, expiry,
 * acceptance and promotion all come from the commercial-document architecture.
 *
 * Issued revisions are never overwritten: an issued quotation is cancelled and
 * a new revision is created, and an accepted quotation cannot be revised.
 */
class SchoolQuotationService
{
    public function __construct(
        private readonly CommercialDocumentService $documents,
        private readonly SchoolMealOrderService $orders,
        private readonly AuditService $audit,
    ) {}

    /**
     * Prepare (or re-prepare) the quotation for a school order.
     */
    public function prepare(User $actor, SchoolMealOrder $schoolOrder, array $input, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $schoolOrder, $input, $request): CommercialDocument {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->with(['days.items', 'quotation'])->findOrFail($schoolOrder->id);

            if ($locked->status !== SchoolMealOrder::STATUS_APPROVED) {
                throw new DomainException('Approve the school order before preparing a quotation.');
            }
            if ($locked->invoice_id !== null) {
                throw new DomainException('This school order already has an invoice.');
            }
            if ($locked->quotation && $locked->quotation->status === CommercialDocument::STATUS_ACCEPTED) {
                throw new DomainException('An accepted quotation cannot be revised. Raise a new school order for changes.');
            }

            $payload = [
                'document_type' => CommercialDocument::TYPE_QUOTATION,
                'customer_id' => $locked->submitted_by_customer_id,
                'organisation_id' => $locked->organisation_id,
                'expiry_date' => $input['expiry_date'] ?? null,
                'notes' => $input['notes'] ?? null,
                'terms' => $input['terms'] ?? null,
                'discount_amount' => $input['discount_amount'] ?? '0.00',
                'discount_description' => $input['discount_description'] ?? null,
                'lines' => $this->linesFor($locked, $input['lines'] ?? null),
            ];

            $current = $locked->quotation;
            if ($current && $current->status === CommercialDocument::STATUS_DRAFT) {
                $document = $this->documents->updateDraft($actor, $current, $payload, $request);
                $revision = (int) $current->school_revision;
            } else {
                if ($current && $current->status === CommercialDocument::STATUS_ISSUED) {
                    $this->documents->staffTransition($actor, $current, 'cancel', 'Superseded by quotation revision', $request);
                }
                $revision = $current ? (int) $current->school_revision + 1 : 1;
                $document = $this->documents->create($actor, $payload, $request);
                $document->forceFill([
                    'school_meal_order_id' => $locked->id,
                    'school_revision' => $revision,
                ])->save();
            }

            $locked->forceFill(['quotation_id' => $document->id])->save();

            $this->orders->recordEvent($locked, 'staff', null, $actor, $revision > 1 ? 'quotation_revised' : 'quotation_prepared', $locked->status, $locked->status, [
                'document_id' => $document->id,
                'document_number' => $document->document_number,
                'revision' => $revision,
                'total' => $document->total,
            ]);
            $this->audit->log($actor, 'school.quotation.prepared', 'Prepared school order quotation', $document, null, [
                'school_reference' => $locked->reference, 'revision' => $revision, 'total' => $document->total,
            ], $request);

            return $document->fresh(['lines', 'customer', 'organisation']);
        });
    }

    /** Staff issue the prepared quotation so the school can respond. */
    public function issue(User $actor, SchoolMealOrder $schoolOrder, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $schoolOrder, $request): CommercialDocument {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->with('quotation')->findOrFail($schoolOrder->id);
            $quotation = $this->quotation($locked);

            if ($quotation->status !== CommercialDocument::STATUS_DRAFT) {
                throw new DomainException('Only a draft quotation can be issued.');
            }

            $document = $this->documents->issue($actor, $quotation, $request);

            $this->orders->recordEvent($locked, 'staff', null, $actor, 'quotation_issued', $locked->status, $locked->status, [
                'document_id' => $document->id,
                'document_number' => $document->document_number,
                'total' => $document->total,
                'expiry_date' => $document->expiry_date?->toDateString(),
            ]);
            $this->audit->log($actor, 'school.quotation.issued', 'Issued school order quotation', $document, null, [
                'school_reference' => $locked->reference, 'total' => $document->total,
            ], $request);

            return $document->fresh(['lines', 'customer', 'organisation']);
        });
    }

    /**
     * Authorised representative accepts, rejects or asks for a revision of the
     * issued quotation.
     */
    public function respond(Customer $customer, SchoolMealOrder $schoolOrder, string $action, ?string $reason, Request $request): CommercialDocument
    {
        // Expiry is committed before the approval transaction so a rejected
        // approval cannot roll the expired state back to `issued`.
        $quotation = $this->quotation($schoolOrder);
        $this->documents->expireIfNeeded($quotation, $request);

        return DB::transaction(function () use ($customer, $schoolOrder, $action, $reason, $request): CommercialDocument {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->with('quotation')->findOrFail($schoolOrder->id);
            if ((int) $locked->organisation_id !== (int) $schoolOrder->organisation_id) {
                throw new DomainException('This quotation does not belong to that school.');
            }
            $quotation = $this->quotation($locked);

            $updated = $this->documents->customerTransition($customer, $quotation, $action, $reason, $request);
            if ($updated->status === CommercialDocument::STATUS_EXPIRED) {
                throw new DomainException('This quotation has expired.');
            }

            $this->orders->recordEvent($locked, 'customer', $customer, null, $action === 'accept' ? 'quotation_accepted' : 'quotation_declined', $locked->status, $locked->status, [
                'document_id' => $updated->id,
                'document_number' => $updated->document_number,
                'reason' => $reason,
            ]);

            return $updated;
        });
    }

    /** Promote the accepted quotation into an issued invoice. */
    public function promote(User $actor, SchoolMealOrder $schoolOrder, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $schoolOrder, $request): CommercialDocument {
            /** @var SchoolMealOrder $locked */
            $locked = SchoolMealOrder::query()->lockForUpdate()->with(['quotation', 'invoice', 'order'])->findOrFail($schoolOrder->id);

            if ($locked->invoice) {
                return $locked->invoice->fresh(['lines']);
            }

            $quotation = $this->quotation($locked);
            if ($quotation->status !== CommercialDocument::STATUS_ACCEPTED) {
                throw new DomainException('Only an accepted quotation can be promoted to an invoice.');
            }

            $invoice = $this->documents->promoteQuotation($actor, $quotation, $request);
            $invoice = $this->documents->issue($actor, $invoice, $request);
            $invoice->forceFill(['school_meal_order_id' => $locked->id])->save();

            $locked->forceFill(['invoice_id' => $invoice->id])->save();
            if ($locked->order) {
                $locked->order->forceFill(['commercial_document_id' => $invoice->id])->save();
            }

            $this->orders->recordEvent($locked, 'staff', null, $actor, 'invoice_issued', $locked->status, $locked->status, [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->document_number,
                'quotation_id' => $quotation->id,
                'total' => $invoice->total,
            ]);
            $this->audit->log($actor, 'school.invoice.promoted', 'Promoted an accepted school quotation to an invoice', $invoice, null, [
                'school_reference' => $locked->reference, 'quotation_id' => $quotation->id, 'total' => $invoice->total,
            ], $request);

            return $invoice->fresh(['lines', 'paymentSchedules']);
        });
    }

    /**
     * Accept staff-adjusted lines, or fall back to the school order's own meal
     * lines. Prices are validated and totals recalculated by the
     * commercial-document service.
     *
     * @return array<int, array<string, mixed>>
     */
    private function linesFor(SchoolMealOrder $schoolOrder, ?array $lines): array
    {
        if ($lines === null) {
            $lines = $this->defaultLines($schoolOrder);
        }
        if ($lines === []) {
            throw new DomainException('A quotation needs at least one line.');
        }

        $prepared = [];
        foreach (array_values($lines) as $line) {
            $description = trim((string) ($line['description'] ?? ''));
            if ($description === '') {
                throw new DomainException('Every quotation line needs a description.');
            }
            $quantity = (int) ($line['quantity'] ?? 0);
            if ($quantity < 1) {
                throw new DomainException('Every quotation line needs a quantity of at least one.');
            }
            $unitPrice = (string) ($line['unit_price'] ?? '');
            if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $unitPrice)) {
                throw new DomainException('Every quotation line needs a valid unit price.');
            }

            $prepared[] = [
                'menu_item_id' => isset($line['menu_item_id']) ? (int) $line['menu_item_id'] : null,
                'description' => $description,
                'detail' => isset($line['detail']) ? trim((string) $line['detail']) : null,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
            ];
        }

        return $prepared;
    }

    /**
     * Default quotation lines: every meal line with its service date and its
     * class or student allocation, plus the delivery occurrences the order
     * actually incurs.
     *
     * @return array<int, array<string, mixed>>
     */
    private function defaultLines(SchoolMealOrder $schoolOrder): array
    {
        $schoolOrder->loadMissing(['days.items.mealGroup', 'days.items.student']);
        $lines = [];
        foreach ($schoolOrder->days as $day) {
            foreach ($day->items as $item) {
                $allocation = $item->student?->display_label ?? $item->mealGroup?->label ?? 'Whole school';
                $lines[] = [
                    'menu_item_id' => $item->menu_item_id,
                    'description' => $item->item_name,
                    'detail' => $day->service_date?->toDateString().' · '.$allocation,
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (string) $item->unit_price,
                ];
            }
        }

        // One delivery charge per actual delivery occurrence, exactly as the
        // invoice charges it: a quotation the school accepts must total the same
        // as the invoice it is promoted to. Collection occurrences are free.
        foreach (SchoolMealOrderService::deliveryBreakdown($schoolOrder) as $delivery) {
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

    private function quotation(SchoolMealOrder $schoolOrder): CommercialDocument
    {
        if ($schoolOrder->quotation_id === null) {
            throw new DomainException('This school order has no quotation.');
        }

        $quotation = CommercialDocument::query()->with('lines')->find($schoolOrder->quotation_id);
        if (! $quotation) {
            throw new DomainException('This school order has no quotation.');
        }

        return $quotation;
    }
}

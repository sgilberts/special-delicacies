<?php

namespace App\Services;

use App\Models\CateringRequest;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12 — catering quotations on top of the accepted commercial document
 * architecture. Quotations are ordinary `quotation` documents linked to a
 * catering request; invoices are promoted with the existing service.
 */
class CateringQuotationService
{
    public function __construct(
        private readonly CommercialDocumentService $documents,
        private readonly CommercialDocumentScheduleService $schedules,
        private readonly CateringRequestService $requests,
        private readonly AuditService $audit,
    ) {}

    /**
     * Prepare (or re-prepare) the quotation for a request.
     *
     * A draft is edited in place. An issued quotation is never overwritten: it is
     * cancelled and a new revision is created. An accepted quotation cannot be
     * revised at all.
     */
    public function prepare(User $actor, CateringRequest $catering, array $input, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $catering, $input, $request): CommercialDocument {
            /** @var CateringRequest $locked */
            $locked = CateringRequest::query()->lockForUpdate()->with(['items', 'quotation'])->findOrFail($catering->id);

            if ($locked->customer_id === null) {
                throw new DomainException('Link the request to a registered customer before preparing a quotation.');
            }
            if (in_array($locked->status, [CateringRequest::STATUS_COMPLETED, CateringRequest::STATUS_DECLINED, CateringRequest::STATUS_CANCELLED], true)) {
                throw new DomainException('This request is closed and cannot be quoted.');
            }
            if ($locked->quotation && $locked->quotation->status === CommercialDocument::STATUS_ACCEPTED) {
                throw new DomainException('An accepted quotation cannot be revised. Raise a new request for changes.');
            }

            $lines = $this->linesFor($locked, $input['lines'] ?? null);
            $payload = [
                'document_type' => CommercialDocument::TYPE_QUOTATION,
                'customer_id' => $locked->customer_id,
                'organisation_id' => $locked->organisation_id,
                'expiry_date' => $input['expiry_date'] ?? null,
                'notes' => $input['notes'] ?? null,
                'terms' => $input['terms'] ?? null,
                'discount_amount' => $input['discount_amount'] ?? '0.00',
                'discount_description' => $input['discount_description'] ?? null,
                'lines' => $lines,
            ];

            $current = $locked->quotation;
            if ($current && $current->status === CommercialDocument::STATUS_DRAFT) {
                $document = $this->documents->updateDraft($actor, $current, $payload, $request);
                $revision = (int) $current->catering_revision;
            } else {
                if ($current && $current->status === CommercialDocument::STATUS_ISSUED) {
                    $this->documents->staffTransition($actor, $current, 'cancel', 'Superseded by quotation revision', $request);
                }
                $revision = $current ? (int) $current->catering_revision + 1 : 1;
                $document = $this->documents->create($actor, $payload, $request);
                $document->forceFill([
                    'catering_request_id' => $locked->id,
                    'catering_revision' => $revision,
                ])->save();
            }

            $old = $locked->status;
            $locked->forceFill([
                'quotation_id' => $document->id,
                'status' => CateringRequest::STATUS_QUOTATION_PREPARATION,
                'reviewed_at' => $locked->reviewed_at ?? now(),
                'internal_notes' => $input['internal_notes'] ?? $locked->internal_notes,
            ])->save();

            $this->requests->recordEvent($locked, 'staff', $actor, $revision > 1 ? 'quotation_revised' : 'quotation_prepared', $old, $locked->status, $request, [
                'document_id' => $document->id,
                'document_number' => $document->document_number,
                'revision' => $revision,
                'total' => $document->total,
            ]);
            $this->audit->log($actor, 'catering.quotation.prepared', 'Prepared catering quotation', $document, null, ['revision' => $revision, 'total' => $document->total], $request);

            return $document->fresh(['lines', 'customer', 'organisation']);
        });
    }

    public function issue(User $actor, CateringRequest $catering, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $catering, $request): CommercialDocument {
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);
            $quotation = $this->quotation($locked);
            $document = $this->documents->issue($actor, $quotation, $request);

            $old = $locked->status;
            $locked->forceFill([
                'status' => CateringRequest::STATUS_QUOTATION_ISSUED,
                'quoted_at' => now(),
            ])->save();

            $this->requests->recordEvent($locked, 'staff', $actor, 'quotation_issued', $old, $locked->status, $request, [
                'document_id' => $document->id,
                'document_number' => $document->document_number,
                'total' => $document->total,
                'expiry_date' => $document->expiry_date?->toDateString(),
            ]);

            return $document;
        });
    }

    /** Customer or authorised organisation representative approves or declines. */
    public function respond(Customer $customer, CateringRequest $catering, string $action, ?string $reason, Request $request): CateringRequest
    {
        // Expiry is committed before the approval transaction so a rejected
        // approval cannot roll the expired state back to `issued`.
        $this->documents->expireIfNeeded($this->quotation($catering), $request);

        return DB::transaction(function () use ($customer, $catering, $action, $reason, $request): CateringRequest {
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);
            $quotation = $this->quotation($locked);

            $updated = $this->documents->customerTransition($customer, $quotation, $action, $reason, $request);
            if ($updated->status === CommercialDocument::STATUS_EXPIRED) {
                throw new DomainException('This quotation has expired.');
            }

            $old = $locked->status;
            if ($action === 'accept') {
                if (! $locked->canTransitionTo(CateringRequest::STATUS_AWAITING_PAYMENT)) {
                    throw new DomainException('This request is not awaiting customer approval.');
                }
                // The invoice is promoted and issued by authorised staff, so the
                // customer's approval never fabricates a staff-authored document.
                $locked->forceFill([
                    'status' => CateringRequest::STATUS_AWAITING_PAYMENT,
                    'approved_at' => now(),
                ])->save();
                $this->requests->recordEvent($locked, 'customer', $customer, 'quotation_approved', $old, $locked->status, $request, [
                    'quotation_id' => $quotation->id,
                    'quotation_number' => $quotation->document_number,
                    'revision' => $quotation->catering_revision,
                    'comment' => $reason,
                ]);
            } else {
                if (! $locked->canTransitionTo(CateringRequest::STATUS_DECLINED)) {
                    throw new DomainException('This request is not awaiting customer approval.');
                }
                $locked->forceFill([
                    'status' => CateringRequest::STATUS_DECLINED,
                    'decline_reason' => $reason,
                ])->save();
                $this->requests->recordEvent($locked, 'customer', $customer, 'quotation_declined', $old, $locked->status, $request, [
                    'quotation_id' => $quotation->id,
                    'revision' => $quotation->catering_revision,
                    'reason' => $reason,
                ]);
            }

            return $locked->fresh(['items', 'quotation.lines', 'invoice']);
        });
    }

    public function issueInvoice(User $actor, CateringRequest $catering, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $catering, $request): CommercialDocument {
            $locked = CateringRequest::query()->lockForUpdate()->findOrFail($catering->id);
            $invoice = $locked->invoice;
            if (! $invoice) {
                $quotation = $this->quotation($locked);
                if ($quotation->status !== CommercialDocument::STATUS_ACCEPTED) {
                    throw new DomainException('The quotation must be approved before an invoice can be raised.');
                }
                $invoice = $this->documents->promoteQuotation($actor, $quotation, $request);
                $locked->forceFill(['invoice_id' => $invoice->id])->save();
            }
            if ($invoice->status !== CommercialDocument::STATUS_DRAFT) {
                return $invoice;
            }
            $issued = $this->documents->issue($actor, $invoice, $request);
            $this->requests->recordEvent($locked, 'staff', $actor, 'invoice_issued', $locked->status, $locked->status, $request, [
                'invoice_id' => $issued->id,
                'invoice_number' => $issued->document_number,
            ]);

            return $issued;
        });
    }

    /** Configure the configurable deposit / instalment schedule on the invoice. */
    public function schedule(User $actor, CateringRequest $catering, array $rows, Request $request): array
    {
        $locked = CateringRequest::query()->findOrFail($catering->id);
        $invoice = $locked->invoice;
        if (! $invoice || $invoice->status !== CommercialDocument::STATUS_ISSUED) {
            throw new DomainException('Issue the invoice before configuring its payment schedule.');
        }

        $summary = $this->schedules->replace($actor, $invoice, $rows, $request);
        $this->requests->recordEvent($locked, 'staff', $actor, 'payment_schedule_updated', $locked->status, $locked->status, $request, [
            'schedules' => $summary['schedules'],
        ]);

        return $summary;
    }

    public function quotation(CateringRequest $catering): CommercialDocument
    {
        $quotation = $catering->quotation;
        if (! $quotation) {
            throw new DomainException('No quotation has been prepared for this request.');
        }

        return $quotation;
    }

    /**
     * Build quotation lines from staff overrides, or from the request snapshot.
     * Menu item prices always come from the catalogue on the server.
     *
     * @return array<int, array<string, mixed>>
     */
    private function linesFor(CateringRequest $catering, ?array $overrides): array
    {
        $lines = [];
        if ($overrides !== null) {
            foreach (array_values($overrides) as $row) {
                $lines[] = [
                    'menu_item_id' => $row['menu_item_id'] ?? null,
                    'description' => $row['description'] ?? null,
                    'detail' => $row['detail'] ?? null,
                    'quantity' => $row['quantity'],
                    'unit_price' => $row['unit_price'] ?? null,
                ];
            }
        } else {
            foreach ($catering->items as $item) {
                $lines[] = [
                    'menu_item_id' => $item->menu_item_id,
                    'description' => $item->description,
                    'detail' => $item->notes,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                ];
            }
        }

        if ($catering->fulfilment_method === CateringRequest::FULFILMENT_DELIVERY) {
            $zone = $catering->delivery_zone_id ? DeliveryZone::query()->find($catering->delivery_zone_id) : null;
            $feeMinor = $zone ? (int) round((float) $zone->delivery_fee * 100) : 0;
            if ($feeMinor > 0) {
                $lines[] = [
                    'description' => 'Delivery — '.($zone?->name ?? 'event venue'),
                    'quantity' => '1.000',
                    'unit_price' => number_format($feeMinor / 100, 2, '.', ''),
                ];
            }
        }

        if ($lines === []) {
            throw new DomainException('The quotation needs at least one menu item.');
        }

        return $lines;
    }
}

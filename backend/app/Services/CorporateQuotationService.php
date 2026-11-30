<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\CorporateMealOrder;
use App\Models\Customer;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 13 — optional quotations for bespoke corporate weekly meal orders.
 *
 * Quotations are ordinary `quotation` commercial documents linked to a
 * corporate order; invoices are promoted with the existing promotion service.
 * There is no second quotation or invoice system: snapshots, revision history,
 * expiry, acceptance and promotion all come from the commercial-document
 * architecture.
 */
class CorporateQuotationService
{
    public function __construct(
        private readonly CommercialDocumentService $documents,
        private readonly CorporateMealOrderService $orders,
        private readonly AuditService $audit,
    ) {}

    /**
     * Prepare (or re-prepare) the quotation for a corporate order.
     *
     * A draft is edited in place. An issued quotation is never overwritten: it is
     * cancelled and a new revision is created. An accepted quotation cannot be
     * revised at all.
     */
    public function prepare(User $actor, CorporateMealOrder $corporate, array $input, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $corporate, $input, $request): CommercialDocument {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->with(['days.items', 'quotation'])->findOrFail($corporate->id);

            if ($locked->status !== CorporateMealOrder::STATUS_APPROVED) {
                throw new DomainException('Approve the corporate order before preparing a quotation.');
            }
            if ($locked->invoice_id !== null) {
                throw new DomainException('This corporate order already has an invoice.');
            }
            if ($locked->quotation && $locked->quotation->status === CommercialDocument::STATUS_ACCEPTED) {
                throw new DomainException('An accepted quotation cannot be revised. Raise a new corporate order for changes.');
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
                $revision = (int) $current->corporate_revision;
            } else {
                if ($current && $current->status === CommercialDocument::STATUS_ISSUED) {
                    $this->documents->staffTransition($actor, $current, 'cancel', 'Superseded by quotation revision', $request);
                }
                $revision = $current ? (int) $current->corporate_revision + 1 : 1;
                $document = $this->documents->create($actor, $payload, $request);
                $document->forceFill([
                    'corporate_meal_order_id' => $locked->id,
                    'corporate_revision' => $revision,
                ])->save();
            }

            $locked->forceFill(['quotation_id' => $document->id])->save();

            $this->orders->recordEvent($locked, 'staff', null, $actor, $revision > 1 ? 'quotation_revised' : 'quotation_prepared', $locked->status, $locked->status, [
                'document_id' => $document->id,
                'document_number' => $document->document_number,
                'revision' => $revision,
                'total' => $document->total,
            ]);
            $this->audit->log($actor, 'corporate.quotation.prepared', 'Prepared corporate order quotation', $document, null, [
                'corporate_reference' => $locked->reference, 'revision' => $revision, 'total' => $document->total,
            ], $request);

            return $document->fresh(['lines', 'customer', 'organisation']);
        });
    }

    /** Staff issue the prepared quotation so the representative can respond. */
    public function issue(User $actor, CorporateMealOrder $corporate, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $corporate, $request): CommercialDocument {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->with('quotation')->findOrFail($corporate->id);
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
            $this->audit->log($actor, 'corporate.quotation.issued', 'Issued corporate order quotation', $document, null, [
                'corporate_reference' => $locked->reference, 'total' => $document->total,
            ], $request);

            return $document->fresh(['lines', 'customer', 'organisation']);
        });
    }

    /**
     * Authorised representative accepts, rejects or asks for a revision of the
     * issued quotation. "Request revision" declines with a reason; staff then
     * prepare a new revision.
     */
    public function respond(Customer $customer, CorporateMealOrder $corporate, string $action, ?string $reason, Request $request): CommercialDocument
    {
        // Expiry is committed before the approval transaction so a rejected
        // approval cannot roll the expired state back to `issued`.
        $quotation = $this->quotation($corporate);
        $this->documents->expireIfNeeded($quotation, $request);

        return DB::transaction(function () use ($customer, $corporate, $action, $reason, $request): CommercialDocument {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->with('quotation')->findOrFail($corporate->id);
            if ((int) $locked->organisation_id !== (int) $corporate->organisation_id) {
                throw new DomainException('This quotation does not belong to that organisation.');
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

    /**
     * Promote the accepted quotation into an invoice with the existing
     * promotion service and issue it, so payments and credit can be applied.
     */
    public function promote(User $actor, CorporateMealOrder $corporate, Request $request): CommercialDocument
    {
        return DB::transaction(function () use ($actor, $corporate, $request): CommercialDocument {
            /** @var CorporateMealOrder $locked */
            $locked = CorporateMealOrder::query()->lockForUpdate()->with(['quotation', 'invoice', 'order'])->findOrFail($corporate->id);

            if ($locked->invoice) {
                return $locked->invoice->fresh(['lines']);
            }

            $quotation = $this->quotation($locked);
            if ($quotation->status !== CommercialDocument::STATUS_ACCEPTED) {
                throw new DomainException('Only an accepted quotation can be promoted to an invoice.');
            }

            $invoice = $this->documents->promoteQuotation($actor, $quotation, $request);
            $invoice = $this->documents->issue($actor, $invoice, $request);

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
            $this->audit->log($actor, 'corporate.invoice.promoted', 'Promoted an accepted corporate quotation to an invoice', $invoice, null, [
                'corporate_reference' => $locked->reference, 'quotation_id' => $quotation->id, 'total' => $invoice->total,
            ], $request);

            return $invoice->fresh(['lines', 'paymentSchedules']);
        });
    }

    private function quotation(CorporateMealOrder $corporate): CommercialDocument
    {
        if ($corporate->quotation_id === null) {
            throw new DomainException('This corporate order has no quotation.');
        }

        $quotation = CommercialDocument::query()->with('lines')->find($corporate->quotation_id);
        if (! $quotation) {
            throw new DomainException('This corporate order has no quotation.');
        }

        return $quotation;
    }

    /**
     * Accept staff-adjusted lines, or fall back to the corporate order's own
     * meal lines. Prices are validated and totals are recalculated by the
     * commercial-document service.
     *
     * @return array<int, array<string, mixed>>
     */
    private function linesFor(CorporateMealOrder $corporate, ?array $lines): array
    {
        if ($lines === null) {
            $lines = $this->defaultLines($corporate);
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

    /** @return array<int, array<string, mixed>> */
    private function defaultLines(CorporateMealOrder $corporate): array
    {
        $corporate->loadMissing('days.items');
        $lines = [];
        foreach ($corporate->days as $day) {
            foreach ($day->items as $item) {
                $lines[] = [
                    'menu_item_id' => $item->menu_item_id,
                    'description' => $item->item_name,
                    'detail' => $day->service_date?->toDateString().' · '.($item->recipient_name ?: 'Unassigned recipient'),
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (string) $item->unit_price,
                ];
            }
        }

        return $lines;
    }
}

<?php

namespace App\Services;

use App\Models\CateringRequest;

/**
 * Phase 12 — response shaping for catering requests.
 *
 * Internal staff notes, database identifiers and access hashes are only present
 * in the staff payload. Customer and public payloads use the non-sequential
 * request reference instead of the row id.
 */
class CateringPresenter
{
    public function __construct(
        private readonly CommercialDocumentPresenter $documents,
        private readonly CommercialDocumentScheduleService $schedules,
        private readonly CateringOrderService $orders,
        private readonly TrackingTimeline $timeline,
        private readonly PaymentAllocationService $payments,
    ) {}

    public function present(CateringRequest $catering, string $audience = 'staff'): array
    {
        $catering->loadMissing(['items', 'quotation.lines', 'invoice.paymentSchedules', 'order', 'detail', 'customer:id,name', 'organisation:id,name,reference', 'assignedStaff:id,name']);

        $staff = $audience === 'staff';
        $includeFinancials = $audience !== 'public';

        $data = [
            'reference' => $catering->reference,
            'request_type' => $catering->request_type,
            'status' => $catering->status,
            'event_name' => $catering->event_name,
            'event_type' => $catering->event_type,
            'event_date' => $catering->event_date?->toDateString(),
            'service_time' => $catering->service_time,
            'guest_count' => $catering->guest_count,
            'venue_name' => $catering->venue_name,
            'venue_address' => $catering->venue_address,
            'area' => $catering->area,
            'fulfilment_method' => $catering->fulfilment_method,
            'contact_name' => $catering->contact_name,
            'contact_phone' => $catering->contact_phone,
            'contact_email' => $catering->contact_email,
            'additional_info' => $catering->additional_info,
            'special_instructions' => $catering->special_instructions,
            'clarification_message' => $catering->clarification_message,
            'decline_reason' => $catering->decline_reason,
            'submitted_at' => $catering->submitted_at,
            'quoted_at' => $catering->quoted_at,
            'approved_at' => $catering->approved_at,
            'confirmed_at' => $catering->confirmed_at,
            'completed_at' => $catering->completed_at,
            'cancelled_at' => $catering->cancelled_at,
            'customer' => $catering->customer ? ['name' => $catering->customer->name] : null,
            'organisation' => $catering->organisation ? ['name' => $catering->organisation->name, 'reference' => $catering->organisation->reference] : null,
            'items' => $catering->items->map(fn ($item) => [
                'menu_item_id' => $item->menu_item_id,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price' => $includeFinancials ? $item->unit_price : null,
                'notes' => $item->notes,
                'special_instructions' => $item->special_instructions,
            ])->values(),
            'quotation' => $catering->quotation ? $this->document($catering->quotation, $includeFinancials, $staff) : null,
            'invoice' => $catering->invoice ? $this->document($catering->invoice, $includeFinancials, $staff) : null,
            'order' => $catering->order ? [
                'order_number' => $catering->order->order_number,
                'status' => $catering->order->status,
                'order_type' => $catering->order->order_type,
                'payment_status' => $catering->order->payment_status,
            ] : null,
            'fulfilment' => $catering->detail ? $this->detail($catering->detail, $staff) : null,
        ];

        // The clarification conversation, kept in one thread for both sides.
        $data['clarifications'] = app(CateringClarificationService::class)->thread($catering);

        // Phase 18: unified milestone timeline for public, customer and staff views.
        $timeline = $this->timeline->catering($catering);
        $data['timeline'] = $timeline['events'];
        $data['next_step'] = $timeline['next_step'];

        // A settled invoice must never keep asking the customer for the deposit.
        // The request itself still waits for the staff confirmation step, so the
        // status is left alone and only the instruction changes.
        if (! $staff
            && $catering->status === CateringRequest::STATUS_AWAITING_PAYMENT
            && $catering->invoice
            && $this->payments->invoiceOutstandingMinor($catering->invoice) === 0) {
            $data['next_step'] = 'Your invoice is paid in full. The restaurant will confirm your event shortly.';
        }

        if ($includeFinancials && $catering->invoice) {
            $data['payment_schedule'] = $this->schedules->summary($catering->invoice);
            $viewer = auth()->user();
            $balance = $this->payments->balance($catering->invoice);
            $data['financial_summary'] = $viewer instanceof \App\Models\User && ! ServiceAccess::canViewMoney($viewer, 'catering') ? null : ServiceFinancials::block(
                $catering->invoice->currency,
                PaymentAllocationService::toMinorUnits($balance['invoice_total']),
                PaymentAllocationService::toMinorUnits($balance['settled_amount']),
                PaymentAllocationService::toMinorUnits((string) ($catering->invoice->paymentSchedules->firstWhere('kind', 'deposit')?->amount ?? $catering->invoice->minimum_payment_amount ?? '0')),
                $catering->status === CateringRequest::STATUS_COMPLETED,
            );
        }
        if ($staff) {
            $data['id'] = $catering->id;
            $data['customer_id'] = $catering->customer_id;
            $data['organisation_id'] = $catering->organisation_id;
            $data['internal_notes'] = $catering->internal_notes;
            $data['assigned_staff'] = $catering->assignedStaff ? ['id' => $catering->assignedStaff->id, 'name' => $catering->assignedStaff->name] : null;
            $data['readiness'] = $this->orders->readiness($catering);
            $data['quotations'] = $catering->quotations()->get()->map(fn ($quotation) => [
                'id' => $quotation->id,
                'document_number' => $quotation->document_number,
                'status' => $quotation->status,
                'revision' => $quotation->catering_revision,
                'total' => $quotation->total,
                'issue_date' => $quotation->issue_date?->toDateString(),
            ])->values();
            $data['history'] = $catering->events()->with(['user:id,name', 'customer:id,name'])->get()->map(fn ($event) => [
                'action' => $event->action,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'metadata' => $event->metadata,
                'actor' => $event->user ? ['type' => 'staff', 'name' => $event->user->name]
                    : ($event->customer ? ['type' => 'customer', 'name' => $event->customer->name] : ['type' => 'system', 'name' => null]),
                'created_at' => $event->created_at,
            ]);
        } else {
            $data['history'] = $catering->events()->get()->map(fn ($event) => [
                'action' => $event->action,
                'created_at' => $event->created_at,
            ]);
        }

        return $data;
    }

    private function document($document, bool $includeFinancials, bool $staff): array
    {
        if ($staff) {
            return $this->documents->present($document, $includeFinancials);
        }

        $data = [
            'document_number' => $document->document_number,
            'document_type' => $document->document_type,
            'status' => $document->status,
            'revision' => $document->catering_revision,
            'issue_date' => $document->issue_date?->toDateString(),
            'expiry_date' => $document->expiry_date?->toDateString(),
            'currency' => $document->currency,
            'subtotal' => $includeFinancials ? $document->subtotal : null,
            'discount_amount' => $includeFinancials ? $document->discount_amount : null,
            'tax_amount' => $includeFinancials ? $document->tax_amount : null,
            'total' => $includeFinancials ? $document->total : null,
            'terms' => $document->terms,
            'notes' => $document->notes,
            'lines' => $document->lines->map(fn ($line) => [
                'description' => $line->description,
                'detail' => $line->detail,
                'quantity' => $line->quantity,
                'unit_price' => $includeFinancials ? $line->unit_price : null,
                'line_total' => $includeFinancials ? $line->line_total : null,
            ])->values(),
        ];

        // An invoice's authoritative balance comes from the allocation ledger, so
        // the customer sees the same amounts the payment services enforce.
        if ($includeFinancials && $document->document_type === \App\Models\CommercialDocument::TYPE_INVOICE) {
            $data['id'] = $document->id;
            $summary = $this->payments->summaryForDocument($document);
            $data['payment_summary'] = [
                'invoice_total' => $summary['invoice_total'],
                'settled_amount' => $summary['settled_amount'],
                'credit_applied_amount' => $summary['credit_applied_amount'],
                'outstanding_balance' => $summary['outstanding_balance'],
                'payment_state' => $summary['payment_state'],
                'payments' => collect($summary['payments'])->map(fn ($payment) => [
                    'amount' => $payment['amount'] ?? null,
                    'currency' => $payment['currency'] ?? null,
                    'reference' => $payment['transaction_reference'] ?? null,
                    'operation_reference' => $payment['operation_reference'] ?? null,
                    'allocated_at' => $payment['allocated_at'] ?? null,
                    'balance_after' => $payment['invoice_balance_after'] ?? null,
                    'reversal' => $payment['reversal'] ?? null,
                ])->values(),
            ];
            // The customer pays this invoice with the same payment service and
            // canonical allocation ledger used everywhere else.
            $data['invoice_payment'] = app(CustomerInvoicePaymentService::class)->present($document);
        }

        return $data;
    }

    private function detail($detail, bool $staff): array
    {
        $data = [
            'stage' => $detail->stage,
            'quality_checked_at' => $detail->quality_checked_at,
            'packed_at' => $detail->packed_at,
            'dispatched_at' => $detail->dispatched_at,
            'delivered_at' => $detail->delivered_at,
            'collected_at' => $detail->collected_at,
            'completed_at' => $detail->completed_at,
        ];
        if ($staff) {
            $data['prep_notes'] = $detail->prep_notes;
            $data['assigned_staff_id'] = $detail->assigned_staff_id;
            $data['dispatch_notes'] = $detail->dispatch_notes;
            $data['next_stages'] = \App\Models\CateringOrderDetail::TRANSITIONS[$detail->stage] ?? [];
        }

        return $data;
    }
}

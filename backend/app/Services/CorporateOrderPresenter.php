<?php

namespace App\Services;

use App\Models\CorporateMealOrder;
use App\Models\CorporateMealOrderDay;
use App\Models\CorporateMealOrderEvent;
use App\Models\CorporateMealOrderItem;
use App\Models\Customer;

/**
 * Phase 13 — safe corporate order presentation.
 *
 * Customer responses never contain internal notes, staff assignments or other
 * organisations' data. Financial figures are derived from the canonical invoice
 * and its verified allocations, never from a stored browser value.
 */
class CorporateOrderPresenter
{
    public function __construct(
        private readonly OrganisationAuthorization $authorization,
        private readonly PaymentAllocationService $allocations,
    ) {}

    /** @return array<string, mixed> */
    public function present(CorporateMealOrder $order, string $audience, ?Customer $viewer = null): array
    {
        $order->loadMissing([
            'organisation:id,name,reference,status', 'weeklyMenu:id,title,week_start,week_end',
            'submitter:id,name', 'approver:id,name', 'order', 'invoice', 'quotation',
            'days.items', 'events', 'assignedStaff:id,name',
        ]);

        $payload = [
            'id' => $order->id,
            'reference' => $order->reference,
            'status' => $order->status,
            'approval_required' => (bool) $order->approval_required,
            'organisation' => $order->organisation ? [
                'id' => $order->organisation->id,
                'name' => $order->organisation->name,
                'reference' => $order->organisation->reference,
            ] : null,
            'weekly_menu' => $order->weeklyMenu ? [
                'id' => $order->weeklyMenu->id,
                'title' => $order->weeklyMenu->title,
                'week_start' => $order->weeklyMenu->week_start?->toDateString(),
                'week_end' => $order->weeklyMenu->week_end?->toDateString(),
            ] : null,
            'fulfilment_method' => $order->fulfilment_method,
            'contact_name' => $order->contact_name,
            'contact_phone' => $order->contact_phone,
            'contact_email' => $order->contact_email,
            'notes' => $order->notes,
            'subtotal' => (string) $order->subtotal,
            'delivery_fee' => (string) $order->delivery_fee,
            'total' => (string) $order->total,
            'currency' => $order->currency,
            'days' => $order->days->map(fn (CorporateMealOrderDay $day) => [
                'service_date' => $day->service_date?->toDateString(),
                'fulfilment_method' => $day->fulfilment_method,
                'delivery_address' => $day->delivery_address,
                'delivery_fee' => (string) $day->delivery_fee,
                'items' => $day->items->map(fn (CorporateMealOrderItem $item) => [
                    'item_name' => $item->item_name,
                    'unit_price' => (string) $item->unit_price,
                    'quantity' => (int) $item->quantity,
                    'line_total' => (string) $item->line_total,
                    'recipient_name' => $item->recipient_name,
                    'recipient_phone' => $item->recipient_phone,
                    'notes' => $item->notes,
                ])->values()->all(),
            ])->values()->all(),
            'order' => $order->order ? [
                'id' => $order->order->id,
                'order_number' => $order->order->order_number,
                'status' => $order->order->status,
                'payment_status' => $order->order->payment_status,
            ] : null,
            'invoice' => $order->invoice ? [
                'id' => $order->invoice->id,
                'document_number' => $order->invoice->document_number,
                'status' => $order->invoice->status,
                'total' => (string) $order->invoice->total,
                'currency' => $order->invoice->currency,
            ] : null,
            'quotation' => $order->quotation ? [
                'id' => $order->quotation->id,
                'document_number' => $order->quotation->document_number,
                'status' => $order->quotation->status,
                'total' => (string) $order->quotation->total,
            ] : null,
            'financials' => $this->financials($order),
            'history' => $order->events->map(fn (CorporateMealOrderEvent $event) => [
                'action' => $event->action,
                'actor_type' => $event->actor_type,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'created_at' => $event->created_at?->toIso8601String(),
                'metadata' => $audience === 'staff' ? $event->metadata : $this->publicMetadata($event),
            ])->values()->all(),
            'submitted_at' => $order->submitted_at?->toIso8601String(),
            'approved_at' => $order->approved_at?->toIso8601String(),
            'rejected_at' => $order->rejected_at?->toIso8601String(),
            'rejection_reason' => $order->rejection_reason,
            'created_at' => $order->created_at?->toIso8601String(),
        ];

        if ($audience === 'staff') {
            $payload['internal_notes'] = $order->internal_notes;
            $payload['assigned_staff'] = $order->assignedStaff ? ['id' => $order->assignedStaff->id, 'name' => $order->assignedStaff->name] : null;
            $payload['submitted_by'] = $order->submitter?->name;
            $payload['approved_by'] = $order->approver?->name;
            $payload['organisation_status'] = $order->organisation?->status;
            return $payload;
        }

        $payload['submitted_by'] = $order->submitter?->name;
        $payload['approved_by'] = $order->approver?->name;

        if ($viewer) {
            $isSubmitter = (int) $order->submitted_by_customer_id === (int) $viewer->id;
            $canApprove = $order->organisation
                && $order->isPendingApproval()
                && ! $isSubmitter
                && $this->authorization->allows($viewer, $order->organisation, 'orders.approve');
            $canCancel = $order->isOpen() && ($isSubmitter || ($order->organisation
                && $this->authorization->allows($viewer, $order->organisation, 'orders.approve')));

            $payload['abilities'] = ['approve' => $canApprove, 'reject' => $canApprove, 'cancel' => $canCancel];
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function financials(CorporateMealOrder $order): array
    {
        if ($order->invoice) {
            $balance = $this->allocations->balance($order->invoice);
            return [
                'currency' => $balance['currency'],
                'invoice_total' => $balance['invoice_total'],
                'allocated_amount' => $balance['allocated_amount'],
                'credit_applied_amount' => $balance['credit_applied_amount'],
                'settled_amount' => $balance['settled_amount'],
                'outstanding_balance' => $balance['outstanding_balance'],
                'payment_state' => $balance['payment_state'],
            ];
        }

        return [
            'currency' => $order->currency,
            'invoice_total' => (string) $order->total,
            'allocated_amount' => '0.00',
            'credit_applied_amount' => '0.00',
            'settled_amount' => '0.00',
            'outstanding_balance' => (string) $order->total,
            'payment_state' => 'unpaid',
        ];
    }

    /** @return array<string, mixed>|null */
    private function publicMetadata(CorporateMealOrderEvent $event): ?array
    {
        $metadata = $event->metadata ?? [];
        $allowed = array_intersect_key($metadata, array_flip(['reason', 'comment', 'invoice_number', 'order_number', 'service_dates', 'total']));

        return $allowed === [] ? null : $allowed;
    }
}

<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\SchoolMealOrder;
use App\Models\SchoolMealOrderDay;
use App\Models\SchoolMealOrderEvent;
use App\Models\SchoolMealOrderItem;
use App\Models\SchoolMealOrderItemDietaryInstruction;

/**
 * Phase 14 (P14.5–P14.7) — safe school order presentation.
 *
 * School responses never contain internal notes, staff assignments or another
 * school's data. Financial figures are derived from the canonical invoice and
 * its verified allocations, never from a stored browser value.
 *
 * Ordering, payment and fulfilment are reported as three distinct statuses:
 * `status` is the order/approval state, `payment_status` comes from the
 * invoice balance, and `fulfilment_status` comes from the delivery occurrences.
 * None of them is inferred from another.
 */
class SchoolOrderPresenter
{
    public function __construct(
        private readonly OrganisationAuthorization $authorization,
        private readonly PaymentAllocationService $allocations,
    ) {}

    /** @return array<string, mixed> */
    public function present(SchoolMealOrder $order, string $audience, ?Customer $viewer = null): array
    {
        $order->loadMissing([
            'organisation:id,name,reference,status,type,owner_customer_id', 'weeklyMenu:id,title,week_start,week_end',
            'submitter:id,name', 'approver:id,name', 'order', 'invoice', 'quotation.lines',
            'days.items.dietaryInstructions.student', 'days.items.mealGroup', 'days.items.student',
            'days.deliveryZone', 'days.deliveryLocation',
            'events', 'assignedStaff:id,name',
        ]);

        $payload = [
            'id' => $order->id,
            'reference' => $order->reference,
            'status' => $order->status,
            'ordering_status' => $order->status,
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
            'contact_name' => $order->contact_name,
            'contact_phone' => $order->contact_phone,
            'contact_email' => $order->contact_email,
            'notes' => $order->notes,
            'subtotal' => (string) $order->subtotal,
            'delivery_fee' => (string) $order->delivery_fee,
            'delivery_breakdown' => SchoolMealOrderService::deliveryBreakdown($order),
            'service_date_count' => $order->days->pluck('service_date')->filter()->map->toDateString()->unique()->count(),
            'total' => (string) $order->total,
            'currency' => $order->currency,
            'fulfilment_status' => $this->fulfilmentStatus($order),
            'days' => $order->days->map(fn (SchoolMealOrderDay $day) => [
                'id' => $day->id,
                'occurrence' => $day->occurrence_key,
                'service_date' => $day->service_date?->toDateString(),
                'fulfilment_method' => $day->fulfilment_method,
                'status' => $day->status,
                'delivery_location' => $day->deliveryLocation ? [
                    'id' => $day->deliveryLocation->id,
                    'label' => $day->deliveryLocation->label,
                ] : null,
                'delivery_zone_id' => $day->delivery_zone_id,
                'delivery_zone' => $day->deliveryZone?->name,
                'delivery_address' => $day->delivery_address,
                'delivery_fee' => (string) $day->delivery_fee,
                'delivery_instructions' => $day->delivery_instructions,
                'dispatched_at' => $day->dispatched_at?->toIso8601String(),
                'completed_at' => $day->completed_at?->toIso8601String(),
                'items' => $day->items->map(fn (SchoolMealOrderItem $item) => [
                    'id' => $item->id,
                    'item_name' => $item->item_name,
                    'meal_type' => $item->meal_type,
                    'unit_price' => (string) $item->unit_price,
                    'quantity' => (int) $item->quantity,
                    'line_total' => (string) $item->line_total,
                    'dietary_profile' => $item->dietary_profile,
                    'meal_group' => $item->mealGroup ? ['id' => $item->mealGroup->id, 'label' => $item->mealGroup->label] : null,
                    'student_label' => $item->student?->display_label,
                    'notes' => $item->notes,
                    'dietary_instructions' => $item->dietaryInstructions->map(fn (SchoolMealOrderItemDietaryInstruction $instruction) => $this->instructionPayload($instruction))->values()->all(),
                    'safety_critical' => $item->dietaryInstructions->contains(
                        fn (SchoolMealOrderItemDietaryInstruction $instruction) => $instruction->severity === SchoolMealOrderItemDietaryInstruction::SEVERITY_SAFETY_CRITICAL,
                    ),
                ])->values()->all(),
            ])->values()->all(),
            'dietary_summary' => $this->dietarySummary($order),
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
                'revision' => (int) $order->quotation->school_revision,
                'total' => (string) $order->quotation->total,
                'expiry_date' => $order->quotation->expiry_date?->toDateString(),
                'issued_at' => $order->quotation->issued_at?->toIso8601String(),
                'terms' => $order->quotation->terms,
                'lines' => $order->quotation->lines->map(fn ($line) => [
                    'description' => $line->description,
                    'detail' => $line->detail,
                    'quantity' => (int) $line->quantity,
                    'unit_price' => (string) $line->unit_price,
                    'line_total' => (string) $line->line_total,
                ])->values()->all(),
            ] : null,
            'financials' => $this->financials($order),
            'history' => $order->events->map(fn (SchoolMealOrderEvent $event) => [
                'action' => $event->action,
                'actor_type' => $event->actor_type,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'created_at' => $event->created_at?->toIso8601String(),
                'metadata' => $audience === 'staff' ? $event->metadata : null,
            ])->values()->all(),
            'submitted_at' => $order->submitted_at?->toIso8601String(),
            'approved_at' => $order->approved_at?->toIso8601String(),
            'rejected_at' => $order->rejected_at?->toIso8601String(),
            'rejection_reason' => $order->rejection_reason,
            'created_at' => $order->created_at?->toIso8601String(),
        ];

        $payload['payment_status'] = $payload['financials']['payment_state'];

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

        // Phase 18: unified milestone timeline for the school's representatives.
        $timeline = app(TrackingTimeline::class)->school($order);
        $payload['timeline'] = $timeline['events'];
        $payload['next_step'] = $timeline['next_step'];

        if ($viewer) {
            $isSubmitter = (int) $order->submitted_by_customer_id === (int) $viewer->id;
            $canApprove = $order->organisation
                && $order->isPendingApproval()
                && ! $isSubmitter
                && $this->authorization->allows($viewer, $order->organisation, 'orders.approve');
            $canCancel = $order->isOpen() && ($isSubmitter || ($order->organisation
                && $this->authorization->allows($viewer, $order->organisation, 'orders.approve')));

            $canRespondToQuotation = $order->quotation !== null
                && $order->quotation->status === \App\Models\CommercialDocument::STATUS_ISSUED
                && $order->organisation
                && $this->authorization->allows($viewer, $order->organisation, 'documents.accept');

            $payload['abilities'] = [
                'approve' => $canApprove,
                'reject' => $canApprove,
                'cancel' => $canCancel,
                'respond_quotation' => (bool) $canRespondToQuotation,
            ];
        }

        return $payload;
    }

    /**
     * The dietary picture for the whole order, safety-critical first. Counts are
     * reported separately so a warning can never be read as a preference.
     *
     * @return array<string, mixed>
     */
    public function dietarySummary(SchoolMealOrder $order): array
    {
        $instructions = $order->days->flatMap(fn (SchoolMealOrderDay $day) => $day->items->flatMap(fn (SchoolMealOrderItem $item) => $item->dietaryInstructions));

        $safety = $instructions->filter(fn (SchoolMealOrderItemDietaryInstruction $row) => $row->severity === SchoolMealOrderItemDietaryInstruction::SEVERITY_SAFETY_CRITICAL);
        $advisory = $instructions->filter(fn (SchoolMealOrderItemDietaryInstruction $row) => $row->severity !== SchoolMealOrderItemDietaryInstruction::SEVERITY_SAFETY_CRITICAL);

        return [
            'safety_critical_count' => $safety->count(),
            'advisory_count' => $advisory->count(),
            'allergens' => $safety->pluck('allergen')->filter()->unique()->values()->all(),
            'safety_critical' => $safety->map(fn (SchoolMealOrderItemDietaryInstruction $row) => $this->instructionPayload($row))->values()->all(),
            'advisory' => $advisory->map(fn (SchoolMealOrderItemDietaryInstruction $row) => $this->instructionPayload($row))->values()->all(),
            // Standing statement: the system communicates instructions and never
            // certifies that a meal is allergy-safe.
            'notice' => 'The kitchen must verify ingredients and preparation. This system records instructions; it does not certify a meal as allergy-safe.',
        ];
    }

    /** @return array<string, mixed> */
    private function instructionPayload(SchoolMealOrderItemDietaryInstruction $instruction): array
    {
        return [
            'source_type' => $instruction->source_type,
            'subject_label' => $instruction->subject_label,
            'student_label' => $instruction->student?->display_label,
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

    private function fulfilmentStatus(SchoolMealOrder $order): string
    {
        if ($order->days->isEmpty()) {
            return 'scheduled';
        }
        if ($order->days->every(fn (SchoolMealOrderDay $day) => $day->status === SchoolMealOrderDay::STATUS_COMPLETED)) {
            return 'completed';
        }
        if ($order->days->contains(fn (SchoolMealOrderDay $day) => in_array($day->status, [SchoolMealOrderDay::STATUS_DISPATCHED, SchoolMealOrderDay::STATUS_COMPLETED], true))) {
            return 'in_progress';
        }

        return 'scheduled';
    }

    /** @return array<string, mixed> */
    private function financials(SchoolMealOrder $order): array
    {
        if ($order->invoice) {
            return $this->allocations->balance($order->invoice);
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
}

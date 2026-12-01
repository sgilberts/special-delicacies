<?php

namespace App\Services;

use App\Models\Order;
use App\Models\ProductionJob;
use App\Models\ProductionJobDietaryWarning;
use App\Models\ProductionJobItem;
use App\Models\User;

/**
 * Phase 17 — API shaping for the production, packaging and dispatch surfaces.
 *
 * The presenter is the single place that decides what a viewer may see. Dietary
 * and allergen detail requires `production.view_dietary_warnings`; no payload
 * ever carries customer contact details, a delivery street address for a shared
 * queue row, a balance or a payment status.
 */
class ProductionPresenter
{
    public function present(User $viewer, ProductionJob $job, bool $detail = true): array
    {
        $job->loadMissing(['items', 'warnings', 'organisation:id,name,reference', 'deliveryZone:id,name', 'assignedStaff:id,name', 'dispatchAssignee:id,name']);

        $canSeeDietary = $this->canSeeDietary($viewer);

        $payload = [
            'id' => $job->id,
            'reference' => $job->reference,
            'source_type' => $job->source_type,
            'source_type_label' => ProductionJob::SOURCE_LABELS[$job->source_type] ?? $job->source_type,
            'source_reference' => $job->source_reference,
            'order_number' => $job->sourceOrder?->order_number,
            'organisation' => $job->organisation ? ['name' => $job->organisation->name, 'reference' => $job->organisation->reference] : null,
            'subject_label' => $job->subject_label,
            'customer_label' => $job->customer_label,
            'fulfilment_method' => $job->fulfilment_method,
            'fulfilment_date' => $job->fulfilment_date?->toDateString(),
            'required_ready_at' => $job->required_ready_at?->toIso8601String(),
            'service_time' => $job->service_time,
            'location_label' => $job->location_label,
            'delivery_zone' => $job->deliveryZone?->name,
            'delivery_instructions' => $detail ? $job->delivery_instructions : null,
            'preparation_notes' => $job->preparation_notes,
            'priority' => $job->priority,
            'status' => $job->status,
            'status_label' => ProductionJob::STATUS_LABELS[$job->status] ?? $job->status,
            'kitchen_station' => $job->kitchen_station,
            'assigned_staff' => $job->assignedStaff?->name,
            'assigned_staff_id' => $job->assigned_staff_id,
            'overdue' => $job->isOverdue(),
            'requires_review' => (bool) $job->requires_review,
            'review_reason' => $job->requires_review ? $job->review_reason : null,
            'safety_warning_count' => (int) $job->safety_critical_count,
            'has_safety_warnings' => (bool) $job->has_safety_warnings,
            'item_count' => $job->items->count(),
            'quantity_total' => (int) $job->items->sum('quantity'),
            'dispatch_status' => $job->dispatch_status,
            'dispatch_status_label' => $job->dispatch_status ? (ProductionJob::DISPATCH_LABELS[$job->dispatch_status] ?? $job->dispatch_status) : null,
            'dispatch_assigned_to' => $job->dispatchAssignee?->name,
            'dispatch_assigned_to_id' => $job->dispatch_assigned_to,
            'timestamps' => [
                'accepted_at' => $job->accepted_at?->toIso8601String(),
                'preparation_started_at' => $job->preparation_started_at?->toIso8601String(),
                'preparation_completed_at' => $job->preparation_completed_at?->toIso8601String(),
                'quality_checked_at' => $job->quality_checked_at?->toIso8601String(),
                'packaging_started_at' => $job->packaging_started_at?->toIso8601String(),
                'packaged_at' => $job->packaged_at?->toIso8601String(),
                'ready_at' => $job->ready_at?->toIso8601String(),
                'collected_at' => $job->collected_at?->toIso8601String(),
                'dispatched_at' => $job->dispatched_at?->toIso8601String(),
                'delivery_completed_at' => $job->delivery_completed_at?->toIso8601String(),
                'delivery_failed_at' => $job->delivery_failed_at?->toIso8601String(),
                'completed_at' => $job->completed_at?->toIso8601String(),
                'cancelled_at' => $job->cancelled_at?->toIso8601String(),
            ],
            'delivery_failure_reason' => $job->delivery_failure_reason,
            'cancelled_reason' => $job->cancelled_reason,
            'next_statuses' => ProductionJob::TRANSITIONS[$job->status] ?? [],
        ];

        if (! $detail) {
            return $payload;
        }

        $payload['items'] = $job->items->map(fn (ProductionJobItem $item) => [
            'id' => $item->id,
            'position' => $item->position,
            'item_name' => $item->item_name,
            'meal_type' => $item->meal_type,
            'quantity' => (int) $item->quantity,
            'student_label' => $item->student_label,
            'meal_group_label' => $item->meal_group_label,
            'dietary_profile' => $item->dietary_profile,
            'notes' => $item->notes,
            'packaging_required' => (bool) $item->packaging_required,
            'packaged_at' => $item->packaged_at?->toIso8601String(),
            'package_verified_at' => $item->package_verified_at?->toIso8601String(),
            'package_verified_by' => $item->package_verified_by,
            'label_code' => $item->label_code,
            'label_issued_at' => $item->label_issued_at?->toIso8601String(),
            'label_issue_count' => (int) $item->label_issue_count,
        ])->values()->all();

        $payload['dietary'] = $canSeeDietary
            ? $job->warnings->map(fn (ProductionJobDietaryWarning $warning) => [
                'id' => $warning->id,
                'item_id' => $warning->production_job_item_id,
                'subject_label' => $warning->subject_label,
                'restriction_type' => $warning->restriction_type,
                'allergen' => $warning->allergen,
                'severity' => $warning->severity,
                'ingredients_to_avoid' => $warning->ingredients_to_avoid,
                'preparation_instructions' => $warning->preparation_instructions,
                'packaging_instructions' => $warning->packaging_instructions,
                'cross_contact_instructions' => $warning->cross_contact_instructions,
                'notes' => $warning->notes,
                'requires_review' => (bool) $warning->requires_review,
                'acknowledged_at' => $warning->acknowledged_at?->toIso8601String(),
                'acknowledged_by' => $warning->acknowledged_by,
            ])->values()->all()
            : null;

        // A missing dietary record is never presented as proof of safety.
        $payload['dietary_recorded'] = $job->warnings->isNotEmpty();
        $payload['dietary_notice'] = $job->warnings->isEmpty()
            ? 'No dietary information was recorded on this order. The kitchen must confirm directly before serving.'
            : 'Recorded customer requirements only. This system does not certify a meal as allergy-safe.';

        $payload['history'] = $job->events()->limit(100)->get()->map(fn ($event) => [
            'id' => $event->id,
            'event_type' => $event->event_type,
            'previous_status' => $event->previous_status,
            'new_status' => $event->new_status,
            'actor_label' => $event->actor_label,
            'note' => $event->note,
            'metadata' => $event->metadata,
            'created_at' => $event->created_at?->toIso8601String(),
        ])->values()->all();

        $payload['package_checks'] = $job->packageChecks()->get()->map(fn ($check) => [
            'item_id' => $check->production_job_item_id,
            'check_type' => $check->check_type,
            'passed' => (bool) $check->passed,
            'verified_by' => $check->verified_by,
            'created_at' => $check->created_at?->toIso8601String(),
        ])->values()->all();

        return $payload;
    }

    /** Printable label data for one package line. */
    public function presentLabel(User $viewer, ProductionJob $job, ProductionJobItem $item): array
    {
        $canSeeDietary = $this->canSeeDietary($viewer);
        $warnings = $canSeeDietary ? $item->warnings : collect();

        return [
            'label_code' => $item->label_code,
            'production_reference' => $job->reference,
            'source_type' => $job->source_type,
            'batch_reference' => $job->source_reference,
            'school_or_organisation' => $job->subject_label,
            'delivery_date' => $job->fulfilment_date?->toDateString(),
            'student_identifier' => $item->student_label,
            'class_or_group' => $item->meal_group_label,
            'meal_description' => $item->item_name,
            'meal_type' => $item->meal_type,
            'quantity' => (int) $item->quantity,
            'dietary_requirements' => $warnings->pluck('restriction_type')->filter()->unique()->values()->all(),
            'allergens' => $warnings->pluck('allergen')->filter()->unique()->values()->all(),
            'safety_critical' => $warnings->contains(fn ($warning) => $warning->severity === ProductionJobDietaryWarning::SEVERITY_SAFETY_CRITICAL),
            'handling_instructions' => $warnings->pluck('packaging_instructions')->filter()->unique()->values()->all(),
            'cross_contact_instructions' => $warnings->pluck('cross_contact_instructions')->filter()->unique()->values()->all(),
            'issued_at' => $item->label_issued_at?->toIso8601String(),
            'issue_count' => (int) $item->label_issue_count,
            'notice' => 'Requirements recorded on the accepted order. The kitchen must verify ingredients and preparation.',
        ];
    }

    /**
     * Customer and organisation view of operational progress. Coarse milestones
     * only — no kitchen notes, staff names, student data or financial detail.
     */
    public function presentCustomerProgress(Order $order): array
    {
        $jobs = ProductionJob::query()
            ->where('source_order_id', $order->id)
            ->orderBy('id')
            ->get();

        return [
            'order_number' => $order->order_number,
            'order_status' => $order->status,
            'milestones' => $jobs->map(fn (ProductionJob $job) => [
                'reference' => $job->reference,
                'source_type' => $job->source_type,
                'fulfilment_method' => $job->fulfilment_method,
                'fulfilment_date' => $job->fulfilment_date?->toDateString(),
                'milestone' => \App\Events\ProductionProgressUpdated::milestone($job->status),
                'ready' => in_array($job->status, [
                    ProductionJob::STATUS_READY_FOR_COLLECTION, ProductionJob::STATUS_READY_FOR_DISPATCH,
                ], true),
                'fulfilled' => $job->status === ProductionJob::STATUS_COMPLETED,
                'out_for_delivery' => $job->dispatch_status === ProductionJob::DISPATCH_IN_TRANSIT,
                // Phase 24: the delivery milestone the customer can see. No
                // driver identity, contact number or address is included.
                'delivery_status' => $job->isDelivery() ? $job->dispatch_status : null,
                'delivery_milestone' => $job->isDelivery()
                    ? (ProductionJob::DISPATCH_LABELS[$job->dispatch_status] ?? null)
                    : null,
                'delivered_at' => $job->delivery_completed_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    public function canSeeDietary(User $viewer): bool
    {
        return $viewer->hasRole('super-admin') || $viewer->hasPermission('production.view_dietary_warnings');
    }
}

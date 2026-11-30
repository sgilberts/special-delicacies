<?php

namespace App\Services;

use App\Models\SchoolMealOrder;
use App\Models\SchoolMealOrderDay;
use App\Models\SchoolMealOrderItem;
use App\Models\SchoolMealOrderItemDietaryInstruction;
use Illuminate\Support\Carbon;

/**
 * Phase 14 (P14.6) — kitchen production view for school meal orders.
 *
 * This is a read model over the existing kitchen surface: no separate kitchen
 * application and no production record of its own. It reads the school order's
 * delivery occurrences and its frozen dietary snapshots.
 *
 * Safety rule (design §10): aggregate quantities are computed **for display
 * only**. They are always returned beside the per-allocation breakdown, and a
 * line carrying a safety-critical instruction is never merged into a plain
 * quantity total: every such allocation keeps its own student/group label and
 * its own preparation, packaging and cross-contact instructions.
 */
class SchoolProductionService
{
    /**
     * Production picture for one service date, grouped by school.
     *
     * @return array<string, mixed>
     */
    public function forDate(string $date): array
    {
        $serviceDate = Carbon::parse($date)->startOfDay();

        $days = SchoolMealOrderDay::query()
            ->whereDate('service_date', $serviceDate)
            ->whereHas('order', fn ($query) => $query->where('status', SchoolMealOrder::STATUS_APPROVED))
            ->with([
                'order.organisation:id,name,reference',
                'order.organisation.schoolProfile',
                'order.order:id,order_number,status,payment_status',
                'deliveryLocation', 'deliveryZone',
                'items.dietaryInstructions.student', 'items.mealGroup', 'items.student',
            ])
            ->orderBy('school_meal_order_id')
            ->orderBy('position')
            ->get();

        $schools = [];
        $mealTotal = 0;
        $safetyTotal = 0;

        foreach ($days->groupBy(fn (SchoolMealOrderDay $day) => $day->order->organisation_id) as $schoolDays) {
            $organisation = $schoolDays->first()->order->organisation;
            $profile = $organisation?->schoolProfile;

            $orders = [];
            foreach ($schoolDays->groupBy('school_meal_order_id') as $orderDays) {
                $order = $orderDays->first()->order;
                $meals = $this->mealAggregates($orderDays);
                $warnings = $this->safetyWarnings($orderDays);

                $mealTotal += array_sum(array_column($meals, 'total_quantity'));
                $safetyTotal += count($warnings);

                $orders[] = [
                    'reference' => $order->reference,
                    'ordering_status' => $order->status,
                    // Preparation and dispatch are distinct: preparation comes from
                    // the ordinary order the kitchen already works from, dispatch
                    // comes from each actual delivery occurrence below.
                    'preparation_status' => $order->order?->status,
                    'meals' => $meals,
                    'safety_warnings' => $warnings,
                    'occurrences' => $orderDays->map(fn (SchoolMealOrderDay $day) => [
                        'day_id' => $day->id,
                        'fulfilment_method' => $day->fulfilment_method,
                        'delivery_location' => $day->deliveryLocation?->label,
                        'delivery_address' => $day->delivery_address,
                        'delivery_zone' => $day->deliveryZone?->name,
                        'delivery_instructions' => $day->delivery_instructions,
                        'dispatch_status' => $day->status,
                        'dispatched_at' => $day->dispatched_at?->toIso8601String(),
                        'completed_at' => $day->completed_at?->toIso8601String(),
                        'meals' => $day->items->groupBy('item_name')->map(fn ($items, string $name) => [
                            'item_name' => $name,
                            'quantity' => (int) $items->sum('quantity'),
                        ])->values()->all(),
                    ])->values()->all(),
                ];
            }

            $schools[] = [
                'organisation' => $organisation ? [
                    'id' => $organisation->id,
                    'name' => $organisation->name,
                    'reference' => $organisation->reference,
                ] : null,
                'packaging_instructions' => $profile?->packaging_instructions,
                'labelling_instructions' => $this->labellingInstructions($schoolDays),
                'orders' => $orders,
            ];
        }

        return [
            'service_date' => $serviceDate->toDateString(),
            'totals' => ['meals' => $mealTotal, 'safety_critical_allocations' => $safetyTotal],
            'schools' => $schools,
            'notice' => 'The kitchen must verify ingredients and preparation. This system records instructions; it does not certify a meal as allergy-safe.',
        ];
    }

    /**
     * Aggregate meal quantities for display, always beside the allocation
     * breakdown. A line carrying a safety-critical instruction is flagged and
     * never merged into a plain total.
     *
     * @param  \Illuminate\Support\Collection<int, SchoolMealOrderDay>  $days
     * @return array<int, array<string, mixed>>
     */
    private function mealAggregates($days): array
    {
        $items = $days->flatMap(fn (SchoolMealOrderDay $day) => $day->items);

        return $items
            ->groupBy(fn (SchoolMealOrderItem $item) => $item->item_name.'|'.(string) $item->meal_type)
            ->map(function ($lines) {
                /** @var SchoolMealOrderItem $first */
                $first = $lines->first();

                $allocations = [];
                $safety = [];
                $advisory = [];
                $packaging = [];
                $preparation = [];

                foreach ($lines as $item) {
                    $label = $item->student?->display_label
                        ?? $item->mealGroup?->label
                        ?? 'Whole school';

                    $itemSafety = [];
                    foreach ($item->dietaryInstructions as $instruction) {
                        $row = [
                            'subject_label' => $instruction->subject_label ?? $label,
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

                        if ($instruction->severity === SchoolMealOrderItemDietaryInstruction::SEVERITY_SAFETY_CRITICAL) {
                            $safety[] = $row;
                            $itemSafety[] = $row;
                        } else {
                            $advisory[] = $row;
                        }
                        if (trim((string) $instruction->packaging_instructions) !== '') {
                            $packaging[] = $instruction->packaging_instructions;
                        }
                        if (trim((string) $instruction->preparation_instructions) !== '') {
                            $preparation[] = $instruction->preparation_instructions;
                        }
                    }

                    $allocations[] = [
                        'label' => $label,
                        'meal_group' => $item->mealGroup?->label,
                        'student_label' => $item->student?->display_label,
                        'quantity' => (int) $item->quantity,
                        'dietary_profile' => $item->dietary_profile,
                        'safety_critical' => $itemSafety !== [],
                        'safety_instructions' => $itemSafety,
                    ];
                }

                return [
                    'item_name' => $first->item_name,
                    'meal_type' => $first->meal_type,
                    'total_quantity' => (int) $lines->sum('quantity'),
                    'allocations' => $allocations,
                    'safety_instructions' => $safety,
                    'advisory_instructions' => $advisory,
                    'packaging_instructions' => array_values(array_unique(array_filter($packaging))),
                    'preparation_instructions' => array_values(array_unique(array_filter($preparation))),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Every safety-critical instruction, with the meal it belongs to, kept
     * separate from any aggregate quantity.
     *
     * @param  \Illuminate\Support\Collection<int, SchoolMealOrderDay>  $days
     * @return array<int, array<string, mixed>>
     */
    private function safetyWarnings($days): array
    {
        $warnings = [];

        foreach ($days as $day) {
            foreach ($day->items as $item) {
                foreach ($item->dietaryInstructions as $instruction) {
                    if ($instruction->severity !== SchoolMealOrderItemDietaryInstruction::SEVERITY_SAFETY_CRITICAL) {
                        continue;
                    }
                    $warnings[] = [
                        'meal_name' => $item->item_name,
                        'meal_type' => $item->meal_type,
                        'quantity' => (int) $item->quantity,
                        'meal_group' => $item->mealGroup?->label,
                        'student_label' => $item->student?->display_label ?? $instruction->student?->display_label,
                        'subject_label' => $instruction->subject_label,
                        'restriction_type' => $instruction->restriction_type,
                        'allergen' => $instruction->allergen,
                        'ingredients_to_avoid' => $instruction->ingredients_to_avoid,
                        'preparation_instructions' => $instruction->preparation_instructions,
                        'packaging_instructions' => $instruction->packaging_instructions,
                        'cross_contact_instructions' => $instruction->cross_contact_instructions,
                        'notes' => $instruction->notes,
                    ];
                }
            }
        }

        return $warnings;
    }

    /**
     * School-wide labelling requirements carried on the order snapshot.
     *
     * @param  \Illuminate\Support\Collection<int, SchoolMealOrderDay>  $days
     * @return array<int, string>
     */
    private function labellingInstructions($days): array
    {
        $labels = [];
        foreach ($days as $day) {
            foreach ($day->items as $item) {
                foreach ($item->dietaryInstructions as $instruction) {
                    if ($instruction->restriction_type === 'labelling' && trim((string) $instruction->notes) !== '') {
                        $labels[] = $instruction->notes;
                    }
                }
            }
        }

        return array_values(array_unique($labels));
    }
}

<?php

namespace App\Services\Intelligence;

use App\Models\RecurringServiceOccurrence;
use Carbon\CarbonImmutable;

/**
 * Phase 27 — confirmed and expected recurring meal demand.
 *
 * Confirmed occurrences are commitments. Scheduled but unconfirmed occurrences
 * are shown separately as expected demand and are never presented as confirmed.
 */
class ContractDemandInsightService
{
    /**
     * @return array<string, mixed>
     */
    public function upcoming(int $days = 7): array
    {
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $to = $today->addDays(max(1, min(56, $days)) - 1);

        $occurrences = RecurringServiceOccurrence::query()
            ->whereBetween('service_date', [$today->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->whereNotIn('operational_status', [
                RecurringServiceOccurrence::OPERATIONAL_CANCELLED,
                RecurringServiceOccurrence::OPERATIONAL_MISSED,
            ])
            ->with(['contract:id,reference,title', 'plan:id,name,reference'])
            ->get();

        $rows = [];
        foreach ($occurrences as $occurrence) {
            $key = $occurrence->service_contract_id.'|'.$occurrence->recurring_service_plan_id;
            $rows[$key] ??= [
                'contract_reference' => $occurrence->contract?->reference,
                'contract_title' => $occurrence->contract?->title,
                'plan' => $occurrence->plan?->name,
                'confirmed_quantity' => 0,
                'expected_quantity' => 0,
                'occurrences' => 0,
            ];

            $quantity = (int) $occurrence->effectiveQuantity();
            $rows[$key]['occurrences']++;
            if ($occurrence->isConfirmed()) {
                $rows[$key]['confirmed_quantity'] += $quantity;
            } else {
                $rows[$key]['expected_quantity'] += $quantity;
            }
        }

        usort($rows, fn (array $a, array $b): int => ($b['confirmed_quantity'] + $b['expected_quantity']) <=> ($a['confirmed_quantity'] + $a['expected_quantity']));

        $confirmed = array_sum(array_column($rows, 'confirmed_quantity'));
        $expected = array_sum(array_column($rows, 'expected_quantity'));

        return [
            'status' => $rows === [] ? 'insufficient_data' : 'ok',
            'window' => ['from' => $today->toDateString(), 'to' => $to->toDateString(), 'days' => $days],
            'figures' => [
                'confirmed_meals' => $confirmed,
                'expected_meals' => $expected,
                'contracts' => array_values($rows),
            ],
            'sources' => [
                ['type' => 'recurring_service_occurrences', 'description' => 'Phase 26 scheduled occurrences and quantity confirmations'],
            ],
            'basis' => [
                'Confirmed quantity uses the confirmed quantity where recorded, otherwise the requested or planned quantity of a confirmed occurrence.',
                'Scheduled but unconfirmed occurrences are reported as expected, never as confirmed.',
            ],
            'limitations' => $rows === [] ? ['No recurring service occurrences fall in this window.'] : [],
            'warnings' => [],
        ];
    }
}

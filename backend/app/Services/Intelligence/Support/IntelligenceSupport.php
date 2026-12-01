<?php

namespace App\Services\Intelligence\Support;

use App\Services\Inventory\Decimal;
use Carbon\CarbonImmutable;

/**
 * Phase 27 — shared intelligence helpers.
 *
 * Formatting and freshness only. No analytical calculation lives here.
 */
final class IntelligenceSupport
{
    /** Two-decimal money string in the application currency. */
    public static function money(mixed $value): string
    {
        return Decimal::money($value);
    }

    /** Three-decimal quantity string. */
    public static function quantity(mixed $value): string
    {
        return Decimal::quantity($value);
    }

    /**
     * Describe how current each source is.
     *
     * @param  array<string, array{label:string,latest:?string}>  $sources
     * @return list<array{key:string,label:string,latest:?string,age_hours:?float,stale:bool}>
     */
    public static function freshness(array $sources): array
    {
        $threshold = (int) config('intelligence.freshness.stale_after_hours', 48);
        $now = CarbonImmutable::now((string) config('app.timezone', 'Africa/Accra'));
        $rows = [];

        foreach ($sources as $key => $source) {
            $latest = $source['latest'] ?? null;
            $ageHours = null;
            $stale = true;

            if ($latest !== null) {
                try {
                    $ageHours = round($now->diffInMinutes(CarbonImmutable::parse($latest)) / 60, 1);
                    $stale = $ageHours > $threshold;
                } catch (\Throwable) {
                    $ageHours = null;
                }
            }

            $rows[] = [
                'key' => $key,
                'label' => $source['label'],
                'latest' => $latest,
                'age_hours' => $ageHours,
                'stale' => $stale,
            ];
        }

        return $rows;
    }

    /**
     * Unique warning keys with a human-readable message.
     *
     * @param  array<int, string>  $keys
     * @return list<array{code:string,message:string}>
     */
    public static function warnings(array $keys): array
    {
        $messages = [
            'insufficient_historical_data' => 'There is not enough recorded history for a statistical forecast. Only confirmed commitments are shown.',
            'no_confirmed_future_demand' => 'No confirmed future orders, approved production or confirmed recurring occurrences fall inside this window.',
            'unconfirmed_demand_excluded' => 'Unconfirmed quotations, draft orders and pending requests are excluded from demand.',
            'missing_approved_recipe' => 'At least one menu item has no approved current recipe, so its ingredients cannot be forecast.',
            'missing_portion_count' => 'At least one approved recipe has no portion count, so portions cannot be scaled.',
            'unresolved_menu_item' => 'Some recorded lines could not be matched to a menu item and were excluded.',
            'missing_unit_conversion' => 'At least one purchase line has no usable unit conversion and was not counted as incoming stock.',
            'incoming_without_delivery_date' => 'Some open purchase orders have no expected delivery date; they are counted as incoming without a date.',
            'no_stock_record' => 'At least one ingredient has no stock balance, so availability may be incomplete.',
            'capacity_not_configured' => 'No kitchen capacity is configured, so capacity shortages cannot be calculated.',
            'no_duration_history' => 'No completed preparation durations are recorded, so workload minutes cannot be estimated.',
            'no_production_history' => 'No completed production work is recorded, so production workload cannot be forecast.',
            'no_delivery_history' => 'No delivery history is recorded for this period.',
            'incomplete_recipe_cost' => 'Some recipe costs are incomplete because an ingredient has no verified cost, so margin is not calculated for those items.',
            'no_expense_data' => 'Recorded operating expenses are not available here, so net profit is not calculated.',
            'provider_not_configured' => 'No external AI provider is approved or configured. Answers are produced by the local deterministic assistant.',
            'unconfirmed_events_excluded' => 'Catering enquiries, quotations and unconfirmed reservations are not counted as guaranteed demand.',
            'recurring_occurrences_unconfirmed' => 'Some recurring service occurrences are still unconfirmed and are shown as expected rather than confirmed demand.',
        ];

        $seen = [];
        $result = [];

        foreach ($keys as $key) {
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = ['code' => $key, 'message' => $messages[$key] ?? $key];
        }

        return $result;
    }
}

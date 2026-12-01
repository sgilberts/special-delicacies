<?php

namespace App\Services\Intelligence;

use App\Models\GoodsReceiptLine;
use App\Models\IntelligenceAnomalyAcknowledgement;
use App\Models\Order;
use App\Models\ProductionAlert;
use App\Models\ProductionJob;
use App\Models\RefundRequest;
use App\Models\StockCountLine;
use App\Models\StockCountSession;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Intelligence\Forecast\TimeSeriesForecaster;
use App\Services\Intelligence\Support\IntelligenceSupport;
use App\Services\Inventory\Decimal;
use App\Models\RecurringServiceOccurrence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 27 — evidence-based operational anomaly indicators.
 *
 * Each indicator compares a recent window with a recorded baseline and shows
 * the rule, the evidence and a neutral investigation suggestion. Nothing here
 * asserts fraud, misconduct or fault by any staff member, customer or supplier.
 * Alerts are raised only when a documented threshold is crossed.
 */
class AnomalyDetectionService
{
    public function __construct(
        private readonly TimeSeriesForecaster $forecaster,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function build(array $input = []): array
    {
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $windowDays = max(1, (int) config('intelligence.anomaly.window_days', 7));
        $baselineDays = max(7, (int) config('intelligence.anomaly.baseline_days', 28));

        $windowFrom = $today->subDays($windowDays - 1);
        $windowTo = $today;
        $baselineTo = $windowFrom->subDay();
        $baselineFrom = $baselineTo->subDays($baselineDays - 1);

        $anomalies = array_merge(
            $this->orderVolume($windowFrom, $windowTo, $baselineFrom, $baselineTo),
            $this->productionDelays($windowFrom, $windowTo, $baselineFrom, $baselineTo),
            $this->productionAlerts($windowFrom, $windowTo, $baselineFrom, $baselineTo),
            $this->failedDeliveries($windowFrom, $windowTo, $baselineFrom, $baselineTo),
            $this->wastage($windowFrom, $windowTo, $baselineFrom, $baselineTo),
            $this->refunds($windowFrom, $windowTo, $baselineFrom, $baselineTo),
            $this->stockDiscrepancies($windowFrom, $windowTo),
            $this->recurringGaps($windowFrom, $windowTo),
            $this->supplierDiscrepancies($windowFrom, $windowTo),
        );

        $acknowledgements = IntelligenceAnomalyAcknowledgement::query()
            ->whereIn('anomaly_key', array_column($anomalies, 'key'))
            ->get()
            ->keyBy('anomaly_key');

        foreach ($anomalies as $index => $anomaly) {
            $ack = $acknowledgements->get($anomaly['key']);
            $anomalies[$index]['acknowledgement'] = $ack === null ? null : [
                'acknowledged_at' => $ack->acknowledged_at?->toDateTimeString(),
                'note' => $ack->note,
                'acknowledged_by' => $ack->acknowledged_by,
            ];
        }

        $severityRank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($anomalies, fn (array $a, array $b): int => [$severityRank[$a['severity']] ?? 3, $b['occurred_at']]
            <=> [$severityRank[$b['severity']] ?? 3, $a['occurred_at']]);

        $counts = ['high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($anomalies as $anomaly) {
            $counts[$anomaly['severity']] = ($counts[$anomaly['severity']] ?? 0) + 1;
        }

        return [
            'generated_at' => CarbonImmutable::now($timezone)->toDateTimeString(),
            'window' => [
                'from' => $windowFrom->toDateString(),
                'to' => $windowTo->toDateString(),
                'days' => $windowDays,
                'baseline_from' => $baselineFrom->toDateString(),
                'baseline_to' => $baselineTo->toDateString(),
                'baseline_days' => $baselineDays,
                'timezone' => $timezone,
            ],
            'anomalies' => $anomalies,
            'summary' => [
                'total' => count($anomalies),
                'high' => $counts['high'] ?? 0,
                'medium' => $counts['medium'] ?? 0,
                'low' => $counts['low'] ?? 0,
                'unacknowledged' => count(array_filter($anomalies, fn (array $row): bool => $row['acknowledgement'] === null)),
            ],
            'rules' => $this->rules(),
            'limitations' => [
                'An anomaly is an indication for review, not proof of wrongdoing.',
                'Quality-control failures are not recorded as a distinct outcome in the accepted kitchen data, so production alerts and delays are used instead.',
                'Baseline comparisons use the preceding period of the same length and require a minimum amount of activity.',
            ],
            'data_freshness' => IntelligenceSupport::freshness([
                'orders' => ['label' => 'Orders', 'latest' => Order::query()->max('updated_at')],
                'production' => ['label' => 'Production', 'latest' => ProductionJob::query()->max('updated_at')],
                'stock' => ['label' => 'Stock movements', 'latest' => StockMovement::query()->max('occurred_at')],
            ]),
        ];
    }

    public function acknowledge(User $actor, string $key, ?string $note): array
    {
        $detected = $this->build();
        $match = collect($detected['anomalies'])->firstWhere('key', $key);

        if ($match === null) {
            abort(404, 'That anomaly indicator is not currently detected.');
        }

        $ack = IntelligenceAnomalyAcknowledgement::updateOrCreate(
            ['anomaly_key' => $key],
            [
                'module' => $match['module'],
                'severity' => $match['severity'],
                'acknowledged_by' => $actor->id,
                'note' => $note,
                'acknowledged_at' => now(),
            ],
        );

        $this->audit->log($actor, 'intelligence.anomaly_acknowledged', "Acknowledged anomaly indicator {$key}", $ack, null, [
            'anomaly_key' => $key,
            'severity' => $match['severity'],
        ]);

        return [
            'key' => $key,
            'acknowledged_at' => $ack->acknowledged_at?->toDateTimeString(),
            'note' => $ack->note,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function orderVolume(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $bFrom, CarbonImmutable $bTo): array
    {
        $rows = Order::query()
            ->whereBetween('created_at', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->selectRaw('DATE(created_at) as date, COUNT(*) as value')
            ->groupBy(DB::raw('DATE(created_at)'))
            ->get();

        $baselineRows = Order::query()
            ->whereBetween('created_at', [$bFrom->startOfDay()->toDateTimeString(), $bTo->endOfDay()->toDateTimeString()])
            ->selectRaw('DATE(created_at) as date, COUNT(*) as value')
            ->groupBy(DB::raw('DATE(created_at)'))
            ->get();

        $window = $this->forecaster->buildDailySeries($from, $to, $rows)['values'];
        $baseline = $this->forecaster->buildDailySeries($bFrom, $bTo, $baselineRows)['values'];

        return $this->statisticalRule(
            key: 'orders.volume_spike.'.$to->toDateString(),
            module: 'orders',
            label: 'Order volume',
            observed: array_sum($window),
            baseline: array_sum($baseline),
            window: $window,
            baselineValues: $baseline,
            unit: 'orders',
            sourceReferences: [],
            explanation: 'Recorded order volume in the recent window is above the recorded baseline.',
            investigation: 'Check whether a promotion, event or seasonal peak explains the change before acting on it.',
            occurredAt: $to->toDateString(),
        );
    }

    /** @return list<array<string, mixed>> */
    private function productionDelays(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $bFrom, CarbonImmutable $bTo): array
    {
        $query = fn (CarbonImmutable $start, CarbonImmutable $end) => ProductionJob::query()
            ->whereNotNull('completed_at')
            ->whereNotNull('required_ready_at')
            ->whereBetween('fulfilment_date', [$start->startOfDay()->toDateTimeString(), $end->endOfDay()->toDateTimeString()])
            ->whereColumn('ready_at', '>', 'required_ready_at')
            ->selectRaw('DATE(fulfilment_date) as date, COUNT(*) as value')
            ->groupBy(DB::raw('DATE(fulfilment_date)'))
            ->get();

        $window = $this->forecaster->buildDailySeries($from, $to, $query($from, $to))['values'];
        $baseline = $this->forecaster->buildDailySeries($bFrom, $bTo, $query($bFrom, $bTo))['values'];

        return $this->statisticalRule(
            key: 'production.delays.'.$to->toDateString(),
            module: 'production',
            label: 'Late production completions',
            observed: array_sum($window),
            baseline: array_sum($baseline),
            window: $window,
            baselineValues: $baseline,
            unit: 'jobs',
            sourceReferences: [],
            explanation: 'More production work was recorded ready after its required time than the baseline rate suggests.',
            investigation: 'Review station staffing and recorded preparation durations for the affected days.',
            occurredAt: $to->toDateString(),
        );
    }

    /** @return list<array<string, mixed>> */
    private function productionAlerts(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $bFrom, CarbonImmutable $bTo): array
    {
        $query = fn (CarbonImmutable $start, CarbonImmutable $end) => ProductionAlert::query()
            ->whereBetween('first_raised_at', [$start->startOfDay()->toDateTimeString(), $end->endOfDay()->toDateTimeString()])
            ->selectRaw('DATE(first_raised_at) as date, COUNT(*) as value')
            ->groupBy(DB::raw('DATE(first_raised_at)'))
            ->get();

        $window = $this->forecaster->buildDailySeries($from, $to, $query($from, $to))['values'];
        $baseline = $this->forecaster->buildDailySeries($bFrom, $bTo, $query($bFrom, $bTo))['values'];

        return $this->statisticalRule(
            key: 'production.alerts.'.$to->toDateString(),
            module: 'production',
            label: 'Preparation alerts',
            observed: array_sum($window),
            baseline: array_sum($baseline),
            window: $window,
            baselineValues: $baseline,
            unit: 'alerts',
            sourceReferences: [],
            explanation: 'More preparation-delay alerts were raised than the recorded baseline.',
            investigation: 'Review the acknowledged alerts and the affected station workload.',
            occurredAt: $to->toDateString(),
        );
    }

    /** @return list<array<string, mixed>> */
    private function failedDeliveries(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $bFrom, CarbonImmutable $bTo): array
    {
        $query = fn (CarbonImmutable $start, CarbonImmutable $end) => ProductionJob::query()
            ->where('dispatch_status', ProductionJob::DISPATCH_FAILED)
            ->whereBetween('delivery_failed_at', [$start->startOfDay()->toDateTimeString(), $end->endOfDay()->toDateTimeString()])
            ->selectRaw('DATE(delivery_failed_at) as date, COUNT(*) as value')
            ->groupBy(DB::raw('DATE(delivery_failed_at)'))
            ->get();

        $window = $this->forecaster->buildDailySeries($from, $to, $query($from, $to))['values'];
        $baseline = $this->forecaster->buildDailySeries($bFrom, $bTo, $query($bFrom, $bTo))['values'];

        return $this->statisticalRule(
            key: 'delivery.failed.'.$to->toDateString(),
            module: 'delivery',
            label: 'Failed deliveries',
            observed: array_sum($window),
            baseline: array_sum($baseline),
            window: $window,
            baselineValues: $baseline,
            unit: 'deliveries',
            sourceReferences: [],
            explanation: 'More delivery attempts failed than the recorded baseline.',
            investigation: 'Review recorded delivery exceptions (access, address, customer availability) for the affected days.',
            occurredAt: $to->toDateString(),
        );
    }

    /** @return list<array<string, mixed>> */
    private function wastage(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $bFrom, CarbonImmutable $bTo): array
    {
        $query = fn (CarbonImmutable $start, CarbonImmutable $end) => StockMovement::query()
            ->whereIn('movement_type', [StockMovement::TYPE_WASTAGE, StockMovement::TYPE_SPOILAGE])
            ->whereBetween('occurred_at', [$start->startOfDay()->toDateTimeString(), $end->endOfDay()->toDateTimeString()])
            ->selectRaw('DATE(occurred_at) as date, SUM(base_quantity) as value')
            ->groupBy(DB::raw('DATE(occurred_at)'))
            ->get();

        $window = $this->forecaster->buildDailySeries($from, $to, $query($from, $to))['values'];
        $baseline = $this->forecaster->buildDailySeries($bFrom, $bTo, $query($bFrom, $bTo))['values'];

        return $this->statisticalRule(
            key: 'inventory.wastage.'.$to->toDateString(),
            module: 'inventory',
            label: 'Recorded wastage and spoilage',
            observed: array_sum($window),
            baseline: array_sum($baseline),
            window: $window,
            baselineValues: $baseline,
            unit: 'base units',
            sourceReferences: [],
            explanation: 'Recorded wastage or spoilage is above the recorded baseline.',
            investigation: 'Review the recorded wastage reasons and batch expiry dates.',
            occurredAt: $to->toDateString(),
            decimal: true,
        );
    }

    /** @return list<array<string, mixed>> */
    private function refunds(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $bFrom, CarbonImmutable $bTo): array
    {
        $query = fn (CarbonImmutable $start, CarbonImmutable $end) => RefundRequest::query()
            ->whereBetween('created_at', [$start->startOfDay()->toDateTimeString(), $end->endOfDay()->toDateTimeString()])
            ->selectRaw('DATE(created_at) as date, COUNT(*) as value')
            ->groupBy(DB::raw('DATE(created_at)'))
            ->get();

        $window = $this->forecaster->buildDailySeries($from, $to, $query($from, $to))['values'];
        $baseline = $this->forecaster->buildDailySeries($bFrom, $bTo, $query($bFrom, $bTo))['values'];

        return $this->statisticalRule(
            key: 'finance.refunds.'.$to->toDateString(),
            module: 'finance',
            label: 'Refund requests',
            observed: array_sum($window),
            baseline: array_sum($baseline),
            window: $window,
            baselineValues: $baseline,
            unit: 'refund requests',
            sourceReferences: [],
            explanation: 'More refund requests were recorded than the baseline suggests.',
            investigation: 'Review the refund reasons and the related orders through the existing refund workflow.',
            occurredAt: $to->toDateString(),
        );
    }

    /** @return list<array<string, mixed>> */
    private function stockDiscrepancies(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lines = StockCountLine::query()
            ->whereNotNull('variance')
            ->whereBetween('counted_at', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->whereHas('session', fn ($query) => $query->whereIn('status', [StockCountSession::STATUS_SUBMITTED, StockCountSession::STATUS_APPROVED]))
            ->with(['item:id,name,sku'])
            ->get();

        $significant = $lines->filter(function (StockCountLine $line): bool {
            $variance = abs((float) $line->variance);
            $system = abs((float) $line->system_quantity);

            return $variance > 0 && ($variance >= 1 || ($system > 0 && $variance / $system >= 0.05));
        });

        if ($significant->isEmpty()) {
            return [];
        }

        $totalVariance = $significant->sum(fn (StockCountLine $line): float => abs((float) $line->variance));

        return [[
            'key' => 'inventory.discrepancy.'.$to->toDateString(),
            'module' => 'inventory',
            'label' => 'Stock-count discrepancies',
            'occurred_at' => $to->toDateString(),
            'observed' => Decimal::quantity($totalVariance),
            'baseline' => 'Zero variance expected',
            'unit' => 'base units',
            'rule' => 'Counted quantity differs from the system quantity by at least 1 unit or 5% in a submitted or approved stock count.',
            'severity' => $totalVariance >= 20 ? 'high' : ($totalVariance >= 5 ? 'medium' : 'low'),
            'explanation' => 'Recorded stock-count variances indicate that physical stock and system stock do not agree.',
            'investigation' => 'Review the count session, recent movements and batch handling for the listed items.',
            'source_references' => $significant->take(10)->map(fn (StockCountLine $line): array => [
                'type' => 'stock_count_line',
                'id' => $line->id,
                'reference' => $line->item?->sku,
                'item' => $line->item?->name,
                'variance' => (string) $line->variance,
            ])->all(),
            'acknowledgement' => null,
        ]];
    }

    /** @return list<array<string, mixed>> */
    private function recurringGaps(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $occurrences = RecurringServiceOccurrence::query()
            ->whereBetween('service_date', [$from->startOfDay()->toDateTimeString(), $to->endOfDay()->toDateTimeString()])
            ->whereIn('operational_status', [
                RecurringServiceOccurrence::OPERATIONAL_SCHEDULED,
                RecurringServiceOccurrence::OPERATIONAL_MISSED,
            ])
            ->with(['plan:id,reference,name'])
            ->get();

        if ($occurrences->isEmpty()) {
            return [];
        }

        return [[
            'key' => 'contracts.occurrence_gap.'.$to->toDateString(),
            'module' => 'contracts',
            'label' => 'Recurring occurrences without generated work',
            'occurred_at' => $to->toDateString(),
            'observed' => $occurrences->count(),
            'baseline' => 0,
            'unit' => 'occurrences',
            'rule' => 'A scheduled recurring service occurrence inside the window has no generated order and is not cancelled.',
            'severity' => $occurrences->count() >= 3 ? 'medium' : 'low',
            'explanation' => 'Scheduled recurring meals exist without generated fulfilment work. This may be a timing effect or a generation gap.',
            'investigation' => 'Review the recurring plan schedule and whether occurrence generation has run for these dates.',
            'source_references' => $occurrences->take(10)->map(fn (RecurringServiceOccurrence $occurrence): array => [
                'type' => 'recurring_occurrence',
                'id' => $occurrence->id,
                'reference' => $occurrence->reference,
                'plan' => $occurrence->plan?->name,
                'service_date' => $occurrence->service_date?->toDateString(),
                'status' => $occurrence->operational_status,
            ])->all(),
            'acknowledgement' => null,
        ]];
    }

    /** @return list<array<string, mixed>> */
    private function supplierDiscrepancies(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lines = GoodsReceiptLine::query()
            ->where(function ($query): void {
                $query->where('rejected_quantity', '>', 0)->orWhere('damaged_quantity', '>', 0);
            })
            ->whereHas('receipt', fn ($query) => $query->whereBetween('received_at', [
                $from->startOfDay()->toDateTimeString(),
                $to->endOfDay()->toDateTimeString(),
            ]))
            ->with(['receipt.purchaseOrder.supplier:id,name'])
            ->get();

        if ($lines->isEmpty()) {
            return [];
        }

        $bySupplier = [];
        foreach ($lines as $line) {
            $supplier = $line->receipt?->purchaseOrder?->supplier;
            $key = $supplier?->id ?? 0;
            $bySupplier[$key] ??= [
                'name' => $supplier?->name ?? 'Unknown supplier',
                'rejected' => 0.0,
                'damaged' => 0.0,
                'lines' => 0,
            ];
            $bySupplier[$key]['rejected'] += (float) $line->rejected_quantity;
            $bySupplier[$key]['damaged'] += (float) $line->damaged_quantity;
            $bySupplier[$key]['lines']++;
        }

        $anomalies = [];
        foreach ($bySupplier as $supplierId => $row) {
            $quantity = $row['rejected'] + $row['damaged'];
            if ($quantity <= 0) {
                continue;
            }

            $anomalies[] = [
                'key' => 'procurement.receipt_discrepancy.'.$supplierId.'.'.$to->toDateString(),
                'module' => 'procurement',
                'label' => 'Goods-receipt discrepancies',
                'occurred_at' => $to->toDateString(),
                'observed' => Decimal::quantity($quantity),
                'baseline' => 'No rejected or damaged quantity expected',
                'unit' => 'base units',
                'rule' => 'A goods receipt in the window recorded rejected or damaged quantity.',
                'severity' => $quantity >= 10 ? 'medium' : 'low',
                'explanation' => 'Received goods were recorded as rejected or damaged.',
                'investigation' => 'Review the receipt, the rejection reason and the supplier conversation record.',
                'source_references' => [[
                    'type' => 'supplier',
                    'id' => $supplierId,
                    'supplier' => $row['name'],
                    'receipt_lines' => $row['lines'],
                ]],
                'acknowledgement' => null,
            ];
        }

        return $anomalies;
    }

    /**
     * Compare a recent daily series with its baseline and emit an anomaly only
     * when a documented threshold is crossed.
     *
     * @param  list<float>  $window
     * @param  list<float>  $baselineValues
     * @return list<array<string, mixed>>
     */
    private function statisticalRule(
        string $key,
        string $module,
        string $label,
        float $observed,
        float $baseline,
        array $window,
        array $baselineValues,
        string $unit,
        array $sourceReferences,
        string $explanation,
        string $investigation,
        string $occurredAt,
        bool $decimal = false,
    ): array {
        $comparison = $this->compare($window, $baselineValues);

        if (! $comparison['triggered']) {
            return [];
        }

        return [[
            'key' => $key,
            'module' => $module,
            'label' => $label,
            'occurred_at' => $occurredAt,
            'observed' => $decimal ? Decimal::quantity($observed) : (string) (int) $observed,
            'baseline' => $decimal ? Decimal::quantity($baseline) : (string) (int) $baseline,
            'unit' => $unit,
            'rule' => $comparison['rule'],
            'severity' => $comparison['severity'],
            'explanation' => $explanation,
            'investigation' => $investigation,
            'source_references' => $sourceReferences,
            'acknowledgement' => null,
        ]];
    }

    /**
     * @param  list<float>  $window
     * @param  list<float>  $baseline
     * @return array{triggered:bool,severity:string,rule:string,window_mean:string,baseline_mean:string,z_score:?string,ratio:?string}
     */
    private function compare(array $window, array $baseline): array
    {
        $threshold = (float) config('intelligence.anomaly.z_threshold', 2.0);
        $ratioThreshold = (float) config('intelligence.anomaly.ratio_threshold', 1.75);
        $minBaseline = (float) config('intelligence.anomaly.min_baseline_total', 5);

        $windowMean = $window === [] ? 0.0 : array_sum($window) / count($window);
        $baselineMean = $baseline === [] ? 0.0 : array_sum($baseline) / count($baseline);
        $baselineTotal = array_sum($baseline);

        $variance = 0.0;
        foreach ($baseline as $value) {
            $variance += ($value - $baselineMean) ** 2;
        }
        $stdDev = $baseline === [] ? 0.0 : sqrt($variance / count($baseline));

        $z = $stdDev > 0 ? ($windowMean - $baselineMean) / $stdDev : null;
        $ratio = $baselineMean > 0 ? $windowMean / $baselineMean : null;

        $triggered = ($z !== null && $z >= $threshold)
            || ($ratio !== null && $ratio >= $ratioThreshold && $baselineTotal >= $minBaseline);

        $severity = 'low';
        if (($z !== null && $z >= 3.0) || ($ratio !== null && $ratio >= 2.5)) {
            $severity = 'high';
        } elseif (($z !== null && $z >= 2.5) || ($ratio !== null && $ratio >= 2.0)) {
            $severity = 'medium';
        }

        return [
            'triggered' => $triggered,
            'severity' => $severity,
            'rule' => 'Recent daily average must exceed the baseline by at least '.$threshold.' standard deviations or reach '.$ratioThreshold.'× the baseline with at least '.$minBaseline.' baseline events.',
            'window_mean' => number_format($windowMean, 2, '.', ''),
            'baseline_mean' => number_format($baselineMean, 2, '.', ''),
            'z_score' => $z === null ? null : number_format($z, 2, '.', ''),
            'ratio' => $ratio === null ? null : number_format($ratio, 2, '.', ''),
        ];
    }

    /** @return list<array{key:string,description:string}> */
    private function rules(): array
    {
        return [
            ['key' => 'orders.volume_spike', 'description' => 'Daily order volume against the preceding period.'],
            ['key' => 'production.delays', 'description' => 'Production completed after its required ready time.'],
            ['key' => 'production.alerts', 'description' => 'Preparation-delay alerts raised by the kitchen.'],
            ['key' => 'delivery.failed', 'description' => 'Delivery attempts recorded as failed.'],
            ['key' => 'inventory.wastage', 'description' => 'Recorded wastage and spoilage quantity.'],
            ['key' => 'inventory.discrepancy', 'description' => 'Stock-count variance above 1 unit or 5%.'],
            ['key' => 'finance.refunds', 'description' => 'Refund requests recorded.'],
            ['key' => 'contracts.occurrence_gap', 'description' => 'Scheduled recurring occurrences without generated work.'],
            ['key' => 'procurement.receipt_discrepancy', 'description' => 'Rejected or damaged quantity on a goods receipt.'],
        ];
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Reporting\CateringReportService;
use App\Services\Reporting\CustomerActivityReportService;
use App\Services\Reporting\ExceptionReportService;
use App\Services\Reporting\FinancialReportService;
use App\Services\Reporting\OverviewReportService;
use App\Services\Reporting\ProductionReportService;
use App\Services\Reporting\ProgrammeReportService;
use App\Services\Reporting\ReportPeriod;
use App\Services\Reporting\ReservationReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 19 — management reporting.
 *
 * Every endpoint is protected by its own reporting permission in routes/api.php.
 * The CSV export of a report is protected by the same permission plus
 * `reports.export`, and it streams the same filtered query the screen uses.
 */
class ReportingController extends Controller
{
    public function overview(Request $request, OverviewReportService $service): JsonResponse
    {
        $validated = $this->validated($request);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->build($period, $request->user()));
    }

    public function catering(Request $request, CateringReportService $service): JsonResponse
    {
        $validated = $this->validated($request, ['status' => ['nullable', 'string', 'max:40']]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->build($period, $validated, $this->page($validated), $this->perPage($validated)));
    }

    public function corporate(Request $request, ProgrammeReportService $service): JsonResponse
    {
        return $this->programme($request, $service, 'corporate');
    }

    public function school(Request $request, ProgrammeReportService $service): JsonResponse
    {
        return $this->programme($request, $service, 'school');
    }

    public function production(Request $request, ProductionReportService $service): JsonResponse
    {
        $validated = $this->validated($request, [
            'status' => ['nullable', 'string', 'max:40'],
            'source_type' => ['nullable', 'in:order,catering,corporate,school'],
        ]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->production($period, $validated, $this->page($validated), $this->perPage($validated)));
    }

    public function delivery(Request $request, ProductionReportService $service): JsonResponse
    {
        $validated = $this->validated($request, [
            'dispatch_status' => ['nullable', 'in:awaiting_dispatch,assigned,collected_by_driver,in_transit,delivered,failed'],
        ]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->delivery($period, $validated, $this->page($validated), $this->perPage($validated)));
    }

    public function reservations(Request $request, ReservationReportService $service): JsonResponse
    {
        $validated = $this->validated($request, [
            'status' => ['nullable', 'in:pending,awaiting_payment,confirmed,declined,cancelled,expired,completed'],
            'resource_mode' => ['nullable', 'in:table,seating_area,venue'],
        ]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->build(
            $period,
            $validated,
            $this->page($validated),
            $this->perPage($validated),
            $this->financialVisible($request),
        ));
    }

    public function quotations(Request $request, FinancialReportService $service): JsonResponse
    {
        $validated = $this->validated($request, [
            'status' => ['nullable', 'in:draft,issued,accepted,declined,expired,cancelled,voided'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'organisation_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->quotations($period, $validated, $this->page($validated), $this->perPage($validated)));
    }

    public function receivables(Request $request, FinancialReportService $service): JsonResponse
    {
        $validated = $this->validated($request, ['only_outstanding' => ['nullable', 'in:true,false']]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->receivables($period, $validated, $this->page($validated), $this->perPage($validated)));
    }

    public function payments(Request $request, FinancialReportService $service): JsonResponse
    {
        $validated = $this->validated($request, [
            'status' => ['nullable', 'in:pending,succeeded,failed,cancelled,refunded'],
            'payment_method' => ['nullable', 'in:cash,gateway'],
        ]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->payments($period, $validated, $this->page($validated), $this->perPage($validated)));
    }

    public function refunds(Request $request, FinancialReportService $service): JsonResponse
    {
        $validated = $this->validated($request, [
            'status' => ['nullable', 'in:requested,approved,submitting,submitted,confirmed,failed,rejected'],
        ]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->refunds($period, $validated, $this->page($validated), $this->perPage($validated)));
    }

    public function customers(Request $request, CustomerActivityReportService $service): JsonResponse
    {
        $validated = $this->validated($request, ['new_only' => ['nullable', 'in:true,false']]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->build(
            $period,
            $validated,
            $this->page($validated),
            $this->perPage($validated),
            $this->financialVisible($request),
        ));
    }

    public function exceptions(Request $request, ExceptionReportService $service): JsonResponse
    {
        $validated = $this->validated($request);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->build($period, $request->user()));
    }

    public function exportCatering(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'catering');
    }

    public function exportCorporate(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'corporate');
    }

    public function exportSchool(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'school');
    }

    public function exportProduction(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'production');
    }

    public function exportDelivery(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'delivery');
    }

    public function exportReservations(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'reservations');
    }

    public function exportQuotations(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'quotations');
    }

    public function exportReceivables(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'receivables');
    }

    public function exportPayments(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'payments');
    }

    public function exportRefunds(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'refunds');
    }

    public function exportCustomers(Request $request): StreamedResponse
    {
        return $this->streamReport($request, 'customers');
    }

    private function streamReport(Request $request, string $report): StreamedResponse
    {
        $validated = $this->validated($request, [
            'status' => ['nullable', 'string', 'max:40'],
            'source_type' => ['nullable', 'in:order,catering,corporate,school'],
            'dispatch_status' => ['nullable', 'string', 'max:40'],
            'resource_mode' => ['nullable', 'in:table,seating_area,venue'],
            'payment_method' => ['nullable', 'in:cash,gateway'],
            'only_outstanding' => ['nullable', 'in:true,false'],
            'new_only' => ['nullable', 'in:true,false'],
        ]);
        $period = ReportPeriod::fromRequest($validated);

        [$headings, $rows] = match ($report) {
            'catering' => [app(CateringReportService::class)->headings(), app(CateringReportService::class)->stream($period, $validated)],
            'corporate' => [app(ProgrammeReportService::class)->headings(), app(ProgrammeReportService::class)->stream('corporate', $period, $validated)],
            'school' => [app(ProgrammeReportService::class)->headings(), app(ProgrammeReportService::class)->stream('school', $period, $validated)],
            'production' => [app(ProductionReportService::class)->productionHeadings(), app(ProductionReportService::class)->productionStream($period, $validated)],
            'delivery' => [app(ProductionReportService::class)->deliveryHeadings(), app(ProductionReportService::class)->deliveryStream($period, $validated)],
            'reservations' => [
                app(ReservationReportService::class)->headings($this->financialVisible($request)),
                app(ReservationReportService::class)->stream($period, $validated, $this->financialVisible($request)),
            ],
            'quotations' => [app(FinancialReportService::class)->quotationHeadings(), app(FinancialReportService::class)->quotationStream($period, $validated)],
            'receivables' => [app(FinancialReportService::class)->receivableHeadings(), app(FinancialReportService::class)->receivableStream($period, $validated)],
            'payments' => [app(FinancialReportService::class)->paymentHeadings(), app(FinancialReportService::class)->paymentStream($period, $validated)],
            'refunds' => [app(FinancialReportService::class)->refundHeadings(), app(FinancialReportService::class)->refundStream($period, $validated)],
            'customers' => [
                app(CustomerActivityReportService::class)->headings($this->financialVisible($request)),
                app(CustomerActivityReportService::class)->stream($period, $validated, $this->financialVisible($request)),
            ],
            default => abort(404, 'Unknown report.'),
        };

        return $this->csv($report.'-'.$period->startDate().'-to-'.$period->endDate().'.csv', $headings, $rows);
    }

    private function programme(Request $request, ProgrammeReportService $service, string $kind): JsonResponse
    {
        $validated = $this->validated($request, ['status' => ['nullable', 'in:pending_approval,approved,rejected,cancelled']]);
        $period = ReportPeriod::fromRequest($validated);

        return $this->ok($service->build($kind, $period, $validated, $this->page($validated), $this->perPage($validated)));
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $extra = []): array
    {
        return $request->validate(array_merge([
            'preset' => ['nullable', 'in:today,this_week,this_month,this_quarter,custom'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            // Each report whitelists its own keys; an unknown one keeps its default order.
            'sort' => ['nullable', 'string', 'max:60'],
            'direction' => ['nullable', 'string', 'max:10'],
        ], $extra));
    }

    /** @param array<string, mixed> $validated */
    private function page(array $validated): int
    {
        return (int) ($validated['page'] ?? 1);
    }

    /** @param array<string, mixed> $validated */
    private function perPage(array $validated): int
    {
        return (int) ($validated['per_page'] ?? 25);
    }

    /** Financial figures inside an operational report follow the financial reporting grants. */
    private function financialVisible(Request $request): bool
    {
        return $request->user()?->hasAnyPermission([
            'reports.receivables.view', 'reports.payments.view', 'reports.refunds.view', 'financials.reports.view',
        ]) ?? false;
    }

    private function ok(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * @param  list<string>  $headings
     * @param  iterable<array<int, string>>  $rows
     */
    private function csv(string $filename, array $headings, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headings, $rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headings);

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($value): string => $this->csvSafe((string) $value), $row));
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Neutralise spreadsheet formula injection without mangling numeric cells. */
    private function csvSafe(string $value): string
    {
        if (preg_match('/^-?\d+(\.\d+)?$/', $value) === 1) {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}

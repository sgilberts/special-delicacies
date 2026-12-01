<?php

namespace App\Http\Controllers\Api\V1\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\OperationalSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 25 — operational financial summary.
 *
 * Not a statutory profit-and-loss statement. Sections that need records the
 * application does not hold are reported as unavailable with the blocking
 * decision, never estimated.
 */
class OperationalSummaryController extends Controller
{
    use FinanceResponses;

    public function __construct(private readonly OperationalSummaryService $summary) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return $this->ok(['data' => $this->summary->build($filters)]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $summary = $this->summary->build($filters);

        return response()->streamDownload(function () use ($summary): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Section', 'Detail', 'Currency', 'Amount', 'Count']);
            fputcsv($out, ['Period', $summary['period']['from'].' to '.$summary['period']['to'], '', '', '']);

            foreach ($summary['receipts']['by_currency'] as $row) {
                fputcsv($out, ['Receipts received', 'Successful received payments', $row['currency'], $row['amount'], $row['receipt_count']]);
            }
            foreach ($summary['refunds']['lifecycle'] as $status => $rows) {
                foreach ($rows as $row) {
                    fputcsv($out, ['Refunds', (string) $status, $row['currency'], $row['amount'], $row['refund_count']]);
                }
            }
            foreach ($summary['credit_notes']['issued'] as $row) {
                fputcsv($out, ['Credit notes', 'Issued credit notes', $row['currency'], $row['amount'], $row['note_count']]);
            }
            foreach ($summary['tax']['by_currency'] as $row) {
                fputcsv($out, ['Tax stored on invoices', 'Issued invoice tax', $row['currency'], $row['tax_amount'], '']);
            }
            foreach ($summary['receivables']['currencies'] as $row) {
                fputcsv($out, ['Receivables', 'Outstanding at period end', $row['currency'], $row['outstanding'], '']);
            }
            foreach ($summary['payables']['currencies'] as $row) {
                fputcsv($out, ['Payables', 'Recorded supplier invoices', $row['currency'], $row['recorded_total'], $row['invoice_count']]);
            }
            foreach ($summary['not_available'] as $row) {
                fputcsv($out, ['Not available', $row['section'].' — '.$row['reason'], '', '', $row['decision']]);
            }

            fclose($out);
        }, 'operational-financial-summary-'.$summary['period']['to'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

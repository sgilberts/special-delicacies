<?php

namespace App\Services\Finance;

use App\Models\CommercialDocument;
use App\Models\RefundRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 25 — operational financial summary.
 *
 * This is NOT a statutory profit-and-loss statement and it does not report a
 * profit or a loss. The application has no expense record, no cost-of-sales
 * record and no revenue-recognition model, so the cost side cannot be measured
 * (D25-03, D25-14). What it reports is a set of operational measures that each
 * have an authoritative source, and it states plainly which sections are
 * unavailable and why.
 *
 * Every figure is grouped by currency and never summed across currencies.
 */
class OperationalSummaryService
{
    public function __construct(
        private readonly ReceivablesService $receivables,
        private readonly PayablesService $payables,
    ) {}

    /** @param array<string, mixed> $filters */
    public function build(array $filters = []): array
    {
        [$from, $to] = $this->period($filters);

        return [
            'period' => ['from' => $from, 'to' => $to, 'timezone' => config('app.timezone')],
            'receipts' => $this->receipts($from, $to),
            'refunds' => $this->refunds($from, $to),
            'credit_notes' => $this->creditNotes($from, $to),
            'tax' => $this->tax($from, $to),
            'receivables' => $this->receivables->summary(['as_of' => $to]),
            'payables' => $this->payables->summary(['from' => $from, 'to' => $to, 'as_of' => $to]),
            'not_available' => $this->notAvailable(),
            'definitions' => $this->definitions(),
        ];
    }

    /** @return array<string, mixed> */
    private function receipts(string $from, string $to): array
    {
        $base = DB::table('payment_transactions')
            ->where('status', 'succeeded')
            ->whereNotNull('received_at')
            ->whereDate('received_at', '>=', $from)
            ->whereDate('received_at', '<=', $to);

        $byCurrency = (clone $base)
            ->select('currency')
            ->selectRaw('ROUND(SUM(amount), 2) as amount')
            ->selectRaw('COUNT(*) as receipt_count')
            ->groupBy('currency')
            ->get()
            ->map(fn ($row): array => [
                'currency' => (string) $row->currency,
                'amount' => Money::format(Money::minor($row->amount)),
                'receipt_count' => (int) $row->receipt_count,
            ])->values()->all();

        $byMethod = (clone $base)
            ->select('currency', 'payment_method')
            ->selectRaw('ROUND(SUM(amount), 2) as amount')
            ->groupBy('currency', 'payment_method')
            ->orderBy('currency')
            ->orderBy('payment_method')
            ->get()
            ->map(fn ($row): array => [
                'currency' => (string) $row->currency,
                'payment_method' => (string) $row->payment_method,
                'amount' => Money::format(Money::minor($row->amount)),
            ])->values()->all();

        $gatewayVerified = (clone $base)
            ->whereNotNull('provider')
            ->whereNotNull('verified_at')
            ->select('currency', 'provider')
            ->selectRaw('ROUND(SUM(amount), 2) as amount')
            ->selectRaw('COUNT(*) as receipt_count')
            ->groupBy('currency', 'provider')
            ->orderBy('currency')
            ->orderBy('provider')
            ->get()
            ->map(fn ($row): array => [
                'currency' => (string) $row->currency,
                'provider' => (string) $row->provider,
                'amount' => Money::format(Money::minor($row->amount)),
                'receipt_count' => (int) $row->receipt_count,
                'settlement' => null,
            ])->values()->all();

        return [
            'by_currency' => $byCurrency,
            'by_payment_method' => $byMethod,
            'gateway_verified' => $gatewayVerified,
            'provider_settlement' => [
                'available' => false,
                'reason' => 'The application records gateway verification, not provider settlement or bank credit. A successful verification does not prove funds were settled.',
                'decision' => 'D25-11',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function refunds(string $from, string $to): array
    {
        $rows = DB::table('refund_requests')
            ->whereDate('requested_at', '>=', $from)
            ->whereDate('requested_at', '<=', $to)
            ->select('status', 'currency')
            ->selectRaw('ROUND(SUM(amount), 2) as amount')
            ->selectRaw('COUNT(*) as refund_count')
            ->groupBy('status', 'currency')
            ->orderBy('status')
            ->get();

        $lifecycle = [];
        foreach ($rows as $row) {
            $lifecycle[(string) $row->status][] = [
                'currency' => (string) $row->currency,
                'amount' => Money::format(Money::minor($row->amount)),
                'refund_count' => (int) $row->refund_count,
            ];
        }

        return [
            'lifecycle' => $lifecycle,
            'note' => 'Counts are by the status recorded on the refund request. A confirmed refund is money returned; an approved refund is not.',
        ];
    }

    /** @return array<string, mixed> */
    private function creditNotes(string $from, string $to): array
    {
        $rows = DB::table('commercial_documents')
            ->where('document_type', CommercialDocument::TYPE_CREDIT_NOTE)
            ->where('status', CommercialDocument::STATUS_ISSUED)
            ->whereNotNull('issued_at')
            ->whereDate('issued_at', '>=', $from)
            ->whereDate('issued_at', '<=', $to)
            ->select('currency')
            ->selectRaw('ROUND(SUM(total), 2) as amount')
            ->selectRaw('COUNT(*) as note_count')
            ->groupBy('currency')
            ->get();

        return [
            'issued' => $rows->map(fn ($row): array => [
                'currency' => (string) $row->currency,
                'amount' => Money::format(Money::minor($row->amount)),
                'note_count' => (int) $row->note_count,
            ])->values()->all(),
            'note' => 'A credit note reduces what a customer owes. It is not a cash refund.',
        ];
    }

    /** @return array<string, mixed> */
    private function tax(string $from, string $to): array
    {
        $base = DB::table('commercial_documents')
            ->where('document_type', CommercialDocument::TYPE_INVOICE)
            ->where('status', CommercialDocument::STATUS_ISSUED)
            ->whereNotNull('issued_at')
            ->whereDate('issued_at', '>=', $from)
            ->whereDate('issued_at', '<=', $to);

        $byCurrency = (clone $base)
            ->select('currency')
            ->selectRaw('ROUND(SUM(tax_amount), 2) as tax_amount')
            ->selectRaw('ROUND(SUM(total), 2) as document_total')
            ->groupBy('currency')
            ->get()
            ->map(fn ($row): array => [
                'currency' => (string) $row->currency,
                'tax_amount' => Money::format(Money::minor($row->tax_amount)),
                'document_total' => Money::format(Money::minor($row->document_total)),
            ])->values()->all();

        $rates = DB::table('commercial_document_lines as l')
            ->join('commercial_documents as d', 'd.id', '=', 'l.commercial_document_id')
            ->where('d.document_type', CommercialDocument::TYPE_INVOICE)
            ->where('d.status', CommercialDocument::STATUS_ISSUED)
            ->whereNotNull('d.issued_at')
            ->whereDate('d.issued_at', '>=', $from)
            ->whereDate('d.issued_at', '<=', $to)
            ->whereNotNull('l.tax_rate')
            ->select('l.tax_rate')
            ->distinct()
            ->orderBy('l.tax_rate')
            ->pluck('l.tax_rate')
            ->map(fn ($rate): string => (string) $rate)
            ->values()
            ->all();

        return [
            'by_currency' => $byCurrency,
            'rates_observed' => $rates,
            'note' => 'Amounts are read from the tax already stored on issued documents. No rate is applied, configured or inferred by Phase 25 (D25-13).',
        ];
    }

    /** @return array<int, array<string, string>> */
    private function notAvailable(): array
    {
        return [
            ['section' => 'Operating expenses', 'decision' => 'D25-03', 'reason' => 'No expense record exists in the application.'],
            ['section' => 'Cost of sales and direct costs', 'decision' => 'D25-14', 'reason' => 'Recipe costing is an estimate and inventory purchases are stock movements, not confirmed expenses.'],
            ['section' => 'Profit or loss', 'decision' => 'D25-14', 'reason' => 'Without a cost side no surplus or deficit can be stated.'],
            ['section' => 'Supplier payments and settlement', 'decision' => 'D25-08', 'reason' => 'No supplier payment record exists.'],
            ['section' => 'Provider and bank settlement', 'decision' => 'D25-11', 'reason' => 'No settlement or bank-credit record exists.'],
            ['section' => 'Cash reconciliation', 'decision' => 'D25-09', 'reason' => 'No cash-count or variance record exists.'],
            ['section' => 'Bank reconciliation', 'decision' => 'D25-10', 'reason' => 'No bank statement source or matching policy is approved.'],
            ['section' => 'Financial period closure', 'decision' => 'D25-16', 'reason' => 'No financial period model exists.'],
        ];
    }

    /** @return array<string, string> */
    public function definitions(): array
    {
        return [
            'receipts' => 'Successful payment transactions with a received timestamp inside the period. This is cash received, not recognised revenue.',
            'refunds' => 'Refund requests raised in the period, grouped by their recorded lifecycle status.',
            'credit_notes' => 'Issued credit notes in the period. A credit note is not a cash refund.',
            'tax' => 'Tax amounts already stored on issued invoices in the period, grouped by currency.',
            'receivables' => 'Outstanding issued invoices as at the period end, using the canonical invoice balance rule.',
            'payables' => 'Supplier invoices recorded in the period. Recorded claims, not approved or settled payables.',
            'currency' => 'Totals are always grouped by currency and never summed across currencies.',
        ];
    }

    /** @return array{0: string, 1: string} */
    private function period(array $filters): array
    {
        $to = filled($filters['to'] ?? null)
            ? Carbon::parse((string) $filters['to'])->toDateString()
            : Carbon::now(config('app.timezone'))->toDateString();

        $from = filled($filters['from'] ?? null)
            ? Carbon::parse((string) $filters['from'])->toDateString()
            : Carbon::parse($to)->startOfMonth()->toDateString();

        return [$from, $to];
    }
}

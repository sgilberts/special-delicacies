<?php

namespace App\Http\Controllers\Api\V1\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\CommercialDocument;
use App\Services\Finance\ReceivablesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 25 — accounts receivable.
 *
 * Read-only over canonical records. The balance shown is the allocation
 * engine's balance; nothing here calculates a second invoice balance.
 */
class ReceivablesController extends Controller
{
    use FinanceResponses;

    public function __construct(private readonly ReceivablesService $receivables) {}

    public function summary(Request $request): JsonResponse
    {
        return $this->ok(['data' => $this->receivables->summary($request->query())]);
    }

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->receivables->invoices($request->query(), $this->requestedSort($request, ReceivablesService::SORTS)), [
            'definitions' => $this->receivables->definitions(),
        ]);
    }

    public function show(CommercialDocument $document): JsonResponse
    {
        abort_unless($document->document_type === CommercialDocument::TYPE_INVOICE, 404);

        return $this->ok(['data' => $this->receivables->detail($document->load(['customer:id,name', 'organisation:id,name']))]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'as_of' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'currency' => ['nullable', 'string', 'size:3'],
            'status' => ['nullable', 'in:open,overdue,partially_paid,unpaid,all'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $rows = $this->receivables->exportRows($filters);
        $headings = $this->receivables->exportHeadings();

        return response()->streamDownload(function () use ($rows, $headings): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headings);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($value): string => $this->csvSafe($value), $row));
            }
            fclose($out);
        }, 'receivables-'.($filters['as_of'] ?? now()->toDateString()).'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\PayablesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 25 — accounts payable register.
 *
 * Read-only. Supplier invoices are recorded claims (Phase 21 P7); there is no
 * supplier payment record, so no paid or outstanding-settlement figure is
 * produced. Settlement awaits D25-08.
 */
class PayablesController extends Controller
{
    use FinanceResponses;

    public function __construct(private readonly PayablesService $payables) {}

    public function summary(Request $request): JsonResponse
    {
        return $this->ok(['data' => $this->payables->summary($request->query())]);
    }

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->payables->invoices($request->query(), $this->requestedSort($request, PayablesService::INVOICE_SORTS)), [
            'policy' => $this->payables->policy(),
            'definitions' => $this->payables->definitions(),
        ]);
    }

    public function suppliers(Request $request): JsonResponse
    {
        return $this->paginated($this->payables->suppliers($request->query(), $this->requestedSort($request, PayablesService::SUPPLIER_SORTS)), [
            'policy' => $this->payables->policy(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'as_of' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'supplier_id' => ['nullable', 'integer'],
            'currency' => ['nullable', 'string', 'size:3'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $rows = $this->payables->exportRows($filters);
        $headings = $this->payables->exportHeadings();

        return response()->streamDownload(function () use ($rows, $headings): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headings);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($value): string => $this->csvSafe($value), $row));
            }
            fclose($out);
        }, 'supplier-invoices-'.now()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

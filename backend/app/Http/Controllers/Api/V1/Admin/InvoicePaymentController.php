<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\CommercialDocument;
use App\Models\PaymentTransaction;
use App\Services\CustomerInvoicePaymentService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Administrative view of customer invoice payments and the permission-guarded
 * confirmation of cash actually received.
 *
 * The figures are read from the same allocation ledger the customer sees; the
 * cash confirmation writes the canonical successful receipt and allocates it
 * through the existing PaymentAllocationService.
 */
class InvoicePaymentController extends Controller
{
    public function __construct(private readonly CustomerInvoicePaymentService $payments) {}

    /** Payment detail for one invoice: summary, receipts and pending cash. */
    public function show(CommercialDocument $commercialDocument): JsonResponse
    {
        abort_unless($commercialDocument->document_type === CommercialDocument::TYPE_INVOICE, 404);

        return response()->json(['success' => true, 'data' => $this->payments->present($commercialDocument)]);
    }

    /** Every cash request awaiting staff confirmation. */
    public function pendingCash(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->payments->pendingCashQueue()]);
    }

    public function confirmCash(Request $request, PaymentTransaction $payment): JsonResponse
    {
        /** @var \App\Models\User $staff */
        $staff = $request->user();

        try {
            $confirmed = $this->payments->confirmCash($payment, $staff, $request);
            $invoice = CommercialDocument::query()->findOrFail($confirmed->commercial_document_id);

            return response()->json([
                'success' => true,
                'message' => 'Cash payment confirmed received.',
                'data' => [
                    'transaction_reference' => $confirmed->transaction_reference,
                    'amount' => (string) $confirmed->amount,
                    'received_at' => $confirmed->received_at?->toIso8601String(),
                    'confirmed_by' => $staff->name,
                    'invoice_payment' => $this->payments->present($invoice),
                ],
            ]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }
    }
}

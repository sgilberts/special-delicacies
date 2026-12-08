<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Services\CustomerInvoicePaymentService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Customer-facing payment of an issued invoice through the existing
 * commercial-document and payment-allocation architecture.
 *
 * Every lookup is scoped to the signed-in customer's own invoice, and every
 * amount is recalculated from the invoice and its allocation ledger. The
 * browser never supplies a trusted total, and a frontend success message never
 * settles anything.
 */
class CustomerInvoicePaymentController extends Controller
{
    public function __construct(private readonly CustomerInvoicePaymentService $payments) {}

    public function pay(Request $request, CommercialDocument $commercialDocument): JsonResponse
    {
        $customer = $this->customer($request);
        $invoice = $this->payments->payableInvoice($customer, $commercialDocument);
        $validated = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01', 'max:1000000000', 'decimal:0,2']]);

        try {
            $result = $this->payments->initialize($customer, $invoice, $validated['amount'] ?? null, $request);

            return response()->json(['success' => true, 'data' => $result]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function verify(Request $request, CommercialDocument $commercialDocument): JsonResponse
    {
        $customer = $this->customer($request);
        $invoice = $this->payments->payableInvoice($customer, $commercialDocument);

        try {
            $result = $this->payments->verify(
                $customer,
                $invoice,
                $request->query('reference') ? (string) $request->query('reference') : null,
            );

            return response()->json(['success' => true, 'data' => [
                'provider_status' => $result['provider_status'],
                'invoice_payment' => $this->payments->present($result['invoice']),
            ]]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }
    }

    public function cash(Request $request, CommercialDocument $commercialDocument): JsonResponse
    {
        $customer = $this->customer($request);
        $invoice = $this->payments->payableInvoice($customer, $commercialDocument);
        $validated = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01', 'max:1000000000', 'decimal:0,2']]);

        try {
            $this->payments->requestCash($customer, $invoice, $validated['amount'] ?? null, $request);

            return response()->json([
                'success' => true,
                'message' => 'Cash payment requested. It is not received until an authorised staff member confirms it.',
                'data' => $this->payments->present($invoice->fresh()),
            ]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }
    }

    /** Pay from the customer's own available credit balance. */
    public function credit(Request $request, CommercialDocument $commercialDocument): JsonResponse
    {
        $customer = $this->customer($request);
        $invoice = $this->payments->payableInvoice($customer, $commercialDocument);
        $validated = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01', 'max:1000000000', 'decimal:0,2']]);

        try {
            $entry = $this->payments->applyWalletCredit($customer, $invoice, $validated['amount'] ?? null, $request);

            return response()->json([
                'success' => true,
                'message' => $invoice->currency.' '.$entry->amount.' of your available credit was applied to this invoice.',
                'data' => $this->payments->present($invoice->fresh()),
            ]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }
    }

    private function customer(Request $request): Customer
    {
        /** @var Customer $customer */
        $customer = $request->user();

        return $customer;
    }
}

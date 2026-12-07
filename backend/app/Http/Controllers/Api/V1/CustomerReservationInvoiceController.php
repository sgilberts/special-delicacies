<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Reservation;
use App\Services\ReservationInvoiceService;
use App\Services\ReservationService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Customer-facing reservation invoice retrieval, acceptance and payment.
 *
 * Every lookup starts with the signed-in customer's own reservation, so a
 * guessed reference, invoice id or amount cannot reach another customer's
 * document. Amounts are always recalculated from the invoice and its allocation
 * ledger; the browser never supplies a total, minimum or outstanding balance.
 */
class CustomerReservationInvoiceController extends Controller
{
    public function __construct(
        private readonly ReservationService $reservations,
        private readonly ReservationInvoiceService $invoices,
    ) {}

    public function show(Request $request, string $reference): JsonResponse
    {
        $reservation = $this->reservations->findVisibleToCustomer($this->customer($request), $reference);
        $invoice = $this->invoices->requireInvoiceFor($this->customer($request), $reservation);

        return response()->json(['success' => true, 'data' => $this->payload($invoice, $reservation)]);
    }

    public function accept(Request $request, string $reference): JsonResponse
    {
        $customer = $this->customer($request);
        $reservation = $this->reservations->findVisibleToCustomer($customer, $reference);

        try {
            $invoice = $this->invoices->accept($customer, $reservation, $request);

            return response()->json([
                'success' => true,
                'message' => 'Invoice accepted.',
                'data' => $this->payload($invoice, $reservation->fresh()),
            ]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }
    }

    public function pay(Request $request, string $reference): JsonResponse
    {
        $customer = $this->customer($request);
        $reservation = $this->reservations->findVisibleToCustomer($customer, $reference);
        $invoice = $this->invoices->requireInvoiceFor($customer, $reservation);
        $validated = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01', 'max:1000000000', 'decimal:0,2']]);

        try {
            $result = $this->invoices->initialize($customer, $reservation, $invoice, $validated['amount'] ?? null, $request);

            return response()->json(['success' => true, 'data' => $result]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function verify(Request $request, string $reference): JsonResponse
    {
        $customer = $this->customer($request);
        $reservation = $this->reservations->findVisibleToCustomer($customer, $reference);
        $invoice = $this->invoices->requireInvoiceFor($customer, $reservation);

        try {
            $result = $this->invoices->verify($customer, $reservation, $invoice, $request->query('reference') ? (string) $request->query('reference') : null);

            return response()->json(['success' => true, 'data' => [
                'provider_status' => $result['provider_status'],
                'invoice' => $this->payload($result['invoice'], $reservation->fresh()),
            ]]);
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        }
    }

    private function payload($invoice, Reservation $reservation): array
    {
        $data = $this->invoices->present($invoice, $reservation);
        $data['history'] = $this->invoices->financialHistory($reservation);

        return $data;
    }

    private function customer(Request $request): Customer
    {
        /** @var Customer $customer */
        $customer = $request->user();

        return $customer;
    }
}

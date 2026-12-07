<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Services\CommercialDocumentService;
use App\Services\ReservationInvoiceService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Reservation-specific invoice preparation and delivery for authorised staff.
 *
 * Access is enforced by the route middleware: `reservations.view` to read and
 * `commercial_documents.manage` / `commercial_documents.issue` to prepare and
 * send. The controller never accepts a customer id, total or reservation link
 * from the browser; those come from the reservation and the server-side totals.
 */
class ReservationInvoiceController extends Controller
{
    public function __construct(
        private readonly ReservationInvoiceService $invoices,
        private readonly CommercialDocumentService $documents,
    ) {}

    public function show(int $reservation): JsonResponse
    {
        $record = $this->findReservation($reservation);
        $invoice = $this->invoices->activeInvoice($record);

        return response()->json([
            'success' => true,
            'data' => [
                'invoice' => $invoice ? $this->invoices->present($invoice, $record) : null,
                'history' => $this->invoices->financialHistory($record),
            ],
        ]);
    }

    public function store(Request $request, int $reservation): JsonResponse
    {
        $record = $this->findReservation($reservation);
        $validator = Validator::make($request->all(), $this->rules());
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $invoice = $this->invoices->prepare($request->user(), $record, $validator->validated(), $request);

            return response()->json([
                'success' => true,
                'message' => 'Draft invoice saved.',
                'data' => $this->invoices->present($invoice, $record->fresh()),
            ]);
        } catch (DomainException $exception) {
            return $this->conflict($exception->getMessage());
        }
    }

    public function send(Request $request, int $reservation): JsonResponse
    {
        $record = $this->findReservation($reservation);

        try {
            $invoice = $this->invoices->send($request->user(), $record, $request);

            return response()->json([
                'success' => true,
                'message' => 'Invoice sent to the customer.',
                'data' => $this->invoices->present($invoice, $record->fresh()),
            ]);
        } catch (DomainException $exception) {
            return $this->conflict($exception->getMessage());
        }
    }

    public function void(Request $request, int $reservation): JsonResponse
    {
        $record = $this->findReservation($reservation);
        $validator = Validator::make($request->all(), ['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'The given data was invalid.', 'errors' => $validator->errors()], 422);
        }
        $invoice = $this->invoices->activeInvoice($record);
        if (! $invoice) {
            return $this->conflict('This reservation has no open invoice to void.');
        }

        try {
            $this->documents->staffTransition($request->user(), $invoice, 'void', $validator->validated()['reason'], $request);

            return response()->json(['success' => true, 'message' => 'Invoice voided.', 'data' => [
                'invoice' => null,
                'history' => $this->invoices->financialHistory($record),
            ]]);
        } catch (DomainException $exception) {
            return $this->conflict($exception->getMessage());
        }
    }

    public function history(int $reservation): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->invoices->financialHistory($this->findReservation($reservation)),
        ]);
    }

    private function findReservation(int $id): Reservation
    {
        $reservation = Reservation::query()->with(['customer:id,name,email,phone', 'events'])->find($id);
        abort_if(! $reservation, 404, 'Reservation not found.');

        return $reservation;
    }

    /** @return array<string, array<int, string>> */
    private function rules(): array
    {
        return [
            'minimum_payment_percentage' => ['nullable', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
            'non_refundable_notice' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'terms' => ['nullable', 'string', 'max:5000'],
            'discount_amount' => ['nullable', 'numeric', 'min:0', 'max:1000000000', 'decimal:0,2'],
            'discount_description' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.menu_item_id' => ['nullable', 'integer', 'exists:menu_items,id'],
            'lines.*.description' => ['nullable', 'required_without:lines.*.menu_item_id', 'string', 'max:255'],
            'lines.*.detail' => ['nullable', 'string', 'max:2000'],
            'lines.*.unit_of_measure' => ['nullable', 'string', 'max:40'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:10000', 'decimal:0,3'],
            'lines.*.unit_price' => ['nullable', 'required_without:lines.*.menu_item_id', 'numeric', 'min:0', 'max:100000', 'decimal:0,2'],
            'lines.*.discount_amount' => ['nullable', 'numeric', 'min:0', 'max:1000000000', 'decimal:0,2'],
            // No approved tax policy exists for reservation invoices; the
            // existing commercial-document rule prohibits inventing one.
            'lines.*.tax_rate' => ['prohibited'],
            'subtotal' => ['prohibited'], 'tax_amount' => ['prohibited'], 'total' => ['prohibited'],
            'currency' => ['prohibited'], 'status' => ['prohibited'], 'document_number' => ['prohibited'],
            'customer_id' => ['prohibited'], 'reservation_id' => ['prohibited'],
        ];
    }

    private function conflict(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 409);
    }
}

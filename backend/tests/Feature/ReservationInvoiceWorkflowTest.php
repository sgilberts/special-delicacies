<?php

namespace Tests\Feature;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Services\ReservationInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\CreatesReservationFixtures;
use Tests\TestCase;

/**
 * Reservation-specific invoice preparation, delivery, acceptance and payment.
 * Amounts are asserted against the server-calculated invoice and the existing
 * payment-allocation ledger; no provider is called.
 */
class ReservationInvoiceWorkflowTest extends TestCase
{
    use RefreshDatabase, CreatesReservationFixtures;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reservationCategory(ReservationCategory::CODE_TABLE, ['pricing_mode' => ReservationCategory::PRICING_QUOTE]);
        $this->customer = $this->reservationCustomer('0205000101');
    }

    public function test_staff_prepare_a_draft_invoice_with_a_server_calculated_minimum(): void
    {
        $staff = $this->staffWith(['reservations.view', 'reservations.financials.view', 'commercial_documents.view', 'commercial_documents.manage']);
        $reservation = $this->reservation();
        Sanctum::actingAs($staff);

        $response = $this->postJson("/api/v1/admin/reservations/{$reservation->id}/invoice", [
            'minimum_payment_percentage' => '50',
            'lines' => [['description' => 'Table reservation', 'quantity' => '1', 'unit_price' => '1000.00']],
        ])->assertOk();

        $response->assertJsonPath('data.status', CommercialDocument::STATUS_DRAFT)
            ->assertJsonPath('data.total', '1000.00')
            ->assertJsonPath('data.minimum_payment_percentage', '50.00')
            ->assertJsonPath('data.minimum_payment_amount', '500.00')
            ->assertJsonPath('data.reservation.reference', $reservation->reference);

        $invoice = CommercialDocument::firstOrFail();
        $this->assertSame($reservation->id, $invoice->reservation_id);
        $this->assertSame('500.00', $invoice->minimum_payment_amount);
        $this->assertDatabaseHas('commercial_document_histories', [
            'commercial_document_id' => $invoice->id,
            'action' => 'reservation_invoice_prepared',
        ]);
    }

    public function test_a_zero_minimum_percentage_is_rejected(): void
    {
        $staff = $this->staffWith(['reservations.view', 'reservations.financials.view', 'commercial_documents.manage']);
        $reservation = $this->reservation();
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/reservations/{$reservation->id}/invoice", [
            'minimum_payment_percentage' => '0',
            'lines' => [['description' => 'Table reservation', 'quantity' => '1', 'unit_price' => '1000.00']],
        ])->assertStatus(422)->assertJsonValidationErrors('minimum_payment_percentage');
    }

    public function test_sending_moves_the_reservation_to_awaiting_payment_and_cannot_be_repeated(): void
    {
        $staff = $this->staffWith(['reservations.view', 'reservations.financials.view', 'commercial_documents.manage', 'commercial_documents.issue']);
        $reservation = $this->reservation();
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/reservations/{$reservation->id}/invoice", [
            'minimum_payment_percentage' => '50',
            'lines' => [['description' => 'Table reservation', 'quantity' => '1', 'unit_price' => '1000.00']],
        ])->assertOk();

        $this->postJson("/api/v1/admin/reservations/{$reservation->id}/invoice/send")
            ->assertOk()
            ->assertJsonPath('data.status', CommercialDocument::STATUS_ISSUED);

        $this->assertSame(Reservation::STATUS_AWAITING_PAYMENT, $reservation->fresh()->status);
        $this->assertDatabaseHas('reservation_status_events', [
            'reservation_id' => $reservation->id,
            'event_type' => 'invoice_sent',
        ]);

        $this->postJson("/api/v1/admin/reservations/{$reservation->id}/invoice/send")->assertStatus(409);
        $this->assertSame(1, CommercialDocument::where('reservation_id', $reservation->id)->count());
    }

    public function test_customer_can_read_and_accept_only_their_own_invoice(): void
    {
        $invoice = $this->sentInvoice();
        $other = $this->reservationCustomer('0205000102');

        Sanctum::actingAs($other);
        $this->getJson("/api/v1/customer/reservations/{$invoice->reservation->reference}/invoice")->assertNotFound();

        Sanctum::actingAs($this->customer);
        $this->getJson("/api/v1/customer/reservations/{$invoice->reservation->reference}/invoice")
            ->assertOk()
            ->assertJsonPath('data.document_number', $invoice->document_number)
            ->assertJsonPath('data.can_accept', true)
            ->assertJsonPath('data.outstanding_amount', '1000.00');

        $accepted = $this->postJson("/api/v1/customer/reservations/{$invoice->reservation->reference}/invoice/accept")
            ->assertOk()
            ->assertJsonPath('data.can_accept', false)
            ->assertJsonPath('data.can_pay', true);

        $this->assertNotNull($accepted->json('data.accepted_at'));
        $this->assertNotNull($invoice->fresh()->accepted_revision);
    }

    public function test_minimum_payment_confirms_without_completing_and_full_payment_does_not_complete_either(): void
    {
        $invoice = $this->sentInvoice();
        $reservation = $invoice->reservation;
        $service = app(ReservationInvoiceService::class);

        $first = $this->pendingPayment($invoice, '500.00', 'RSVINV-TEST-A');
        $service->applyVerified($first, 'provider-a');

        $reservation->refresh();
        $this->assertSame(Reservation::STATUS_CONFIRMED, $reservation->status);
        $this->assertSame(Reservation::PAYMENT_DEPOSIT_PAID, $reservation->payment_status);
        $this->assertSame('500.00', $reservation->amount_paid);
        $this->assertSame(1, PaymentAllocation::count());
        $this->assertNull($reservation->completed_at);

        $second = $this->pendingPayment($invoice, '500.00', 'RSVINV-TEST-B');
        $service->applyVerified($second, 'provider-b');

        $reservation->refresh();
        $this->assertSame(Reservation::STATUS_CONFIRMED, $reservation->status);
        $this->assertSame(Reservation::PAYMENT_PAID, $reservation->payment_status);
        $this->assertSame('1000.00', $reservation->amount_paid);
        $this->assertNull($reservation->completed_at);
        $this->assertDatabaseHas('reservation_status_events', [
            'reservation_id' => $reservation->id,
            'event_type' => 'invoice_paid',
        ]);
    }

    public function test_duplicate_verification_never_double_credits_the_invoice(): void
    {
        $invoice = $this->sentInvoice();
        $service = app(ReservationInvoiceService::class);
        $payment = $this->pendingPayment($invoice, '500.00', 'RSVINV-TEST-DUP');

        $service->applyVerified($payment, 'provider-1');
        $service->applyVerified($payment->fresh(), 'provider-1');

        $this->assertSame(1, PaymentAllocation::count());
        $this->assertSame('500.00', $service->summary($invoice->fresh())['paid_amount']);
    }

    public function test_staff_without_financial_or_document_permissions_cannot_read_the_invoice(): void
    {
        $invoice = $this->sentInvoice();
        $staff = $this->staffWith(['reservations.view']);
        Sanctum::actingAs($staff);

        $this->getJson("/api/v1/admin/reservations/{$invoice->reservation_id}/invoice")->assertForbidden();
    }

    private function reservation(): Reservation
    {
        $category = ReservationCategory::query()->where('code', ReservationCategory::CODE_TABLE)->firstOrFail();

        return Reservation::create([
            'reference' => 'RSV-'.Str::upper(Str::random(8)),
            'reservation_category_id' => $category->id,
            'customer_id' => $this->customer->id,
            'resource_mode' => Reservation::MODE_TABLE,
            'status' => Reservation::STATUS_PENDING,
            'payment_status' => Reservation::PAYMENT_NOT_REQUIRED,
            'party_size' => 4,
            'starts_at' => now()->addDays(3)->setTime(18, 0),
            'ends_at' => now()->addDays(3)->setTime(20, 0),
            'contact_name' => $this->customer->name,
            'contact_phone' => $this->customer->phone,
            'contact_email' => $this->customer->email,
            'price_total' => '1000.00',
            'currency' => 'GHS',
            'deposit_percentage' => '0.00',
            'deposit_required' => '0.00',
            'amount_paid' => '0.00',
            'submitted_at' => now(),
        ]);
    }

    private function sentInvoice(): CommercialDocument
    {
        $staff = $this->staffWith(['reservations.view', 'reservations.financials.view', 'commercial_documents.manage', 'commercial_documents.issue']);
        $reservation = $this->reservation();
        Sanctum::actingAs($staff);

        $this->postJson("/api/v1/admin/reservations/{$reservation->id}/invoice", [
            'minimum_payment_percentage' => '50',
            'non_refundable_notice' => 'The confirmation payment is non-refundable.',
            'lines' => [['description' => 'Table reservation', 'quantity' => '1', 'unit_price' => '1000.00']],
        ])->assertOk();
        $this->postJson("/api/v1/admin/reservations/{$reservation->id}/invoice/send")->assertOk();

        return CommercialDocument::query()->where('reservation_id', $reservation->id)->firstOrFail();
    }

    private function pendingPayment(CommercialDocument $invoice, string $amount, string $reference): PaymentTransaction
    {
        return PaymentTransaction::create([
            'order_id' => null,
            'reservation_id' => $invoice->reservation_id,
            'commercial_document_id' => $invoice->id,
            'customer_id' => $this->customer->id,
            'organisation_id' => null,
            'payment_purpose' => ReservationInvoiceService::PURPOSE,
            'transaction_reference' => $reference,
            'provider' => 'paystack',
            'payment_method' => 'gateway',
            'amount' => $amount,
            'currency' => 'GHS',
            'status' => 'pending',
            'reporting_date' => now()->toDateString(),
        ]);
    }
}

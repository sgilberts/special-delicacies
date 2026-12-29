<?php

namespace Tests\Feature\Concerns;

use App\Models\CommercialDocument;
use App\Models\Customer;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\User;
use App\Services\CustomerInvoicePaymentService;
use App\Services\PaymentAllocationService;
use App\Services\RefundService;
use App\Services\ReservationInvoiceService;
use App\Services\ReservationPaymentService;
use Illuminate\Support\Str;

/** Money records written straight to the ledger tables, without HTTP. */
trait CreatesPaymentFixtures
{
    protected function paystackGateway(): PaymentGateway
    {
        return PaymentGateway::query()->first() ?? PaymentGateway::create([
            'provider' => 'paystack', 'display_name' => 'Paystack', 'public_key' => 'pk_test', 'secret_key' => 'sk_test',
            'is_enabled' => true, 'is_default' => true,
        ]);
    }

    protected function reservationOf(Customer $customer, array $overrides = []): Reservation
    {
        $category = ReservationCategory::query()->first() ?? ReservationCategory::create([
            'code' => ReservationCategory::CODE_TABLE, 'name' => 'Table', 'pricing_mode' => ReservationCategory::PRICING_QUOTE,
            'deposit_percentage' => '0.00', 'requires_approval' => false, 'is_active' => true,
        ]);

        return Reservation::create($overrides + [
            'reference' => 'RSV-'.Str::upper(Str::random(8)), 'reservation_category_id' => $category->id, 'customer_id' => $customer->id,
            'resource_mode' => Reservation::MODE_TABLE, 'status' => Reservation::STATUS_CONFIRMED, 'payment_status' => Reservation::PAYMENT_NOT_REQUIRED,
            'party_size' => 4, 'starts_at' => now()->addDays(3)->setTime(18, 0), 'ends_at' => now()->addDays(3)->setTime(20, 0),
            'contact_name' => $customer->name, 'contact_phone' => $customer->phone, 'contact_email' => $customer->email,
            'price_total' => '0.00', 'currency' => 'GHS', 'deposit_percentage' => '0.00', 'deposit_required' => '0.00', 'amount_paid' => '0.00', 'submitted_at' => now(),
        ]);
    }

    protected function issuedInvoiceFor(Customer $customer, string $total, ?Reservation $reservation = null): CommercialDocument
    {
        $invoice = CommercialDocument::create([
            'document_number' => 'INV-'.Str::upper(Str::random(10)), 'document_type' => CommercialDocument::TYPE_INVOICE,
            'status' => CommercialDocument::STATUS_ISSUED, 'customer_id' => $customer->id, 'currency' => 'GHS', 'subtotal' => $total,
            'discount_amount' => '0.00', 'tax_amount' => '0.00', 'total' => $total, 'issue_date' => today(), 'issued_at' => now(),
        ]);
        $invoice->forceFill(['reservation_id' => $reservation?->id, 'accepted_at' => now()])->save();

        return $invoice;
    }

    protected function receipt(Customer $customer, string $amount, array $overrides = []): PaymentTransaction
    {
        return PaymentTransaction::create($overrides + [
            'customer_id' => $customer->id, 'payment_purpose' => CustomerInvoicePaymentService::PURPOSE, 'amount' => $amount,
            'transaction_reference' => 'TEST-'.Str::upper(Str::random(12)), 'provider' => 'paystack', 'payment_method' => 'gateway',
            'currency' => 'GHS', 'status' => 'pending', 'reporting_date' => now()->toDateString(),
            'metadata' => ['gateway_id' => $this->paystackGateway()->id],
        ]);
    }

    /** Money received that names no invoice yet. */
    protected function looseReceipt(Customer $customer, string $amount): PaymentTransaction
    {
        return $this->receipt($customer, $amount, ['status' => 'succeeded', 'verified_at' => now(), 'received_at' => now()]);
    }

    protected function reservationCheckout(CommercialDocument $invoice, string $amount): PaymentTransaction
    {
        return $this->receipt($invoice->customer, $amount, [
            'reservation_id' => $invoice->reservation_id, 'commercial_document_id' => $invoice->id, 'payment_purpose' => ReservationInvoiceService::PURPOSE,
        ]);
    }

    protected function depositCheckout(Reservation $reservation, string $amount): PaymentTransaction
    {
        return $this->receipt($reservation->customer, $amount, ['reservation_id' => $reservation->id, 'payment_purpose' => ReservationPaymentService::PURPOSE]);
    }

    protected function outstanding(CommercialDocument $invoice): string
    {
        return app(PaymentAllocationService::class)->balance($invoice->fresh())['outstanding_balance'];
    }

    /** A refund taken to the given stage by two different staff members. */
    protected function refund(PaymentTransaction $payment, string $amount, string $stage, User $requester, User $approver): RefundRequest
    {
        $refunds = app(RefundService::class);
        $refund = $refunds->create($payment->id, $amount, 'Agreed with the customer', 'RF-'.Str::upper(Str::random(12)), $requester);
        if ($stage === RefundRequest::STATUS_REQUESTED) {
            return $refund;
        }
        if ($stage === RefundRequest::STATUS_REJECTED) {
            return $refunds->reject($refund->id, $approver, 'Not agreed');
        }
        $refund = $refunds->approve($refund->id, $approver);
        if ($stage === RefundRequest::STATUS_APPROVED) {
            return $refund;
        }
        $refund = $refunds->submit($refund->id, $approver);

        return match ($stage) {
            RefundRequest::STATUS_SUBMITTED => $refund,
            RefundRequest::STATUS_FAILED => $refunds->fail($refund->id, $approver, 'The bank returned it'),
            RefundRequest::STATUS_CONFIRMED => $refunds->confirm($refund->id, $approver, 'BANK-1', 'Signed receipt on file'),
        };
    }
}

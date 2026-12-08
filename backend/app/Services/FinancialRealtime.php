<?php

namespace App\Services;

use App\Events\CustomerFinancialUpdated;
use App\Events\CustomerWalletUpdated;
use App\Events\FinancialDocumentUpdated;
use App\Models\CommercialDocument;
use App\Models\Customer;

/**
 * Broadcasts the financial position of a document or a customer wallet after
 * the owning service has committed.
 *
 * Callers invoke this *after* their transaction returns, so a listener never
 * sees a state the database has not accepted. Both events carry the
 * authoritative totals this class reads back from the committed records, which
 * lets a screen patch one record instead of reloading a table.
 */
class FinancialRealtime
{
    public function documentChanged(CommercialDocument $document): void
    {
        $fresh = CommercialDocument::query()->find($document->id);
        if (! $fresh) {
            return;
        }

        $balance = app(PaymentAllocationService::class)->balance($fresh);
        $kind = $fresh->document_type === CommercialDocument::TYPE_INVOICE ? 'invoice' : 'quotation';

        event(new FinancialDocumentUpdated($fresh, [
            'payment_state' => $balance['payment_state'],
            'settled_amount' => $balance['settled_amount'],
            'outstanding_balance' => $balance['outstanding_balance'],
        ]));

        if ($fresh->customer_id !== null) {
            event(new CustomerFinancialUpdated(
                customerId: (int) $fresh->customer_id,
                kind: $kind,
                documentId: (int) $fresh->id,
                documentNumber: (string) $fresh->document_number,
                status: (string) $fresh->status,
                paymentState: $balance['payment_state'],
                settledAmount: $balance['settled_amount'],
                outstandingBalance: $balance['outstanding_balance'],
                currency: (string) $fresh->currency,
                occurredAt: now()->toISOString(),
            ));
        }
    }

    public function walletChanged(Customer $customer, string $currency): void
    {
        $available = app(CustomerCreditService::class)->balanceMinor($customer, $currency);

        event(new CustomerWalletUpdated(
            customerId: (int) $customer->id,
            currency: $currency,
            availableBalance: PaymentAllocationService::formatMinorUnits($available),
            occurredAt: now()->toISOString(),
        ));
    }
}

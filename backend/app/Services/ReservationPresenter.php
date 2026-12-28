<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\ReservationAllocation;
use App\Models\PaymentTransaction;

/**
 * Phase 15 — stable API representation of a reservation for the public,
 * customer and staff surfaces. Internal notes and audit detail are only
 * included for staff.
 */
class ReservationPresenter
{
    public const STATUS_LABELS = [
        Reservation::STATUS_PENDING => 'Awaiting review',
        Reservation::STATUS_AWAITING_PAYMENT => 'Awaiting deposit',
        Reservation::STATUS_CONFIRMED => 'Confirmed',
        Reservation::STATUS_DECLINED => 'Declined',
        Reservation::STATUS_CANCELLED => 'Cancelled',
        Reservation::STATUS_EXPIRED => 'Expired',
        Reservation::STATUS_COMPLETED => 'Completed',
    ];

    public const PAYMENT_LABELS = [
        Reservation::PAYMENT_NOT_REQUIRED => 'No deposit required',
        Reservation::PAYMENT_PENDING => 'Deposit pending',
        Reservation::PAYMENT_DEPOSIT_PAID => 'Deposit paid',
        Reservation::PAYMENT_PAID => 'Paid in full',
    ];

    public function present(Reservation $reservation, string $view = 'customer', bool $includeFinancials = true): array
    {
        $reservation->loadMissing(['category', 'allocations.table.seatingArea', 'allocations.seatingArea', 'quotation', 'invoices.activeAllocations', 'invoices.creditApplications']);

        $totalMinor = PaymentAllocationService::toMinorUnits((string) $reservation->price_total);
        $depositMinor = PaymentAllocationService::toMinorUnits((string) $reservation->deposit_required);
        $paidMinor = PaymentAllocationService::toMinorUnits((string) $reservation->amount_paid);

        $tables = $reservation->allocations
            ->filter(fn (ReservationAllocation $allocation) => $allocation->resource_type === ReservationAllocation::TYPE_TABLE)
            ->map(fn (ReservationAllocation $allocation) => [
                'id' => $allocation->restaurant_table_id,
                'table_number' => $allocation->table?->table_number,
                'display_name' => $allocation->table?->display_name ?: ($allocation->table ? 'Table '.$allocation->table->table_number : null),
                'capacity' => $allocation->table?->capacity,
            ])->values();

        $areas = $reservation->allocations
            ->filter(fn (ReservationAllocation $allocation) => $allocation->resource_type === ReservationAllocation::TYPE_AREA)
            ->map(fn (ReservationAllocation $allocation) => [
                'id' => $allocation->seating_area_id,
                'name' => $allocation->seatingArea?->name,
                'capacity' => $allocation->seatingArea?->capacity,
            ])->filter(fn (array $row) => $row['id'] !== null)->values();
        $area = $areas->first() ? (object) $areas->first() : null;

        $isStaff = $view === 'staff';

        $payload = [
            'id' => $reservation->id,
            'reference' => $reservation->reference,
            'status' => $reservation->status,
            'status_label' => self::STATUS_LABELS[$reservation->status] ?? $reservation->status,
            'payment_status' => $reservation->payment_status,
            'payment_status_label' => self::PAYMENT_LABELS[$reservation->payment_status] ?? $reservation->payment_status,
            'resource_mode' => $reservation->resource_mode,
            'category' => [
                'code' => $reservation->category?->code,
                'name' => $reservation->category?->name,
                'requires_approval' => (bool) $reservation->category?->requires_approval,
            ],
            'party_size' => $reservation->party_size,
            'starts_at' => $reservation->starts_at?->toIso8601String(),
            'ends_at' => $reservation->ends_at?->toIso8601String(),
            'is_multi_day' => $reservation->isMultiDay(),
            'contact' => [
                'name' => $reservation->contact_name,
                'phone' => $reservation->contact_phone,
                'email' => $reservation->contact_email,
            ],
            'tables' => $tables,
            'seating_area' => $area ? ['id' => $area->id, 'name' => $area->name] : null,
            'seating_areas' => $areas,
            'special_requests' => $reservation->special_requests,
            'financials' => [
                'currency' => $reservation->currency,
                'price_total' => PaymentAllocationService::formatMinorUnits($totalMinor),
                'deposit_percentage' => (string) $reservation->deposit_percentage,
                'deposit_required' => PaymentAllocationService::formatMinorUnits($depositMinor),
                'amount_paid' => PaymentAllocationService::formatMinorUnits($paidMinor),
                'deposit_outstanding' => PaymentAllocationService::formatMinorUnits(max(0, $depositMinor - $paidMinor)),
                'balance' => PaymentAllocationService::formatMinorUnits(max(0, $totalMinor - $paidMinor)),
                // Phase 16: the shared deposit/balance milestone language, derived
                // from the reservation's own snapshot. No schedule rows are
                // written and no due date or deadline policy is invented.
                'payment_schedule' => $this->paymentSchedule($totalMinor, $depositMinor, $paidMinor, (string) $reservation->deposit_percentage),
            ],
            // What is owed, separate from whether the service has happened.
            'financial_summary' => $this->financialSummary($reservation),
            'price_breakdown' => $reservation->price_breakdown,
            'hold_expires_at' => $reservation->hold_expires_at?->toIso8601String(),
            'quotation' => $reservation->quotation ? [
                'document_number' => $reservation->quotation->document_number,
                'status' => $reservation->quotation->status,
                'total' => $reservation->quotation->total,
            ] : null,
            // Reservation-specific invoice terms. The full document (lines,
            // payments, history) is fetched from the dedicated invoice route.
            'invoice' => app(ReservationInvoiceService::class)->summaryBlock($reservation),
            'created_at' => $reservation->created_at?->toIso8601String(),
            'updated_at' => $reservation->updated_at?->toIso8601String(),
            'confirmed_at' => $reservation->confirmed_at?->toIso8601String(),
            'can_pay_deposit' => in_array($view, ['public', 'customer'], true)
                && $reservation->status === Reservation::STATUS_AWAITING_PAYMENT
                && max(0, $depositMinor - $paidMinor) > 0
                && $reservation->holdIsLive(),
            'can_cancel' => in_array($reservation->status, [
                Reservation::STATUS_PENDING, Reservation::STATUS_AWAITING_PAYMENT, Reservation::STATUS_CONFIRMED,
            ], true),
        ];

        // Phase 18: unified milestone timeline (public-safe: labels and times only).
        $timeline = app(TrackingTimeline::class)->reservation($reservation);
        $payload['timeline'] = $timeline['events'];
        $payload['next_step'] = $timeline['next_step'];

        if ($isStaff) {
            $payload['internal_notes'] = $reservation->internal_notes;
            $payload['decision_reason'] = $reservation->decision_reason;
            $payload['cancellation_reason'] = $reservation->cancellation_reason;
            $payload['customer_id'] = $reservation->customer_id;
            $payload['organisation_id'] = $reservation->organisation_id;
            $payload['events'] = $reservation->events->map(fn ($event) => [
                'event_type' => $event->event_type,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'actor_type' => $event->actor_type,
                'actor_id' => $event->actor_id,
                'notes' => $event->notes,
                'created_at' => $event->created_at?->toIso8601String(),
            ])->values();
            $payload['deposit_changes'] = $reservation->depositChanges->map(fn ($change) => [
                'old_percentage' => (string) $change->old_percentage,
                'new_percentage' => (string) $change->new_percentage,
                'old_deposit_required' => (string) $change->old_deposit_required,
                'new_deposit_required' => (string) $change->new_deposit_required,
                'old_price_total' => (string) $change->old_price_total,
                'new_price_total' => (string) $change->new_price_total,
                'reason' => $change->reason,
                'actor_user_id' => $change->actor_user_id,
                'created_at' => $change->created_at?->toIso8601String(),
            ])->values();
            $payload['payments'] = $reservation->payments->map(fn (PaymentTransaction $payment) => [
                'transaction_reference' => $payment->transaction_reference,
                'provider' => $payment->provider,
                'payment_method' => $payment->payment_method,
                'amount' => (string) $payment->amount,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'verified_at' => $payment->verified_at?->toIso8601String(),
                'created_at' => $payment->created_at?->toIso8601String(),
            ])->values();
        }

        if (! $includeFinancials) {
            // Staff without reservation financial permission never receive
            // prices, deposits, payment records or deposit-change history.
            unset(
                $payload['financials'],
                $payload['financial_summary'],
                $payload['price_breakdown'],
                $payload['quotation'],
                $payload['invoice'],
                $payload['deposit_changes'],
                $payload['payments'],
            );
            $payload['financials_restricted'] = true;
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function financialSummary(Reservation $reservation): array
    {
        $completed = $reservation->status === Reservation::STATUS_COMPLETED;
        $minor = fn ($amount): int => PaymentAllocationService::toMinorUnits((string) ($amount ?? '0'));
        $invoice = $reservation->invoices
            ->where('status', \App\Models\CommercialDocument::STATUS_ISSUED)->whereNull('voided_at')
            ->sortByDesc('id')->first();
        if ($invoice) {
            $summary = app(ReservationInvoiceService::class)->summary($invoice);

            return ServiceFinancials::block($invoice->currency, $minor($summary['invoice_total']), $minor($summary['paid_amount']), $minor($summary['minimum_payment_amount']), $completed);
        }

        return ServiceFinancials::block($reservation->currency, $minor($reservation->price_total), $minor($reservation->amount_paid), $minor($reservation->deposit_required), $completed);
    }

    /**
     * Deposit + balance milestones derived from the reservation's own amounts.
     *
     * Paid amounts are applied in order against the deposit first, then the
     * balance, so a milestone is never reported as settled before real verified
     * money covers it. A reservation with a 0% deposit policy produces a single
     * balance milestone — the configuration is reported as it stands and no
     * replacement percentage is invented.
     *
     * @return array<int, array<string, mixed>>
     */
    private function paymentSchedule(int $totalMinor, int $depositMinor, int $paidMinor, string $depositPercentage): array
    {
        if ($totalMinor <= 0) {
            return [];
        }

        $rows = [];
        $remaining = $paidMinor;

        if ($depositMinor > 0) {
            $applied = min($depositMinor, $remaining);
            $remaining -= $applied;
            $rows[] = $this->scheduleRow('deposit', 'Confirmation deposit', $depositMinor, $applied, $depositPercentage);
        }

        $balanceMinor = $totalMinor - $depositMinor;
        if ($balanceMinor > 0) {
            $applied = min($balanceMinor, $remaining);
            $rows[] = $this->scheduleRow('balance', 'Balance', $balanceMinor, $applied, null);
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function scheduleRow(string $kind, string $label, int $amountMinor, int $paidMinor, ?string $percentage): array
    {
        return [
            'kind' => $kind,
            'label' => $label,
            'percentage' => $percentage,
            'amount' => PaymentAllocationService::formatMinorUnits($amountMinor),
            'paid_amount' => PaymentAllocationService::formatMinorUnits($paidMinor),
            'outstanding_amount' => PaymentAllocationService::formatMinorUnits(max(0, $amountMinor - $paidMinor)),
            'status' => match (true) {
                $paidMinor >= $amountMinor => 'paid',
                $paidMinor > 0 => 'partially_paid',
                default => 'pending',
            },
            'due_date' => null,
        ];
    }
}

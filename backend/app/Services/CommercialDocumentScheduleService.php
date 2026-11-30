<?php

namespace App\Services;

use App\Models\CommercialDocument;
use App\Models\CommercialDocumentHistory;
use App\Models\CommercialDocumentPaymentSchedule;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 11B.6.5 — configurable payment schedules and deposit terms.
 *
 * Schedule rows are planning data. Paid amounts and outstanding balances are
 * derived from the existing payment allocations and applied customer credit, so
 * a scheduled instalment is never reported as paid until real money settles it.
 * All money is handled in integer minor units.
 */
class CommercialDocumentScheduleService
{
    public function __construct(private readonly PaymentAllocationService $allocations) {}

    /**
     * Replace the whole schedule for a document. The scheduled amounts must add
     * up to the document total exactly; partial schedules are rejected so an
     * invoice can never be under- or over-committed.
     *
     * @param  array<int, array{kind?: string, due_date?: ?string, amount?: string|int|float|null, percentage?: string|int|float|null, notes?: ?string}>  $rows
     * @throws DomainException
     */
    public function replace(User $actor, CommercialDocument $document, array $rows, Request $request): array
    {
        return DB::transaction(function () use ($actor, $document, $rows, $request): array {
            /** @var CommercialDocument $locked */
            $locked = CommercialDocument::query()->lockForUpdate()->findOrFail($document->id);
            $this->assertManageable($locked);

            $totalMinor = PaymentAllocationService::toMinorUnits((string) $locked->total);
            if ($totalMinor <= 0) {
                throw new DomainException('A payment schedule requires a document total greater than zero.');
            }
            if ($rows === []) {
                throw new DomainException('Add at least one scheduled instalment.');
            }

            $prepared = [];
            $scheduledMinor = 0;

            foreach (array_values($rows) as $index => $row) {
                $kind = (string) ($row['kind'] ?? CommercialDocumentPaymentSchedule::KIND_INSTALMENT);
                if (! in_array($kind, CommercialDocumentPaymentSchedule::KINDS, true)) {
                    throw new DomainException('Unsupported payment schedule row type.');
                }

                $percentage = null;
                if (isset($row['percentage']) && $row['percentage'] !== '' && $row['percentage'] !== null) {
                    if (isset($row['amount']) && $row['amount'] !== '' && $row['amount'] !== null) {
                        throw new DomainException('Give either an amount or a percentage for a scheduled instalment, not both.');
                    }
                    $percentage = $this->scaledInteger((string) $row['percentage'], 4);
                    if ($percentage <= 0 || $percentage > 1_000_000) {
                        throw new DomainException('Scheduled percentages must be greater than zero and at most 100.');
                    }
                    $amountMinor = $this->roundDivide($totalMinor * $percentage, 1_000_000);
                } else {
                    $amountMinor = PaymentAllocationService::toMinorUnits((string) ($row['amount'] ?? '0'));
                }

                if ($amountMinor <= 0) {
                    throw new DomainException('Every scheduled amount must be greater than zero.');
                }

                $scheduledMinor += $amountMinor;
                $prepared[] = [
                    'position' => $index,
                    'kind' => $kind,
                    'due_date' => $row['due_date'] ?? null,
                    'percentage' => $percentage === null ? null : number_format($percentage / 10000, 4, '.', ''),
                    'amount' => PaymentAllocationService::formatMinorUnits($amountMinor),
                    'notes' => $row['notes'] ?? null,
                    'created_by' => $actor->id,
                ];
            }

            if ($scheduledMinor !== $totalMinor) {
                throw new DomainException(sprintf(
                    'Scheduled amounts must add up to the document total of %s %s.',
                    $locked->currency,
                    PaymentAllocationService::formatMinorUnits($totalMinor)
                ));
            }

            $locked->paymentSchedules()->delete();
            foreach ($prepared as $row) {
                $locked->paymentSchedules()->create($row);
            }

            CommercialDocumentHistory::create([
                'commercial_document_id' => $locked->id,
                'user_id' => $actor->id,
                'action' => 'payment_schedule_updated',
                'metadata' => ['schedules' => $prepared],
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 500),
            ]);

            return $this->summary($locked->fresh(['paymentSchedules']));
        });
    }

    /**
     * Present the schedule with the settled amount applied in order across the
     * planned instalments. No scheduled row is written when money arrives.
     */
    public function summary(CommercialDocument $document): array
    {
        $document->loadMissing('paymentSchedules');

        $totalMinor = PaymentAllocationService::toMinorUnits((string) $document->total);
        $outstandingMinor = max(0, $this->allocations->invoiceOutstandingMinor($document));
        $settledMinor = max(0, $totalMinor - $outstandingMinor);

        $remaining = $settledMinor;
        $scheduledMinor = 0;
        $rows = [];

        foreach ($document->paymentSchedules as $schedule) {
            $amountMinor = PaymentAllocationService::toMinorUnits((string) $schedule->amount);
            $scheduledMinor += $amountMinor;
            $appliedMinor = min($amountMinor, $remaining);
            $remaining -= $appliedMinor;

            $status = match (true) {
                $appliedMinor >= $amountMinor => 'paid',
                $appliedMinor > 0 => 'partially_paid',
                $schedule->due_date !== null && $schedule->due_date->lt(today()) => 'overdue',
                default => 'pending',
            };

            $rows[] = [
                'id' => $schedule->id,
                'position' => $schedule->position,
                'kind' => $schedule->kind,
                'due_date' => $schedule->due_date?->toDateString(),
                'percentage' => $schedule->percentage,
                'amount' => PaymentAllocationService::formatMinorUnits($amountMinor),
                'paid_amount' => PaymentAllocationService::formatMinorUnits($appliedMinor),
                'outstanding_amount' => PaymentAllocationService::formatMinorUnits($amountMinor - $appliedMinor),
                'status' => $status,
                'notes' => $schedule->notes,
            ];
        }

        return [
            'document_id' => $document->id,
            'document_number' => $document->document_number,
            'currency' => $document->currency,
            'total' => PaymentAllocationService::formatMinorUnits($totalMinor),
            'scheduled_total' => PaymentAllocationService::formatMinorUnits($scheduledMinor),
            'settled_amount' => PaymentAllocationService::formatMinorUnits($settledMinor),
            'outstanding_balance' => PaymentAllocationService::formatMinorUnits($outstandingMinor),
            'schedules' => $rows,
        ];
    }

    /** @throws DomainException */
    private function assertManageable(CommercialDocument $document): void
    {
        if (! in_array($document->document_type, [CommercialDocument::TYPE_QUOTATION, CommercialDocument::TYPE_INVOICE], true)) {
            throw new DomainException('Payment schedules are available for quotations and invoices only.');
        }
        if (in_array($document->status, [
            CommercialDocument::STATUS_CANCELLED,
            CommercialDocument::STATUS_VOIDED,
            CommercialDocument::STATUS_DECLINED,
            CommercialDocument::STATUS_EXPIRED,
        ], true)) {
            throw new DomainException('A payment schedule cannot be set on this document in its current status.');
        }
    }

    private function scaledInteger(string $value, int $scale): int
    {
        if (! preg_match('/^(\d{1,10})(?:\.(\d{1,'.$scale.'}))?$/', trim($value), $matches)) {
            throw new DomainException('Scheduled percentages must be valid non-negative decimal values.');
        }
        $fraction = str_pad($matches[2] ?? '', $scale, '0');

        return ((int) $matches[1] * (10 ** $scale)) + (int) ($fraction === '' ? 0 : $fraction);
    }

    private function roundDivide(int $numerator, int $denominator): int
    {
        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }
}

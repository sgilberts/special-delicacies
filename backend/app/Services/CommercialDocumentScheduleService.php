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
     * Replace the whole schedule for a document.
     *
     * Percentage milestones are resolved on the server against the document
     * total in minor units. Their rounded amounts can drift from the total by a
     * minor unit or two, so the final percentage milestone absorbs that
     * remainder instead of leaving an unexplained balance. A drift larger than
     * pure rounding (for example percentages that add up to 110%) is still
     * rejected, as is any fixed-amount schedule that does not add up exactly.
     *
     * A change to a document that already has a schedule is recorded as an
     * explicit amendment: the previous rows and the optional reason are kept in
     * the append-only history, and paid amounts are never rewritten because they
     * are derived from real allocations.
     *
     * @param  array<int, array{kind?: string, due_date?: ?string, amount?: string|int|float|null, percentage?: string|int|float|null, notes?: ?string}>  $rows
     * @throws DomainException
     */
    public function replace(User $actor, CommercialDocument $document, array $rows, Request $request, ?string $reason = null): array
    {
        return DB::transaction(function () use ($actor, $document, $rows, $request, $reason): array {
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
            $percentages = 0;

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
                    $percentages++;
                } else {
                    $amountMinor = PaymentAllocationService::toMinorUnits((string) ($row['amount'] ?? '0'));
                }

                if ($amountMinor <= 0) {
                    throw new DomainException('Every scheduled amount must be greater than zero.');
                }

                $prepared[] = [
                    'position' => $index,
                    'kind' => $kind,
                    'due_date' => $row['due_date'] ?? null,
                    'percentage' => $percentage === null ? null : number_format($percentage / 10000, 4, '.', ''),
                    'amount_minor' => $amountMinor,
                    'notes' => $row['notes'] ?? null,
                    'created_by' => $actor->id,
                ];
            }

            // Absorb the rounding remainder in the final percentage milestone.
            $lastIndex = array_key_last($prepared);
            if ($percentages > 0 && $prepared[$lastIndex]['percentage'] !== null) {
                $othersMinor = 0;
                foreach ($prepared as $index => $row) {
                    if ($index !== $lastIndex) {
                        $othersMinor += $row['amount_minor'];
                    }
                }
                $remainderMinor = $totalMinor - $othersMinor;
                if ($remainderMinor <= 0 || abs($remainderMinor - $prepared[$lastIndex]['amount_minor']) > $percentages) {
                    throw new DomainException(sprintf(
                        'Scheduled amounts must add up to the document total of %s %s.',
                        $locked->currency,
                        PaymentAllocationService::formatMinorUnits($totalMinor)
                    ));
                }
                $prepared[$lastIndex]['amount_minor'] = $remainderMinor;
            }

            $scheduledMinor = 0;
            foreach ($prepared as $row) {
                $scheduledMinor += $row['amount_minor'];
            }
            if ($scheduledMinor !== $totalMinor) {
                throw new DomainException(sprintf(
                    'Scheduled amounts must add up to the document total of %s %s.',
                    $locked->currency,
                    PaymentAllocationService::formatMinorUnits($totalMinor)
                ));
            }

            $previous = $locked->paymentSchedules()->orderBy('position')->get();
            $isAmendment = $previous->isNotEmpty() && $locked->status !== CommercialDocument::STATUS_DRAFT;

            $insertRows = [];
            foreach ($prepared as $row) {
                $insertRows[] = [
                    'position' => $row['position'],
                    'kind' => $row['kind'],
                    'due_date' => $row['due_date'],
                    'percentage' => $row['percentage'],
                    'amount' => PaymentAllocationService::formatMinorUnits($row['amount_minor']),
                    'notes' => $row['notes'],
                    'created_by' => $row['created_by'],
                ];
            }

            $locked->paymentSchedules()->delete();
            foreach ($insertRows as $row) {
                $locked->paymentSchedules()->create($row);
            }

            $metadata = ['schedules' => $insertRows];
            if ($isAmendment) {
                $metadata['reason'] = $reason;
                $metadata['previous'] = $previous->map(fn (CommercialDocumentPaymentSchedule $schedule) => [
                    'position' => $schedule->position,
                    'kind' => $schedule->kind,
                    'due_date' => $schedule->due_date?->toDateString(),
                    'percentage' => $schedule->percentage,
                    'amount' => (string) $schedule->amount,
                ])->values()->all();
            }

            CommercialDocumentHistory::create([
                'commercial_document_id' => $locked->id,
                'user_id' => $actor->id,
                'action' => $isAmendment ? 'payment_schedule_amended' : 'payment_schedule_updated',
                'metadata' => $metadata,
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

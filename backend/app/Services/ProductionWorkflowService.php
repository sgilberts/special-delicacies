<?php

namespace App\Services;

use App\Events\ProductionJobDispatched;
use App\Events\ProductionJobUpdated;
use App\Models\CateringOrderDetail;
use App\Models\CateringRequest;
use App\Models\Order;
use App\Models\ProductionJob;
use App\Models\ProductionJobDietaryWarning;
use App\Models\ProductionJobItem;
use App\Models\ProductionPackageCheck;
use App\Models\SchoolMealOrder;
use App\Models\SchoolMealOrderDay;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Phase 17 (P17.4–P17.10) — controlled production, packaging and dispatch
 * workflow.
 *
 * Every transition is validated here, inside a transaction that locks the job
 * row, so two staff members cannot perform incompatible transitions at once.
 * Nothing in this service touches a payment, allocation, deposit, credit or
 * invoice: production status is never proof of payment.
 */
class ProductionWorkflowService
{
    public function __construct(
        private readonly ProductionJobService $jobs,
        private readonly OrderService $orders,
        private readonly CateringFulfilmentService $catering,
        private readonly SchoolMealOrderService $schoolOrders,
        private readonly AuditService $audit,
    ) {}

    // ---------------------------------------------------------------------
    // Lifecycle
    // ---------------------------------------------------------------------

    public function transition(User $actor, ProductionJob $job, string $target, array $payload = []): ProductionJob
    {
        if (! in_array($target, ProductionJob::STATUSES, true)) {
            throw new DomainException('Unsupported production status.');
        }

        $updated = DB::transaction(function () use ($actor, $job, $target, $payload): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->with(['items', 'warnings', 'sourceOrder'])->findOrFail($job->id);

            if ($target === ProductionJob::STATUS_CANCELLED) {
                return $this->cancel($actor, $locked, $payload);
            }

            if (! $locked->canTransitionTo($target)) {
                throw new DomainException("A production job cannot move from {$locked->status} to {$target}.");
            }

            $this->assertTransitionPreconditions($actor, $locked, $target, $payload);

            $previous = $locked->status;
            $attributes = ['status' => $target] + $this->statusAttributes($target, $locked, $actor, $payload);
            $locked->forceFill($attributes)->save();

            $this->jobs->recordEvent($locked, 'status_changed', $previous, $target, $actor, $payload['note'] ?? null);
            $this->audit->log($actor, 'production.status.'.$target, 'Production job '.$locked->reference.' moved to '.$target, $locked,
                ['status' => $previous], ['status' => $target]);

            return $locked->fresh(['items', 'warnings']);
        });

        $this->mirrorToSource($updated, $actor);
        ProductionJobUpdated::dispatch($updated);

        // Phase 18: describe the committed kitchen stage to the customer.
        app(LifecycleNotifier::class)->productionStageChanged($updated);

        return $updated;
    }

    private function cancel(User $actor, ProductionJob $job, array $payload): ProductionJob
    {
        if ($job->isTerminal()) {
            throw new DomainException('This production job is already finished.');
        }

        $reason = trim((string) ($payload['reason'] ?? $payload['note'] ?? ''));
        if (mb_strlen($reason) < 3) {
            throw new DomainException('Record a reason for cancelling this production job.');
        }

        $previous = $job->status;
        $job->forceFill([
            'status' => ProductionJob::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancelled_reason' => $reason,
            'dispatch_status' => $job->isDelivery() ? null : $job->dispatch_status,
        ])->save();

        $this->jobs->recordEvent($job, 'cancelled', $previous, ProductionJob::STATUS_CANCELLED, $actor, $reason);
        $this->audit->log($actor, 'production.cancelled', 'Production job '.$job->reference.' cancelled', $job,
            ['status' => $previous], ['status' => ProductionJob::STATUS_CANCELLED, 'reason' => $reason]);

        return $job->fresh(['items', 'warnings']);
    }

    /**
     * Backend guards. Each one reports the dependency rather than allowing a
     * bypass.
     */
    private function assertTransitionPreconditions(User $actor, ProductionJob $job, string $target, array $payload): void
    {
        $sourceOrder = $job->sourceOrder;
        if ($sourceOrder && $sourceOrder->status === Order::STATUS_CANCELLED && $target !== ProductionJob::STATUS_CANCELLED) {
            throw new DomainException('The source order is cancelled; this production job cannot continue.');
        }

        if ($target === ProductionJob::STATUS_PREPARING && $job->requires_review) {
            throw new DomainException('This job is held for review after a late dietary change. Record the review decision first.');
        }

        if (in_array($target, [ProductionJob::STATUS_PREPARATION_COMPLETED, ProductionJob::STATUS_QUALITY_CHECK, ProductionJob::STATUS_READY_FOR_PACKAGING], true)
            && $job->requires_review) {
            throw new DomainException('This job is held for review after a late dietary change. Record the review decision first.');
        }

        if ($target === ProductionJob::STATUS_PREPARATION_COMPLETED) {
            if ($job->hasUnacknowledgedCriticalWarnings()) {
                throw new DomainException('Every critical dietary warning must be acknowledged before preparation can be completed.');
            }
        }

        if ($target === ProductionJob::STATUS_READY_FOR_PACKAGING) {
            $job->loadMissing(['items', 'warnings']);
            if ($job->items->isEmpty()) {
                throw new DomainException('This production job has no recorded items; it cannot move to packaging.');
            }
        }

        if ($target === ProductionJob::STATUS_PACKAGED) {
            $this->assertPackagingComplete($job);
        }

        if ($target === ProductionJob::STATUS_READY_FOR_COLLECTION && $job->isDelivery()) {
            throw new DomainException('A delivery production job becomes ready for dispatch, not collection.');
        }

        if ($target === ProductionJob::STATUS_READY_FOR_DISPATCH) {
            if (! $job->isDelivery()) {
                throw new DomainException('A pickup or collection production job has no dispatch stage.');
            }
            if ($job->dispatch_status === null) {
                // Set below in statusAttributes; the guard here is the fulfilment method.
            }
        }

        if ($target === ProductionJob::STATUS_COMPLETED) {
            throw new DomainException('Complete a collection job through the handover action, or a delivery job through the dispatch lane.');
        }
    }

    private function assertPackagingComplete(ProductionJob $job): void
    {
        $job->loadMissing(['items']);

        if ($job->packaging_started_at === null) {
            throw new DomainException('Packaging has not been started for this production job.');
        }

        if ($job->items->isEmpty()) {
            throw new DomainException('This production job has no recorded items to package.');
        }

        $unverified = $job->items->filter(fn (ProductionJobItem $item) => $item->packaging_required && ! $item->isVerified());
        if ($unverified->isNotEmpty()) {
            throw new DomainException('Package verification is incomplete for '.$unverified->count().' line(s).');
        }

        // School batches are labelled per student/group: a batch cannot be
        // packaged while a required label is missing.
        if ($job->source_type === ProductionJob::SOURCE_SCHOOL) {
            $unlabelled = $job->items->filter(fn (ProductionJobItem $item) => blank($item->label_code));
            if ($unlabelled->isNotEmpty()) {
                throw new DomainException('Generate meal labels for every school package before completing packaging.');
            }
        }

        $failed = ProductionPackageCheck::query()
            ->where('production_job_id', $job->id)
            ->where('passed', false)
            ->exists();
        if ($failed) {
            throw new DomainException('A recorded package check failed; resolve it before completing packaging.');
        }
    }

    /** @return array<string, mixed> */
    private function statusAttributes(string $target, ProductionJob $job, User $actor, array $payload): array
    {
        return match ($target) {
            ProductionJob::STATUS_ACCEPTED => ['accepted_at' => now(), 'assigned_staff_id' => $job->assigned_staff_id ?? $actor->id],
            ProductionJob::STATUS_PREPARING => ['preparation_started_at' => $job->preparation_started_at ?? now()],
            ProductionJob::STATUS_PREPARATION_COMPLETED => ['preparation_completed_at' => now()],
            ProductionJob::STATUS_QUALITY_CHECK => ['quality_checked_at' => null],
            ProductionJob::STATUS_READY_FOR_PACKAGING => [],
            ProductionJob::STATUS_PACKAGED => ['packaged_at' => now(), 'packaged_by' => $actor->id,
                'dispatch_status' => $job->isDelivery() ? ($job->dispatch_status ?? ProductionJob::DISPATCH_AWAITING) : null],
            ProductionJob::STATUS_READY_FOR_COLLECTION => ['ready_at' => now()],
            ProductionJob::STATUS_READY_FOR_DISPATCH => ['ready_at' => now(), 'dispatch_status' => ProductionJob::DISPATCH_AWAITING],
            default => [],
        };
    }

    /** Record the quality-check decision that follows the quality-check stage. */
    public function recordQualityCheck(User $actor, ProductionJob $job, bool $passed, ?string $note = null): ProductionJob
    {
        return DB::transaction(function () use ($actor, $job, $passed, $note): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);
            if ($locked->status !== ProductionJob::STATUS_QUALITY_CHECK) {
                throw new DomainException('A quality check can only be recorded while the job is at the quality-check stage.');
            }

            $locked->forceFill([
                'quality_checked_at' => now(),
                'quality_checked_by' => $actor->id,
            ])->save();

            $this->jobs->recordEvent($locked, $passed ? 'quality_check_passed' : 'quality_check_failed',
                $locked->status, $locked->status, $actor, $note);

            if (! $passed) {
                $previous = $locked->status;
                $locked->forceFill(['status' => ProductionJob::STATUS_PREPARING])->save();
                $this->jobs->recordEvent($locked, 'status_changed', $previous, ProductionJob::STATUS_PREPARING, $actor,
                    $note ?? 'Quality check failed; returned to preparation.');
            }

            return $locked->fresh(['items', 'warnings']);
        });
    }

    // ---------------------------------------------------------------------
    // Assignment and safety acknowledgement
    // ---------------------------------------------------------------------

    public function assign(User $actor, ProductionJob $job, ?int $staffId, ?string $station, ?string $note = null): ProductionJob
    {
        return DB::transaction(function () use ($actor, $job, $staffId, $station, $note): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);
            if ($locked->isTerminal()) {
                throw new DomainException('A finished production job cannot be reassigned.');
            }

            if ($staffId !== null && ! User::query()->whereKey($staffId)->where('is_active', true)->exists()) {
                throw new DomainException('Select an active staff member.');
            }

            $previous = ['assigned_staff_id' => $locked->assigned_staff_id, 'kitchen_station' => $locked->kitchen_station];
            $locked->forceFill([
                'assigned_staff_id' => $staffId ?? $locked->assigned_staff_id,
                'kitchen_station' => $station ?? $locked->kitchen_station,
            ])->save();

            $this->jobs->recordEvent($locked, 'assigned', $locked->status, $locked->status, $actor, $note, [
                'previous' => $previous,
                'assigned_staff_id' => $locked->assigned_staff_id,
                'kitchen_station' => $locked->kitchen_station,
            ]);
            $this->audit->log($actor, 'production.assigned', 'Assigned production job '.$locked->reference, $locked,
                $previous, ['assigned_staff_id' => $locked->assigned_staff_id, 'kitchen_station' => $locked->kitchen_station]);

            return $locked->fresh(['items', 'warnings']);
        });
    }

    /**
     * Record a staff acknowledgement of the job's critical dietary warnings.
     * Acknowledgement is not a safety guarantee and never replaces a warning.
     *
     * @param  array<int, int>|null  $warningIds  null acknowledges every unacknowledged critical warning
     */
    public function acknowledgeSafety(User $actor, ProductionJob $job, ?array $warningIds = null, ?string $note = null): ProductionJob
    {
        return DB::transaction(function () use ($actor, $job, $warningIds, $note): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);
            if ($locked->isTerminal()) {
                throw new DomainException('A finished production job cannot receive a safety acknowledgement.');
            }

            $query = $locked->warnings()->where('severity', ProductionJobDietaryWarning::SEVERITY_SAFETY_CRITICAL)->whereNull('acknowledged_at');
            if (is_array($warningIds) && $warningIds !== []) {
                $query->whereIn('id', $warningIds);
            }

            $warnings = $query->get();
            if ($warnings->isEmpty()) {
                throw new DomainException('There are no unacknowledged critical dietary warnings on this job.');
            }

            foreach ($warnings as $warning) {
                $warning->forceFill(['acknowledged_at' => now(), 'acknowledged_by' => $actor->id])->save();
            }

            $this->jobs->recordEvent($locked, 'safety_acknowledged', $locked->status, $locked->status, $actor,
                $note ?? 'Critical dietary warnings acknowledged.',
                ['warning_ids' => $warnings->pluck('id')->all()]);
            $this->audit->log($actor, 'production.safety_acknowledged', 'Acknowledged dietary warnings on '.$locked->reference,
                $locked, null, ['warning_ids' => $warnings->pluck('id')->all()]);

            return $locked->fresh(['items', 'warnings']);
        });
    }

    /**
     * Record an authorised decision on a job held for review after a late
     * dietary change. Existing acknowledged warnings are never rewritten.
     */
    public function resolveReview(User $actor, ProductionJob $job, string $decision, ?string $note = null): ProductionJob
    {
        if (! in_array($decision, ['continue', 'hold', 'cancel'], true)) {
            throw new DomainException('Unsupported review decision.');
        }

        return DB::transaction(function () use ($actor, $job, $decision, $note): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);

            if ($decision === 'cancel') {
                return $this->cancel($actor, $locked, ['reason' => $note ?: 'Cancelled after a late dietary change.']);
            }

            $locked->forceFill([
                'requires_review' => $decision === 'hold',
                'review_reason' => $decision === 'hold' ? ($note ?: $locked->review_reason) : null,
            ])->save();

            $this->jobs->recordEvent($locked, 'review_'.$decision, $locked->status, $locked->status, $actor, $note);
            $this->audit->log($actor, 'production.review.'.$decision, 'Production review decision recorded', $locked,
                null, ['decision' => $decision, 'note' => $note]);

            return $locked->fresh(['items', 'warnings']);
        });
    }

    // ---------------------------------------------------------------------
    // Packaging and labels
    // ---------------------------------------------------------------------

    public function startPackaging(User $actor, ProductionJob $job): ProductionJob
    {
        return DB::transaction(function () use ($actor, $job): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);

            if (! in_array($locked->status, [ProductionJob::STATUS_READY_FOR_PACKAGING, ProductionJob::STATUS_PACKAGED], true)) {
                throw new DomainException('Packaging cannot start before the job is ready for packaging.');
            }
            if ($locked->packaging_started_at !== null) {
                return $locked->fresh(['items', 'warnings']);
            }

            $locked->forceFill(['packaging_started_at' => now(), 'packaging_started_by' => $actor->id])->save();
            $this->jobs->recordEvent($locked, 'packaging_started', $locked->status, $locked->status, $actor);

            return $locked->fresh(['items', 'warnings']);
        });
    }

    /**
     * Verify one package line. A school line cannot be verified before its label
     * exists, and the recorded checks are the audit evidence for the batch.
     *
     * @param  array<int, string>  $checks
     */
    public function verifyItem(User $actor, ProductionJob $job, int $itemId, array $checks = [], ?string $note = null): ProductionJobItem
    {
        return DB::transaction(function () use ($actor, $job, $itemId, $checks, $note): ProductionJobItem {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);

            if ($locked->packaging_started_at === null) {
                throw new DomainException('Start packaging before verifying packages.');
            }
            if ($locked->status === ProductionJob::STATUS_CANCELLED) {
                throw new DomainException('A cancelled production job cannot be packaged.');
            }

            /** @var ProductionJobItem $item */
            $item = ProductionJobItem::query()->where('production_job_id', $locked->id)->findOrFail($itemId);

            $checks = array_values(array_intersect($checks, ProductionPackageCheck::TYPES));
            if ($checks === []) {
                $checks = $locked->source_type === ProductionJob::SOURCE_SCHOOL
                    ? [ProductionPackageCheck::CHECK_MEAL, ProductionPackageCheck::CHECK_SUBJECT,
                        ProductionPackageCheck::CHECK_QUANTITY, ProductionPackageCheck::CHECK_LABEL,
                        ProductionPackageCheck::CHECK_DIETARY, ProductionPackageCheck::CHECK_BATCH]
                    : [ProductionPackageCheck::CHECK_MEAL, ProductionPackageCheck::CHECK_QUANTITY];
            }

            if (in_array(ProductionPackageCheck::CHECK_LABEL, $checks, true) && blank($item->label_code)) {
                throw new DomainException('Generate a label for this line before verifying its label.');
            }

            foreach ($checks as $check) {
                ProductionPackageCheck::create([
                    'production_job_id' => $locked->id,
                    'production_job_item_id' => $item->id,
                    'check_type' => $check,
                    'passed' => true,
                    'note' => $note,
                    'verified_by' => $actor->id,
                ]);
            }

            $item->forceFill([
                'package_verified_at' => now(),
                'package_verified_by' => $actor->id,
                'packaged_at' => $item->packaged_at ?? now(),
                'packaged_by' => $item->packaged_by ?? $actor->id,
            ])->save();

            $this->jobs->recordEvent($locked, 'package_verified', $locked->status, $locked->status, $actor, $note, [
                'item_id' => $item->id,
                'item_name' => $item->item_name,
                'checks' => $checks,
            ]);

            return $item->fresh();
        });
    }

    /**
     * Generate labels for the job's package lines. Reprinting an already issued
     * label never creates an order, a production job or a financial record.
     *
     * @param  array<int, int>|null  $itemIds
     * @return array<int, ProductionJobItem>
     */
    public function generateLabels(User $actor, ProductionJob $job, ?array $itemIds = null, bool $reprint = false): array
    {
        return DB::transaction(function () use ($actor, $job, $itemIds, $reprint): array {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);

            if ($locked->status === ProductionJob::STATUS_CANCELLED) {
                throw new DomainException('A cancelled production job cannot be labelled.');
            }

            $query = ProductionJobItem::query()->where('production_job_id', $locked->id)->orderBy('position')->orderBy('id');
            if (is_array($itemIds) && $itemIds !== []) {
                $query->whereIn('id', $itemIds);
            }
            $items = $query->get();

            if ($items->isEmpty()) {
                throw new DomainException('There are no package lines to label.');
            }

            $issued = [];
            foreach ($items as $item) {
                if ($reprint) {
                    if (blank($item->label_code)) {
                        throw new DomainException('Generate this label before reprinting it.');
                    }
                    $item->forceFill([
                        'label_issue_count' => $item->label_issue_count + 1,
                        'label_issued_at' => now(),
                    ])->save();
                    $this->jobs->recordEvent($locked, 'label_reprinted', $locked->status, $locked->status, $actor,
                        'Label reprinted.', ['item_id' => $item->id, 'label_code' => $item->label_code]);
                    $issued[] = $item->fresh();
                    continue;
                }

                if (filled($item->label_code)) {
                    $issued[] = $item;
                    continue;
                }

                $item->forceFill([
                    'label_code' => $this->uniqueLabelCode($locked, $item),
                    'label_issued_at' => now(),
                    'label_issue_count' => $item->label_issue_count + 1,
                ])->save();

                $this->jobs->recordEvent($locked, 'label_generated', $locked->status, $locked->status, $actor,
                    null, ['item_id' => $item->id, 'label_code' => $item->label_code]);
                $issued[] = $item->fresh();
            }

            return $issued;
        });
    }

    private function uniqueLabelCode(ProductionJob $job, ProductionJobItem $item): string
    {
        $base = 'LBL-'.$job->reference.'-'.str_pad((string) $item->position, 3, '0', STR_PAD_LEFT);
        $code = $base;
        $attempt = 0;
        while (ProductionJobItem::query()->where('label_code', $code)->exists()) {
            $code = $base.'-'.(++$attempt);
        }

        return $code;
    }

    // ---------------------------------------------------------------------
    // Fulfilment: collection handover and delivery dispatch
    // ---------------------------------------------------------------------

    /**
     * Phase 23: the handover record may carry a receiving-person reference and
     * the quantity handed over. Both are stored on the existing production event
     * metadata; the production job remains the single fulfilment record.
     *
     * @param  array<string, mixed>  $handover
     */
    public function recordCollection(User $actor, ProductionJob $job, ?string $note = null, array $handover = []): ProductionJob
    {
        $updated = DB::transaction(function () use ($actor, $job, $note, $handover): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);

            if ($locked->status !== ProductionJob::STATUS_READY_FOR_COLLECTION) {
                throw new DomainException('Only a job that is ready for collection can be handed over.');
            }

            $previous = $locked->status;
            $locked->forceFill([
                'status' => ProductionJob::STATUS_COMPLETED,
                'collected_at' => now(),
                'collected_by' => $actor->id,
                'completed_at' => now(),
            ])->save();

            $this->jobs->recordEvent($locked, 'collected', $previous, ProductionJob::STATUS_COMPLETED, $actor, $note,
                $handover === [] ? [] : ['handover' => $handover]);
            $this->audit->log($actor, 'production.collected', 'Handed over production job '.$locked->reference, $locked,
                ['status' => $previous], ['status' => ProductionJob::STATUS_COMPLETED, 'handover' => $handover]);

            return $locked->fresh(['items', 'warnings']);
        });

        $this->mirrorToSource($updated, $actor);
        ProductionJobUpdated::dispatch($updated);

        return $updated;
    }

    public function assignDispatch(User $actor, ProductionJob $job, int $staffId, ?string $note = null): ProductionJob
    {
        $updated = DB::transaction(function () use ($actor, $job, $staffId, $note): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);

            if (! $locked->isDelivery()) {
                throw new DomainException('This production job is not a delivery.');
            }
            if (! in_array($locked->status, [ProductionJob::STATUS_PACKAGED, ProductionJob::STATUS_READY_FOR_DISPATCH], true)) {
                throw new DomainException('A delivery can only be assigned once the job is packaged and ready for dispatch.');
            }
            if ($locked->dispatch_status === ProductionJob::DISPATCH_DELIVERED) {
                throw new DomainException('A completed delivery cannot be reassigned.');
            }

            $staff = User::query()->whereKey($staffId)->where('is_active', true)->first();
            if (! $staff) {
                throw new DomainException('Select an active delivery staff member.');
            }

            $previous = $locked->dispatch_status;
            $locked->forceFill([
                'dispatch_status' => ProductionJob::DISPATCH_ASSIGNED,
                'dispatch_assigned_to' => $staff->id,
                'dispatch_assigned_at' => now(),
            ])->save();

            $this->jobs->recordEvent($locked, 'dispatch_assigned', $locked->status, $locked->status, $actor, $note, [
                'previous_dispatch_status' => $previous,
                'dispatch_assigned_to' => $staff->id,
            ]);
            $this->audit->log($actor, 'delivery.dispatch.assigned', 'Assigned delivery for '.$locked->reference, $locked,
                ['dispatch_assigned_to' => null], ['dispatch_assigned_to' => $staff->id]);

            return $locked->fresh(['items', 'warnings']);
        });

        ProductionJobDispatched::dispatch($updated);
        ProductionJobUpdated::dispatch($updated);

        return $updated;
    }

    public function updateDispatch(User $actor, ProductionJob $job, string $target, array $payload = []): ProductionJob
    {
        if (! array_key_exists($target, ProductionJob::DISPATCH_LABELS)) {
            throw new DomainException('Unsupported dispatch status.');
        }

        $updated = DB::transaction(function () use ($actor, $job, $target, $payload): ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->with(['sourceOrder'])->findOrFail($job->id);

            if (! $locked->isDelivery()) {
                throw new DomainException('This production job is not a delivery.');
            }
            if (! in_array($locked->status, [ProductionJob::STATUS_PACKAGED, ProductionJob::STATUS_READY_FOR_DISPATCH, ProductionJob::STATUS_COMPLETED], true)) {
                throw new DomainException('A delivery can only move through dispatch once its production is packaged.');
            }
            if (! $locked->canTransitionDispatchTo($target)) {
                throw new DomainException("A delivery cannot move from {$locked->dispatch_status} to {$target}.");
            }

            if (in_array($target, [ProductionJob::DISPATCH_COLLECTED, ProductionJob::DISPATCH_IN_TRANSIT], true) && ! $locked->dispatch_assigned_to) {
                throw new DomainException('Assign the delivery to delivery staff before it leaves the kitchen.');
            }

            $reason = trim((string) ($payload['reason'] ?? $payload['note'] ?? ''));
            if ($target === ProductionJob::DISPATCH_FAILED && mb_strlen($reason) < 3) {
                throw new DomainException('Record a reason for the failed delivery.');
            }

            $previous = $locked->dispatch_status;
            $attributes = ['dispatch_status' => $target];

            if ($target === ProductionJob::DISPATCH_COLLECTED) {
                $attributes['collected_at'] = $locked->collected_at ?? now();
            }
            if ($target === ProductionJob::DISPATCH_IN_TRANSIT) {
                $attributes['dispatched_at'] = now();
                if ($locked->status === ProductionJob::STATUS_PACKAGED) {
                    $attributes['status'] = ProductionJob::STATUS_READY_FOR_DISPATCH;
                    $attributes['ready_at'] = $locked->ready_at ?? now();
                }
            }
            if ($target === ProductionJob::DISPATCH_DELIVERED) {
                $attributes['delivery_completed_at'] = now();
                $attributes['completed_at'] = now();
                $attributes['status'] = ProductionJob::STATUS_COMPLETED;
            }
            if ($target === ProductionJob::DISPATCH_FAILED) {
                $attributes['delivery_failed_at'] = now();
                $attributes['delivery_failure_reason'] = $reason;
            }
            if ($target === ProductionJob::DISPATCH_AWAITING) {
                $attributes['delivery_failure_reason'] = null;
                $attributes['dispatch_assigned_to'] = null;
                $attributes['dispatch_assigned_at'] = null;
            }

            $locked->forceFill($attributes)->save();

            $this->jobs->recordEvent($locked, 'dispatch_'.$target, $locked->status, $locked->status, $actor,
                $reason !== '' ? $reason : null, ['previous_dispatch_status' => $previous, 'dispatch_status' => $target]);

            if ($target === ProductionJob::DISPATCH_DELIVERED) {
                $this->audit->log($actor, 'delivery.dispatch.delivered', 'Delivery completed for '.$locked->reference, $locked,
                    ['dispatch_status' => $previous], ['dispatch_status' => $target]);
            }
            if ($target === ProductionJob::DISPATCH_FAILED) {
                $this->audit->log($actor, 'delivery.dispatch.failed', 'Delivery failed for '.$locked->reference, $locked,
                    ['dispatch_status' => $previous], ['dispatch_status' => $target, 'reason' => $reason]);
            }

            return $locked->fresh(['items', 'warnings']);
        });

        $this->mirrorToSource($updated, $actor);
        $this->mirrorDispatchToSource($updated, $actor);
        ProductionJobDispatched::dispatch($updated);
        ProductionJobUpdated::dispatch($updated);

        return $updated;
    }

    // ---------------------------------------------------------------------
    // Source mirroring (never financial)
    // ---------------------------------------------------------------------

    /**
     * Reflect a production milestone into the source module's own operational
     * state. Failures are recorded, never silently swallowed, and never allowed
     * to fail the production action itself.
     */
    private function mirrorToSource(ProductionJob $job, User $actor): void
    {
        try {
            if ($job->source_type === ProductionJob::SOURCE_ORDER && $job->sourceOrder) {
                $target = match ($job->status) {
                    ProductionJob::STATUS_PREPARING => Order::STATUS_PREPARING,
                    ProductionJob::STATUS_READY_FOR_COLLECTION, ProductionJob::STATUS_READY_FOR_DISPATCH => Order::STATUS_READY,
                    ProductionJob::STATUS_COMPLETED => Order::STATUS_COMPLETED,
                    default => null,
                };

                // Walk the order's own approved transition map; a step the actor
                // is not authorised for stops the mirror and is recorded, never
                // bypassed.
                if ($target) {
                    foreach ($this->orderPath($job->sourceOrder, $target) as $step) {
                        $this->orders->updateStatus($job->sourceOrder->fresh(), $step, $actor,
                            'Production '.$job->reference.': '.$job->status);
                    }
                }
            }

            if ($job->source_type === ProductionJob::SOURCE_CATERING) {
                $this->mirrorCateringStage($job, $actor);
            }
        } catch (Throwable $exception) {
            $this->jobs->recordEvent($job, 'source_mirror_skipped', $job->status, $job->status, null,
                'The source module did not accept the production milestone: '.$exception->getMessage());
        }
    }

    private function mirrorCateringStage(ProductionJob $job, User $actor): void
    {
        $request = CateringRequest::query()->with('detail')->find($job->source_id);
        $detail = $request?->detail;
        if (! $request || ! $detail) {
            return;
        }

        $target = match ($job->status) {
            ProductionJob::STATUS_QUEUED => CateringOrderDetail::STAGE_SCHEDULED,
            ProductionJob::STATUS_ACCEPTED => CateringOrderDetail::STAGE_SCHEDULED,
            ProductionJob::STATUS_PREPARING => CateringOrderDetail::STAGE_PREPARING,
            ProductionJob::STATUS_PREPARATION_COMPLETED, ProductionJob::STATUS_QUALITY_CHECK,
            ProductionJob::STATUS_READY_FOR_PACKAGING => CateringOrderDetail::STAGE_QUALITY_CHECK,
            ProductionJob::STATUS_PACKAGED => CateringOrderDetail::STAGE_PACKED,
            ProductionJob::STATUS_READY_FOR_COLLECTION => CateringOrderDetail::STAGE_READY_COLLECTION,
            ProductionJob::STATUS_READY_FOR_DISPATCH => CateringOrderDetail::STAGE_READY_DISPATCH,
            ProductionJob::STATUS_COMPLETED => $request->fulfilment_method === CateringRequest::FULFILMENT_DELIVERY
                ? CateringOrderDetail::STAGE_DELIVERED
                : CateringOrderDetail::STAGE_COLLECTED,
            default => null,
        };

        if ($target === null || $detail->stage === $target) {
            return;
        }

        // Walk the existing catering stage map; never jump a stage it forbids.
        foreach ($this->cateringPath($detail->stage, $target) as $step) {
            $detail = $this->catering->advance($actor, $request, $step, [], request());
            $request->refresh();
        }
    }

    /**
     * Shortest path through the order's own approved transition map.
     *
     * @return array<int, string>
     */
    private function orderPath(Order $order, string $target): array
    {
        $from = $order->status;
        if ($from === $target) {
            return [];
        }

        $graph = Order::VALID_TRANSITIONS[$order->order_type] ?? [];
        $queue = [[$from, []]];
        $visited = [$from => true];

        while ($queue !== []) {
            [$status, $path] = array_shift($queue);
            foreach ($graph[$status] ?? [] as $next) {
                if ($next === Order::STATUS_CANCELLED || isset($visited[$next])) {
                    continue;
                }
                $nextPath = [...$path, $next];
                if ($next === $target) {
                    return $nextPath;
                }
                $visited[$next] = true;
                $queue[] = [$next, $nextPath];
            }
        }

        return [];
    }

    /** @return array<int, string> */
    private function cateringPath(string $from, string $to): array
    {
        if ($from === $to) {
            return [];
        }

        $queue = [[$from, []]];
        $visited = [$from => true];

        while ($queue !== []) {
            [$stage, $path] = array_shift($queue);
            foreach (CateringOrderDetail::TRANSITIONS[$stage] ?? [] as $next) {
                if ($next === CateringOrderDetail::STAGE_CANCELLED || isset($visited[$next])) {
                    continue;
                }
                $nextPath = [...$path, $next];
                if ($next === $to) {
                    return $nextPath;
                }
                $visited[$next] = true;
                $queue[] = [$next, $nextPath];
            }
        }

        return [];
    }

    private function mirrorDispatchToSource(ProductionJob $job, User $actor): void
    {
        try {
            // Phase 24: an ordinary delivery order follows the delivery itself.
            // The order's own transition map and payment guards still apply, so
            // a step the actor may not take (or an unpaid gateway order) is
            // recorded and skipped rather than forced.
            if ($job->source_type === ProductionJob::SOURCE_ORDER && $job->sourceOrder) {
                $target = match ($job->dispatch_status) {
                    ProductionJob::DISPATCH_COLLECTED, ProductionJob::DISPATCH_IN_TRANSIT => Order::STATUS_OUT_FOR_DELIVERY,
                    ProductionJob::DISPATCH_DELIVERED => Order::STATUS_DELIVERED,
                    default => null,
                };

                if ($target !== null) {
                    foreach ($this->orderPath($job->sourceOrder, $target) as $step) {
                        $this->orders->updateStatus($job->sourceOrder->fresh(), $step, $actor,
                            'Delivery '.$job->reference.': '.$job->dispatch_status);
                    }
                }
            }

            if ($job->source_type === ProductionJob::SOURCE_SCHOOL && str_starts_with($job->occurrence_key, 'day-')) {
                $dayId = (int) substr($job->occurrence_key, 4);
                /** @var SchoolMealOrderDay|null $day */
                $day = SchoolMealOrderDay::query()->find($dayId);
                $schoolOrder = $day?->order;
                if (! $day || ! $schoolOrder) {
                    return;
                }

                $target = match ($job->dispatch_status) {
                    ProductionJob::DISPATCH_IN_TRANSIT => SchoolMealOrderDay::STATUS_DISPATCHED,
                    ProductionJob::DISPATCH_DELIVERED => SchoolMealOrderDay::STATUS_COMPLETED,
                    default => null,
                };

                if ($target !== null && $day->status !== $target) {
                    $this->schoolOrders->updateOccurrenceStatus($actor, $schoolOrder, $day->id, $target, request());
                }
            }
        } catch (Throwable $exception) {
            $this->jobs->recordEvent($job, 'source_mirror_skipped', $job->status, $job->status, null,
                'The school occurrence did not accept the dispatch milestone: '.$exception->getMessage());
        }
    }

    /**
     * Forward-only reconciliation from a source module back into production.
     * Used when staff advance the legacy order, catering or school surface.
     */
    public function syncFromSource(ProductionJob $job, string $targetStatus, ?User $actor = null, ?string $note = null): ?ProductionJob
    {
        $order = array_search($job->status, ProductionJob::STATUSES, true);
        $index = array_search($targetStatus, ProductionJob::STATUSES, true);
        if ($order === false || $index === false || $index <= $order || $job->isTerminal()) {
            return null;
        }

        return DB::transaction(function () use ($job, $targetStatus, $actor, $note): ?ProductionJob {
            /** @var ProductionJob $locked */
            $locked = ProductionJob::query()->lockForUpdate()->findOrFail($job->id);
            if ($locked->isTerminal()) {
                return null;
            }

            $previous = $locked->status;
            $locked->forceFill(['status' => $targetStatus])->save();
            $this->jobs->recordEvent($locked, 'source_status_synced', $previous, $targetStatus, $actor,
                $note ?? 'Reconciled from the source module.');

            return $locked->fresh(['items', 'warnings']);
        });
    }

    /** Guard helper used by controllers. */
    public static function assertNotCancelledSource(?Order $order): void
    {
        if ($order && $order->status === Order::STATUS_CANCELLED) {
            throw new AuthorizationException('The source order is cancelled.');
        }
    }

    /** Stable, non-guessable public progress token for a job (used in labels). */
    public static function labelToken(ProductionJob $job): string
    {
        return strtoupper(substr(hash('sha256', $job->reference.'|'.Str::uuid()), 0, 12));
    }

    public static function dueLabel(?ProductionJob $job): ?string
    {
        if (! $job?->required_ready_at) {
            return $job?->fulfilment_date ? Carbon::parse($job->fulfilment_date)->toDateString() : null;
        }

        return $job->required_ready_at->toIso8601String();
    }
}

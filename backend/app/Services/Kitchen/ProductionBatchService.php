<?php

namespace App\Services\Kitchen;

use App\Models\KitchenStation;
use App\Models\ProductionBatch;
use App\Models\ProductionBatchJob;
use App\Models\ProductionJob;
use App\Models\ProductionJobDietaryWarning;
use App\Models\RecipeVersion;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 23 (P23.5) — traceable batch and bulk preparation.
 *
 * A batch groups preparation work that the kitchen chooses to cook together. It
 * is built from existing Phase 17 production jobs, optionally against an approved
 * Phase 22 recipe version, and every source line keeps its own allocation row.
 *
 * The service never invents a yield, wastage allowance or batch-size limit. It
 * does enforce the approved quantity already recorded on each source line, so a
 * batch cannot consume more of a commitment than the commitment contains.
 */
class ProductionBatchService
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): ProductionBatch
    {
        $allocations = $data['allocations'] ?? [];
        if (! is_array($allocations) || $allocations === []) {
            throw new DomainException('Select at least one production job to include in the batch.');
        }

        $station = null;
        if (! empty($data['kitchen_station_id'])) {
            $station = KitchenStation::query()->find($data['kitchen_station_id']);
            if (! $station) {
                throw new DomainException('That kitchen station does not exist.');
            }
            if (! $station->is_active) {
                throw new DomainException('That kitchen station is inactive.');
            }
        }

        $recipeVersion = null;
        if (! empty($data['recipe_version_id'])) {
            $recipeVersion = RecipeVersion::query()->find($data['recipe_version_id']);
            if (! $recipeVersion) {
                throw new DomainException('That recipe version does not exist.');
            }
            if ($recipeVersion->status !== RecipeVersion::STATUS_APPROVED) {
                throw new DomainException('Only an approved recipe version can be used for a production batch.');
            }
        }

        return DB::transaction(function () use ($actor, $data, $allocations, $station, $recipeVersion): ProductionBatch {
            $jobs = ProductionJob::query()
                ->with(['items', 'warnings'])
                ->whereIn('id', collect($allocations)->pluck('production_job_id')->unique()->all())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $prepared = [];
            $plannedTotal = 0.0;

            foreach ($allocations as $allocation) {
                $job = $jobs->get((int) ($allocation['production_job_id'] ?? 0));
                if (! $job) {
                    throw new DomainException('A selected production job no longer exists.');
                }
                if ($job->isTerminal()) {
                    throw new DomainException("Production job {$job->reference} is finished and cannot be batched.");
                }

                $item = null;
                if (! empty($allocation['production_job_item_id'])) {
                    $item = $job->items->firstWhere('id', (int) $allocation['production_job_item_id']);
                    if (! $item) {
                        throw new DomainException("The selected item does not belong to production job {$job->reference}.");
                    }
                }

                $quantity = (float) ($allocation['allocated_quantity'] ?? 0);
                if ($quantity <= 0) {
                    throw new DomainException('Every allocation must record a quantity greater than zero.');
                }

                $approved = $item ? (float) $item->quantity : (float) $job->items->sum('quantity');
                $alreadyAllocated = $this->allocatedQuantity($job->id, $item?->id);
                if ($quantity > max($approved - $alreadyAllocated, 0) + 0.0001) {
                    throw new DomainException(
                        "The allocation for {$job->reference} exceeds the approved un-batched quantity."
                    );
                }

                $prepared[] = [
                    'production_job_id' => $job->id,
                    'production_job_item_id' => $item?->id,
                    'allocated_quantity' => $quantity,
                ];
                $plannedTotal += $quantity;
            }

            $this->assertDietaryCompatible($jobs);

            $batch = ProductionBatch::create([
                'reference' => $this->nextReference(),
                'kitchen_station_id' => $station?->id,
                'station_label' => $station?->name,
                'recipe_version_id' => $recipeVersion?->id,
                'planned_quantity' => round($plannedTotal, 3),
                'status' => ProductionBatch::STATUS_PLANNED,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            foreach ($prepared as $row) {
                ProductionBatchJob::create(['production_batch_id' => $batch->id] + $row);
            }

            $this->audit->log($actor, 'kitchen.batch.created', 'Created production batch '.$batch->reference, $batch,
                null, ['planned_quantity' => $batch->planned_quantity, 'sources' => count($prepared)]);

            return $batch->fresh($this->relations());
        });
    }

    public function start(User $actor, ProductionBatch $batch): ProductionBatch
    {
        return DB::transaction(function () use ($actor, $batch): ProductionBatch {
            /** @var ProductionBatch $locked */
            $locked = ProductionBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if (! $locked->canTransitionTo(ProductionBatch::STATUS_IN_PROGRESS)) {
                throw new DomainException("A batch cannot start from {$locked->status}.");
            }

            $locked->forceFill([
                'status' => ProductionBatch::STATUS_IN_PROGRESS,
                'started_at' => now(),
                'started_by' => $actor->id,
            ])->save();

            $this->audit->log($actor, 'kitchen.batch.started', 'Started production batch '.$locked->reference, $locked);

            return $locked->fresh($this->relations());
        });
    }

    public function complete(User $actor, ProductionBatch $batch, float $actualQuantity, ?string $exceptionNotes = null): ProductionBatch
    {
        return DB::transaction(function () use ($actor, $batch, $actualQuantity, $exceptionNotes): ProductionBatch {
            /** @var ProductionBatch $locked */
            $locked = ProductionBatch::query()->lockForUpdate()->with('allocations')->findOrFail($batch->id);
            if (! $locked->canTransitionTo(ProductionBatch::STATUS_COMPLETED)) {
                throw new DomainException("A batch cannot be completed from {$locked->status}.");
            }
            if ($actualQuantity <= 0) {
                throw new DomainException('Record the quantity actually prepared.');
            }

            $planned = (float) $locked->planned_quantity;
            if ($actualQuantity > $planned + 0.0001 && mb_strlen(trim((string) $exceptionNotes)) < 3) {
                throw new DomainException('Preparing more than planned needs a recorded exception reason.');
            }

            $locked->forceFill([
                'status' => ProductionBatch::STATUS_COMPLETED,
                'actual_quantity' => round($actualQuantity, 3),
                'exception_notes' => $actualQuantity > $planned + 0.0001 ? trim((string) $exceptionNotes) : $locked->exception_notes,
                'completed_at' => now(),
                'completed_by' => $actor->id,
            ])->save();

            $this->audit->log($actor, 'kitchen.batch.completed', 'Completed production batch '.$locked->reference, $locked,
                ['actual_quantity' => null], ['actual_quantity' => $locked->actual_quantity]);

            return $locked->fresh($this->relations());
        });
    }

    public function cancel(User $actor, ProductionBatch $batch, string $reason): ProductionBatch
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new DomainException('Record a reason for cancelling this batch.');
        }

        return DB::transaction(function () use ($actor, $batch, $reason): ProductionBatch {
            /** @var ProductionBatch $locked */
            $locked = ProductionBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if (! $locked->canTransitionTo(ProductionBatch::STATUS_CANCELLED)) {
                throw new DomainException("A batch cannot be cancelled from {$locked->status}.");
            }

            $locked->forceFill([
                'status' => ProductionBatch::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_reason' => $reason,
            ])->save();

            $this->audit->log($actor, 'kitchen.batch.cancelled', 'Cancelled production batch '.$locked->reference, $locked,
                null, ['reason' => $reason]);

            return $locked->fresh($this->relations());
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function present(ProductionBatch $batch): array
    {
        $batch->loadMissing(['allocations.job.items', 'allocations.item', 'station:id,name', 'recipeVersion:id,version_number,recipe_id', 'creator:id,name']);

        return [
            'id' => $batch->id,
            'reference' => $batch->reference,
            'status' => $batch->status,
            'status_label' => ProductionBatch::STATUS_LABELS[$batch->status] ?? $batch->status,
            'station' => $batch->station ? ['id' => $batch->station->id, 'name' => $batch->station->name] : null,
            'station_label' => $batch->station_label,
            'recipe_version' => $batch->recipeVersion ? [
                'id' => $batch->recipeVersion->id,
                'version_number' => $batch->recipeVersion->version_number,
            ] : null,
            'planned_quantity' => (float) $batch->planned_quantity,
            'actual_quantity' => $batch->actual_quantity !== null ? (float) $batch->actual_quantity : null,
            'notes' => $batch->notes,
            'exception_notes' => $batch->exception_notes,
            'created_by' => $batch->creator?->name,
            'created_at' => $batch->created_at?->toIso8601String(),
            'started_at' => $batch->started_at?->toIso8601String(),
            'completed_at' => $batch->completed_at?->toIso8601String(),
            'sources' => $batch->allocations->map(fn (ProductionBatchJob $allocation) => [
                'production_job_id' => $allocation->production_job_id,
                'reference' => $allocation->job?->reference,
                'source_type' => $allocation->job?->source_type,
                'source_type_label' => ProductionJob::SOURCE_LABELS[$allocation->job?->source_type] ?? null,
                'subject_label' => $allocation->job?->subject_label,
                'fulfilment_date' => $allocation->job?->fulfilment_date?->toDateString(),
                'item_name' => $allocation->item?->item_name,
                'allocated_quantity' => (float) $allocation->allocated_quantity,
                'approved_quantity' => (float) ($allocation->item?->quantity ?? $allocation->job?->items?->sum('quantity') ?? 0),
            ])->values()->all(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function list(User $user): array
    {
        return ProductionBatch::query()
            ->with($this->relations())
            ->orderByRaw("case when status in ('planned','in_progress') then 0 else 1 end")
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (ProductionBatch $batch) => $this->present($batch))
            ->values()
            ->all();
    }

    // ---------------------------------------------------------------------
    // Guards
    // ---------------------------------------------------------------------

    private function allocatedQuantity(int $jobId, ?int $itemId): float
    {
        return (float) ProductionBatchJob::query()
            ->where('production_job_id', $jobId)
            ->when($itemId, fn ($query) => $query->where('production_job_item_id', $itemId))
            ->whereHas('batch', fn ($query) => $query->where('status', '!=', ProductionBatch::STATUS_CANCELLED))
            ->sum('allocated_quantity');
    }

    /**
     * A batch must not merge incompatible special-meal variants. When two source
     * jobs carry safety-critical dietary instructions that name different
     * allergens or restrictions, the batch is refused. This is a guard only: it
     * does not certify either meal as safe.
     *
     * @param  Collection<int, ProductionJob>  $jobs
     */
    private function assertDietaryCompatible(Collection $jobs): void
    {
        $signatures = $jobs->map(function (ProductionJob $job) {
            return $job->warnings
                ->where('severity', ProductionJobDietaryWarning::SEVERITY_SAFETY_CRITICAL)
                ->map(fn (ProductionJobDietaryWarning $warning) => mb_strtolower(trim(($warning->allergen ?? '').'|'.($warning->restriction_type ?? ''))))
                ->filter()
                ->sort()
                ->values()
                ->all();
        })->filter(fn (array $signature) => $signature !== [])->unique(fn (array $signature) => implode(',', $signature));

        if ($signatures->count() > 1) {
            throw new DomainException('These jobs carry different safety-critical dietary variants and cannot be batched together.');
        }
    }

    private function nextReference(): string
    {
        do {
            $reference = 'BATCH-'.now()->format('Ymd').'-'.Str::upper(Str::random(4));
        } while (ProductionBatch::query()->where('reference', $reference)->exists());

        return $reference;
    }

    /** @return array<int, string> */
    private function relations(): array
    {
        return ['allocations.job.items', 'allocations.item', 'station:id,name', 'recipeVersion:id,version_number,recipe_id', 'creator:id,name'];
    }
}

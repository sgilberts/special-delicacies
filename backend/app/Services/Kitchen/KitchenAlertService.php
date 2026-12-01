<?php

namespace App\Services\Kitchen;

use App\Events\KitchenQueueUpdated;
use App\Models\ProductionAlert;
use App\Models\ProductionJob;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Phase 23 (P23.9) — delayed preparation alerts.
 *
 * Alerts are derived from the deadline the production job already carries. The
 * scan is idempotent: the dedupe key (job + expected completion) guarantees an
 * unchanged delay is never raised twice. An alert never changes the production
 * schedule, the promised delivery time or any commercial commitment.
 */
class KitchenAlertService
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * Raise or refresh alerts for work that is past its recorded deadline, and
     * resolve alerts whose work is no longer delayed.
     *
     * @return array{raised: int, refreshed: int, resolved: int}
     */
    public function scan(): array
    {
        $raised = 0;
        $refreshed = 0;
        $resolved = 0;

        $overdue = ProductionJob::query()
            ->whereNotIn('status', [ProductionJob::STATUS_COMPLETED, ProductionJob::STATUS_CANCELLED])
            ->where(function (Builder $inner) {
                $inner->where(fn (Builder $due) => $due->whereNotNull('required_ready_at')->where('required_ready_at', '<', now()))
                    ->orWhere(fn (Builder $date) => $date->whereNull('required_ready_at')
                        ->whereNotNull('fulfilment_date')->whereDate('fulfilment_date', '<', now()->toDateString()));
            })
            ->with(['assignedStaff:id,name', 'kitchenStation:id,name'])
            ->get();

        $activeKeys = [];

        foreach ($overdue as $job) {
            $key = $this->dedupeKey($job);
            $activeKeys[] = $key;

            $alert = ProductionAlert::query()->where('dedupe_key', $key)->first();

            if (! $alert) {
                ProductionAlert::create([
                    'production_job_id' => $job->id,
                    'alert_type' => ProductionAlert::TYPE_PREPARATION_DELAYED,
                    'dedupe_key' => $key,
                    'status' => ProductionAlert::STATUS_OPEN,
                    'first_raised_at' => now(),
                    'last_raised_at' => now(),
                    'metadata' => $this->metadata($job),
                ]);
                $raised++;
                KitchenQueueUpdated::dispatch($job, 'alert_raised');

                continue;
            }

            if ($alert->status === ProductionAlert::STATUS_RESOLVED) {
                continue;
            }

            $alert->forceFill([
                'last_raised_at' => now(),
                'metadata' => $this->metadata($job),
            ])->save();
            $refreshed++;
        }

        $stale = ProductionAlert::query()
            ->outstanding()
            ->when($activeKeys !== [], fn ($query) => $query->whereNotIn('dedupe_key', $activeKeys))
            ->get();

        foreach ($stale as $alert) {
            $alert->forceFill(['status' => ProductionAlert::STATUS_RESOLVED, 'resolved_at' => now()])->save();
            $resolved++;
        }

        return ['raised' => $raised, 'refreshed' => $refreshed, 'resolved' => $resolved];
    }

    public function acknowledge(User $actor, ProductionAlert $alert, ?string $note = null): ProductionAlert
    {
        if ($alert->status === ProductionAlert::STATUS_RESOLVED) {
            return $alert;
        }

        $alert->forceFill([
            'status' => ProductionAlert::STATUS_ACKNOWLEDGED,
            'acknowledged_at' => now(),
            'acknowledged_by' => $actor->id,
            'acknowledgement_note' => $note,
        ])->save();

        $this->audit->log($actor, 'kitchen.alert.acknowledged', 'Acknowledged delay alert on production job',
            $alert, null, ['alert_id' => $alert->id, 'note' => $note]);

        return $alert->fresh(['job', 'acknowledger:id,name']);
    }

    /** @return array<int, array<string, mixed>> */
    public function outstanding(User $user): array
    {
        return ProductionAlert::query()
            ->outstanding()
            ->with(['job.items', 'job.assignedStaff:id,name', 'job.kitchenStation:id,name', 'acknowledger:id,name'])
            ->whereHas('job', fn (Builder $job) => $this->applyScope($job, $user))
            ->orderBy('first_raised_at')
            ->limit(100)
            ->get()
            ->map(fn (ProductionAlert $alert) => $this->present($alert))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public function present(ProductionAlert $alert): array
    {
        $job = $alert->job;

        return [
            'id' => $alert->id,
            'status' => $alert->status,
            'reference' => $job?->reference,
            'production_job_id' => $job?->id,
            'station' => $job?->kitchenStation?->name ?? $job?->kitchen_station,
            'assigned_staff' => $job?->assignedStaff?->name,
            'production_status' => $job?->status,
            'production_status_label' => ProductionJob::STATUS_LABELS[$job?->status] ?? $job?->status,
            'expected_ready_at' => $job?->required_ready_at?->toIso8601String(),
            'fulfilment_date' => $job?->fulfilment_date?->toDateString(),
            'delay_minutes' => $this->delayMinutes($job),
            'first_raised_at' => $alert->first_raised_at?->toIso8601String(),
            'last_raised_at' => $alert->last_raised_at?->toIso8601String(),
            'acknowledged_at' => $alert->acknowledged_at?->toIso8601String(),
            'acknowledged_by' => $alert->acknowledger?->name,
            'acknowledgement_note' => $alert->acknowledgement_note,
        ];
    }

    private function dedupeKey(ProductionJob $job): string
    {
        $expected = $job->required_ready_at?->format('YmdHi')
            ?? ($job->fulfilment_date ? 'd'.$job->fulfilment_date->toDateString() : 'none');

        return 'prep:'.$job->id.':'.$expected;
    }

    /** @return array<string, mixed> */
    private function metadata(ProductionJob $job): array
    {
        return [
            'reference' => $job->reference,
            'status' => $job->status,
            'station' => $job->kitchenStation?->name ?? $job->kitchen_station,
            'assigned_staff' => $job->assignedStaff?->name,
            'required_ready_at' => $job->required_ready_at?->toIso8601String(),
            'fulfilment_date' => $job->fulfilment_date?->toDateString(),
        ];
    }

    private function delayMinutes(?ProductionJob $job): ?int
    {
        if (! $job) {
            return null;
        }

        if ($job->required_ready_at) {
            return max(0, (int) $job->required_ready_at->diffInMinutes(now(), false));
        }

        if ($job->fulfilment_date) {
            return max(0, (int) $job->fulfilment_date->diffInMinutes(now(), false));
        }

        return null;
    }

    private function applyScope(Builder $query, User $user): Builder
    {
        if ($user->hasRole('super-admin') || $user->hasPermission('production.view_all')) {
            return $query;
        }

        $sources = [];
        if ($user->hasPermission('orders.prepare') || $user->hasPermission('orders.ready') || $user->hasPermission('orders.status.update')) {
            $sources[] = ProductionJob::SOURCE_ORDER;
        }
        if ($user->hasPermission('catering.production.view') || $user->hasPermission('catering.fulfilment.manage')) {
            $sources[] = ProductionJob::SOURCE_CATERING;
        }
        if ($user->hasPermission('corporate_orders.view')) {
            $sources[] = ProductionJob::SOURCE_CORPORATE;
        }
        if ($user->hasPermission('school_orders.production.view')) {
            $sources[] = ProductionJob::SOURCE_SCHOOL;
        }

        return $sources === [] ? $query->whereRaw('1 = 0') : $query->whereIn('source_type', $sources);
    }
}

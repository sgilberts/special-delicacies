<?php

namespace App\Services\Finance;

use App\Exceptions\FinanceRuleException;
use App\Models\CostCentre;
use App\Models\CostCentreEvent;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 25 — cost-centre registry.
 *
 * Phase 25 records the business's cost-centre structure and nothing more. It
 * seeds no centres and attributes no transaction to a centre: retroactive
 * attribution needs an approved policy and an auditable correction path
 * (D25-12). A centre is never hard deleted.
 */
class CostCentreService
{
    /** List sort key => SQL expression. Nothing else can be sorted on. */
    public const SORTS = [
        'code' => 'code',
        'name' => 'name',
        'description' => 'description',
        'status' => 'is_active',
        'updated_at' => 'updated_at',
    ];

    public function __construct(private readonly AuditService $audit) {}

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{column: string, direction: string}|null  $sort  a whitelisted sort, or null for the default order
     */
    public function list(array $filters = [], ?array $sort = null): LengthAwarePaginator
    {
        $query = CostCentre::query()->withCount('events');

        if (($filters['active'] ?? null) !== null && $filters['active'] !== '') {
            $query->where('is_active', filter_var($filters['active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (filled($filters['search'] ?? null)) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%';
            $query->where(fn ($search) => $search
                ->where('code', 'like', $term)
                ->orWhere('name', 'like', $term)
                ->orWhere('description', 'like', $term));
        }

        if ($sort !== null) {
            $query->orderByRaw($sort['column'].' '.$sort['direction'])->orderBy('id', $sort['direction']);
        } else {
            $query->orderBy('name');
        }

        return $query
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 25), 100)))
            ->through(fn (CostCentre $centre): array => $this->present($centre));
    }

    public function create(User $actor, array $data): CostCentre
    {
        $code = FinancialCategoryService::normaliseCode((string) $data['code']);

        return DB::transaction(function () use ($actor, $data, $code): CostCentre {
            $this->assertCodeAvailable($code);

            try {
                $centre = CostCentre::create([
                    'code' => $code,
                    'name' => trim((string) $data['name']),
                    'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
                    'is_active' => (bool) ($data['is_active'] ?? true),
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
            } catch (QueryException $exception) {
                throw $this->duplicateException($exception, $code);
            }

            $this->recordEvent($actor, $centre, 'created', null, $this->snapshot($centre), $data['reason'] ?? null);

            return $centre;
        });
    }

    public function update(User $actor, CostCentre $centre, array $data): CostCentre
    {
        return DB::transaction(function () use ($actor, $centre, $data): CostCentre {
            $before = $this->snapshot($centre);
            $changes = [];

            if (array_key_exists('name', $data)) {
                $changes['name'] = trim((string) $data['name']);
            }

            if (array_key_exists('description', $data)) {
                $changes['description'] = filled($data['description']) ? trim((string) $data['description']) : null;
            }

            if (array_key_exists('code', $data) && $data['code'] !== null) {
                $code = FinancialCategoryService::normaliseCode((string) $data['code']);
                if ($code !== $centre->code) {
                    $this->assertCodeAvailable($code, $centre->id);
                    $changes['code'] = $code;
                }
            }

            if ($changes === []) {
                throw new FinanceRuleException('No supported cost-centre field was supplied.');
            }

            $changes['updated_by'] = $actor->id;

            try {
                $centre->fill($changes)->save();
            } catch (QueryException $exception) {
                throw $this->duplicateException($exception, (string) ($changes['code'] ?? $centre->code));
            }

            $this->recordEvent($actor, $centre, 'updated', $before, $this->snapshot($centre), $data['reason'] ?? null);

            return $centre->refresh();
        });
    }

    public function setActive(User $actor, CostCentre $centre, bool $active, ?string $reason = null): CostCentre
    {
        return DB::transaction(function () use ($actor, $centre, $active, $reason): CostCentre {
            if ($centre->is_active === $active) {
                return $centre;
            }

            $before = $this->snapshot($centre);
            $centre->forceFill(['is_active' => $active, 'updated_by' => $actor->id])->save();

            $this->recordEvent($actor, $centre, $active ? 'activated' : 'deactivated', $before, $this->snapshot($centre), $reason);

            return $centre->refresh();
        });
    }

    /** @return array<string, mixed> */
    public function history(CostCentre $centre): array
    {
        return [
            'cost_centre' => $this->present($centre->loadCount('events')),
            'events' => $centre->events()->with('user:id,name')->get()->map(fn (CostCentreEvent $event): array => [
                'id' => $event->id,
                'action' => $event->action,
                'old_values' => $event->old_values,
                'new_values' => $event->new_values,
                'reason' => $event->reason,
                'user' => $event->user?->name,
                'created_at' => $event->created_at,
            ]),
        ];
    }

    private function assertCodeAvailable(string $code, ?int $ignoreId = null): void
    {
        $exists = CostCentre::query()
            ->where('code', $code)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw new FinanceRuleException("A cost centre with the code {$code} already exists.");
        }
    }

    private function duplicateException(QueryException $exception, string $code): FinanceRuleException
    {
        if (str_contains(strtolower($exception->getMessage()), 'unique')) {
            return new FinanceRuleException("A cost centre with the code {$code} already exists.");
        }

        return new FinanceRuleException('The cost centre could not be saved.', ['error' => $exception->getMessage()]);
    }

    private function recordEvent(User $actor, CostCentre $centre, string $action, ?array $old, ?array $new, ?string $reason): void
    {
        CostCentreEvent::create([
            'cost_centre_id' => $centre->id,
            'user_id' => $actor->id,
            'action' => $action,
            'old_values' => $old,
            'new_values' => $new,
            'reason' => $reason,
        ]);

        $this->audit->log(
            $actor,
            'cost_centre.'.$action,
            "Cost centre {$centre->code} {$action}.",
            $centre,
            $old,
            $new,
        );
    }

    /** @return array<string, mixed> */
    private function snapshot(CostCentre $centre): array
    {
        return [
            'code' => $centre->code,
            'name' => $centre->name,
            'description' => $centre->description,
            'is_active' => $centre->is_active,
        ];
    }

    /** @return array<string, mixed> */
    private function present(CostCentre $centre): array
    {
        return [
            'id' => $centre->id,
            'code' => $centre->code,
            'name' => $centre->name,
            'description' => $centre->description,
            'is_active' => $centre->is_active,
            'event_count' => $centre->events_count ?? null,
            'created_at' => $centre->created_at,
            'updated_at' => $centre->updated_at,
        ];
    }
}

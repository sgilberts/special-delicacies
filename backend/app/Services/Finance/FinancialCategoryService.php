<?php

namespace App\Services\Finance;

use App\Exceptions\FinanceRuleException;
use App\Models\FinancialCategory;
use App\Models\FinancialCategoryEvent;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 25 — income and expense category registry.
 *
 * A category classifies financial activity for reporting. It is never linked to
 * a historical transaction by this service, and it is never hard deleted: a
 * category in use is deactivated so its classification history survives.
 */
class FinancialCategoryService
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
        $query = FinancialCategory::query()->withCount('events');

        if (filled($filters['type'] ?? null)) {
            $query->where('category_type', (string) $filters['type']);
        }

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
            $query->orderBy('category_type')->orderBy('name');
        }

        return $query
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 25), 100)))
            ->through(fn (FinancialCategory $category): array => $this->present($category));
    }

    public function create(User $actor, array $data): FinancialCategory
    {
        $type = (string) $data['category_type'];
        $code = self::normaliseCode((string) $data['code']);

        return DB::transaction(function () use ($actor, $data, $type, $code): FinancialCategory {
            $this->assertCodeAvailable($type, $code);

            try {
                $category = FinancialCategory::create([
                    'category_type' => $type,
                    'code' => $code,
                    'name' => trim((string) $data['name']),
                    'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
                    'is_active' => (bool) ($data['is_active'] ?? true),
                    'is_system' => false,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
            } catch (QueryException $exception) {
                throw $this->duplicateException($exception, $type, $code);
            }

            $this->recordEvent($actor, $category, 'created', null, $this->snapshot($category), $data['reason'] ?? null);

            return $category;
        });
    }

    public function update(User $actor, FinancialCategory $category, array $data): FinancialCategory
    {
        return DB::transaction(function () use ($actor, $category, $data): FinancialCategory {
            $before = $this->snapshot($category);
            $changes = [];

            if (array_key_exists('name', $data)) {
                $changes['name'] = trim((string) $data['name']);
            }

            if (array_key_exists('description', $data)) {
                $changes['description'] = filled($data['description']) ? trim((string) $data['description']) : null;
            }

            if (array_key_exists('code', $data) && $data['code'] !== null) {
                $code = self::normaliseCode((string) $data['code']);
                if ($code !== $category->code) {
                    $this->assertCodeAvailable($category->category_type, $code, $category->id);
                    $changes['code'] = $code;
                }
            }

            if ($changes === []) {
                throw new FinanceRuleException('No supported category field was supplied.');
            }

            $changes['updated_by'] = $actor->id;

            try {
                $category->fill($changes)->save();
            } catch (QueryException $exception) {
                throw $this->duplicateException($exception, $category->category_type, (string) ($changes['code'] ?? $category->code));
            }

            $this->recordEvent($actor, $category, 'updated', $before, $this->snapshot($category), $data['reason'] ?? null);

            return $category->refresh();
        });
    }

    public function setActive(User $actor, FinancialCategory $category, bool $active, ?string $reason = null): FinancialCategory
    {
        return DB::transaction(function () use ($actor, $category, $active, $reason): FinancialCategory {
            if ($category->is_active === $active) {
                return $category;
            }

            if (! $active && $category->is_system) {
                throw new FinanceRuleException('A system category cannot be deactivated.');
            }

            $before = $this->snapshot($category);
            $category->forceFill(['is_active' => $active, 'updated_by' => $actor->id])->save();

            $this->recordEvent($actor, $category, $active ? 'activated' : 'deactivated', $before, $this->snapshot($category), $reason);

            return $category->refresh();
        });
    }

    /** @return array<string, mixed> */
    public function history(FinancialCategory $category): array
    {
        return [
            'category' => $this->present($category->loadCount('events')),
            'events' => $category->events()->with('user:id,name')->get()->map(fn (FinancialCategoryEvent $event): array => [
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

    public static function normaliseCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    private function assertCodeAvailable(string $type, string $code, ?int $ignoreId = null): void
    {
        $exists = FinancialCategory::query()
            ->where('category_type', $type)
            ->where('code', $code)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw new FinanceRuleException("An {$type} category with the code {$code} already exists.");
        }
    }

    private function duplicateException(QueryException $exception, string $type, string $code): FinanceRuleException
    {
        if (str_contains(strtolower($exception->getMessage()), 'unique')) {
            return new FinanceRuleException("An {$type} category with the code {$code} already exists.");
        }

        return new FinanceRuleException('The financial category could not be saved.', ['error' => $exception->getMessage()]);
    }

    private function recordEvent(User $actor, FinancialCategory $category, string $action, ?array $old, ?array $new, ?string $reason): void
    {
        FinancialCategoryEvent::create([
            'financial_category_id' => $category->id,
            'user_id' => $actor->id,
            'action' => $action,
            'old_values' => $old,
            'new_values' => $new,
            'reason' => $reason,
        ]);

        $this->audit->log(
            $actor,
            'financial_category.'.$action,
            "Financial category {$category->code} ({$category->category_type}) {$action}.",
            $category,
            $old,
            $new,
        );
    }

    /** @return array<string, mixed> */
    private function snapshot(FinancialCategory $category): array
    {
        return [
            'category_type' => $category->category_type,
            'code' => $category->code,
            'name' => $category->name,
            'description' => $category->description,
            'is_active' => $category->is_active,
        ];
    }

    /** @return array<string, mixed> */
    private function present(FinancialCategory $category): array
    {
        return [
            'id' => $category->id,
            'category_type' => $category->category_type,
            'code' => $category->code,
            'name' => $category->name,
            'description' => $category->description,
            'is_active' => $category->is_active,
            'is_system' => $category->is_system,
            'event_count' => $category->events_count ?? null,
            'created_at' => $category->created_at,
            'updated_at' => $category->updated_at,
        ];
    }
}

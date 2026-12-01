<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 26 — contract and recurring meal-service permissions.
 *
 * Reading follows the existing order-operations audience. Mutations are granted
 * only to `super-admin`; the owner assigns them deliberately to contract and
 * operations roles after reviewing docs/PHASE-26-OWNER-DECISIONS.md (D26-02).
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Service Contracts', 'contracts.view', 'View service contracts, recurring plans and scheduled service occurrences'],
        ['Manage Service Contracts', 'contracts.manage', 'Create and edit contracts and submit them for approval'],
        ['Approve Service Contracts', 'contracts.approve', 'Approve, activate, suspend, resume, expire, renew and terminate contracts'],
        ['Amend Service Contracts', 'contracts.amend', 'Propose and decide contract amendments with an effective date'],
        ['View Recurring Meal Services', 'recurring_meals.view', 'View recurring plans, scheduled occurrences and quantity confirmations'],
        ['Manage Recurring Meal Plans', 'recurring_meals.manage', 'Create, activate, pause, resume and terminate recurring plans'],
        ['Confirm Recurring Meal Quantities', 'recurring_meals.confirm', 'Confirm or amend the quantity of a scheduled service occurrence'],
        ['Generate Recurring Meal Work', 'recurring_meals.generate', 'Generate scheduled occurrences and their fulfilment orders'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$name, $slug, $description]) {
            Permission::updateOrCreate(['slug' => $slug], compact('name', 'description'));
        }

        $viewIds = Permission::query()
            ->whereIn('slug', ['contracts.view', 'recurring_meals.view'])
            ->pluck('id');

        Role::query()->whereHas('permissions', fn ($query) => $query->where('slug', 'orders.view'))
            ->get()->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($viewIds->all()));

        $allIds = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id');
        Role::query()->where('slug', 'super-admin')->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($allIds->all()));
    }

    public function down(): void
    {
        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();
    }
};

<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 25 — financial management permissions.
 *
 * Viewing follows the existing financial-dashboard audience. Mutations are
 * granted only to `super-admin`; the owner assigns them deliberately to finance
 * roles after reviewing the proposed mapping in
 * docs/PHASE-25-OWNER-DECISIONS.md (D25-06, D25-15).
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Financial Categories', 'financials.categories.view', 'View income and expense categories and their change history'],
        ['Manage Income Categories', 'financials.categories.income.manage', 'Create, edit, activate and deactivate income categories'],
        ['Manage Expense Categories', 'financials.categories.expense.manage', 'Create, edit, activate and deactivate expense categories'],
        ['View Accounts Receivable', 'financials.receivables.view', 'View outstanding receivables, ageing and invoice payment history'],
        ['View Accounts Payable', 'financials.payables.view', 'View recorded supplier invoices and supplier totals'],
        ['View Customer Credit Limits', 'financials.credit_limits.view', 'View customer and organisation credit limits and exposure'],
        ['Set Customer Credit Limits', 'financials.credit_limits.set', 'Propose, amend, suspend and remove customer credit limits'],
        ['Approve Customer Credit Limits', 'financials.credit_limits.approve', 'Approve or reject a proposed customer credit limit'],
        ['View Cost Centres', 'financials.cost_centres.view', 'View the cost-centre registry'],
        ['Manage Cost Centres', 'financials.cost_centres.manage', 'Create, edit, activate and deactivate cost centres'],
        ['View Operational Financial Summary', 'financials.operational_summary.view', 'View the operational financial summary, tax totals and refund tracking'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$name, $slug, $description]) {
            Permission::updateOrCreate(['slug' => $slug], compact('name', 'description'));
        }

        $viewIds = Permission::query()
            ->whereIn('slug', [
                'financials.categories.view',
                'financials.receivables.view',
                'financials.payables.view',
                'financials.credit_limits.view',
                'financials.cost_centres.view',
                'financials.operational_summary.view',
            ])->pluck('id');

        Role::query()->whereHas('permissions', fn ($query) => $query->where('slug', 'financials.view'))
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

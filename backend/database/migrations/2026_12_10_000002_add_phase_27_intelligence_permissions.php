<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 27 — business intelligence permissions.
 *
 * Additive. Reading is granted to the existing reporting audience; financial
 * intelligence stays with the financial reporting audience; export and
 * configuration remain super-admin only. No ordinary administrator is granted
 * every intelligence permission automatically (see
 * docs/PHASE-27-OWNER-DECISIONS.md, D27-03).
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Business Intelligence', 'business_intelligence.view', 'Open the business intelligence area'],
        ['View Intelligence Dashboard', 'business_intelligence.dashboard.view', 'Read the management intelligence dashboard'],
        ['View Ingredient Demand Forecast', 'forecasting.ingredients.view', 'Read ingredient demand forecasts and their assumptions'],
        ['View Production Forecast', 'forecasting.production.view', 'Read production workload forecasts and capacity limitations'],
        ['View Purchasing Suggestions', 'forecasting.purchasing.view', 'Read advisory purchasing suggestions'],
        ['View Menu Planning Insights', 'forecasting.menu.view', 'Read menu planning insights and recipe-cost estimates'],
        ['View Sales Intelligence', 'business_intelligence.sales.view', 'Read sales trend and order-value analysis'],
        ['View Profitability Intelligence', 'business_intelligence.profitability.view', 'Read estimated gross-margin analysis'],
        ['View Reservation Intelligence', 'business_intelligence.reservations.view', 'Read reservation demand trends'],
        ['View Event Demand Intelligence', 'business_intelligence.events.view', 'Read catering and event demand trends'],
        ['Use Management AI Assistant', 'business_intelligence.ai_assistant.use', 'Ask natural-language questions through approved reporting tools'],
        ['View Operational Anomalies', 'business_intelligence.anomalies.view', 'Read evidence-based operational anomaly indicators'],
        ['Export Forecasts', 'business_intelligence.forecasts.export', 'Download authorised forecast and insight exports'],
        ['Manage Intelligence Configuration', 'business_intelligence.configuration.manage', 'Review intelligence configuration and assistant provider status'],
    ];

    /** Read-only intelligence areas shared with the Phase 19 reporting audience. */
    private const REPORTING_AUDIENCE = [
        'business_intelligence.view',
        'business_intelligence.dashboard.view',
        'forecasting.ingredients.view',
        'forecasting.production.view',
        'forecasting.purchasing.view',
        'forecasting.menu.view',
        'business_intelligence.reservations.view',
        'business_intelligence.events.view',
        'business_intelligence.anomalies.view',
        'business_intelligence.ai_assistant.use',
    ];

    /** Financial intelligence stays with the financial reporting audience. */
    private const FINANCIAL_AUDIENCE = [
        'business_intelligence.sales.view',
        'business_intelligence.profitability.view',
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$name, $slug, $description]) {
            Permission::updateOrCreate(['slug' => $slug], compact('name', 'description'));
        }

        $all = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();

        Role::query()->where('slug', 'super-admin')->each(function (Role $role) use ($all): void {
            $role->permissions()->syncWithoutDetaching($all);
        });

        $reportingIds = Permission::query()->whereIn('slug', self::REPORTING_AUDIENCE)->pluck('id')->all();
        Role::query()
            ->where('slug', '!=', 'super-admin')
            ->whereHas('permissions', fn ($query) => $query->where('slug', 'reports.dashboard.view'))
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($reportingIds));

        $financialIds = Permission::query()->whereIn('slug', self::FINANCIAL_AUDIENCE)->pluck('id')->all();
        Role::query()
            ->where('slug', '!=', 'super-admin')
            ->whereHas('permissions', fn ($query) => $query->where('slug', 'reports.payments.view'))
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($financialIds));
    }

    public function down(): void
    {
        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();
    }
};

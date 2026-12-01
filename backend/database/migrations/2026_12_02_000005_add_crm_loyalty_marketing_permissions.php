<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 20 — CRM, loyalty, voucher and marketing permissions.
 *
 * Additive: existing grants are untouched. Following the `customers.*`,
 * `financials.*` and `reports.*` precedent, every new permission is granted to
 * `super-admin` only. An administrator must assign it deliberately; nothing here
 * widens what an ordinary staff role can already do.
 *
 * Separation of duties is preserved by distinct slugs:
 *   crm.view                 ≠ crm.view_customer_value
 *   loyalty.view_ledger      ≠ loyalty.adjust_points
 *   marketing.manage_campaigns ≠ marketing.send_campaigns
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['Open the CRM', 'crm.view', 'Open the customer CRM area and read a customer profile'],
        ['View Customer Service History', 'crm.view_customer_history', 'Read the consolidated customer service history'],
        ['Manage Customer Categories', 'crm.manage_categories', 'Assign and remove customer categories'],
        ['Manage Customer Notes', 'crm.manage_notes', 'Record internal customer notes'],
        ['View Customer Segments', 'crm.manage_segments', 'View computed segment definitions and membership counts'],
        ['View Customer Value', 'crm.view_customer_value', 'View customer spend and value metrics (also requires a financial grant)'],
        ['View Customer Feedback', 'crm.view_feedback', 'Read internal customer feedback'],
        ['Moderate Customer Feedback', 'crm.moderate_feedback', 'Approve, reject or hide feedback and record a response'],
        ['View Loyalty Programme', 'loyalty.view', 'View the loyalty programme configuration and account summaries'],
        ['Manage Loyalty Programme', 'loyalty.manage_program', 'Change the loyalty earning rate and programme configuration'],
        ['View Loyalty Ledger', 'loyalty.view_ledger', 'Read customer points ledger entries'],
        ['Adjust Loyalty Points', 'loyalty.adjust_points', 'Issue a manual loyalty points adjustment once an approved workflow exists'],
        ['Manage Loyalty Rewards', 'loyalty.manage_rewards', 'Create and edit reward definitions (inactive until the catalogue is approved)'],
        ['Approve Loyalty Redemption', 'loyalty.approve_redemption', 'Approve a loyalty redemption once redemption is approved'],
        ['Open Marketing', 'marketing.view', 'Open the marketing area'],
        ['Manage Vouchers', 'marketing.manage_vouchers', 'Create, edit and issue vouchers'],
        ['Manage Marketing Campaigns', 'marketing.manage_campaigns', 'Draft marketing campaigns'],
        ['Manage Marketing Consent', 'marketing.manage_consent', 'Record marketing consent and withdrawal events'],
        ['Send Marketing Campaigns', 'marketing.send_campaigns', 'Queue a campaign for sending once sending is approved'],
        ['View Campaign Results', 'marketing.view_campaign_results', 'Read campaign recipient outcomes'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$name, $slug, $description]) {
            Permission::updateOrCreate(['slug' => $slug], compact('name', 'description'));
        }

        $ids = Permission::query()->whereIn('slug', array_column(self::PERMISSIONS, 1))->pluck('id')->all();

        Role::query()->where('slug', 'super-admin')->each(function (Role $role) use ($ids): void {
            $role->permissions()->syncWithoutDetaching($ids);
        });
    }

    public function down(): void
    {
        $slugs = array_column(self::PERMISSIONS, 1);

        foreach (Role::query()->where('slug', 'super-admin')->get() as $role) {
            $role->permissions()->detach(Permission::query()->whereIn('slug', $slugs)->pluck('id')->all());
        }

        Permission::query()->whereIn('slug', $slugs)->delete();
    }
};

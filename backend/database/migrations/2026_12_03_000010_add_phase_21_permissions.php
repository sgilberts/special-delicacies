<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 21 — inventory, procurement and supplier permissions.
 *
 * Additive and non-destructive: existing grants are untouched and every new
 * permission is granted to `super-admin` only. An administrator must assign a
 * permission deliberately; ordinary administrator roles are not widened.
 *
 * The existing `permission:` middleware is OR-based, so separation of duties is
 * expressed with distinct slugs and enforced in the services:
 *   procurement.create_requisitions ≠ procurement.approve_requisitions
 *   inventory.manage_stock_counts  ≠ inventory.approve_stock_counts
 *   procurement.manage_purchase_orders ≠ procurement.approve_purchase_orders
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['View Inventory', 'inventory.view', 'Open the inventory area and read stock records'],
        ['Manage Stock Items', 'inventory.manage_items', 'Create, edit and deactivate stock items, categories and units'],
        ['Manage Stock Locations', 'inventory.manage_locations', 'Create, edit and deactivate stock locations'],
        ['View Stock Movements', 'inventory.view_movements', 'Read the append-only stock movement ledger'],
        ['Record Opening Balances', 'inventory.record_opening_balances', 'Post the opening stock balance for an item and location'],
        ['Issue Stock', 'inventory.issue_stock', 'Record a manual stock issue or consumption'],
        ['Adjust Stock', 'inventory.adjust_stock', 'Record a stock adjustment increase or decrease'],
        ['Record Wastage', 'inventory.record_wastage', 'Record wastage and spoilage'],
        ['Manage Batches', 'inventory.manage_batches', 'Create and inspect ingredient batches'],
        ['Manage Stock Counts', 'inventory.manage_stock_counts', 'Create a count, record physical quantities and submit it'],
        ['Approve Stock Counts', 'inventory.approve_stock_counts', 'Independently approve or reject a submitted stock count'],
        ['Transfer Stock', 'inventory.transfer_stock', 'Transfer stock between locations atomically'],
        ['View Inventory Reports', 'inventory.view_reports', 'Read operational inventory reports'],

        ['View Procurement', 'procurement.view', 'Open the procurement area'],
        ['Create Purchase Requisitions', 'procurement.create_requisitions', 'Create and submit a purchase requisition'],
        ['Approve Purchase Requisitions', 'procurement.approve_requisitions', 'Approve or reject a submitted requisition'],
        ['Manage Purchase Orders', 'procurement.manage_purchase_orders', 'Create, cancel and replace purchase orders'],
        ['Approve Purchase Orders', 'procurement.approve_purchase_orders', 'Approve a submitted purchase order'],
        ['Receive Goods', 'procurement.receive_goods', 'Record a goods receipt against an approved purchase order'],
        ['Manage Supplier Invoices', 'procurement.manage_supplier_invoices', 'Record supplier invoices'],
        ['View Procurement Reports', 'procurement.view_reports', 'Read operational procurement reports'],

        ['View Suppliers', 'suppliers.view', 'Open the supplier directory and read supplier records'],
        ['Manage Suppliers', 'suppliers.manage', 'Create and edit supplier records'],
        ['View Supplier Reports', 'suppliers.view_reports', 'Read operational supplier activity'],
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

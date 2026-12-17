<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleAndPermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // 1. Define permissions
        $permissions = [
            // Menu permissions (Foundation & Phase 4 Granular)
            [
                'name' => 'View Menu',
                'slug' => 'menu.view',
                'description' => 'View menu categories and items',
            ],
            [
                'name' => 'Manage Menu',
                'slug' => 'menu.manage',
                'description' => 'Create, edit, and deactivate menu categories and items',
            ],
            [
                'name' => 'Edit Menu Prices',
                'slug' => 'menu.price.edit',
                'description' => 'Modify prices for menu items (Restricted from Waiter/Waitress)',
            ],
            [
                'name' => 'View Menu Categories',
                'slug' => 'menu.categories.view',
                'description' => 'View administrative menu categories listing and details',
            ],
            [
                'name' => 'Create Menu Categories',
                'slug' => 'menu.categories.create',
                'description' => 'Create new menu categories',
            ],
            [
                'name' => 'Update Menu Categories',
                'slug' => 'menu.categories.update',
                'description' => 'Edit menu categories and toggle active status',
            ],
            [
                'name' => 'Delete Menu Categories',
                'slug' => 'menu.categories.delete',
                'description' => 'Safely delete empty menu categories',
            ],
            [
                'name' => 'View Menu Items',
                'slug' => 'menu.items.view',
                'description' => 'View administrative menu items listing and details',
            ],
            [
                'name' => 'Create Menu Items',
                'slug' => 'menu.items.create',
                'description' => 'Create new restaurant menu items',
            ],
            [
                'name' => 'Update Menu Items',
                'slug' => 'menu.items.update',
                'description' => 'Edit menu item descriptions, categories, and details',
            ],
            [
                'name' => 'Delete Menu Items',
                'slug' => 'menu.items.delete',
                'description' => 'Safely delete menu items',
            ],
            [
                'name' => 'Update Menu Item Prices',
                'slug' => 'menu.items.update_price',
                'description' => 'Modify prices for menu items in Ghana Cedis',
            ],
            [
                'name' => 'Update Menu Item Availability',
                'slug' => 'menu.items.update_availability',
                'description' => 'Mark menu items as available or unavailable',
            ],
            [
                'name' => 'Upload Menu Item Images',
                'slug' => 'menu.items.upload_image',
                'description' => 'Upload, replace, and remove menu item photographs',
            ],

            // Order permissions
            [
                'name' => 'View Orders',
                'slug' => 'orders.view',
                'description' => 'View order details and status histories',
            ],
            [
                'name' => 'Create Orders',
                'slug' => 'orders.create',
                'description' => 'Create new dine-in or delivery orders',
            ],
            [
                'name' => 'Update Order Status',
                'slug' => 'orders.status.update',
                'description' => 'Update operational status of orders (preparing, ready, delivered, etc.)',
            ],
            [
                'name' => 'Confirm Orders',
                'slug' => 'orders.confirm',
                'description' => 'Confirm pending dine-in or delivery orders (Waiter/Super Admin)',
            ],
            [
                'name' => 'Prepare Orders',
                'slug' => 'orders.prepare',
                'description' => 'Start food preparation of confirmed orders (Kitchen Staff/Super Admin)',
            ],
            [
                'name' => 'Mark Orders Ready',
                'slug' => 'orders.ready',
                'description' => 'Mark prepared orders as ready for waiter pickup (Kitchen Staff/Super Admin)',
            ],
            [
                'name' => 'Deliver Orders',
                'slug' => 'orders.deliver',
                'description' => 'Deliver ready food orders to restaurant tables (Waiter/Super Admin)',
            ],
            [
                'name' => 'Complete Orders',
                'slug' => 'orders.complete',
                'description' => 'Complete delivered orders and close tickets (Waiter/Super Admin)',
            ],
            [
                'name' => 'Cancel Orders',
                'slug' => 'orders.cancel',
                'description' => 'Cancel orders with authorized status checks',
            ],

            // Restaurant Tables & QR permissions
            [
                'name' => 'View Tables',
                'slug' => 'tables.view',
                'description' => 'View restaurant tables and active QR code status',
            ],
            [
                'name' => 'Manage Tables',
                'slug' => 'tables.manage',
                'description' => 'Create, edit tables and generate or revoke QR tokens',
            ],

            // Delivery zones permissions
            [
                'name' => 'View Delivery Zones',
                'slug' => 'delivery_zones.view',
                'description' => 'View delivery zones and configured delivery fees',
            ],
            [
                'name' => 'Manage Delivery Zones',
                'slug' => 'delivery_zones.manage',
                'description' => 'Create, edit, and configure delivery zones and fees',
            ],

            // Phase 5 granular table permissions
            ['name' => 'Create Tables', 'slug' => 'tables.create', 'description' => 'Create new restaurant tables'],
            ['name' => 'Update Tables', 'slug' => 'tables.update', 'description' => 'Edit table details and toggle active status'],
            ['name' => 'Delete Tables', 'slug' => 'tables.delete', 'description' => 'Safely delete restaurant tables when no orders exist'],
            ['name' => 'View Table QR Codes', 'slug' => 'tables.qr.view', 'description' => 'View QR code status for restaurant tables'],
            ['name' => 'Generate Table QR Codes', 'slug' => 'tables.qr.generate', 'description' => 'Generate and regenerate QR codes for tables'],
            ['name' => 'Revoke Table QR Codes', 'slug' => 'tables.qr.revoke', 'description' => 'Revoke active QR codes for restaurant tables'],

            // Delivery permissions (Phase 8)
            [
                'name'        => 'View Delivery Orders',
                'slug'        => 'delivery.orders.view',
                'description' => 'View delivery orders assigned to or available for the delivery staff',
            ],
            [
                'name'        => 'Assign Delivery Orders',
                'slug'        => 'delivery.orders.assign',
                'description' => 'Self-assign ready delivery orders for dispatch',
            ],
            [
                'name'        => 'Dispatch Delivery Orders',
                'slug'        => 'delivery.orders.dispatch',
                'description' => 'Mark delivery orders as out-for-delivery',
            ],
            [
                'name'        => 'Confirm Delivery Received',
                'slug'        => 'delivery.orders.deliver',
                'description' => 'Mark delivery orders as delivered to the customer',
            ],

            // Settings permissions
            [
                'name' => 'View Settings',
                'slug' => 'settings.view',
                'description' => 'View restaurant operational settings',
            ],
            [
                'name' => 'Manage Settings',
                'slug' => 'settings.manage',
                'description' => 'Modify restaurant configuration (Restricted from Kitchen Staff)',
            ],

            // Staff permissions
            [
                'name' => 'View Staff',
                'slug' => 'staff.view',
                'description' => 'View staff directory and details',
            ],
            [
                'name' => 'Manage Staff',
                'slug' => 'staff.manage',
                'description' => 'Manage staff accounts and assign roles',
            ],

            // Role and permission management
            [
                'name' => 'Manage Roles and Permissions',
                'slug' => 'roles.manage',
                'description' => 'View and manage roles and assignable permissions',
            ],

            // Website content permissions
            [
                'name' => 'Manage Website Content',
                'slug' => 'content.manage',
                'description' => 'Manage restaurant public website copy, banners, and gallery',
            ],

            // Audit trail permissions
            [
                'name' => 'View Audit Trail',
                'slug' => 'audit.view',
                'description' => 'View administrative audit trail and historical activity',
            ],
            ['name' => 'View Financial Dashboard', 'slug' => 'financials.view', 'description' => 'View financial dashboard and aggregates'],
            ['name' => 'View Reverb Monitor', 'slug' => 'reverb.monitor', 'description' => 'View live broadcast diagnostics and send test pings'],
            ['name' => 'View Financial Transactions', 'slug' => 'financials.transactions.view', 'description' => 'View transaction register and payment details'],
            ['name' => 'View Financial Reports', 'slug' => 'financials.reports.view', 'description' => 'View financial reports'],
            ['name' => 'Export Financial Reports', 'slug' => 'financials.reports.export', 'description' => 'Export validated financial reports'],
            ['name' => 'View Payment Reconciliation', 'slug' => 'financials.reconciliation.view', 'description' => 'View payment reconciliation queue'],
            ['name' => 'View Payment Allocations', 'slug' => 'financials.allocations.view', 'description' => 'View eligible invoice receipts and payment allocation history'],
            ['name' => 'Manage Payment Allocations', 'slug' => 'financials.allocations.manage', 'description' => 'Allocate eligible receipts to issued invoices'],
            ['name' => 'Reverse Payment Allocations', 'slug' => 'financials.allocations.reverse', 'description' => 'Reverse an allocation with an audited reason'],
            ['name' => 'View Deposit and Advance Receipts', 'slug' => 'financials.deposits.view', 'description' => 'View eligible deposit and advance-payment receipts'],
            ['name' => 'Manage Deposit and Advance Receipts', 'slug' => 'financials.deposits.manage', 'description' => 'Classify verified receipts as deposits or advances'],
            ['name' => 'View Customer Credit', 'slug' => 'financials.customer_credit.view', 'description' => 'View customer and organisation credit balances and ledger history'],
            ['name' => 'Manage Customer Credit', 'slug' => 'financials.customer_credit.manage', 'description' => 'Designate eligible receipts as credit and apply credit to invoices'],
            ['name' => 'View Invoice Payment Balances', 'slug' => 'financials.invoice_balances.view', 'description' => 'View derived invoice payment balances'],
            ['name' => 'Confirm Cash Payments', 'slug' => 'financials.payments.confirm_cash', 'description' => 'Confirm cash collection for an order'],
            ['name' => 'View Refunds', 'slug' => 'financials.refunds.view', 'description' => 'View refund requests, provider status and refund history'],
            ['name' => 'Initiate Refunds', 'slug' => 'financials.refunds.initiate', 'description' => 'Request a refund against an eligible payment receipt'],
            ['name' => 'Approve Refunds', 'slug' => 'financials.refunds.approve', 'description' => 'Approve, submit and confirm or reject refund requests'],
            ['name' => 'View Credit Notes', 'slug' => 'financials.credit_notes.view', 'description' => 'View credit notes and their originating invoices'],
            ['name' => 'Create Credit Notes', 'slug' => 'financials.credit_notes.create', 'description' => 'Create draft credit notes against eligible invoices'],
            ['name' => 'Approve Credit Notes', 'slug' => 'financials.credit_notes.approve', 'description' => 'Issue or void a draft credit note'],
            ['name' => 'View Credit Reversals', 'slug' => 'financials.credit_reversals.view', 'description' => 'View customer credit reversal requests and history'],
            ['name' => 'Initiate Credit Reversals', 'slug' => 'financials.credit_reversals.initiate', 'description' => 'Request a reversal of unspent customer credit'],
            ['name' => 'Approve Credit Reversals', 'slug' => 'financials.credit_reversals.approve', 'description' => 'Approve or reject a customer credit reversal'],
            ['name' => 'View Commercial Documents', 'slug' => 'commercial_documents.view', 'description' => 'View quotations and invoices'],
            ['name' => 'Manage Commercial Documents', 'slug' => 'commercial_documents.manage', 'description' => 'Create and edit draft quotations and invoices'],
            ['name' => 'Issue Commercial Documents', 'slug' => 'commercial_documents.issue', 'description' => 'Issue quotations and invoices'],
            ['name' => 'Void Commercial Documents', 'slug' => 'commercial_documents.void', 'description' => 'Void issued invoices with an audited reason'],
            ['name' => 'Receive Chat Conversations', 'slug' => 'chat.receive', 'description' => 'Receive automatically assigned customer conversations'],
            ['name' => 'View Assigned Chats', 'slug' => 'chat.view_assigned', 'description' => 'View conversations assigned to the current staff member'],
            ['name' => 'View All Chats', 'slug' => 'chat.view_all', 'description' => 'View all customer conversations'],
            ['name' => 'Reply to Chats', 'slug' => 'chat.reply', 'description' => 'Send replies in authorized conversations'],
            ['name' => 'Assign Chats', 'slug' => 'chat.assign', 'description' => 'Assign conversations to eligible staff'],
            ['name' => 'Reassign Chats', 'slug' => 'chat.reassign', 'description' => 'Change the assigned staff member'],
            ['name' => 'Close Chats', 'slug' => 'chat.close', 'description' => 'Close or reopen conversations'],
            ['name' => 'Delete Chat Messages', 'slug' => 'chat.delete_message', 'description' => 'Tombstone messages while preserving audit evidence'],
            ['name' => 'Manage Chat Settings', 'slug' => 'chat.manage_settings', 'description' => 'Manage chat availability and assignment settings'],
            ['name' => 'View Chat Audit Logs', 'slug' => 'chat.view_audit_logs', 'description' => 'Review conversation audit history'],

            // Customer support / customer management. Granted explicitly per
            // role in Roles & Permissions; never handed to every administrator.
            ['name' => 'View Customers', 'slug' => 'customers.view', 'description' => 'View customer records and customer profiles'],
            ['name' => 'Create Customers', 'slug' => 'customers.create', 'description' => 'Create customer records from the admin portal'],
            ['name' => 'Update Customers', 'slug' => 'customers.update', 'description' => 'Edit customer profile and contact details'],
            ['name' => 'Archive Customers', 'slug' => 'customers.archive', 'description' => 'Archive a customer while preserving financial and audit history'],
            ['name' => 'Restore Customers', 'slug' => 'customers.restore', 'description' => 'Restore an archived customer to active status'],
            ['name' => 'View Customer Financials', 'slug' => 'customers.view_financials', 'description' => 'View a customer\'s payments, deposits, invoices, refunds and credit balance'],

            // Phase 13: corporate weekly ordering. Narrowly scoped; financial
            // figures remain behind the existing financial permissions.
            ['name' => 'View Weekly Menus', 'slug' => 'weekly_menus.view', 'description' => 'View corporate weekly menus'],
            ['name' => 'Manage Weekly Menus', 'slug' => 'weekly_menus.manage', 'description' => 'Create, edit, publish and archive corporate weekly menus'],
            ['name' => 'View Corporate Orders', 'slug' => 'corporate_orders.view', 'description' => 'View corporate weekly meal orders, recipients and balances'],
            ['name' => 'Manage Corporate Orders', 'slug' => 'corporate_orders.manage', 'description' => 'Update corporate order planning, internal notes and invoices'],
            ['name' => 'Approve Corporate Orders', 'slug' => 'corporate_orders.approve', 'description' => 'Record restaurant-side approval decisions on corporate orders'],

            // Phase 15: reservations and venue booking. Listed here so a re-seed
            // keeps the grant matrix defined by the Phase 15 migration instead of
            // syncing these permissions away from the admin and waiter roles.
            ['name' => 'View Reservations', 'slug' => 'reservations.view', 'description' => 'View reservations, allocations and the booking calendar'],
            ['name' => 'Manage Reservations', 'slug' => 'reservations.manage', 'description' => 'Create, modify, reallocate and complete reservations'],
            ['name' => 'Approve Reservations', 'slug' => 'reservations.approve', 'description' => 'Approve, decline and confirm reservation requests and whole-venue bookings'],
            ['name' => 'Cancel Reservations', 'slug' => 'reservations.cancel', 'description' => 'Cancel reservations and release their resources'],
            ['name' => 'Manage Reservation Resources', 'slug' => 'reservations.resources.manage', 'description' => 'Manage tables, seating areas and booking eligibility'],
            ['name' => 'View Reservation Financials', 'slug' => 'reservations.financials.view', 'description' => 'View reservation prices, deposits, payments and balances'],
            ['name' => 'Manage Reservation Deposits', 'slug' => 'reservations.deposits.manage', 'description' => 'Set category deposit defaults, override a reservation deposit and set reservation prices'],

            // Phase 17: unified production, packaging and dispatch. Listed here so
            // a re-seed keeps the grant matrix defined by the Phase 17 migration
            // instead of syncing these permissions away from the kitchen and
            // delivery roles. None of them grants financial authority.
            ['name' => 'View Production Queue', 'slug' => 'production.view', 'description' => 'Open the unified production queue'],
            ['name' => 'View All Production', 'slug' => 'production.view_all', 'description' => 'See production work from every source type and organisation'],
            ['name' => 'Manage Production', 'slug' => 'production.manage', 'description' => 'Generate production jobs, edit kitchen notes and assign work'],
            ['name' => 'Update Production Status', 'slug' => 'production.update_status', 'description' => 'Move a production job through its lifecycle'],
            ['name' => 'Assign Kitchen Station', 'slug' => 'production.assign_station', 'description' => 'Assign or change a production job kitchen station'],
            ['name' => 'View Dietary Warnings', 'slug' => 'production.view_dietary_warnings', 'description' => 'View dietary, allergen and cross-contact instructions'],
            ['name' => 'Acknowledge Safety Warnings', 'slug' => 'production.acknowledge_safety_warnings', 'description' => 'Record a staff acknowledgement of a critical dietary warning'],
            ['name' => 'View Packaging Queue', 'slug' => 'production.packaging.view', 'description' => 'Open the packaging queue'],
            ['name' => 'Manage Packaging', 'slug' => 'production.packaging.manage', 'description' => 'Start packaging and confirm packaging completion'],
            ['name' => 'Generate Meal Labels', 'slug' => 'production.labels.generate', 'description' => 'Generate school and meal package labels'],
            ['name' => 'Reprint Meal Labels', 'slug' => 'production.labels.reprint', 'description' => 'Reprint an already issued meal label'],
            ['name' => 'Verify Packages', 'slug' => 'production.packaging.verify', 'description' => 'Record package verification checks'],
            ['name' => 'View Dispatch Queue', 'slug' => 'delivery.dispatch.view', 'description' => 'Open the fulfilment dispatch queue'],
            ['name' => 'Manage Dispatch', 'slug' => 'delivery.dispatch.manage', 'description' => 'Record dispatch operational changes and notes'],
            ['name' => 'Assign Dispatch', 'slug' => 'delivery.dispatch.assign', 'description' => 'Assign or reassign a delivery to delivery staff'],
            ['name' => 'Update Dispatch Status', 'slug' => 'delivery.dispatch.update_status', 'description' => 'Move a dispatch through its operational statuses'],
            ['name' => 'Complete Dispatch', 'slug' => 'delivery.dispatch.complete', 'description' => 'Record delivery completion or a failed delivery'],

            // Phase 24: delivery fleet, dispatch and driver operations. Listed
            // here so a re-seed keeps the Phase 24 grant matrix instead of
            // syncing these permissions away. None grants financial authority
            // except the explicit cash delivery-fee confirmation.
            ['name' => 'View Delivery Fleet', 'slug' => 'fleet.view', 'description' => 'Open the fleet dashboard, driver list and vehicle list'],
            ['name' => 'Manage Drivers', 'slug' => 'fleet.manage_drivers', 'description' => 'Create and edit driver profiles and change driver status'],
            ['name' => 'Manage Vehicles', 'slug' => 'fleet.manage_vehicles', 'description' => 'Create and edit delivery vehicles'],
            ['name' => 'Manage Driver Availability', 'slug' => 'fleet.manage_availability', 'description' => 'Change a driver operational availability'],
            ['name' => 'Reassign Delivery', 'slug' => 'delivery.dispatch.reassign', 'description' => 'Move an active delivery to another driver, recording the reason'],
            ['name' => 'Cancel Delivery Assignment', 'slug' => 'delivery.dispatch.cancel_assignment', 'description' => 'Cancel an active delivery assignment'],
            ['name' => 'View Delivery Operations', 'slug' => 'deliveries.view', 'description' => 'Open the delivery operations dashboard and delivery records'],
            ['name' => 'View Own Deliveries', 'slug' => 'driver.deliveries.view_own', 'description' => 'See only the deliveries assigned to the signed-in driver'],
            ['name' => 'Accept Delivery', 'slug' => 'driver.deliveries.accept', 'description' => 'Accept an assigned delivery'],
            ['name' => 'Collect Delivery', 'slug' => 'driver.deliveries.collect', 'description' => 'Confirm collection of an order from the restaurant'],
            ['name' => 'Update Delivery Progress', 'slug' => 'driver.deliveries.update', 'description' => 'Record arrival, start of delivery and progress updates'],
            ['name' => 'Complete Delivery', 'slug' => 'driver.deliveries.complete', 'description' => 'Confirm successful delivery with the approved evidence'],
            ['name' => 'Report Delivery Exception', 'slug' => 'driver.deliveries.report_exception', 'description' => 'Report a delivery problem or failed delivery'],
            ['name' => 'Submit Proof of Delivery', 'slug' => 'driver.deliveries.submit_proof', 'description' => 'Record recipient confirmation for a completed delivery'],
            ['name' => 'Confirm Cash Delivery Fee', 'slug' => 'deliveries.confirm_cash_collection', 'description' => 'Confirm that a cash delivery fee was received'],

            // Module views the kitchen role depends on. Registered here (idempotent)
            // so the role's grant list below survives a re-seed.
            ['name' => 'View Catering Production', 'slug' => 'catering.production.view', 'description' => 'View the catering production planning board'],
            ['name' => 'View School Kitchen Production', 'slug' => 'school_orders.production.view', 'description' => 'View the school weekly meal kitchen production sheet'],

            // Phase 19: management reporting. Granular by report area so an
            // operational reader never gains financial visibility by default.
            // None of these is granted to a role automatically; assign them
            // explicitly in Roles & Permissions.
            ['name' => 'View Management Dashboard', 'slug' => 'reports.dashboard.view', 'description' => 'Open the management overview dashboard'],
            ['name' => 'View Catering Reports', 'slug' => 'reports.catering.view', 'description' => 'View event catering reporting'],
            ['name' => 'View Corporate Programme Reports', 'slug' => 'reports.corporate.view', 'description' => 'View corporate meal programme reporting'],
            ['name' => 'View School Programme Reports', 'slug' => 'reports.school.view', 'description' => 'View school meal programme reporting'],
            ['name' => 'View Production Reports', 'slug' => 'reports.production.view', 'description' => 'View production and fulfilment reporting'],
            ['name' => 'View Reservation Reports', 'slug' => 'reports.reservations.view', 'description' => 'View reservation and venue reporting'],
            ['name' => 'View Quotation Reports', 'slug' => 'reports.quotations.view', 'description' => 'View quotations awaiting a customer response'],
            ['name' => 'View Receivable Reports', 'slug' => 'reports.receivables.view', 'description' => 'View invoices and outstanding balances'],
            ['name' => 'View Payment Reports', 'slug' => 'reports.payments.view', 'description' => 'View verified receipts and payment allocations'],
            ['name' => 'View Refund Reports', 'slug' => 'reports.refunds.view', 'description' => 'View refunds, credit notes and adjustments'],
            ['name' => 'View Delivery Reports', 'slug' => 'reports.delivery.view', 'description' => 'View delivery performance reporting'],
            ['name' => 'View Customer Activity Reports', 'slug' => 'reports.customers.view', 'description' => 'View customer activity reporting'],
            ['name' => 'View Operational Exceptions', 'slug' => 'reports.exceptions.view', 'description' => 'View the operational exceptions report'],
            ['name' => 'Export Reports', 'slug' => 'reports.export', 'description' => 'Download CSV exports of reports the user may already view'],

            // Phase 23: kitchen display and advanced kitchen operations. Listed
            // here so a re-seed keeps the grant matrix defined by the Phase 23
            // migration instead of syncing these permissions away from the
            // kitchen role. None of them grants financial authority.
            ['name' => 'View Kitchen Display', 'slug' => 'kitchen.view', 'description' => 'Open the kitchen command centre, live queue and station queues'],
            ['name' => 'Operate Kitchen Work', 'slug' => 'kitchen.operate', 'description' => 'Acknowledge, start, progress and complete preparation work'],
            ['name' => 'Manage Kitchen Stations', 'slug' => 'kitchen.stations.manage', 'description' => 'Create, edit, activate and deactivate preparation stations'],
            ['name' => 'Assign Kitchen Work', 'slug' => 'kitchen.assign', 'description' => 'Assign or reassign preparation work and station staffing'],
            ['name' => 'Manage Batch Production', 'slug' => 'kitchen.batches.manage', 'description' => 'Create and complete traceable batch and bulk preparation runs'],
            ['name' => 'Perform Kitchen Quality Checks', 'slug' => 'kitchen.quality_check', 'description' => 'Record a quality-check result on prepared work'],
            ['name' => 'Manage Kitchen Packaging', 'slug' => 'kitchen.packaging', 'description' => 'Start packaging and confirm kitchen packaging completion'],
            ['name' => 'Record Kitchen Handover', 'slug' => 'kitchen.handover', 'description' => 'Hand prepared work over to collection or dispatch'],
            ['name' => 'Manage Kitchen Alerts', 'slug' => 'kitchen.alerts.manage', 'description' => 'Review and acknowledge delayed preparation alerts'],
            ['name' => 'View Kitchen History', 'slug' => 'kitchen.history.view', 'description' => 'Read the kitchen activity and handover history'],
            ['name' => 'View Kitchen Dietary Detail', 'slug' => 'kitchen.dietary.view', 'description' => 'Read dietary, allergen and special-meal instructions in the kitchen display'],
        ];

        $permissionModels = [];
        foreach ($permissions as $perm) {
            $permissionModels[$perm['slug']] = Permission::updateOrCreate(
                ['slug' => $perm['slug']],
                ['name' => $perm['name'], 'description' => $perm['description']]
            );
        }

        // 2. Define the four approved roles
        $roles = [
            'super-admin' => [
                'name' => 'Super Admin',
                'slug' => 'super-admin',
                'description' => 'Full administrative access to restaurant operations, settings, menu, and staff.',
                'permissions' => array_keys($permissionModels), // Super Admin has all permissions
            ],
            'admin' => [
                'name' => 'Admin',
                'slug' => 'admin',
                'description' => 'Restaurant administrator; access is controlled by assigned permissions.',
                // Customer management is granted explicitly per role in Roles &
                // Permissions, never to every administrator by default. The
                // migration that creates these permissions grants them to
                // super-admin only, so a re-seed never silently removes a grant.
                'permissions' => array_values(array_filter(
                    array_keys($permissionModels),
                    fn ($slug) => ! str_starts_with($slug, 'financials.')
                        && ! str_starts_with($slug, 'chat.')
                        && ! str_starts_with($slug, 'customers.')
                        && ! str_starts_with($slug, 'reports.')
                        // Phase 21: inventory, procurement and supplier authority is
                        // granted deliberately, never to every administrator by
                        // default (decision 22.1).
                        && ! str_starts_with($slug, 'inventory.')
                        && ! str_starts_with($slug, 'procurement.')
                        && ! str_starts_with($slug, 'suppliers.')
                        // Phase 23: kitchen station configuration, assignment,
                        // alert review and history are granted deliberately, never
                        // to every administrator by default.
                        && ! str_starts_with($slug, 'kitchen.')
                        // Security monitoring, raw-IP visibility, session
                        // revocation and device blocking are granted per role in
                        // Roles & Permissions, never to every administrator.
                        && ! str_starts_with($slug, 'security.')
                        && $slug !== 'reverb.monitor'
                )),
            ],
            'waiter-waitress' => [
                'name' => 'Waiter/Waitress',
                'slug' => 'waiter-waitress',
                'description' => 'Service staff handling table orders, status updates, and viewing menu. Cannot edit prices.',
                'permissions' => [
                    'menu.view',
                    'orders.view',
                    'orders.create',
                    'orders.status.update',
                    'orders.confirm',
                    'orders.deliver',
                    'orders.complete',
                    'reservations.view',
                    'reservations.manage',
                    'reservations.cancel',
                ],
            ],
            'kitchen-staff' => [
                'name' => 'Kitchen Staff',
                'slug' => 'kitchen-staff',
                'description' => 'Kitchen operations staff managing food preparation and order readiness. Cannot access settings.',
                'permissions' => [
                    'menu.view',
                    'orders.view',
                    'orders.prepare',
                    'orders.ready',
                    'weekly_menus.view',
                    'corporate_orders.view',
                    // Module views the kitchen already relies on; kept here so a
                    // re-seed never strips them.
                    'catering.production.view',
                    'school_orders.production.view',
                    // Phase 17 production and packaging authority. No financial grant.
                    'production.view',
                    'production.manage',
                    'production.update_status',
                    'production.assign_station',
                    'production.view_dietary_warnings',
                    'production.acknowledge_safety_warnings',
                    'production.packaging.view',
                    'production.packaging.manage',
                    'production.labels.generate',
                    'production.labels.reprint',
                    'production.packaging.verify',
                    // Phase 23 kitchen display and preparation authority. Station
                    // configuration, assignment, alert review and history stay
                    // supervisor-level grants and are not given to every cook.
                    'kitchen.view',
                    'kitchen.operate',
                    'kitchen.batches.manage',
                    'kitchen.quality_check',
                    'kitchen.packaging',
                    'kitchen.handover',
                    'kitchen.dietary.view',
                ],
            ],
            'delivery-staff' => [
                'name'        => 'Delivery Staff',
                'slug'        => 'delivery-staff',
                'description' => 'Delivery personnel managing out-for-delivery orders and completion status.',
                'permissions' => [
                    'menu.view',
                    'orders.view',
                    'delivery_zones.view',
                    'delivery.orders.view',
                    'delivery.orders.assign',
                    'delivery.orders.dispatch',
                    'delivery.orders.deliver',
                    // Phase 17 dispatch lane. The queue read is the production queue
                    // filtered to dispatchable jobs; no financial or dietary access.
                    'production.view',
                    'delivery.dispatch.view',
                    'delivery.dispatch.manage',
                    'delivery.dispatch.assign',
                    'delivery.dispatch.update_status',
                    'delivery.dispatch.complete',
                    // Phase 24 driver self-service: own deliveries only.
                    'fleet.view',
                    'driver.deliveries.view_own',
                    'driver.deliveries.accept',
                    'driver.deliveries.collect',
                    'driver.deliveries.update',
                    'driver.deliveries.complete',
                    'driver.deliveries.report_exception',
                    'driver.deliveries.submit_proof',
                ],
            ],
            'dispatch-manager' => [
                'name'        => 'Dispatch Manager',
                'slug'        => 'dispatch-manager',
                'description' => 'Runs the delivery dispatch board and the delivery fleet. No financial authority.',
                'permissions' => [
                    'menu.view',
                    'orders.view',
                    'production.view',
                    'delivery_zones.view',
                    'fleet.view',
                    'fleet.manage_drivers',
                    'fleet.manage_vehicles',
                    'fleet.manage_availability',
                    'delivery.dispatch.view',
                    'delivery.dispatch.manage',
                    'delivery.dispatch.assign',
                    'delivery.dispatch.reassign',
                    'delivery.dispatch.cancel_assignment',
                    'delivery.dispatch.update_status',
                    'delivery.dispatch.complete',
                    'deliveries.view',
                    'reports.delivery.view',
                ],
            ],
        ];

        foreach ($roles as $roleKey => $roleData) {
            $role = Role::updateOrCreate(
                ['slug' => $roleData['slug']],
                ['name' => $roleData['name'], 'description' => $roleData['description']]
            );

            // Super Admin is defined as having every staff permission. Include
            // permissions registered by approved migrations as well as the
            // catalogue above, without crossing into organisation permissions.
            if ($roleKey === 'super-admin') {
                $permIds = Permission::query()->pluck('id')->all();
            } else {
                $permIds = [];
                foreach ($roleData['permissions'] as $slug) {
                    if (isset($permissionModels[$slug])) {
                        $permIds[] = $permissionModels[$slug]->id;
                    }
                }
            }
            $role->permissions()->sync($permIds);
        }
    }
}

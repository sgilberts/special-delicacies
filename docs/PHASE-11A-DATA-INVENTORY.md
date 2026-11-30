# PHASE 11A — DATABASE & DATA INVENTORY
**Special Delicacies Restaurant Management & Ordering Platform**
**Auditor Role:** Database Architect, Senior Software Architect, Technical Auditor  
**Date of Audit:** November 29, 2026  
**Audited Target Database:** `special_delicacies_db`  
**Database Server Engine & Version:** MySQL 8.4.11 (InnoDB Storage Engine)  
**Host Connection:** `127.0.0.1:3306` via TCP

---

## 1. DATABASE ENVIRONMENT & MIGRATION STATUS

### 1.1 Server Environment
- **Database Name:** `special_delicacies_db`
- **RDBMS Engine:** MySQL Community Server `8.4.11`
- **Default Storage Engine:** `InnoDB`
- **Character Set & Collation:** `utf8mb4_unicode_ci`
- **Total Tables:** Exactly **56 tables** in `special_delicacies_db`
- **Total Foreign Keys:** Exactly **122 foreign keys**

### 1.2 Migration Execution Audit
A complete audit of `migrations` table and `backend/database/migrations` directory was conducted via `php artisan migrate:status`.
- **Total Migrations Ran:** **54 migrations** (Batches 1 through 29).
- **Total Migrations Pending:** **0 migrations**.
- **Historical Discrepancy Note:** Previous architectural documentation reported 27 migrations. The actual state is **54 executed migrations** up to `2026_11_27_000006_add_customer_management`.

#### Complete Migration Log (Batches 1 – 29)
| # | Migration Name | Batch | Status |
| :-: | :--- | :-: | :-: |
| 1 | `0001_01_01_000000_create_users_table` | 1 | Ran |
| 2 | `0001_01_01_000001_create_cache_table` | 1 | Ran |
| 3 | `0001_01_01_000002_create_jobs_table` | 1 | Ran |
| 4 | `2026_11_22_002429_create_personal_access_tokens_table` | 2 | Ran |
| 5 | `2026_11_22_224329_add_phone_and_is_active_to_users_table` | 3 | Ran |
| 6 | `2026_11_22_230001_create_roles_and_permissions_tables` | 4 | Ran |
| 7 | `2026_11_22_230002_create_menu_categories_and_items_tables` | 5 | Ran |
| 8 | `2026_11_22_230003_create_restaurant_tables_and_qr_codes_tables` | 6 | Ran |
| 9 | `2026_11_22_230004_create_delivery_zones_table` | 7 | Ran |
| 10 | `2026_11_22_230005_create_orders_tables` | 8 | Ran |
| 11 | `2026_11_22_230006_create_restaurant_settings_table` | 9 | Ran |
| 12 | `2026_11_22_233001_update_foreign_key_deletion_rules` | 10 | Ran |
| 13 | `2026_11_22_233002_add_idempotency_key_to_orders_table` | 11 | Ran |
| 14 | `2026_11_23_000001_add_payment_fields_to_orders_table` | 12 | Ran |
| 15 | `2026_11_23_000002_add_description_to_delivery_zones_table` | 12 | Ran |
| 16 | `2026_11_23_000003_create_admin_audit_logs_table` | 13 | Ran |
| 17 | `2026_11_23_000004_add_profile_photo_path_to_users_table` | 14 | Ran |
| 18 | `2026_11_24_000001_add_online_payment_fields_to_orders_table` | 15 | Ran |
| 19 | `2026_11_24_000002_expand_payment_gateway_accounts_and_promote_super_admin` | 16 | Ran |
| 20 | `2026_11_24_000003_create_payment_transactions_table` | 17 | Ran |
| 21 | `2026_11_24_000004_add_financial_permissions_and_admin_role` | 17 | Ran |
| 22 | `2026_11_24_000005_create_chat_tables` | 18 | Ran |
| 23 | `2026_11_24_000006_add_chat_permissions_to_rbac` | 19 | Ran |
| 24 | `2026_11_24_000007_add_chat_availability_and_presence` | 20 | Ran |
| 25 | `2026_11_24_000008_add_reverb_monitor_permission` | 21 | Ran |
| 26 | `2026_11_24_000009_add_assigned_at_to_chat_conversations` | 21 | Ran |
| 27 | `2026_11_24_000010_add_paystack_webhook_signing_secret` | 22 | Ran |
| 28 | `2026_11_25_000001_create_customers_table` | 23 | Ran |
| 29 | `2026_11_25_000002_add_customer_id_to_orders_table` | 23 | Ran |
| 30 | `2026_11_25_000003_create_customer_audit_logs_table` | 23 | Ran |
| 31 | `2026_11_25_000004_create_organisations_table` | 24 | Ran |
| 32 | `2026_11_25_000005_create_organisation_memberships_table` | 24 | Ran |
| 33 | `2026_11_25_000006_add_organisation_to_customer_audit_logs` | 24 | Ran |
| 34 | `2026_11_25_000007_create_organisation_invitations_table` | 24 | Ran |
| 35 | `2026_11_25_000008_create_commercial_document_tables` | 25 | Ran |
| 36 | `2026_11_25_000009_add_commercial_document_permissions` | 25 | Ran |
| 37 | `2026_11_25_000010_create_payment_allocation_tables` | 26 | Ran |
| 38 | `2026_11_25_000011_add_payment_allocation_permissions` | 26 | Ran |
| 39 | `2026_11_26_000001_add_stage4a_financial_visibility_and_actor_snapshots` | 26 | Ran |
| 40 | `2026_11_26_000002_preserve_existing_financial_dashboard_permission` | 26 | Ran |
| 41 | `2026_11_26_000003_create_stage4b_credit_and_deposit_tables` | 27 | Ran |
| 42 | `2026_11_26_000004_add_customer_verification_and_security_challenges` | 27 | Ran |
| 43 | `2026_11_26_000005_add_pickup_and_delivery_fee_tracking_to_orders` | 28 | Ran |
| 44 | `2026_11_27_000001_create_refund_requests_and_events_tables` | 29 | Ran |
| 45 | `2026_11_27_000001_create_staff_deposit_records_table` | 29 | Ran |
| 46 | `2026_11_27_000001_create_stage4c_refunds_table` | 28 | Ran |
| 47 | `2026_11_27_000002_add_credit_note_link_to_commercial_documents` | 29 | Ran |
| 48 | `2026_11_27_000002_extend_credit_ledger_for_refund_credits` | 28 | Ran |
| 49 | `2026_11_27_000003_create_credit_reversal_requests_table` | 29 | Ran |
| 50 | `2026_11_27_000003_create_stage4c_credit_notes_tables` | 28 | Ran |
| 51 | `2026_11_27_000004_add_stage4c_permissions` | 28 | Ran |
| 52 | `2026_11_27_000004_extend_customer_credit_ledger_for_reversals` | 29 | Ran |
| 53 | `2026_11_27_000005_add_stage4c_financial_permissions` | 29 | Ran |
| 54 | `2026_11_27_000006_add_customer_management` | 29 | Ran |

---

## 2. COMPLETE TABLE INVENTORY (ALL 56 TABLES)

| # | Table Name | Engine | Rows | Primary Key | Soft Delete | Functional Purpose |
| :-: | :--- | :---: | :-: | :--- | :---: | :--- |
| 1 | `account_security_challenges` | InnoDB | 3 | `id` | No | OTP & MFA challenges for customer verification |
| 2 | `account_security_events` | InnoDB | 3 | `id` | No | Security audit trail for account challenges |
| 3 | `admin_audit_logs` | InnoDB | 57 | `id` | No | Staff administrative mutation audit log |
| 4 | `cache` | InnoDB | 12 | `key` | No | Application cache store (Laravel cache) |
| 5 | `cache_locks` | InnoDB | 0 | `key` | No | Atomic lock table for cache concurrency |
| 6 | `chat_agent_presence` | InnoDB | 1 | `id` | No | Realtime online presence of support staff |
| 7 | `chat_audit_logs` | InnoDB | 10 | `id` | No | Lifecycle audit of customer chat threads |
| 8 | `chat_conversations` | InnoDB | 1 | `id` | No | Customer support conversation threads |
| 9 | `chat_messages` | InnoDB | 6 | `id` | **Yes (`deleted_at`)** | Messages exchanged in chat conversations |
| 10 | `chat_notifications` | InnoDB | 4 | `id` | No | Realtime notification dispatch state |
| 11 | `chat_settings` | InnoDB | 1 | `id` | No | Support hours and chat configuration |
| 12 | `commercial_document_histories` | InnoDB | 3 | `id` | No | State transitions of quotes and invoices |
| 13 | `commercial_document_lines` | InnoDB | 1 | `id` | No | Line items for quotations and invoices |
| 14 | `commercial_documents` | InnoDB | 1 | `id` | No | B2B quotations and invoices |
| 15 | `credit_note_applications` | InnoDB | 0 | `id` | No | Credit note settlement against invoices |
| 16 | `credit_note_lines` | InnoDB | 0 | `id` | No | Line items on credit notes |
| 17 | `credit_notes` | InnoDB | 0 | `id` | No | Formal credit note financial records |
| 18 | `credit_reversal_requests` | InnoDB | 0 | `id` | No | Reversal workflows for credit transactions |
| 19 | `customer_audit_logs` | InnoDB | 6 | `id` | No | Customer profile and account activity audit |
| 20 | `customer_credit_ledger_entries` | InnoDB | 0 | `id` | No | Append-only ledger for customer credit balances |
| 21 | `customers` | InnoDB | 1 | `id` | No (`archived_at`) | Registered customer accounts |
| 22 | `delivery_zones` | InnoDB | 6 | `id` | No | Geographical zones and delivery fees |
| 23 | `failed_jobs` | InnoDB | 0 | `id` | No | Dead-letter queue for failed background jobs |
| 24 | `job_batches` | InnoDB | 0 | `id` | No | Batch processing tracker for queued tasks |
| 25 | `jobs` | InnoDB | 5 | `id` | No | Database queue jobs waiting for execution |
| 26 | `menu_categories` | InnoDB | 1 | `id` | No | Food categories (e.g. Delicacies, Drinks) |
| 27 | `menu_items` | InnoDB | 3 | `id` | No | Food dishes and active prices |
| 28 | `migrations` | InnoDB | 54 | `id` | No | Laravel schema migration execution register |
| 29 | `order_items` | InnoDB | 13 | `id` | No | Food line items associated with orders |
| 30 | `order_status_histories` | InnoDB | 51 | `id` | No | State transition audit log for food orders |
| 31 | `orders` | InnoDB | 11 | `id` | No | Food orders (dine-in and delivery) |
| 32 | `organisation_invitations` | InnoDB | 0 | `id` | No | Pending invitations to join an organisation |
| 33 | `organisation_membership_permissions` | InnoDB | 1 | `id` | No | Granular capability grants per membership |
| 34 | `organisation_memberships` | InnoDB | 1 | `id` | No | Customer membership in organisations |
| 35 | `organisations` | InnoDB | 1 | `id` | No | Corporate, group, or school accounts |
| 36 | `password_reset_tokens` | InnoDB | 0 | `email` | No | Password recovery tokens |
| 37 | `payment_allocation_operations` | InnoDB | 0 | `id` | No | Header operation grouping allocations |
| 38 | `payment_allocation_reversals` | InnoDB | 0 | `id` | No | Reversal records for allocation entries |
| 39 | `payment_allocations` | InnoDB | 0 | `id` | No | Mapping payments to commercial invoices |
| 40 | `payment_gateways` | InnoDB | 3 | `id` | No | Gateway configurations (Paystack, Hubtel, Cash)|
| 41 | `payment_receipt_intents` | InnoDB | 0 | `id` | No | Classification intent for raw receipts |
| 42 | `payment_transactions` | InnoDB | 11 | `id` | No | Canonical transaction ledger entries |
| 43 | `permission_role` | InnoDB | 254 | `(permission_id, role_id)` | No | RBAC permission assignments to roles |
| 44 | `permissions` | InnoDB | 95 | `id` | No | System capability declarations |
| 45 | `personal_access_tokens` | InnoDB | 20 | `id` | No | Sanctum API bearer tokens |
| 46 | `refund_events` | InnoDB | 0 | `id` | No | Audit events for refund requests (Batch 29) |
| 47 | `refund_requests` | InnoDB | 0 | `id` | No | Refund requests (Batch 29 competing model) |
| 48 | `refunds` | InnoDB | 0 | `id` | No | Canonical refunds table (Batch 28 Stage 4C) |
| 49 | `restaurant_settings` | InnoDB | 18 | `id` | No | Key-value application settings |
| 50 | `restaurant_tables` | InnoDB | 3 | `id` | No | Physical dining tables in the restaurant |
| 51 | `role_user` | InnoDB | 6 | `(role_id, user_id)` | No | Staff role assignments |
| 52 | `roles` | InnoDB | 6 | `id` | No | System roles (Super Admin, Waiter, etc.) |
| 53 | `sessions` | InnoDB | 4 | `id` | No | Web HTTP sessions |
| 54 | `staff_deposit_records` | InnoDB | 0 | `id` | No | Staff-recorded cash/bank deposits |
| 55 | `table_qr_codes` | InnoDB | 3 | `id` | No | QR code tokens for physical dining tables |
| 56 | `users` | InnoDB | 6 | `id` | No | Staff user accounts |

---

## 3. MONETARY & DECIMAL PRECISION AUDIT

The database exhibits **three different monetary precision standards** across modules:
1. **`DECIMAL(10,2)` — Used in Order & Delivery Engine:**
   - Tables: `orders` (`subtotal`, `delivery_fee`, `total`, `grand_total`), `order_items` (`unit_price`, `line_total`), `menu_items` (`price`), `delivery_zones` (`delivery_fee`).
   - Maximum value: `99,999,999.99 GHS`.
2. **`DECIMAL(12,2)` — Used in Payment Transactions:**
   - Tables: `payment_transactions` (`amount`).
   - Maximum value: `9,999,999,999.99 GHS`.
3. **`DECIMAL(14,2)` — Used in Commercial Documents & Ledger:**
   - Tables: `commercial_documents` (`subtotal`, `discount_amount`, `tax_amount`, `total`), `commercial_document_lines` (`unit_price`, `subtotal`, `discount_amount`, `tax_amount`, `total`), `payment_allocations` (`amount`, `invoice_balance_before`, `invoice_balance_after`), `customer_credit_ledger_entries` (`amount`, `credit_balance_before`, `credit_balance_after`, `payment_unallocated_before`, `payment_unallocated_after`, `invoice_outstanding_before`, `invoice_outstanding_after`), `refunds` (`amount`), `credit_notes` (`subtotal`, `discount_amount`, `tax_amount`, `total`).
   - Maximum value: `999,999,999,999.99 GHS`.

> [!WARNING]
> **Precision Inconsistency Risk:** When transferring or comparing amounts between the order engine (`decimal(10,2)`) and the financial ledger (`decimal(14,2)`), PHP floating-point casting risks rounding discrepancies. In minor unit calculations (pesewas/cents), arithmetic must use explicit integer or string-based `bcmath` operations.

---

## 4. INTEGRITY, ORPHAN & DUPLICATE RECORD CHECKS

Direct SQL verification on `special_delicacies_db` produced the following verified results:

| Integrity Check | Target Entities | Found Defects | Evidence |
| :--- | :--- | :---: | :--- |
| **Orphaned Orders (Customer)** | `orders.customer_id` -> `customers.id` | **0** | Verified: All non-null `customer_id` values match valid customer rows. (Guest orders have null `customer_id`). |
| **Orphaned Orders (Table)** | `orders.restaurant_table_id` -> `restaurant_tables.id` | **0** | Verified: All non-null table references point to valid tables. |
| **Orphaned Order Items** | `order_items.order_id` -> `orders.id` | **0** | Verified: Zero line items without an existing parent order. |
| **Orphaned Order Menu Items**| `order_items.menu_item_id` -> `menu_items.id` | **0** | Verified: Zero line items with invalid menu item foreign keys. |
| **Orphaned Transactions** | `payment_transactions.order_id` -> `orders.id` | **0** | Verified: All order-linked transactions point to valid orders. |
| **Duplicate Order Numbers** | `orders.order_number` | **0** | Verified: All 11 orders have strictly unique order numbers (`ORD-...`). |
| **Duplicate Staff Emails** | `users.email` | **0** | Verified: All 6 staff accounts have unique email addresses. |
| **Duplicate Customer Emails**| `customers.email` | **0** | Verified: Unique across customers. |
| **Duplicate Txn References** | `payment_transactions.transaction_reference` | **0** | Verified: All 11 transaction references are unique. |

---

## 5. AUDIT OF KEY ENTITIES & DOMAIN MODELS

### 5.1 Customers (`customers`)
- **Rows:** 1 active record.
- **Columns:** `id`, `name`, `email` (nullable, unique), `email_verified_at`, `phone` (unique), `phone_verified_at`, `password`, `is_active`, `archived_at`, `remember_token`, `timestamps`.
- **Soft Deletion:** Does not use Laravel SoftDeletes. Instead, uses `archived_at` timestamp. Customers with `archived_at IS NOT NULL` are blocked from logging in.

### 5.2 Organisations (`organisations` & `organisation_memberships`)
- **Rows:** 1 organisation, 1 membership, 1 membership permission grant, 0 invitations.
- **Relationships:** `organisations.owner_customer_id` -> `customers.id`. Memberships link `customer_id` and `organisation_id` with `role` (`owner`, `admin`, `member`, `billing`).

### 5.3 Orders (`orders` & `order_items`)
- **Rows:** 11 orders, 13 order items, 51 order status histories.
- **Structure:** `id`, `customer_id` (nullable), `order_number`, `idempotency_key`, `order_type` (`dine_in`, `delivery`), `restaurant_table_id` (nullable), `delivery_zone_id` (nullable), `customer_name`, `customer_phone`, `customer_email`, `delivery_address`, `customer_notes`, `status` (`pending`, `confirmed`, `preparing`, `ready`, `out_for_delivery`, `completed`, `cancelled`), `subtotal`, `delivery_fee`, `total`, `grand_total`, `delivery_fee_payment_method`, `delivery_fee_payment_status`, `payment_method`, `payment_status`, `payment_reference`, `gateway_checkout_url`, `payment_gateway_id`, `waiter_id`, `kitchen_staff_id`, `delivery_staff_id`.
- **Missing Columns:** No `organisation_id`, no `tax_amount`, no `discount_amount`, no dietary / allergen flags.

### 5.4 Financial & Payment Records
- **`payment_transactions` (11 rows):** Supports `order_id` (nullable), `customer_id` (nullable), `organisation_id` (nullable), `transaction_reference`, `payment_purpose` (`order`, `invoice`, `deposit`), `provider` (`paystack`, `hubtel`, `cash`), `amount` (`decimal(12,2)`), `currency` (`GHS`), `status` (`pending`, `succeeded`, `failed`, `cancelled`), `reporting_date`.
- **`commercial_documents` (1 row, 1 line):** Supports `document_type` (`quotation`, `invoice`), `subtotal`, `discount_amount`, `tax_amount`, `total` (`decimal(14,2)`).
- **`payment_allocations` (0 rows):** Bridges `payment_allocation_operations` to `commercial_documents`.
- **`customer_credit_ledger_entries` (0 rows):** Append-only credit ledger with balance snapshots before/after.

### 5.5 Reservations & Schedules: Non-Existent
- **Reservations:** No `reservations`, `reservation_allocations`, or booking tables exist.
- **Delivery Schedules:** No `delivery_schedules` or recurring delivery tables exist.
- **Dietary Information:** No dietary or allergy tables or columns exist.

---

## 6. PRESERVATION OF PSYSH ARTIFACTS

Inspection confirmed the existence of four parser error capture files in `backend/`:
1. `backend/all())` (133 bytes)
2. `backend/count()])` (55 bytes)
3. `backend/listTableNames())` (133 bytes)
4. `backend/pluck(slug))` (133 bytes)
5. `backend/toArray())` (133 bytes)

In accordance with Phase 11A instructions, all five artifacts were left completely untouched and preserved.

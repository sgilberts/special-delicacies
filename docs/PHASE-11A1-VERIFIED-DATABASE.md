# PHASE 11A.1 — VERIFIED DATABASE REPORT
**Special Delicacies Restaurant Management System**  
**Audit Verification Agent:** Codex / Antigravity  
**Database Server:** MySQL Community Server 8.4.11  
**Target Schema:** `special_delicacies_db` (Isolated inspection; no access to `erm_db`)  
**Storage Engine:** InnoDB across all 56 tables  
**Active Migrations:** 54 executed migrations (Batch 1 to Batch 29), 0 pending

---

## 1. CORE HOSPITALITY DOMAIN SCHEMAS

### 1.1 Customer & Organisation Domain

```
+-------------------+             +-----------------------------+             +----------------------+
|     customers     | 1         * |  organisation_memberships   | *         1 |    organisations     |
+-------------------+-------------+-----------------------------+-------------+----------------------+
| id (PK)           |             | id (PK)                     |             | id (PK)              |
| name              |             | organisation_id (FK)        |             | reference (UQ)       |
| email (UQ, Null)  |             | customer_id (FK)            |             | owner_customer_id(FK)|
| phone (UQ)        |             | role (owner/admin/member)   |             | name                 |
| password          |             | status (active/pending)     |             | status (active/susp) |
| is_active         |             +--------------+--------------+             +----------------------+
| archived_at (Null)|                            | 1
+-------------------+                            |
                                                 | *
                                  +--------------v--------------+
                                  | org_membership_permissions  |
                                  +-----------------------------+
                                  | id (PK)                     |
                                  | org_membership_id (FK)      |
                                  | permission                  |
                                  +-----------------------------+
```

- **`customers`:** 1 row. Columns: `id`, `name`, `email`, `email_verified_at`, `phone`, `phone_verified_at`, `password`, `is_active`, `archived_at`, `remember_token`, `timestamps`. (Soft archival enforced via `archived_at`).
- **`organisations`:** 1 row. Columns: `id`, `reference` (`ORG-XXXX`), `owner_customer_id` (FK -> `customers.id`), `name`, `description`, `business_email`, `business_phone`, `address`, `status`, `timestamps`.
- **`organisation_memberships`:** 1 row. Compound unique key: `(organisation_id, customer_id)`.
- **`organisation_membership_permissions`:** 1 row. Granular access grants (`financials.view`, `documents.accept`).

---

### 1.2 Food Ordering & Fulfilment Domain

```
+--------------------+ 1       * +--------------------+
|  delivery_zones    +-----------+       orders       |
+--------------------+           +--------------------+
| id (PK)            |           | id (PK)            |
| name               |           | customer_id (FK,N) |
| delivery_fee       |           | order_number (UQ)  |
+--------------------+           | order_type         |
                                 | table_id (FK,N)    |
+--------------------+ 1       * | delivery_zone_id(N)|
| restaurant_tables  +-----------+ status             |
+--------------------+           | subtotal (10,2)    |
| id (PK)            |           | delivery_fee (10,2)|
| table_number (UQ)  |           | total (10,2)       |
| capacity           |           | payment_status     |
+--------------------+           +---------+----------+
                                           | 1
                                           |
                                           | *
                                 +---------v----------+
                                 |    order_items     |
                                 +--------------------+
                                 | id (PK)            |
                                 | order_id (FK)      |
                                 | menu_item_id (FK,N)|
                                 | item_name          |
                                 | unit_price (10,2)  |
                                 | quantity           |
                                 | line_total (10,2)  |
                                 | special_instr (Txt)|
                                 +--------------------+
```

- **`orders`:** 11 rows. Columns: `id`, `customer_id` (nullable FK), `order_number` (unique), `idempotency_key` (unique), `order_type` (`dine_in`, `delivery`), `restaurant_table_id` (nullable FK), `delivery_zone_id` (nullable FK), `customer_name`, `customer_phone`, `customer_email`, `delivery_address`, `customer_notes`, `status`, `subtotal` (`decimal(10,2)`), `delivery_fee` (`decimal(10,2)`), `total` (`decimal(10,2)`), `grand_total` (`decimal(10,2)`), `delivery_fee_payment_method`, `delivery_fee_payment_status`, `payment_method`, `payment_status`, `payment_reference`, `waiter_id` (FK), `kitchen_staff_id` (FK), `delivery_staff_id` (FK), `timestamps`.
- **`order_items`:** 13 rows. Line item price snapshots. Note: `special_instructions` is unformatted `TEXT`.
- **`order_status_histories`:** 51 rows. State transition audit records.
- **Architectural Omission:** Zero `organisation_id` column exists on `orders`.

---

### 1.3 Financial, Document & Ledger Domain

```
+-----------------------------------+             +----------------------------------+
|       payment_transactions        | 1         * |  payment_allocation_operations   |
+-----------------------------------+-------------+----------------------------------+
| id (PK)                           |             | id (PK)                          |
| order_id (FK, Null)               |             | payment_transaction_id (FK)      |
| customer_id (FK, Null)            |             | operation_reference (UQ)         |
| organisation_id (FK, Null)        |             +----------------+-----------------+
| amount (decimal(12,2))            |                              | 1
| status (pending/succeeded/failed) |                              | *
| payment_purpose (order/invoice/..) |             +----------------v-----------------+
+-----------------+-----------------+             |       payment_allocations        |
                  | 1                             +----------------------------------+
                  |                               | id (PK)                          |
                  | *                             | payment_alloc_operation_id (FK)  |
+-----------------v-----------------+             | commercial_document_id (FK)      |
|         refund_requests           |             | amount (decimal(14,2))           |
+-----------------------------------+             | invoice_balance_before (14,2)    |
| id (PK)                           |             | invoice_balance_after (14,2)     |
| refund_reference (UQ)             |             +----------------+-----------------+
| payment_transaction_id (FK)       |                              | *
| customer_id / organisation_id (FK)|                              |
| amount (decimal(10,2))            |                              | 1
| status (requested/approved/conf.) |             +----------------v-----------------+
+-----------------+-----------------+             |      commercial_documents        |
                  | 1                             +----------------------------------+
                  | *                             | id (PK)                          |
+-----------------v-----------------+             | document_number (UQ)             |
|          refund_events            |             | document_type (quote/invoice)    |
+-----------------------------------+             | customer_id (FK)                 |
| id (PK)                           |             | organisation_id (FK, Null)       |
| refund_request_id (FK)            |             | subtotal / tax / discount (14,2) |
| from_status / to_status           |             | total (decimal(14,2))            |
| actor_user_id (FK)                |             | status (draft/issued/paid/void)  |
+-----------------------------------+             +----------------------------------+
```

- **`payment_transactions`:** 11 rows. Canonical transaction registry with monetary precision `DECIMAL(12,2)`.
- **`commercial_documents`:** 1 row. B2B invoices and quotes with monetary precision `DECIMAL(14,2)`.
- **`payment_allocations`:** 0 rows. Links allocations to commercial invoices.
- **`customer_credit_ledger_entries`:** 0 rows. Append-only ledger with balance before/after snapshots (`DECIMAL(14,2)`).
- **`refund_requests` & `refund_events`:** 0 rows. Active event-sourced refund workflow (Batch 29).
- **`refunds`:** 0 rows. Competing monolithic refund table (Batch 28).

---

## 2. MONETARY PRECISION INVENTORY

| Subsystem / Domain | Table Name | Columns | Column Data Type |
| :--- | :--- | :--- | :--- |
| **Menu System** | `menu_items` | `price` | `DECIMAL(10,2)` |
| **Delivery System**| `delivery_zones` | `delivery_fee` | `DECIMAL(10,2)` |
| **Order Engine** | `orders` | `subtotal`, `delivery_fee`, `total`, `grand_total` | `DECIMAL(10,2)` |
| **Order Items** | `order_items` | `unit_price`, `line_total` | `DECIMAL(10,2)` |
| **Raw Payments** | `payment_transactions` | `amount` | `DECIMAL(12,2)` |
| **Invoices/Quotes**| `commercial_documents` | `subtotal`, `discount_amount`, `tax_amount`, `total` | `DECIMAL(14,2)` |
| **Document Lines** | `commercial_document_lines` | `unit_price`, `subtotal`, `discount`, `tax`, `total` | `DECIMAL(14,2)` |
| **Allocations** | `payment_allocations` | `amount`, `invoice_balance_before`, `invoice_balance_after` | `DECIMAL(14,2)` |
| **Credit Ledger** | `customer_credit_ledger_entries` | `amount`, `credit_balance_before/after`, `unallocated_before/after` | `DECIMAL(14,2)` |
| **Refund Requests**| `refund_requests` | `amount` | `DECIMAL(10,2)` |
| **Legacy Refunds** | `refunds` | `amount` | `DECIMAL(14,2)` |
| **Credit Notes** | `credit_notes` | `subtotal`, `discount_amount`, `tax_amount`, `total` | `DECIMAL(14,2)` |

> [!IMPORTANT]
> To prevent floating-point precision loss when bridging orders (`decimal(10,2)`) to financial allocations (`decimal(14,2)`), all financial math in PHP services must execute using integer minor units (pesewas) or `bcmath`.

---

## 3. PHYSICAL TABLES VS RESERVATIONS AUDIT

- **`restaurant_tables` (3 rows):** Contains Table 1, Table 2, Table 3. Holds `capacity` and `is_active`.
- **`table_qr_codes` (3 rows):** Contains cryptographic lookup tokens and QR image paths linked to `restaurant_tables`.
- **Reservations:** **0 tables.** There are no `reservations`, `reservation_slots`, `table_holds`, or `reservation_allocations` tables in the database.

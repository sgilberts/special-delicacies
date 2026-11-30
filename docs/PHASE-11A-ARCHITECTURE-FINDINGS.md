# PHASE 11A — ARCHITECTURE FINDINGS & SYSTEM EVALUATION
**Special Delicacies Restaurant Management & Ordering Platform**
**Auditor Role:** Senior Software Architect, Laravel Architect, React/TypeScript Architect, Database Architect, Security Engineer  
**Date:** November 29, 2026  
**Audited Codebases:** `backend/` (Laravel 13.43.0), `frontend/` (React 19.3.1)  
**Audited Database:** `special_delicacies_db` (MySQL 8.4.11)

---

## 1. ARCHITECTURAL TOPOLOGY & CURRENT STRUCTURAL STATE

The Special Delicacies platform operates as a decoupled two-tier architecture:
1. **Frontend Tier (`frontend/`):** A client-side Single Page Application (SPA) built on React 19.3.1, TypeScript ~7.0.2, Vite 8.3.6, and Tailwind CSS 4.3.5. State management is organized around React Contexts (`AuthContext`, `ThemeContext`), React Hook Form with Zod schemas, and Axios HTTP clients communicating with the backend. Real-time notifications are handled via Laravel Echo and Pusher-JS over secure WebSockets.
2. **Backend Tier (`backend/`):** A RESTful API built on Laravel Framework 13.43.0 running PHP 8.4.26. The backend exposes 230 routes and relies on Laravel Sanctum for stateless bearer token authentication, Laravel Reverb on port 8082 for WebSocket broadcast events, and MySQL 8.4.11 for persistent relational storage.

```
+--------------------------------------------------------------------------------------------------+
|                                        FRONTEND SPA                                              |
|   +--------------------------+  +--------------------------+  +------------------------------+   |
|   |   Public Restaurant Web  |  | Customer Portal & Orgs   |  | Admin, Kitchen, Waiter, Del  |   |
|   +--------------------------+  +--------------------------+  +------------------------------+   |
|          | React 19 / TypeScript / Vite 8 / Tailwind CSS 4 / React Router v7 / Axios / Echo      |
+----------|----------------------------------------------------------------|----------------------+
           | HTTPS REST API (JSON)                                          | WSS (TLS Port 8082)
+----------v----------------------------------------------------------------v----------------------+
|                                        LARAVEL 13 BACKEND                                        |
|   +---------------------+  +------------------------+  +-------------------+  +---------------+  |
|   | Sanctum Dual Auth   |  | Central Order Engine   |  | Financial & Doc   |  | Reverb Server |  |
|   | (Users & Customers) |  | (Dine-In & Delivery)   |  | Engine (Invoices) |  | (WebSockets)  |  |
|   +---------------------+  +------------------------+  +-------------------+  +---------------+  |
|                                            | MySQL (InnoDB)                                      |
|                                            v                                                     |
|                               +--------------------------+                                       |
|                               |  special_delicacies_db   |                                       |
|                               |  (56 Tables / 122 FKs)   |                                       |
|                               +--------------------------+                                       |
+--------------------------------------------------------------------------------------------------+
```

---

## 2. PAYMENT & FINANCIAL ARCHITECTURE AUDIT

### 2.1 The Architectural Bifurcation: Orders vs. Commercial Documents
A fundamental finding of this audit is that **the application contains two separate, disconnected financial tracks**:
1. **The Fast E-Commerce Food Order Track:**
   - Entities: `orders`, `order_items`, `payment_transactions` (with `order_id`).
   - Characteristics: Simple flat pricing, no tax columns, no discount columns, single flat string `payment_status` (`pending`, `paid`, `failed`).
   - Financial limitation: Orders do **not** participate in the multi-allocation or credit ledger system. They cannot have partial payments, remaining balances, or multiple allocation lines recorded in `payment_allocations`.
2. **The Commercial Document & Corporate Accounting Track:**
   - Entities: `commercial_documents` (invoices, quotations), `commercial_document_lines`, `payment_allocations`, `payment_allocation_operations`, `customer_credit_ledger_entries`, `credit_notes`.
   - Characteristics: Formal B2B document lifecycle (`draft`, `issued`, `paid`, `void`), explicit subtotal, discount, tax, total in `decimal(14,2)`, append-only credit ledger, multi-invoice allocation operations.
   - Financial limitation: Food orders placed by customers through `/delivery` or `/table` do not generate commercial documents and cannot be paid using customer credit or allocations.

```
TRACK A: FAST FOOD ORDERING                    TRACK B: CORPORATE / COMMERCIAL ACCOUNTING
+------------------------+                     +------------------------+
|         orders         |                     |  commercial_documents |
| (subtotal, del_fee,    |                     | (quotes & invoices,    |
|  total: decimal(10,2)) |                     |  subtotal, tax, disc:  |
+-----------+------------+                     |  decimal(14,2))        |
            |                                  +-----------+------------+
            v                                              ^
+------------------------+                                 |
|  payment_transactions  |                                 |
| (order_id,             |                                 |
|  amount: decimal(12,2))|                                 |
+------------------------+                                 |
                                                           v
                                               +------------------------+
                                               |  payment_allocations   |
                                               | (invoice_balance_before|
                                               |  invoice_balance_after)|
                                               +------------------------+
```

### 2.2 Evaluation of 11 Target Financial Capabilities

| Financial Capability | Current Architecture Support | Verified Implementation Mechanism / Gap |
| :--- | :--- | :--- |
| **1. One payment to multiple obligations** | **Supported for Invoices; Unsupported for Orders** | `PaymentAllocationService.php:143` allows one `PaymentTransaction` to be allocated across multiple `commercial_documents` via `payment_allocations`. Food `orders` cannot be batched under a single payment allocation. |
| **2. Multiple payments to one obligation** | **Supported for Invoices; Limited for Orders** | Multiple `payment_allocations` can target the same invoice. For `orders`, multiple `payment_transactions` can point to `order_id`, but `orders` has no remaining balance tracking column. |
| **3. Partial payments** | **Supported for Invoices; Unsupported for Orders** | Invoices track `invoice_balance_before` and `invoice_balance_after`. Orders have no partial payment logic; `orders.payment_status` is an atomic enum (`pending`, `paid`, `failed`). |
| **4. Customer deposits** | **Partially Implemented (Routing Defect)** | `DepositService.php`, `StaffDepositRecord.php`, and `PaymentReceiptIntent.php` support online and cash deposits crediting the ledger, but routes are currently missing in `api.php`. |
| **5. Remaining balances** | **Supported for Invoices; Unsupported for Orders** | Tracked dynamically in `PaymentAllocationService` for invoices. Non-existent on `orders`. |
| **6. Refunds** | **Duplicated / Defective** | Two conflicting schemas (`refunds` vs `refund_requests`). `RefundService.php` connects to gateways, ledger, and allocations, but exists alongside an incompatible `refund_requests` table. |
| **7. Payment reversals** | **Supported for Allocations** | `PaymentAllocationReversal.php` and `CreditReversalRequest.php` support reversing invoice allocations and credit entries with snapshot audit trails. |
| **8. Reservation deposits** | **Unsupported (0%)** | Zero reservation models or table structures exist. |
| **9. Event deposits** | **Unsupported as distinct workflow** | Can only be handled manually as a generic customer credit deposit or advance invoice. |
| **10. Corporate credit arrangements** | **Partially Supported** | `organisations` exist, and `commercial_documents` can be billed to an organisation. However, automated credit limit checking is absent. |
| **11. School account billing** | **Unsupported as distinct workflow** | Requires manual creation of organisation invoices; no student, meal plan, or school billing logic exists. |

---

## 3. ORDER & FULFILMENT ARCHITECTURE AUDIT

### 3.1 Order Lifecycle & Workflow
The central order engine is implemented in `backend/app/Services/OrderService.php` and persisted in `orders` and `order_items`.
- **Order Types:** Exactly two types supported: `dine_in` and `delivery`. (No `takeaway` or `scheduled` types exist).
- **Status Lifecycle State Machine:**
  ```
  [pending] ---> [confirmed] ---> [preparing] ---> [ready] ---> [completed]
      |              |                                             ^
      |              |                  (Delivery only)            |
      |              +----------------> [out_for_delivery] --------+
      v
  [cancelled]
  ```
- **Line Item Pricing Integrity:** Client-submitted unit prices and line totals are strictly ignored. `OrderService::createOrder()` resolves active prices directly from `menu_items.price` in the database, recalculating subtotal and delivery fee.
- **Tax and Discount Handling:** **Missing.** The `orders` table has no columns for tax or discounts (unlike `commercial_documents` which contains `tax_amount` and `discount_amount`).
- **Kitchen Operational Workflow:** Staff with role `Kitchen Staff` or permission `orders.prepare` / `orders.ready` access `KitchenDashboard.tsx`. They can transition orders from `confirmed` to `preparing` and `ready`. Kitchen staff are strictly prevented by RBAC from cancelling or completing orders.
- **Waiter Workflow:** Staff with role `Waiter` access `WaiterDashboard.tsx`. They view active orders linked to `restaurant_table_id` and transition them through the lifecycle.
- **Delivery Workflow:** Delivery staff access `DeliveryDashboard.tsx`. Delivery orders require assignment (`delivery_staff_id`), transition to `out_for_delivery`, and payment confirmation for cash-on-delivery delivery fees.
- **Organisation Association:** **Missing.** The `orders` table contains `customer_id` but **no `organisation_id`**. Orders cannot currently be attributed to an organisation.

### 3.2 Reusability Assessment for Future Workflows
- **Can future business workflows reuse the existing order engine?**
  - **Yes, for direct meal preparation and kitchen dispatch.** The kitchen, waiter, and delivery state machine is well-tested and robust.
  - **No, for complex billing, scheduled generation, and event bookings without extension.** To support school meals, events, or corporate billing, the order engine must either:
    1. Gain an optional link to `commercial_documents` (so an invoice can spawn or settle fulfilled orders); or
    2. Add `organisation_id`, tax, and multi-payment allocation support directly to the `orders` schema.

---

## 4. SCHEDULED & RECURRING DELIVERY ARCHITECTURE

### 4.1 Current Repository Status: 0% Implemented
Inspection of `backend/database/migrations/`, `backend/app/Models/`, and `backend/routes/api.php` confirms that **no scheduled delivery or recurring order architecture exists**:
- No `delivery_schedules`, `recurring_orders`, or `schedules` tables exist.
- No recurrence generation console commands, queue jobs, or cron schedules are registered in `backend/routes/console.php`.

### 4.2 Architectural Risks & Idempotency Requirements for Phase 11
1. **Duplicate Generation Risk:** Without deterministic generation logic, running a scheduler job twice (or retrying a failed job) can generate duplicate orders and duplicate payment charges.
2. **Idempotency Strategy:** Future recurrence generation must utilize a deterministic compound unique constraint: `(schedule_id, delivery_date)`. Generation jobs must write to an occurrences ledger before creating the order record.
3. **Time Zone Handling:** ServBay and MySQL run in local server time, while payments and mobile clients operate in Ghana Standard Time (GMT / UTC+0). All recurrence rules must be evaluated against explicit date boundaries in GMT.
4. **Schedule Mutations:** Changes to an active delivery schedule (e.g. changing delivery zone or meal selection) must strictly affect future, ungenerated occurrences, leaving past generated orders and financial records immutable.

---

## 5. RESERVATION ARCHITECTURE AUDIT

### 5.1 Current Repository Status: 0% Implemented
- **Tables Present:** `restaurant_tables` (3 rows) and `table_qr_codes` (3 rows). These represent physical dining tables (Table 1, Table 2, Table 3) and static QR lookup tokens for dine-in ordering.
- **Tables Absent:** No `reservations`, `reservation_allocations`, `reservation_deposits`, or table availability tables exist.
- **APIs Absent:** No reservation booking endpoints exist.

### 5.2 Critical Concurrency & Double-Booking Risks Identified
1. **Concurrent Booking Collision:** If two customers attempt to reserve the same table for the same time window, standard non-locking `SELECT` followed by `INSERT` will result in race-condition double bookings.
2. **Mitigation Requirement:** When implemented in Phase 11, table availability checks must execute within a database transaction using explicit pessimistic row locking (`SELECT ... FOR UPDATE`) or range-based reservation exclusion constraints on `(table_id, reservation_window)`.
3. **Active Dine-In Order Conflict:** Currently, an existing dine-in order does not block a table from receiving additional orders. A table can have multiple active `pending` or `preparing` orders simultaneously. Reservation logic must integrate table occupancy status with active order status.

---

## 6. CUSTOMER & HYBRID ORGANISATION ARCHITECTURE

### 6.1 Entity Identification & Separation
The application strictly enforces a dual-user model:
- **Staff Accounts (`users` table):** Authenticated via Sanctum under the `web` / staff guard. Governed by RBAC roles (`Super Admin`, `Admin`, `Kitchen Staff`, `Waiter`, `Delivery Staff`, `Customer Support`).
- **Customer Accounts (`customers` table):** Authenticated via Sanctum under the `customer` guard. Stores customer credentials (`email`, `phone`, `password`, `is_active`, `archived_at`).
- **Data Isolation:** `EnsureStaffAccount` middleware strictly blocks customer tokens from accessing administrative or staff routes.

### 6.2 Organisation Structure & Permissions
- **Organisations (`organisations` table):** Represents corporate entities, schools, or groups. Owned by a customer (`owner_customer_id`).
- **Memberships (`organisation_memberships` table):** Links customers to organisations with roles (`owner`, `admin`, `member`, `billing`) and status (`active`, `pending`, `suspended`).
- **Granular Permissions (`organisation_membership_permissions` table):** Allows fine-grained capabilities within an organisation (e.g. `commercial_documents.view`, `invoices.accept`).
- **Architectural Boundary Limitation:** While `commercial_documents`, `payment_transactions`, and `customer_credit_ledger_entries` support `organisation_id`, **`orders` does not**. A customer cannot place a food delivery order on behalf of an organisation.

---

## 7. DIETARY & FOOD SAFETY DATA AUDIT

### 7.1 Current Status: High-Risk Unstructured Representation
- **`menu_items` Schema:** Contains only `name`, `slug`, `description`, `price`, `image_path`, `is_available`, `sort_order`. There are **zero** columns for allergens, dietary categories, vegetarian flags, spice ratings, or nutritional data.
- **`order_items` Schema:** Contains `special_instructions` as a nullable `TEXT` column.
- **Customer Profiles:** No customer allergy profiles or safety warnings exist in `customers`.

### 7.2 Safety-Critical Risk Analysis
> [!CAUTION]
> **Food Safety Risk:** Customer food allergies (e.g. peanut, shellfish, gluten) are currently entered as unstructured free text in the same field as culinary preferences (e.g. "extra napkins", "sauce on the side").
> - There is no kitchen warning badge or safety validation.
> - An unformatted allergy note can easily be overlooked by busy kitchen staff.
> - For school meal safety and corporate catering in Phase 11, safety-critical allergen data must be structured separately from subjective preparation preferences.

---

## 8. INTEGRATIONS AUDIT

| Integration Provider | Implementation File / Route | Status | Security & Verification Findings |
| :--- | :--- | :--- | :--- |
| **Paystack** | `PaymentController.php@webhook`, `GatewayPaymentService.php` | Implemented | HMAC SHA512 signature validation verified on raw payload. Verified in `PaystackWebhookSignatureTest.php`. |
| **Hubtel** | `PaymentController.php@providerWebhook`, `GatewayPaymentService.php` | Implemented | Hosted checkout redirect and callback verification. Idempotent payment processing. |
| **Kora** | `GatewayPaymentService.php`, `KoraGatewayTest.php` | Implemented (Service Level) | Documented JSON webhook signature validation with replay prevention. |
| **Laravel Reverb** | `routes/channels.php`, `AdminReverbPage.tsx`, TLS port 8082 | Implemented & Running | Channel authorization on `private-orders.{id}`, `private-chat.conversation.{id}`. Verified via `broadcasting/auth`. |
| **SMS Service** | `App\Services\UnavailableSmsOtpDelivery.php`, `SmsOtpDelivery.php` | Incomplete (Stub) | An interface exists, but default implementation throws `OtpDeliveryUnavailable`. Live gateway (e.g. Hubtel SMS / Twilio) is not yet wired. |
| **Email Service** | `backend/config/mail.php` | Configured | Configured to `MAIL_MAILER=log` in local development environment. |

---

## 9. UNIVERSAL DESIGN SYSTEM & FRONTEND ARCHITECTURE

### 9.1 Theme & Layout System
- **Design Tokens:** Defined centrally in `frontend/src/index.css` using CSS custom properties (`--color-bg-primary`, `--color-bg-secondary`, `--color-text-primary`, `--color-accent`, etc.).
- **Theme Modes:** `ThemeProvider.tsx` supports three distinct modes: `light`, `dark`, and `system` (evaluating `prefers-color-scheme`).
- **Responsive Breakpoints:** Fully responsive across Mobile (`<640px`), Tablet (`640px-1024px`), Laptop (`1024px-1280px`), and Desktop (`>1280px`).
- **Layout Architecture:** Clean separation between `PublicLayout.tsx` (header, navigation, footer, chat widget) and `AdminLayout.tsx` (collapsible sidebar, staff profile, permission-guarded nav items).

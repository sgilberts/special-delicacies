# PHASE 11A.1 — VERIFIED ARCHITECTURE REPORT
**Special Delicacies Restaurant Management System**  
**Audit Verification Agent:** Codex / Antigravity  
**Audit Date:** November 30, 2026  
**Repositories Audited:** `backend/` (Laravel 13.43.0), `frontend/` (React 19.3.1)  
**Database Audited:** `special_delicacies_db` (MySQL 8.4.11)

---

## 1. COMPONENT ARCHITECTURE & SYSTEM BOUNDARIES

The application maintains a strict separation between a standalone Laravel 13 API backend and a Vite-powered React 19 frontend Single Page Application (SPA).

```
+---------------------------------------------------------------------------------------------------+
|                                          FRONTEND SPA                                             |
|                                                                                                   |
|  +------------------------+  +------------------------+  +-------------------------------------+  |
|  | Public Restaurant Web  |  | Customer Portal & Orgs |  | Admin & Operational Staff Dashboards|  |
|  +------------------------+  +------------------------+  +-------------------------------------+  |
|  | - HomePage / About     |  | - Profile & Account    |  | - Central Admin Dashboard           |  |
|  | - Menu & Dishes        |  | - Order History        |  | - Menu & Price Management           |  |
|  | - Delivery Checkout    |  | - Organisations & Orgs |  | - Kitchen Dashboard                 |  |
|  | - Order Tracking       |  | - Quotes & Invoices    |  | - Waiter Dashboard                  |  |
|  | - Live Chat Widget     |  | - Customer Credit      |  | - Delivery Dashboard                |  |
|  | - Dine-In QR Landing   |  | - Deposits (Broken UI) |  | - Financial Reporting & Allocations |  |
|  +------------------------+  +------------------------+  +-------------------------------------+  |
|                                                                                                   |
|   Framework: React 19.3.1 / TypeScript ~7.0.2 / Vite 8.3.6 / Tailwind CSS 4.3.5 / Axios          |
|   Broadcasting Client: Laravel Echo 2.6.3 / Pusher-JS 8.6.0                                       |
+---------------------------------------------------------------------------------------------------+
                                            │                                      ▲
                                 HTTPS REST │                                      │ WSS (TLS Port 8082)
                                 JSON APIs  │                                      │ Echo Broadcasts
                                            ▼                                      │
+---------------------------------------------------------------------------------------------------+
|                                      LARAVEL 13 API BACKEND                                       |
|                                                                                                   |
|  +--------------------+  +--------------------+  +--------------------+  +---------------------+  |
|  | Authentication     |  | RBAC Authorization |  | Realtime Reverb    |  | Central Order       |  |
|  | & Token Guards     |  | Engine             |  | Broadcast Engine   |  | Engine              |  |
|  | (Staff & Customer) |  | (95 Permissions)   |  | (TLS Port 8082)    |  | (Orders & Items)    |  |
|  +--------------------+  +--------------------+  +--------------------+  +---------------------+  |
|                                                                                                   |
|  +--------------------------------------------+  +---------------------------------------------+  |
|  | Commercial Accounting & Documents          |  | Third-Party Integration Layer               |  |
|  | - Invoices & Quotations                    |  | - Paystack (Card, MoMo, Webhook HMAC)       |  |
|  | - Payment Allocations & Operations         |  | - Hubtel (Mobile Money, Card, Webhook HMAC) |  |
|  | - Append-Only Customer Credit Ledger       |  | - Kora (Service abstraction)                |  |
|  | - Event-Sourced Refund Requests            |  | - SMS OTP Delivery (Stubbed)                |  |
|  +--------------------------------------------+  +---------------------------------------------+  |
|                                                                                                   |
|  Database Layer: MySQL 8.4.11 (`special_delicacies_db`, InnoDB, 56 Tables, 122 Foreign Keys)      |
+---------------------------------------------------------------------------------------------------+
```

---

## 2. SHARED SERVICES & DOMAIN RESPONSIBILITIES

### 2.1 Central Order Engine (`App\Services\OrderService.php`)
- **Owned Entities:** `orders`, `order_items`, `order_status_histories`.
- **Core Functionality:** Validates items against active menu prices, enforces server-calculated totals, handles stock availability checks, and controls the state machine:
  `pending` -> `confirmed` -> `preparing` -> `ready` -> `out_for_delivery` -> `completed` / `cancelled`.
- **Broadcast Integration:** Automatically dispatches domain events (`OrderPlaced`, `OrderConfirmed`, `OrderPreparing`, `OrderReady`, `OrderDelivered`, `OrderCancelled`) over private Reverb channels.

### 2.2 Commercial Document Engine (`App\Services\CommercialDocumentService.php`)
- **Owned Entities:** `commercial_documents`, `commercial_document_lines`, `commercial_document_histories`.
- **Core Functionality:** Handles B2B and catering formal commercial agreements (quotes and invoices). Supports formal document lifecycle (`draft`, `issued`, `accepted`, `declined`, `cancelled`, `voided`), tax/discount calculation, and version histories.

### 2.3 Payment Allocation Engine (`App\Services\PaymentAllocationService.php`)
- **Owned Entities:** `payment_allocations`, `payment_allocation_operations`, `payment_allocation_reversals`.
- **Core Functionality:** Maps verified incoming `PaymentTransaction` records (where `payment_purpose = 'invoice'`) to outstanding invoices. Enforces point-in-time balance tracking (`invoice_balance_before`, `invoice_balance_after`) and allocation reversals.

### 2.4 Customer Credit & Ledger Service (`App\Services\CustomerCreditService.php`)
- **Owned Entities:** `customer_credit_ledger_entries`.
- **Core Functionality:** Enforces an append-only ledger for customer and organisation credits. Updates credit balances atomically, snapshots user/admin actor details, and prevents model mutation/deletion.

### 2.5 Refund Processing Engine (`App\Services\RefundService.php`)
- **Owned Entities:** `refund_requests`, `refund_events`.
- **Core Functionality:** Event-sourced refund state machine (`requested` -> `approved` -> `submitting` -> `submitted` -> `confirmed` / `failed` / `rejected`). Integrates with `RefundGatewayService` for external provider settlement.

---

## 3. IDENTIFIED ARCHITECTURAL DUPLICATIONS & GAPS

### 3.1 Financial Bifurcation (Orders vs Commercial Documents)
The system maintains two disconnected financial pipelines:
- **Order Pipeline:** Fast-food ordering with atomic payment status (`pending`, `paid`, `failed`). Does not participate in multi-payment allocations, partial payments, remaining balance tracking, tax lines, or credit ledger settlement.
- **Commercial Document Pipeline:** Formal invoicing with multi-payment allocations, credit ledger settlement, and tax lines. Cannot be initiated from the online food checkout.

### 3.2 Competing Refund Schemas
- **Active Workflow:** `RefundRequest` + `RefundEvent` (`refund_requests` table, Batch 29). Used by `RefundController` and the frontend UI.
- **Orphaned Schema:** `Refund` (`refunds` table, Batch 28). Created in Stage 4C but superseded by Batch 29. Retained only in a fallback query in `RefundGatewayService.php`.

### 3.3 Duplicate Order Controllers
- `OrderController.php` exposes `/api/v1/orders` (used by customers, kitchen, waiters).
- `AdminOrderController.php` exposes `/api/v1/admin/orders` (used by admins).
- Status update validations and queries are duplicated across both controllers rather than consolidated into a single administrative operational service.

### 3.4 Missing Relationship: Orders to Organisations
- `orders` contains `customer_id` but no `organisation_id`.
- Corporate employees cannot place catering or lunch orders directly billed to their organisation account.

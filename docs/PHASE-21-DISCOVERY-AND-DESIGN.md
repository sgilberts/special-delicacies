# Phase 21 — Discovery and Design: Inventory, Procurement and Supplier Management

**Phase:** 21 (P21.0 — repository discovery and architectural design)
**Status:** P21.0 complete. **No code, migration, route, permission or database change has been made.**
Implementation is gated on owner approval of the open decisions in `PHASE-21-OWNER-DECISIONS.md`.
**Register date:** 2026-12-01
**Companion documents:**
- `PHASE-21-OWNER-DECISIONS.md` — the 25 decisions that gate implementation.
- `PHASE-21-IMPLEMENTATION-PLAN.md` — work packages, migrations, tests, exit criteria.
- `PHASE-21-DEPENDENCY-REGISTER.md` — internal, external and decision dependencies.

> This document records what the application **already contains**, verified by reading the code and the
> repository history, and what Phase 21 **proposes** to add. It deliberately contains no approved unit
> catalogue, stock location list, valuation method, approval threshold, payment term or expiry policy:
> those are owner decisions and are listed in the companion register, never invented here.

---

## 0. Baseline verification

### 0.1 Repository state (verified on this branch)

| Item | Verified value |
|---|---|
| Working branch | `phase-21-inventory-procurement` (dedicated Phase 21 branch) |
| Base branch | `complete-crm-integration` (verified integration baseline; **contains Phase 20**) |
| HEAD commit | `9068a03cd01f1e81a553710da9365cc11e11c7c0` — "Complete Phase 20 implementation and documentation" |
| HEAD date | 2026-12-01 09:18:01 +0000 |
| Working tree | clean (`git status --porcelain` returned 0 entries) |
| Local `main` | `95d6517` — **does not contain Phase 20** (`git merge-base --is-ancestor` returned NO) |

**Consequence:** Phase 21 must be developed from `complete-crm-integration`, not from the local `main`. The
local `main` ref is stale relative to the accepted work; using it would silently discard Phases 18–20.

### 0.2 Recent merges on the baseline

| Commit | Meaning |
|---|---|
| `4cd112f` | Merge of PR #34 (`crm-loyalty-marketing`) — Phase 20 backend and frontend |
| `62516b4` | Phase 20 CRM, loyalty, voucher and marketing foundation |
| `358aa13` | Phase 20 discovery and design documentation |
| `2c7a132` | Merge of PR #33 — Phase 19 management reporting |
| `1936750` | Merge of PR #32 — Phase 18 tracking and notifications |

### 0.3 Phase 20 acceptance status

Phase 20 is **present and accepted**. Verified artefacts in the tree:

- Migrations `2026_12_02_000001` … `2026_12_02_000005` (CRM, loyalty, vouchers, marketing, permissions).
- Models `CustomerCategory`, `CustomerCategoryAssignment`, `CustomerFeedback`, `CustomerNote`,
  `LoyaltyAccount`, `LoyaltyLedgerEntry`, `LoyaltyProgrammeSetting`, `LoyaltyRedemption`, `LoyaltyReward`,
  `Voucher`, `VoucherIssuance`, `VoucherRedemption`, `MarketingCampaign`, `MarketingCampaignRecipient`,
  `MarketingConsentEvent`.
- Services `App\Services\Crm\*`, `App\Services\Loyalty\*`, `App\Services\Marketing\*`.
- Admin controllers `CrmCustomerController`, `CustomerFeedbackController`, `AdminLoyaltyController`,
  `AdminLoyaltyRewardController`, `VoucherController`, `MarketingController`.
- Customer endpoints `CustomerLoyaltyController`, `CustomerFeedbackController`, `CustomerMarketingConsentController`.
- Frontend routes `/admin/crm`, `/admin/customer-feedback`, `/admin/loyalty`, `/admin/vouchers`,
  `/admin/marketing`, plus customer account links.
- Suites under `tests/Feature/Crm`, `tests/Feature/Loyalty`, `tests/Feature/Marketing`.
- Documentation `PHASE-20-*.md`.

Phase 21 must not modify Phase 20 behaviour. It will reuse Phase 20 only as a consumer of customer
notifications if stock alerts are approved (decision R1), and it must not touch the loyalty ledger,
voucher redemption or campaign controls.

---

## 1. Existing architecture findings

### 1.1 Stack and runtime

| Layer | Verified implementation |
|---|---|
| Backend | Laravel (PHP), `backend/`, Sanctum token/session auth |
| Frontend | React 19 + TypeScript + Vite + Tailwind CSS, `frontend/` |
| Database | MySQL 8.4 in the compose stack (`mysql:8.4`); SQLite in-memory for the default test suite |
| Real-time | Laravel Reverb / Echo, private channels in `routes/channels.php` |
| Currency | GHS, money stored as `decimal(…,2)` across orders, documents and payments |
| Scale of codebase | 82 migrations, 95 models, 77 controllers, 84 service files, 97 feature test files, 1 unit test file |

### 1.2 Menu and product architecture

- `MenuCategory` → `MenuItem` (`name`, `slug`, `description`, `price`, `image_path`, `is_available`,
  `sort_order`). `MenuItem` has **no quantity, stock, cost or supplier concept**.
- Menu availability is a manual boolean. Nothing in the current code derives availability from stock.
- **Implication:** a stock item is a new entity. It may optionally reference a `menu_item_id`, but a menu
  item is not a stock item and must not be converted into one. Phase 21 keeps the distinction explicit
  (decision S2 covers categories; the menu link is optional and read-only).

### 1.3 Order and production architecture

- `Order`: `order_number`, `idempotency_key`, `order_type`, customer/organisation links, optional links to
  `commercial_document_id`, `catering_request_id`, `corporate_meal_order_id`, `school_meal_order_id`,
  `status`, `subtotal`, `delivery_fee`, `total`, `grand_total`, `payment_method`, `payment_status`, staff
  assignments. `OrderItem`: `menu_item_id`, `item_name`, `unit_price`, `quantity`, `line_total`.
- `OrderStatusHistory` records status transitions.
- Phase 17 production: `ProductionJob` with `source_type` in `order|catering|corporate|school`,
  `source_order_id`, `occurrence_key`, `status`, `dispatch_status`, stage timestamps and an immutable
  `snapshot`. `ProductionJobItem` copies `item_name` and integer `quantity` at generation time and
  deliberately carries **no price** ("production quantities are operational, never financial").
  `ProductionJobEvent`, `ProductionJobDietaryWarning`, `ProductionPackageCheck` complete the model.
- **Implication:** Phase 21's demand connection reads confirmed orders and production jobs. It does not
  write to them, and it does not introduce recipes. Production quantities are integers of menu portions,
  not ingredient quantities — the bridge to ingredient demand belongs to Phase 22.

### 1.4 Financial architecture (Stage 4A–4D)

| Concern | Existing implementation |
|---|---|
| Commercial documents | `CommercialDocument` (`quotation`, `invoice`, `credit_note`), lines, history, payment schedules — **receivables**, customer-facing |
| Payments | `PaymentTransaction`, `PaymentReceiptIntent`, `GatewayPaymentService` |
| Allocation | `PaymentAllocation`, `PaymentAllocationOperation`, `PaymentAllocationReversal` |
| Credit | `CustomerCreditLedgerEntry`, `CustomerCreditService`, `CustomerCreditReversalService` |
| Refunds | `RefundRequest`, `RefundEvent`, `CreditNoteService` |
| Deposits | `StaffDepositRecord`, `DepositService`, `DepositReceiptService` |
| Reporting | Phase 19/4D report services under `App\Services\Reporting\` |

Every one of these is a **receivable from a customer** or a customer-credit movement. There is **no
accounts-payable, supplier invoice, supplier payment or stock valuation** anywhere in the codebase.

**Implication:** Phase 21 must not reuse `CommercialDocument` for supplier invoices. Mixing payables into
the customer invoice table would corrupt receivables reporting and payment allocation. Supplier invoices get
their own table (proposed `supplier_invoices`) that is explicitly a **payables record**, and Phase 21 records
them only — no supplier payment, no ledger, no "paid" status without a verified payment record (decision P7;
Phase 25 owns supplier payments).

### 1.5 RBAC and permissions

- Tables `permissions`, `roles`, `permission_role`, `role_user`; models `Permission`, `Role`; the user
  resolves permissions through roles.
- `EnsureUserHasPermission` middleware; **305** `permission:` occurrences in `routes/api.php`.
- **Super-admin is intrinsic**: `User::hasPermission()` and `hasAnyPermission()` return `true` for
  `super-admin` without consulting the pivot.
- **Critical semantic:** the middleware uses `hasAnyPermission()` — `permission:a,b` is **OR**, not AND.
  Separation of duties therefore requires distinct routes, never a comma list that implies both.
- Permission migrations follow one convention: `updateOrCreate` by slug, then `syncWithoutDetaching` to
  `super-admin` only; `down()` detaches then deletes. Phase 20 is the reference implementation.

### 1.6 Audit logging

- `AuditService::log(actor, action, description, entity, oldValues, newValues, request)` writes to
  `admin_audit_logs` with actor id, entity type/id, sanitized before/after arrays, IP and user agent.
- Sensitive keys (password, token, secret, api_key, …) are scrubbed recursively.
- `AdminAuditLogController` exposes the trail at `/admin/audit-logs` under a permission.

**Implication:** stock adjustments, approvals, stock-count approvals, supplier deactivation and invoice
verification must call `AuditService`. The append-only stock movement table is the *operational* trail; the
audit log is the *administrative* trail. Both are required; neither replaces the other.

### 1.7 Real-time

Private channels already authorised in `routes/channels.php`: `orders.waiter`, `orders.kitchen`,
`orders.{orderId}`, `orders.delivery`, `production.kitchen`, `production.packaging`, `production.dispatch`,
`production.job.{jobId}`, `financials`, `chat.*`, `reverb.monitor`. Broadcast routes are registered under
`api/v1` with `auth:sanctum`. Channel authorisation is a closure that checks the same permission service the
routes use (`ProductionChannelAccess` is the precedent).

**Implication:** new inventory channels must be private, permission-checked and published **after commit**
(`afterCommit()`), never before the transaction commits.

### 1.8 Frontend navigation and design system

- `AdminLayout` builds `sections` conditionally from `userPermissions`; Phase 20 added a
  "Customer Management" section.
- `App.tsx` registers lazy pages with `<ProtectedRoute requiredPermissions={[…]}>`.
- Tailwind with Light / Dark / System themes; shared admin table, dialog, empty-state and loading patterns.
- **Implication:** Phase 21 adds one "Inventory & Procurement" section and lazy routes, following the exact
  Phase 20 pattern. No second design system.

### 1.9 Test infrastructure

- `phpunit.xml`: SQLite `:memory:`, `BROADCAST_CONNECTION=null`, sync queue, array cache — fast default suite.
- `phpunit.mysql.xml`: the same suites against a **disposable** MySQL 8.4 schema (used for Phase 20
  verification: 107 tests, 452 assertions).
- 97 feature test files, including `MigrationRollbackVerificationTest`, `ForeignKeyRestrictionTest`,
  `ProductionBroadcastAndAuthorizationTest`, and the Phase 20 suites.
- Known pre-existing issue: an unauthenticated request to a guarded route **without** `Accept: application/json`
  can return 500 instead of 401. New tests must send the JSON `Accept` header and assert 401 explicitly.

### 1.10 Existing stock, supplier or purchasing functionality — **none**

Verified by exhaustive search of migrations, models, permissions and routes:

| Check | Result |
|---|---|
| Migrations matching `stock|supplier|purchase|inventor|goods` | **NONE** |
| Models matching the same | **NONE** |
| Permission slugs matching the same | **NONE** |
| Routes in `routes/api.php` matching the same | **NONE** |

The only textual occurrences of "supplier"/"ingredient" in the tree are marketing copy (About/Home pages)
and dietary/ingredient prose. There is **no partial module to extend and no legacy table to migrate**.

**Consequence:** Phase 21 starts from a clean foundation. There is no competing stock ledger, which makes
the "one stock foundation" principle achievable without reconciliation work.

---

## 2. Recovery and safety status — **honest assessment**

### 2.1 What the documentation says

`docs/Special_Delicacies_Master_Expansion_Roadmap.md` §3.2 states that the Phase 11A assessment identified
gaps in verified source and data protection, **including no verified backup and restore procedure in the
inspected environment at that time**, and that establishing a recoverable baseline is a programme-wide
safety gate.

`docs/PHASE-11A-ARCHITECTURE-AUDIT-FINAL-CONTINUATION-REPORT.md` records the same prerequisite as an
**exit criterion**, not as completed work.

### 2.2 What was verified in this repository

| Recovery element | Status | Evidence |
|---|---|---|
| Source backup / change review | **Partial** — Git history exists on GitHub, but no approved backup/change-review runbook is recorded | Branch history present; no runbook document found |
| Database backup | **NOT ESTABLISHED** | No backup script, cron, dump configuration or backup record anywhere in the repository |
| Uploaded media backup | **NOT ESTABLISHED** | No storage backup configuration found |
| Recovery-critical configuration (e.g. `APP_KEY`) | **NOT DOCUMENTED as protected** | No secret-handling runbook found |
| Tested restoration in isolation | **NOT EVIDENCED** | No restoration test record found |
| Recovery test scope/result record | **NOT EVIDENCED** | None found |

### 2.3 Conclusion

**Recovery readiness is NOT established, and this document does not claim it is.** The absence of a verified
database backup and a tested restore is a **programme blocker for P21.1 (the first migration)**, not for
P21.0 (this read-only design). The owner must either (a) confirm a verified, tested backup/restore of
`special_delicacies_db`, uploaded media and `APP_KEY`, or (b) explicitly accept the risk in writing before
Phase 21 migrations are applied to any shared environment.

### 2.4 Database safety rules for Phase 21

- `special_delicacies_db` is protected. It is never reset, truncated, reseeded, migrated experimentally or
  used for disposable tests.
- Every Phase 21 test run uses SQLite `:memory:` or a **newly created, disposable** MySQL schema
  (e.g. `special_delicacies_p21_test_<timestamp>`), created and dropped within the same run.
- Before any database-changing command, verify connection, database name, host and engine, and abort if the
  identity is not positively disposable.
- No credentials are invented. The compose stack's local credentials are development-only and are not
  treated as production secrets.

---

## 3. Inventory design

### 3.1 Principles (binding)

1. **One stock foundation.** One `stock_movements` ledger for every location, category and product type.
   No kitchen/bar/store/procurement sub-ledgers.
2. **Every quantity change is a movement.** No endpoint may write a stock balance directly.
3. **Append-only.** Movements are inserted, never updated or deleted; corrections are new movements.
4. **Location-explicit.** Balances are per item **and** location; the UI never shows a combined figure that
   hides where stock physically is.
5. **No invented policy.** Units, thresholds, valuation, approval and issuing policy are owner decisions.
6. **No premature deduction.** Quotations and unconfirmed requests never move stock.

### 3.2 Proposed data model

All tables are new and additive. Column types follow existing conventions (money `decimal(15,2)`, quantities
`decimal(15,4)`, timestamps, soft state via status columns rather than hard deletes).

#### Units and conversions

| Table | Purpose | Key columns |
|---|---|---|
| `stock_units` | Owner-approved unit catalogue | `code`, `name`, `kind` (`mass|volume|count|packaging`), `is_base`, `precision`, `is_active` |
| `stock_unit_conversions` | Approved conversion rules | `from_unit_id`, `to_unit_id`, `factor` (decimal 18,8), `stock_item_id` nullable, `is_active` |

A **global** conversion (kg↔g, L↔ml) is item-independent. A **cross-dimension** conversion (kg↔L) requires an
item-specific approved factor; the system refuses a conversion when no rule exists (decision S4).

#### Locations and items

| Table | Purpose | Key columns |
|---|---|---|
| `stock_locations` | Physical/operational stock locations | `code`, `name`, `type`, `is_active`, `sort_order` |
| `stock_categories` | Owner-approved stock categories | `name`, `slug`, `requires_batch`, `requires_expiry`, `is_active` |
| `stock_items` | Stockable records | `reference` (unique), `name`, `description`, `stock_category_id`, `sku`, `barcode`, `base_unit_id`, `purchase_unit_id`, `minimum_stock`, `reorder_threshold`, `track_batches`, `track_expiry`, `preferred_supplier_id`, `menu_item_id` (nullable, informational), `is_active` |

`stock_items.menu_item_id` is nullable and never drives menu availability. No existing menu row is modified.

#### Batches, movements and balances

| Table | Purpose | Key columns |
|---|---|---|
| `stock_batches` | Batch/lot traceability | `stock_item_id`, `batch_reference`, `supplier_id`, `goods_receipt_id`, `received_quantity`, `remaining_quantity`, `unit_id`, `manufactured_on`, `expires_on`, `stock_location_id`, `inspection_status`, `condition`, `status` |
| `stock_movements` | **Append-only ledger** | `stock_item_id`, `stock_location_id`, `stock_batch_id` nullable, `movement_type`, `quantity_delta`, `unit_id`, `unit_cost` nullable, `source_type`, `source_id`, `reason_code`, `reason_note`, `actor_id`, `occurred_at`, `approved_by`, `approved_at`, `idempotency_key` unique, `metadata` json |
| `stock_balances` | Derived per item+location balance | `stock_item_id`, `stock_location_id`, `quantity`, `updated_at`; unique pair |

`movement_type` (proposed): `opening`, `receipt`, `transfer_in`, `transfer_out`, `issue`, `consumption`,
`return`, `wastage`, `spoilage`, `expiry_writeoff`, `adjustment`, `count_correction`, `reversal`.

`stock_balances` is a **cache**, rebuildable from `stock_movements`; every write happens inside the same
transaction as the movement and is locked (`SELECT … FOR UPDATE`) to prevent lost updates.

#### Counts

| Table | Purpose | Key columns |
|---|---|---|
| `stock_counts` | Count session | `reference`, `status` (`draft|counting|submitted|approved|rejected`), `scope` json (location ids), `started_at`, `started_by`, `submitted_at`, `approved_at`, `approved_by`, `notes` |
| `stock_count_lines` | One line per item/location/batch | `stock_count_id`, `stock_item_id`, `stock_location_id`, `stock_batch_id`, `system_quantity`, `counted_quantity`, `variance`, `unit_id`, `reason`, `explanation`, `is_stale` |

#### Settings

Phase 21 reuses the existing `restaurant_settings` key/value/group store with a new `group = 'inventory'`
rather than introducing a second configuration table. Policy keys are written only for owner-approved values.

### 3.3 Stock movement lifecycle

```
                       ┌──────────────── opening balance (authorised) ───────────────┐
                       │                                                             │
purchase order ──► goods receipt ──► receipt movement (+qty, batch) ──► balance     │
                       │                                                             │
supplier return ◄──────┘  → return movement (−qty)                                  │
                                                                                     ▼
transfer: transfer_out (−) at source + transfer_in (+) at destination (one transaction)
issue to production ──► issue movement (−qty)          [only at the approved trigger — S8]
wastage / spoilage ──► wastage|spoilage movement (−qty, reason, actor, optional approval)
stock count approval ──► count_correction movement (±variance)
manual adjustment ──► adjustment movement (±qty, reason, approval per S12)
```

Rules:
- Every movement stores actor, timestamp, reason and source reference.
- `idempotency_key` is unique per logical operation, so a retried request cannot double-post.
- A movement that would take a balance below zero is rejected unless negative stock is explicitly approved
  (decision S6).
- Transfers are two movements in one transaction; a partial failure rolls both back.

### 3.4 Batches and expiry

- Batch tracking and expiry tracking are **per stock category** (decision S10), not global.
- A batch records supplier, goods receipt, received/remaining quantity, manufacture and expiry dates,
  location, inspection status and condition.
- Expiry monitoring is a read model (near-expiry and expired lists) plus optional alerts (decision R1).
- Expired stock is **never consumed silently**: issuing or consuming an expired batch requires an explicit
  override permission and reason, or is blocked, per decision S10.
- Issuing policy (FIFO vs FEFO) is decision S9; the ledger supports both because batches carry receipt and
  expiry dates. **No default policy is applied until approved** — batch selection is explicit in the API.

### 3.5 Wastage, spoilage and adjustments

Each record captures item, location, batch (where applicable), quantity, unit, adjustment type, reason,
actor, timestamp, note/evidence reference and approval information where required. Wastage and spoilage are
distinct movement types so reporting can separate them from count corrections and manual adjustments.

Approval requirements are decisions S12 (adjustments) and S13 (wastage/spoilage). Until approved, the
proposed default is: record the movement and flag it for review, but do not require a second approver.

### 3.6 Stock counts and reconciliation (concurrency-safe)

Proposed workflow:

1. Create a session, choose locations, freeze the scope.
2. System snapshots `system_quantity` per line at session start.
3. Staff record counted quantities (draft is editable).
4. Submit: variances are computed and explained.
5. Review; approve or reject (decision S14).
6. On approval, generate `count_correction` movements **only for lines whose item/location had no movement
   after the session started**. A line that received a movement in the meantime is marked `is_stale` and must
   be re-counted instead of overwriting newer activity.
7. Preserve the session and lines permanently as reconciliation history.

Concurrency controls: database transaction, `SELECT … FOR UPDATE` on `stock_balances`, a per-session
`started_at` watermark compared against `stock_movements.occurred_at`, and unique idempotency keys on the
generated corrections.

### 3.7 Thresholds and alerts

- `minimum_stock` and `reorder_threshold` are per item (and optionally per location, per decision S11).
- Status is computed: out of stock (≤0), low (≤ minimum), reorder (≤ reorder threshold), healthy.
- Alerts are **advisory**. Reaching a threshold never creates or submits a purchase order; automatic
  purchasing would require a separate approved policy and is explicitly out of Phase 21 scope.

---

## 4. Supplier management design

### 4.1 Supplier profile

`suppliers`: `reference` (unique), `name`, `registration_number`, `contact_name`, `email`, `phone`,
`address`, `notes`, `is_preferred`, `is_active`, `created_by`, timestamps. Supplied categories are a pivot
`supplier_stock_categories`. Supporting documents are an optional `supplier_documents` table (storage decision
required; no upload path is created in P21.0).

### 4.2 Duplicate prevention

Proposed: unique normalised name per active supplier, plus a warning (not a hard block) when a new supplier's
name or phone matches an inactive one, so staff can reactivate instead of duplicating. Exact rule is part of
decision P9's supporting policy and will be confirmed during P21.6.

### 4.3 Deactivation, never deletion

A supplier with any purchase order, goods receipt or invoice **cannot be deleted**. Deactivation sets
`is_active = false`, preserves all history, blocks new requisitions/POs pointing at it, and is audited.

### 4.4 Performance history

Derived from real records only: purchase orders, goods receipts, accepted/rejected quantities, delivery
dates versus expected dates, recorded returns and supplier notes. **No score, rating or formula is
implemented until the owner approves measurable criteria (decision P9).** Until then the screen shows raw
counts and lists, never a fabricated number.

---

## 5. Procurement lifecycle

```
requisition (draft) ──► submitted ──► approved ──► converted to purchase order
        │                    │
        └──► rejected ◄──────┘

purchase order (draft) ──► approved ──► sent ──► partially received ──► fully received ──► closed
                                                    │
goods receipt (against PO lines) ───────────────────┘  → stock movements for accepted qty only
                                                    │
supplier invoice (recorded, matched) ───────────────┘  → payables record, NOT a payment
```

Distinctions enforced in code and schema:

| Record | Is not | Enforcement |
|---|---|---|
| Purchase requisition | a purchase order | separate table; conversion is an explicit approved action |
| Purchase order | a goods receipt | receipt references PO lines; PO never creates stock |
| Goods receipt | a supplier invoice | invoice references PO and/or receipts; receipt never creates a payable |
| Supplier invoice | a payment | `amount_paid` only from verified payment records; Phase 21 has none |
| Payment | a stock movement | no stock effect from any financial record |

### 5.1 Requisition

`purchase_requisitions` + lines: requesting location, items, quantities, units, reason, required-by date,
preferred supplier, notes, requester, status, approver, approval timestamp, rejection reason. Lifecycle:
`draft → submitted → approved|rejected → converted|cancelled`. Approval workflow is decision P1.

### 5.2 Purchase order

`purchase_orders` + lines + events: PO number, supplier, location, items, quantities, units, **approved unit
prices frozen on the line**, currency (GHS), expected delivery date, terms (decision P8), notes, created by,
approved by, approval history. A price change in the supplier record never rewrites an existing PO line.
Modification after approval is decision P3 (proposed default: no edit; cancel and re-issue).

### 5.3 Goods received

`goods_receipts` + lines: PO, supplier, receipt reference, date/time, ordered/received/accepted/rejected/
damaged quantities, batch reference, expiry, receiving staff, evidence reference, notes. Partial deliveries
are supported (decision P4). Over-receipt is rejected unless an approved exception exists (decision P5).
**Stock movements are created only for accepted quantities**, inside the same transaction as the receipt.

### 5.4 Supplier invoices

`supplier_invoices`: supplier invoice number, supplier, PO, linked receipts, invoice date, due date, currency,
subtotal, tax/charges, total, amount paid (default 0), outstanding balance (derived), verification status,
verified by/at. Uniqueness on `(supplier_id, supplier_invoice_number)` prevents duplicates (decision P7).
No payment, allocation or ledger entry is created in Phase 21.

---

## 6. Demand integration

### 6.1 Sources

- **Confirmed orders** — `orders` in a confirmed/paid state, as defined by the existing order lifecycle.
- **Approved production schedules** — `ProductionJob` rows generated from confirmed sources.
- **Explicitly excluded:** quotations (`CommercialDocument` type `quotation`), unconfirmed catering requests,
  draft corporate/school orders and any request that has not been confirmed.

### 6.2 Distinct concepts (design only in Phase 21)

| Concept | Meaning | Phase 21 implementation |
|---|---|---|
| Estimated demand | Requirement implied by confirmed demand, once recipes exist | Read-only planning view; **no ingredient quantities without recipes (Phase 22)** |
| Reserved stock | Stock earmarked but not moved | Only if decision S7 approves; table `stock_reservations` |
| Issued stock | Physically moved to production | `issue` movement at the approved trigger (decision S8) |
| Actual consumption | What production actually used | Recorded at the approved consumption event (decision S8) |
| Returned unused stock | Issued stock coming back | `return` movement |

### 6.3 What Phase 21 will and will not do

- It **will** expose confirmed demand (order counts, portion counts by date, production job load) next to
  stock availability, so management can compare demand with stock.
- It **will not** compute ingredient requirements: that needs recipes and yields (Phase 22).
- It **will not** deduct stock for a quotation, an unconfirmed request or merely because an order was placed,
  unless the owner defines that as the consumption event (decision S8).
- No consumption event is invented.

---

## 7. Financial integration

- Supplier invoices are **payables**, kept in `supplier_invoices`, never in `commercial_documents`.
- No supplier payment, allocation, credit ledger or accounting entry is created in Phase 21.
- `amount_paid` stays at zero unless a verified payment record exists; Phase 25 (advanced financial
  management) owns supplier payments and accounts payable. Phase 21 documents that dependency explicitly.
- Stock valuation (decision S5) is a reporting concern; it does not create journal entries.
- Currency is GHS and matches existing money columns. No tax policy is invented (decision P7 covers tax
  treatment on invoices).

---

## 8. Permission model

New slugs follow the existing `group.action` convention and are granted to `super-admin` only in their
migration, exactly like Phase 20. Ordinary staff receive nothing automatically.

| Group | Proposed slugs |
|---|---|
| Inventory | `inventory.view`, `inventory.manage_items`, `inventory.manage_locations`, `inventory.view_movements`, `inventory.adjust`, `inventory.count`, `inventory.approve_count`, `inventory.manage_batches`, `inventory.reconcile` |
| Procurement | `procurement.view_requisitions`, `procurement.create_requisitions`, `procurement.approve_requisitions`, `procurement.view_orders`, `procurement.create_orders`, `procurement.approve_orders`, `procurement.receive_goods`, `procurement.verify_goods_receipt`, `procurement.view_supplier_invoices`, `procurement.manage_supplier_invoices` |
| Suppliers | `suppliers.view`, `suppliers.create`, `suppliers.update`, `suppliers.deactivate`, `suppliers.view_performance` |

Separation of duties: creating a requisition ≠ approving it; creating a PO ≠ approving it; receiving goods ≠
verifying the receipt; viewing a supplier ≠ approving a purchase; viewing stock ≠ adjusting it. Because the
middleware is OR-based, each capability gets its own route.

---

## 9. Migration strategy

- Additive only, dated `2026_12_03_*` onward, one migration per domain area, each with a working `down()`.
- No change to any existing table is required. Optional nullable foreign keys only.
- No data backfill, no destructive DDL, no enum alteration on existing tables.
- Foreign keys to `users` (actor/approver) and `menu_items` (informational link); `restrictOnDelete` for
  suppliers with history.
- Cross-engine compatibility: SQLite for the fast suite, MySQL 8.4 for locking/concurrency verification
  through `phpunit.mysql.xml` against a disposable schema.
- Rollback verified by a `MigrationRollbackVerificationTest` addition, following the existing precedent.

---

## 10. Testing strategy

| Area | Required coverage |
|---|---|
| Units | Catalogue validation; incompatible conversion refused; precision on fractional quantities |
| Stock | Item creation; per-location balance; movement idempotency (duplicate prevented); transfer atomicity; negative-stock guard; threshold status |
| Batches | Batch receipt; remaining quantity; expiry list; expired-stock issue refused/flagged |
| Adjustments | Wastage vs spoilage vs correction separation; actor/reason required; approval path per decision |
| Counts | Variance computation; stale-line protection after a later movement; approval generates corrections only once |
| Suppliers | Create/update; duplicate prevention; deactivation preserves history; delete refused with dependents |
| Procurement | Requisition lifecycle; approval permission; PO snapshot immutability; partial receipt; over-receipt rejection; damaged/missing recording; duplicate invoice refusal |
| Demand | Confirmed order and approved production included; quotation and unconfirmed request excluded; no premature deduction |
| Security | Unauthenticated 401 (with JSON `Accept`); unauthorized 403; adjustment/approval enforcement; supplier scope; invoice data protected; audit trail protected |
| Regression | Orders, production, delivery, payments, allocations, credit, refunds, reporting, Phase 20 CRM/loyalty, notifications, RBAC |
| Concurrency | Two simultaneous receipts and a count approval against the same balance on **MySQL**, not SQLite |

---

## 11. Risks

| # | Risk | Impact | Mitigation |
|---|---|---|---|
| R1 | No verified backup/restore | Data loss during schema work | Owner gate before P21.1; disposable DBs only |
| R2 | 25 open business decisions | Wrong policy baked into code | Implement neutral foundation first; gate policy features |
| R3 | Unit conversion ambiguity (kg↔L) | Wrong quantities | Refuse conversion without an approved rule |
| R4 | Concurrency on balances | Lost updates, wrong stock | Row locks, transactions, idempotency keys, MySQL tests |
| R5 | Duplicate financial ledger | Corrupted reporting | Supplier invoices separate; no payments in P21 |
| R6 | Scope creep into recipes/costing | Phase 22 collision | Explicit exclusion; demand view without recipes |
| R7 | RBAC over-grant | Staff can approve purchases | super-admin-only grants; per-capability routes |
| R8 | Real-time event noise / stale UI | Duplicate processing | afterCommit, private channels, dedupe by movement id, refetch on reconnect |
| R9 | Data volume on movements | Slow reports | Indexes on (item, location, occurred_at); derived balances |
| R10 | SQLite/MySQL divergence | False confidence | MySQL 8.4 run for locking tests |

---

## 12. Implementation sequence (see plan)

P21.1 foundation (units, locations, categories, items) → P21.3 stock ledger and balances → P21.4 batches and
expiry → P21.5 adjustments/wastage → P21.6 stock counts → P21.8 suppliers → P21.9 requisitions/approvals →
P21.11 purchase orders → P21.13 goods receipts → P21.14 supplier invoices → P21.16 demand view, alerts and
real-time → P21.17 frontend completion, full regression, documentation. Exact numbering, tests and exit
criteria are in `PHASE-21-IMPLEMENTATION-PLAN.md`.

---

## 12. What Phase 21 explicitly excludes

- Recipe management, bill of materials, yield and recipe costing (Phase 22).
- Supplier payments, accounts payable settlement, aged payables (Phase 25).
- Stock valuation postings and accounting journals.
- Automatic purchase-order generation from thresholds.
- Menu availability automation.
- Any change to Phase 20 CRM, loyalty, voucher or marketing rules.
- Any change to existing financial stages, orders, production, delivery or payments.

---

## 13. Documentation plan

| Document | Purpose |
|---|---|
| `PHASE-21-DISCOVERY-AND-DESIGN.md` | This record |
| `PHASE-21-OWNER-DECISIONS.md` | 25 decisions with options, consequences, defaults, blockers |
| `PHASE-21-IMPLEMENTATION-PLAN.md` | Work packages, migrations, tests, exit criteria, sequence |
| `PHASE-21-DEPENDENCY-REGISTER.md` | Internal/external/decision dependencies and risk ownership |

A Phase 21 Implementation Report, API reference and Permission Rules document will be produced only after
implementation, following the Phase 20 precedent.

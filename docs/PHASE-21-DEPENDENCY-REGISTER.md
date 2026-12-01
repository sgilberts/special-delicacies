# Phase 21 — Dependency Register

**Phase:** 21
**Register date:** 2026-12-01
**Status:** P21.0 planning. No dependency below has been implemented.
**Companions:** `PHASE-21-DISCOVERY-AND-DESIGN.md`, `PHASE-21-OWNER-DECISIONS.md`,
`PHASE-21-IMPLEMENTATION-PLAN.md`

---

## 1. Dependency classes

| Class | Meaning | Consequence if unmet |
|---|---|---|
| **Verified internal** | Exists in the repository and was read during P21.0 | None; Phase 21 builds on it |
| **Forward** | Belongs to a later phase | The dependent Phase 21 capability is deferred, never faked |
| **Decision** | Owner answer in the decision register | The capability is deferred or built neutral |
| **Operational** | Process or evidence the owner must supply | Migration/deployment blocked |
| **Environment** | Runtime, database or tooling prerequisite | Verification blocked |

---

## 2. Verified internal dependencies

| # | Dependency | What Phase 21 uses | Verified evidence |
|---|---|---|---|
| D1 | RBAC (`permissions`, `roles`, `permission_role`, `role_user`) | New permission groups; `permission:` middleware; super-admin intrinsic bypass | `Permission`, `Role`, `User::hasPermission()`, `EnsureUserHasPermission` |
| D2 | Audit logging | Adjustment, approval, deactivation, invoice verification | `AuditService`, `admin_audit_logs`, `AdminAuditLogController` |
| D3 | Phase 17 production | Demand source: `ProductionJob`, `ProductionJobItem` | Models, `ProductionJobService`, production controllers |
| D4 | Orders | Confirmed demand; PO/GRN never write to orders | `Order`, `OrderItem`, `OrderStatusHistory` |
| D4a | Menu | Optional informational `stock_items.menu_item_id` | `MenuItem` has no stock fields |
| D5 | Phase 18 notifications | Optional stock/expiry alerts | `NotificationService`, notification tables |
| D6 | Reverb/Echo | Private inventory/procurement channels | `routes/channels.php`, `ProductionChannelAccess` precedent |
| D7 | Frontend shell | Admin nav section, lazy routes, `ProtectedRoute` | `AdminLayout`, `App.tsx` |
| D8 | Design system | Tailwind, Light/Dark/System, shared tables/dialogs | Existing admin pages |
| D9 | Test infrastructure | SQLite fast suite, MySQL 8.4 suite | `phpunit.xml`, `phpunit.mysql.xml`, 97 feature tests |
| D10 | Settings store | Inventory policy keys without a new config table | `RestaurantSetting` key/value/group |

**D1 constraint (important):** `EnsureUserHasPermission` uses `hasAnyPermission()` — a comma-separated list is
**OR**. Separation of duties must be expressed as separate routes, not as `permission:a,b`.

**D10 constraint:** `restaurant_settings` is untyped key/value. Inventory policy values written there must be
validated in code and only for approved decisions.

---

## 3. Forward dependencies (explicitly deferred)

| # | Dependency | Phase | What it unlocks | Phase 21 behaviour meanwhile |
|---|---|---|---|---|
| F1 | Recipe management, versions, yields | 22 | Ingredient requirement from a confirmed portion count | Demand view shows portions/orders only; no ingredient quantities |
| F2 | Recipe costing and margin | 22 | Cost per portion, price impact | No costing; `unit_cost` captured on receipts only |
| F3 | Supplier payments / accounts payable | 25 | Paying supplier invoices, ageing, settlement | Invoice recorded; `amount_paid` = 0; status cannot become `paid` |
| F4 | Advanced financial management | 25 | Payables ledger integration, accounting treatment | No journal, no allocation, no second ledger |
| F5 | Stock valuation and COGS reporting | 25 / owner | Valuation reports | Quantity-only reporting (decision S5 default) |
| F6 | Kitchen Display System | 23 | Consumption events from KDS | Manual issue/consumption only |

---

## 4. Decision dependencies

| Work package | Hard-gated by | Soft-gated by (neutral build possible) |
|---|---|---|
| P21.1 Foundations | S1, S2, S3, S4 (seed values) | — |
| P21.2 Ledger | S6, T1 | — |
| P21.3 Batches | S10 | S9, S11 |
| P21.4 Adjustments & counts | S14 | S12, S13 |
| P21.5 Suppliers | — | P8, P9 |
| P21.6 Requisitions | P1 | P2 |
| P21.7 POs & receipts | P4, P5, P6 | P3 |
| P21.8 Supplier invoices | P7 | P8 |
| P21.9 Demand & reports | S8 | S7, R1 |
| P21.10 Acceptance | all | — |

A **hard gate** means the package's core behaviour cannot be defined without the answer. A **soft gate** means
the package ships with the conservative default inactive and the policy switchable later.

---

## 5. Operational and environment dependencies

| # | Dependency | Owner | Status | Blocks |
|---|---|---|---|---|
| O1 | Verified database backup + tested restore | Owner / operations | **NOT ESTABLISHED** | Any migration on a shared environment |
| O2 | Media backup (if supplier documents are stored) | Owner | **NOT ESTABLISHED** | Supplier document upload |
| O4 | Disposable MySQL schema runbook | Engineering | Partly available (`phpunit.mysql.xml`) | MySQL concurrency verification |
| O6 | Production server: the DB | — | Environment | — |

Suppress the environment is the Laravel development; the sandbox executes every command inside the `api` container
(Laravel/PHP) or `web` container. The boot host has no PHP runtime.

---

## 6. Integration contracts

| Contract | Direction | Rule |
|---|---|---|
| Confirmed order → demand view | read-only | Only orders in the existing confirmed/paid states count; the predicate is fixed against the current order status constants in P21.9 |
| Production job → demand view | read-only | `ProductionJob` rows whose source is confirmed; `source_type` in `order|catering|corporate|school` |
| Quotation → stock | **none** | `CommercialDocument` type `quotation` is never a demand source |
| Goods receipt → stock | write | One `receipt` movement per accepted receipt line, same transaction, idempotency key |
| Purchase order → supplier invoice | reference only | Invoice cites PO and receipts; it never creates stock or payment |
| Stock movement → audit log | write | Sensitive actions logged via `AuditService`; movements themselves are append-only |
| Inventory event → Reverb | write | Private channel, permission-checked, published after commit |

---

## 6. Risks and ownership

| # | Risk | Owner | Trigger | Response |
|---|---|---|---|---|
| R1 | No verified backup/restore | Owner | Before P21.1 migration | Stop; produce/verify backup; record restore test |
| R2 | Decision backlog (25 rows) | Owner | Before each gated package | Ship neutral foundation; defer gated feature |
| R3 | Unit conversion errors | Engineering + owner | S4 | Refuse conversion without an approved rule |
| R4 | Concurrent stock writes | Engineering | P21.2 | Transactions, row locks, idempotency, MySQL tests |
| R5 | Duplicate financial ledger | Engineering | P21.8 | Separate payables table; no payment in Phase 21 |
| R6 | Scope creep into Phase 22 | Engineering | Any package | Explicit exclusion list; demand view only |
| R7 | Over-broad RBAC grants | Engineering | P21.1 | super-admin-only seeding; per-capability routes |
| R8 | Real-time duplicates/stale UI | Engineering | P21.10 | afterCommit, private channels, dedupe by movement id, refetch on reconnect |
| R9 | Movement table growth | Engineering | P21.2 | Indexes; derived balances; pagination |
| R10 | SQLite/MySQL divergence | Engineering | P21.2+ | Concurrency and locking verified on MySQL only |

---

## 6. Blockers

| Blocker | Severity | Clears when | Blocks |
|---|---|---|---|
| B1 — No verified backup/restore | **High** | Owner confirms tested restore, or accepts the risk in writing | Applying P21.1+ migrations to any shared environment |
| B2 — Stock structure undecided (S1–S4) | High | Owner approves catalogue values | P21.1 seed data |
| B3 — Negative-stock and transfer policy (S6, T1) | Medium | Owner decision | P21.2 behaviour |
| B4 — Batch/expiry policy (S9, S10) | Medium | Owner decision | P21.3 |
| B5 — Adjustment/count approval (S12–S14) | Medium | Owner decision | P21.4 approval steps |
| B6 — Procurement approvals (P1, P2) | Medium | Owner decision | P21.6 |
| B7 — Receiving policy (P4, P5, P6) | Medium | Owner decision | P21.7 validation |
| B8 — Invoice verification and terms (P7, P8) | Medium | Owner decision | P21.8 fields/status |
| B9 — Performance criteria (P9) | Low | Owner decision | P21.5 performance tab |
| B10 — Reporting scope (R1) | Low | Owner decision | P21.9 report set |
| B11 — Recipe data (F1) | Informational | Phase 22 | Ingredient-level demand |

---

## 7. Dependency matrix (work package × prerequisite)

| WP | D1 RBAC | D2 Audit | D5 Notify | D6 Reverb | D9 Tests | S1–S4 | S6 | S9–S11 | S12–S14 | P1–P2 | P3–P6 | P7–P8 | P9 | R1 | F1 | F3 |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| P21.1 | ● | ○ | — | — | ● | ● | — | — | — | — | — | — | — | — | — | — |
| P21.2 | ● | ● | — | — | ● | ● | ● | — | — | — | — | — | — | — | — | — |
| P21.3 | ● | ○ | ○ | ○ | ● | ● | — | ● | — | — | — | — | — | — | — | — |
| P21.4 | ● | ● | — | ○ | ● | ● | ● | — | ● | — | — | — | — | — | — | — |
| P21.5 | ● | ● | — | — | ● | — | — | — | — | — | — | ○ | ○ | — | — | — |
| P21.6 | ● | ● | ○ | ○ | ● | ● | — | — | — | ● | — | — | — | — | — | — |
| P21.7 | ● | ● | ○ | ● | ● | ● | ● | ○ | — | ● | ● | — | — | — | — | — |
| P21.8 | ● | ● | — | — | ● | ● | — | — | — | ● | ● | ● | — | — | — | ○ |
| P21.9 | ● | — | — | ● | ● | ● | ● | ● | — | — | ● | — | — | ● | ○ | — |
| P21.10 | ● | ● | ● | ● | ● | ● | ● | ● | ● | ● | ● | ● | ● | ● | ○ | ○ |

● = hard dependency · ○ = soft/optional · — = not required

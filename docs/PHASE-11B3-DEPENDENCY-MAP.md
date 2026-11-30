# PHASE 11B.3 — DEPENDENCY MAP
**Special Delicacies Restaurant Management System**
**Document Type:** Implementation Dependency Map (Planning Only)
**Author:** Antigravity Planning Agent
**Date:** 30 November 2026
**Status:** PLANNING PHASE — No implementation authorised

---

> **SAFETY DECLARATION**
> This document is a planning artefact only. No code, database structures, or configuration
> files were created or modified in producing this map.

---

## 1. PURPOSE

This map defines the dependency relationships between all Phase 11B implementation stages and workstreams. It must be consulted before any stage is authorised to ensure that all prerequisites are in place.

---

## 2. STAGE DEPENDENCY CHAIN

```
Stage 11B.4 (Critical Defect Resolution)
    │  Requires: DEC-01 owner approval
    │
    ▼
Stage 11B.5 (Customer Identity & Organisation Foundation)
    │  Requires: 11B.4 complete, DEC-03 decision, DEC-08 decision
    │
    ▼
Stage 11B.6 (Commercial Documents & Financial Architecture)
    │  Requires: 11B.5 complete, DEC-02 approval, DEC-04 approval
    │
    ├─────────────────────────────────────────┐
    ▼                                         ▼
Stage 11B.7 (Event Catering)          Stage 11B.8 (Corporate Meals)
    │  Requires: 11B.5, 11B.6                 │  Requires: 11B.5, 11B.6, DEC-03, DEC-07
    │                                         │
    └────────────────┬────────────────────────┘
                     │
                     ▼
              Stage 11B.9 (Dietary & Allergen Model)
                     │  Requires: 11B.4 complete, DEC-05 approval
                     │
                     ▼
              Stage 11B.10 (School Meal Management)
                     │  Requires: 11B.5, 11B.8, 11B.9
                     │
                     │   [Parallel track, independent]
                     │        Stage 11B.11 (Reservations)
                     │            Requires: 11B.5, 11B.6, DEC-06 approval
                     │
                     ▼
              Stage 11B.12 (Production & Fulfilment Integration)
                     │  Requires: 11B.7, 11B.8, 11B.9, 11B.10 complete
                     │
                     ▼
              Stage 11B.13 (Reporting, Administration & Responsive Portals)
                     │  Requires: 11B.7–11B.12 complete or in parallel
                     │
                     ▼
              Stage 11B.14 (Security Hardening, Notifications & Release Gate)
                          Requires: ALL prior stages complete
```

---

## 3. WORKSTREAM-TO-STAGE DEPENDENCY MATRIX

| Workstream | Name | Depends On Workstreams | Depends On Decisions | Implemented In Stage |
|:---:|:---|:---|:---|:---:|
| — | Baseline Defects | — | DEC-01 | 11B.4 |
| **A** | Customer Identity | — | DEC-08 | 11B.5 |
| **B** | Organisation Management | A | DEC-03 | 11B.5 |
| **C** | Commercial Documents | A, B | DEC-02, DEC-04 | 11B.6 |
| **D** | Financial Architecture | A, B, C | DEC-02, DEC-04 | 11B.6 |
| **E** | Reservations | A, C, D | DEC-06 | 11B.11 |
| **F** | Event Catering | A, B, C, D | DEC-04 | 11B.7 |
| **G** | Corporate Meal Management | A, B, C, D | DEC-03, DEC-07 | 11B.8 |
| **H** | School Meal Management | A, B, D, G + Dietary | DEC-05, DEC-07 | 11B.10 |
| **I** | Production & Fulfilment | F, G, H + Dietary | DEC-05 | 11B.12 |
| **J** | Reporting & Administration | All above | — | 11B.13 |

---

## 4. OWNER DECISION DEPENDENCY MATRIX

| Decision | Description | Blocking Stages | Blocking Workstreams |
|:---:|:---|:---|:---|
| **DEC-01** | Wire deposit routes in `api.php` | **11B.4** (also prerequisite for all) | Customer deposit capability |
| **DEC-02** | Authoritative refund model | **11B.6** | D (Financial Architecture) |
| **DEC-03** | `organisation_id` on `orders` | **11B.5**, **11B.8** | B, G, F (corporate billing) |
| **DEC-04** | Order-to-commercial document bridge | **11B.6**, **11B.7** | C, D, F |
| **DEC-05** | Structured allergen / dietary model | **11B.9**, **11B.10**, **11B.12** | H, I |
| **DEC-06** | Reservation engine scope | **11B.11** | E |
| **DEC-07** | Recurring delivery architecture | **11B.8**, **11B.10** | G, H |
| **DEC-08** | SMS provider selection | **11B.5** | A (customer OTP) |

---

## 5. TECHNICAL FOUNDATION DEPENDENCY MAP

The following existing application components are shared foundations that multiple workstreams depend on. They must remain intact and must not be refactored without reviewing all dependents first.

| Foundation Component | Depended On By | Risk if Modified |
|:---|:---|:---|
| `OrderService` | Stages 11B.7, 11B.8, 11B.10, 11B.12 | Kitchen state machine regression across all order types |
| `CommercialDocumentService` | Stages 11B.6, 11B.7 | Quote/invoice lifecycle breakage |
| `PaymentAllocationService` | Stages 11B.6, 11B.7, 11B.8, 11B.11 | Invoice balance calculation errors |
| `DepositService` | Stages 11B.4, 11B.7, 11B.11 | Deposit recording failure |
| `CustomerCreditService` | Stage 11B.6 | Ledger immutability violation |
| `RefundService` / `RefundGatewayService` | Stage 11B.6 | Refund reconciliation divergence |
| `AuditService` | All stages | Audit trail gaps |
| `GatewayPaymentService` | Stages 11B.7, 11B.8, 11B.11 | Gateway callback / idempotency failure |
| Staff RBAC middleware | All stages | Privilege escalation / access denial regression |
| Reverb broadcasting | Stages 11B.7, 11B.11, 11B.12 | Real-time event delivery failure |

---

## 6. DATABASE DEPENDENCY MAP

The following table shows which existing database tables each proposed extension depends on.

| Proposed Table / Extension | Depends On Existing Tables |
|:---|:---|
| `customer_addresses` | `customers` |
| `organisation_invitations` | `organisations`, `users` |
| `meal_plans` | `organisations`, `menu_items` |
| `meal_plan_days` | `meal_plans`, `menu_items` |
| `meal_plan_occurrences` | `meal_plans`, `orders` |
| `catering_requests` | `customers`, `organisations` |
| `catering_request_histories` | `catering_requests` |
| `reservations` | `customers`, `restaurant_tables` |
| `reservation_table_allocations` | `reservations`, `restaurant_tables` |
| `reservation_deposit_snapshots` | `reservations`, `payment_transactions` |
| `dietary_categories` | — (lookup table) |
| `allergens` | — (lookup table) |
| `menu_item_allergens` | `menu_items`, `allergens` |
| `order_item_allergen_declarations` | `order_items`, `allergens` |
| `students` | `organisations` |
| `student_dietary_profiles` | `students`, `allergens`, `dietary_categories` |
| `school_terms` | `organisations` |
| `school_meal_schedules` | `school_terms`, `meal_plans` |
| `school_meal_occurrences` | `school_meal_schedules`, `orders` |
| `student_meal_assignments` | `students`, `school_meal_occurrences` |
| `payment_schedule` (deposit terms) | `commercial_documents` |
| `nullable commercial_document_id on orders` | `orders`, `commercial_documents` |
| `nullable organisation_id on orders` | `orders`, `organisations` |

---

## 7. PARALLEL WORK CONSTRAINTS

The following stages can run in parallel, subject to their individual prerequisites being met:

| Parallel Group | Stages | Shared Dependency Risk |
|:---|:---|:---|
| Group 1 | 11B.7 (Catering) + 11B.8 (Corporate) | Both depend on Stage 11B.6 completion. Schema changes must not conflict. |
| Group 2 | 11B.10 (School Meals) + 11B.11 (Reservations) | 11B.11 is independent of 11B.9 and 11B.10. Can run in parallel after 11B.6. |
| Group 3 | 11B.12 (Production) + 11B.13 (Reporting) | 11B.13 depends on features being partially implemented; can begin as workstreams complete. |

> **Warning:** Parallel schema migrations must be coordinated to avoid conflicting `ALTER TABLE` operations on shared tables (especially `orders` and `order_items`). Each stage's migration must be reviewed against all concurrently running migrations before execution.

---

*Document: `docs/PHASE-11B3-DEPENDENCY-MAP.md`*
*Phase: 11B.3 — Planning and Owner Authorisation*
*Next: See `PHASE-11B3-OWNER-DECISION-REGISTER.md`*

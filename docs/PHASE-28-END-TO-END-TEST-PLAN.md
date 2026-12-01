# PHASE 28 — END-TO-END TEST PLAN

**Phase:** 28 — Full-system integration, end-to-end QA and release-readiness validation
**Scope:** Phases 1–27 as accepted. No new functionality, no policy change, no redesign.

This plan is the specification the evidence in
`PHASE-28-INTEGRATION-TEST-EVIDENCE.md` is measured against. Every scenario below names the
surface it exercises, the rule it must honour and the pass condition.

---

## 0. Test-environment rules applied to every scenario

1. **Isolated data only.** Test records are created through the application's own API or UI and
   removed afterwards, or live in a disposable database.
2. **Protected databases.** `special_delicacies_db` and `erm_db` are never used as a test target.
   The suite's own guard (`tests/TestCase.php`) refuses them, and the disposable databases used in
   this phase are `special_delicacies_*_test`.
3. **No real money.** No live payment provider is contacted. Payment behaviour is verified with
   provider fakes in the automated suite and with forged-callback rejection against the running API.
4. **No invented policy.** Where a business rule is ambiguous (reservation fees, cancellation
   charges, settlement timing) the observed behaviour is recorded, not replaced.
5. **Evidence over screenshots.** A scenario passes only when the resulting record, balance, status
   or response body is asserted — a rendered page alone never passes a scenario.

---

## 1. Scenario A — Public customer ordering

| Step | Surface | Pass condition |
|---|---|---|
| A1 | `GET /` public home | Renders hero + commitment sections; no console errors |
| A2 | `GET /api/v1/menu` | Returns only available categories/items |
| A3 | `POST /api/v1/orders` (pickup, cash) | `201`, order number issued, `payment_status=pending`, cash `PaymentTransaction` created `pending` |
| A4 | Replay same `X-Idempotency-Key` | `200`, **same** order id, no second order or transaction |
| A5 | `GET /api/v1/orders/track/{orderNumber}` | Returns timeline, totals and payment details; **no** customer phone, email or address |
| A6 | `GET /api/v1/orders/track/{unknown}` | `404`, no data leaked |
| A7 | `POST /api/v1/orders` (delivery, cash) | `422` — home delivery requires online payment for food |
| A8 | Responsive render | No horizontal overflow at 390 px and 675 px |

## 2. Scenario B — Online payment lifecycle

| Step | Pass condition |
|---|---|
| B1 | `POST /api/v1/payments/paystack/webhook` with no/invalid signature → `401`, nothing written |
| B2 | `POST /api/v1/payments/{provider}/webhook` with a forged body and no matching transaction → acknowledged but **no** transaction, receipt or paid order created |
| B3 | `GET /api/v1/payments/verify/{unknown}` → `404` |
| B4 | Callback idempotency, amount/currency/reference/payer mismatch rejection | Covered by the automated gateway suite (provider fakes) — see evidence §B |

## 3. Scenario C — Commercial documents and customer payment

Executed through the automated finance suite (isolated SQLite and MySQL) plus API spot checks.

* Quotation → approval → invoice generation and numbering
* Payment recording, allocation, reversal, outstanding balance
* Customer credit application and reversal within available credit
* Credit-note issue and its effect on the invoice
* Each operation recorded exactly once (no double allocation, no double credit note)

## 4. Scenario D — Organisation and recurring meal workflow

* Organisation + representative creation and organisation-scoped access
* Contract create → submit → approve → activate recurring plan
* Occurrence generation, quantity confirmation, hand-off to an ordinary order
* Contract price snapshot preserved on the generated order
* Re-running generation produces **no** duplicate occurrence or order

## 5. Scenario E — Reservation and event workflow

* Reservation request → capacity validation → deposit rule → confirmation
* A competing request for the same constrained resource cannot overbook
* Cancellation follows the established rule; no invented charge is applied
* Catering/event enquiry flows through the existing quotation/contract workflow

## 6. Scenario F — Inventory and kitchen workflow

* Ingredient stock read, recipe requirement generation, reservation/issue per the established flow
* Order → kitchen → preparation status → completion
* Stock movements posted once; inventory, recipe and kitchen quantities agree
* Food-safety and allergen controls are not bypassed

## 7. Scenario G — Procurement and supplier workflow

* Purchase requisition/order through the established approval path
* Goods receipt posts stock movements; supplier and invoice relationships hold
* AI purchasing suggestions never create or approve a procurement transaction

## 8. Scenario H — Delivery workflow

* Eligible delivery order → resource assignment → dispatch → progress → completion
* Order and delivery status agree
* Delivery-fee payment status: cash remains **outstanding** until authorised confirmation

## 9. Scenario I — Phase 27 intelligence workflow

| Step | Pass condition |
|---|---|
| I1 | `GET /admin/intelligence/dashboard` → `200` with freshness + limitations |
| I2 | `POST /admin/intelligence/ingredient-forecast` → `200`, advisory only |
| I3 | `POST /admin/intelligence/production-forecast` → `200` |
| I4 | `POST /admin/intelligence/purchasing-suggestions` → `200`, **no** PO created |
| I5 | `GET /admin/intelligence/menu-planning` → `200` for items **with and without** an approved recipe |
| I6 | `GET /admin/intelligence/{sales,profitability,reservations,events,anomalies}` → `200` |
| I7 | `POST /admin/intelligence/assistant/ask` → answer with tool source, no arbitrary SQL |
| I8 | Anomaly acknowledgement on isolated data |
| I9 | CSV export requires `business_intelligence.forecasts.export` |
| I10 | No intelligence call mutates menu price, recipe, order, PO or financial record |

## 10. Authentication, RBAC and isolation matrix

Roles exercised: anonymous, customer A, customer B, waiter, kitchen, delivery, super admin.

| Requirement | Pass condition |
|---|---|
| Unauthenticated access to protected endpoints | `401` |
| Role without a permission | `403` with no data in the body |
| Role with the permission | `200` |
| Customer → admin surface | `403` |
| Customer A → customer B's orders | A's list contains none of B's orders |
| Customer/staff token separation | staff token rejected on `/customer/*`, customer token rejected on `/admin/*` |
| Object-level identifiers | an id from another scope yields `403`/`404`, never the record |

## 11. Financial integrity and concurrency

Executed on MySQL 8.4.13 with the disposable profile. Invariants asserted:

1. Active allocations ≤ eligible receipt amount.
2. Reversed allocations stop reducing the invoice balance.
3. Credit applications ≤ available credit; reversals ≤ unreversed credit.
4. Refunds ≤ eligible refundable amount.
5. Invoice balance agrees with canonical allocation and credit-note arithmetic.
6. Customer/organisation credit agrees with its ledger.
7. Cash delivery fee stays outstanding until authorised confirmation.
8. A recurring occurrence never produces a duplicate ordinary order.
9. Pending ≠ receipt; gateway verification ≠ provider settlement; credit ≠ cash.

## 12. Database and migration QA

Fresh migrate on a new disposable MySQL database; compare table/foreign-key/unique-constraint
counts with the working database; inspect `down()` behaviour; verify decimal precision on money
columns; verify no `float`/`double` is used for currency.

## 13. Real-time, queue and scheduler

* Channel authorisation for every private channel (automated).
* Scheduler entries listed and both commands runnable.
* Queue worker executes a job, records failures, and leaves no duplicate occurrence.
* Push delivery documented as environment-limited (no Reverb process).

## 14. API contract and error handling

Validation shape, status codes, pagination, throttling, and absence of stack traces, credentials,
tokens or provider secrets in error bodies.

## 15. Performance

Measured TTFB/total/size for 20 representative admin endpoints at the current dataset size;
query-count and N+1 review of the heaviest aggregations; export behaviour.

## 16. Frontend, accessibility, responsive

* Light / dark / system themes, `data-theme` and `data-resolved-theme`, preference persistence.
* No horizontal overflow at desktop, tablet, mobile.
* Console error count zero on the pages exercised.
* Keyboard-reachable controls, labelled form inputs, visible focus.
* Loading, empty and error states.

## 17. Security and privacy

* Password hashing, session/token handling, password recovery.
* CSRF/CORS posture, throttling on auth routes.
* Object-level authorisation and organisation isolation.
* Webhook signature verification.
* AI assistant tool allowlist, prompt-injection and SQL-injection resistance.
* Dependency audit (backend and frontend).

## 18. Backup and recovery

Create a dump of the working database, restore into a separate disposable database, verify schema
counts, migration count and representative customer/order/payment rows, then point the application
at the restored copy.

## 19. Regression and browser acceptance

Full backend suite (SQLite and MySQL), frontend lint/typecheck/build, four frontend test suites,
SPA deep-link verification, and authenticated browser walkthroughs of the representative screens.

---

## 20. Exit criteria

| Criterion | Required |
|---|---|
| All scenarios executed or explicitly reported as not verifiable, with the reason | yes |
| No unresolved P0 or P1 defect | yes |
| Every defect in the register has reproduction steps and a verdict | yes |
| Protected databases untouched | yes |
| No merge, no deployment, no Phase 29 work | yes |

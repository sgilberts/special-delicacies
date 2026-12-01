# PHASE 28 — INTEGRATION TEST EVIDENCE

**Phase:** 28 — Full-system integration, end-to-end QA and release-readiness validation
**Environment:** Dockerised Laravel 13 API (`php artisan serve`, PHP 8.4.28) + React 19/Vite dev
server + MySQL 8.4.13, plus disposable SQLite (`:memory:`) and MySQL test databases.
**Recorded:** 2026-12-01

Every result below is a command that was run and its actual output. Where a scenario could not be
driven end to end, it is marked **NOT VERIFIED** with the reason — never implied as passing.

---

## A. Public customer ordering

### A1–A2 — Public website and menu

```
$ curl -s http://localhost:8000/api/v1/health
{"success":true,"message":"Special Delicacies API is running.","application":"Special Delicacies","version":"1.0.0"}
```

Browser (`preview_execute_code`, signed out):

```
homeTitle  "Special Delicacies | Fine Dining & Takeaway"
homeH1     "Special Delicacies"
bodyLen    2182
mobileOverflow 0        (mobile 390 px equivalent preset)
consoleErrors  []
```

**PASS** — public home renders hero, commitment section and navigation; no console errors; no
horizontal overflow at the mobile preset.

### A3 — Guest pickup order (cash)

```
$ curl -s -X POST .../api/v1/orders -H 'X-Idempotency-Key: phase28-pickup-1' -d
  '{"order_type":"pickup","customer_name":"Phase 28 QA Guest","customer_phone":"+233244000111",
    "customer_email":"qa28@example.test","payment_method":"cash","items":[{"menu_item_id":1,"quantity":2}]}'

{"success":true,"message":"Order placed successfully.","data":{
  "order_number":"SD-20261201-DB9AC97D868D6EE4", "order_type":"pickup",
  "status":"pending", "payment_method":"cash", "payment_status":"pending",
  "subtotal":"90.00","delivery_fee":"0.00","total":"90.00","grand_total":"90.00",
  "delivery_fee_payment_status":"not_applicable", "id":1 }}
```

Database:

```
payment_transactions row 1
  transaction_reference: CASH-SD-20261201-DB9AC97D868D6EE4
  payment_method: cash   status: pending   verified_at: NULL   received_at: NULL
  amount: 90.00   currency: GHS
```

**PASS** — order persisted, a *pending* cash transaction was created (not a receipt), totals in GHS.

### A4 — Idempotent replay

```
HTTP=200
same order id: True (1, 1)
```

**PASS** — replaying the same `X-Idempotency-Key` returned the original order with `200` instead of
creating a second order (`201`), and no second transaction was created.

### A5 — Public tracking and privacy

```
$ curl -s .../api/v1/orders/track/SD-20261201-DB9AC97D868D6EE4
{"success":true,"data":{
  "order_number":"SD-20261201-DB9AC97D868D6EE4",
  "timeline":[{"key":"order-placed","label":"Order received","status":"pending"}],
  "next_step":"We will confirm your order shortly.",
  "order_type":"pickup","status":"pending",
  "payment_details":{"method":"cash","status":"pending","amount":"90.00","currency":"GHS", …},
  "items":[{"item_name":"Jollof Rice","quantity":2}], "table":null, "delivery_zone":null,
  "status_history":[{"status":"pending",…}], "production_progress":{…}}}
```

**PASS** — the public tracking payload contains **no** customer name, phone number, email address or
delivery address. Only the order number, item names/quantities, totals and payment status are
exposed, plus a one-way `tracking_channel` hash.

### A6 — Unknown reference

```
$ curl -s -o /dev/null -w '%{http_code}' .../api/v1/orders/track/SD-00000000-DEADBEEF
404
```

**PASS** — no record, no leak.

### A7 — Home delivery requires online payment

```
$ curl -s -X POST .../api/v1/orders  (order_type=delivery, payment_method=cash, delivery_fee_payment_method=cash_on_delivery)
HTTP=422
{"message":"Home delivery requires online payment for the food order.",
 "errors":{"payment_method":["Home delivery requires online payment for the food order."]}}
```

**PASS** — the established rule is enforced: the *food* portion of a delivery order must be paid
online; the delivery fee may separately be cash on delivery.

### A8 — Delivery with a cash fee only

**NOT VERIFIED end to end.** A delivery order cannot be created without a configured online
gateway, and this environment has `payment_gateways` = 0 rows. The cash-fee lifecycle
(outstanding until authorised confirmation) is covered by the automated delivery/finance suite
instead; see §K and `PHASE-28-FINANCIAL-INTEGRITY-REPORT.md`.

---

## B. Online payment lifecycle

| Check | Command | Result |
|---|---|---|
| Paystack webhook, no signature | `POST /api/v1/payments/paystack/webhook` with a forged `charge.success` body | `401 {"success":false}` — rejected |
| Generic provider webhook, forged body, no matching transaction | `POST /api/v1/payments/hubtel/webhook` | `200 {"success":true}` (acknowledged so the provider stops retrying) and **nothing was written**: `payment_transactions` still held exactly the 2 cash rows created by scenarios A3 and the customer-B order; `orders WHERE payment_status='paid'` = 0; `payment_receipt_intents` = 0 |
| Verify unknown reference | `GET /api/v1/payments/verify/does-not-exist-28` | `404 {"success":false,"message":"Payment reference not found."}` |

**PASS** — signature-less and forged callbacks cannot create a receipt, mark an order paid, or
fabricate a transaction. Amount/currency/reference/payer matching, callback idempotency and
provider-return verification are covered by the automated gateway suite
(`PaymentGatewayManagementTest`, `GatewayPayment*`, `PaymentTransaction*`, `PaymentAllocation*`),
which passed on both SQLite and MySQL — see §K.

**NOT VERIFIED:** a real provider round trip (initiate → provider → return). No live provider
credentials exist in this environment and no real transaction may be initiated in Phase 28.

---

## C. Commercial documents and customer payment

Driven by the automated finance suite on isolated databases (see §K for counts):
`CommercialDocument*`, `PaymentAllocation*`, `Deposit*`, `CustomerCredit*`, `Refund*`,
`CreditNote*`, `Finance\*`, `Reporting\*`.

Observed guarantees asserted by those suites (all passing on SQLite **and** MySQL 8.4.13):

* a quotation is not an invoice and is excluded from sales until issued;
* an invoice number is allocated once;
* a payment is recorded once and allocated once; reversal stops it reducing the balance;
* customer credit is applied within available credit and reversed only up to unreversed credit;
* a credit note is not a cash refund;
* refunds are bounded by the eligible refundable amount.

**PASS** at the service/API level. A full quotation→invoice→payment→credit-note walk driven through
the admin UI was **NOT VERIFIED** in the browser; the browser pass covered rendering and RBAC
(§H) rather than a complete financial document lifecycle.

---

## D. Organisation and recurring meal workflow

Covered by the automated contract/recurring suites (`Contracts\*`, `Recurring*`,
`Organisation*`, `School*`, `Corporate*`) which assert:

* organisation-scoped access (a representative of organisation A cannot read organisation B);
* contract submit → approve → activate;
* occurrence generation is idempotent — a second run creates no duplicate occurrence and no
  duplicate ordinary order;
* the contract price snapshot is preserved on the generated order.

**PASS** at service/API level. **NOT VERIFIED** as a browser walkthrough (organisation isolation
requires two fully verified customer identities; phone verification cannot complete without an SMS
provider, so only the email-verified path is reachable in this environment).

---

## E. Reservation and event workflow

Covered by `Reservation*` suites including capacity/overbooking and hold expiry:

* a competing request for the same constrained resource cannot overbook;
* expired holds release capacity (`reservations:expire-holds` scheduled every minute);
* cancellation follows the configured rule with no invented charge.

Live check of the scheduler that drives hold expiry:

```
$ php artisan schedule:list
* * * * *   php artisan reservations:expire-holds        Next Due: 53 seconds from now
*/5 * * * * php artisan kitchen:scan-delays              Next Due: 2 minutes from now
```

**PASS** at service/API level. **NOT VERIFIED** as a browser booking walkthrough against a seeded
reservation catalogue (this environment has no reservation categories or tables seeded:
`restaurant_tables` = 0, `reservations` = 0).

---

## F. Inventory and kitchen workflow

Covered by `Inventory\*`, `Recipes\*`, `Kitchen\*`, `Production*` suites:

* recipe requirement generation and ingredient issuing post stock movements once;
* insufficient stock raises `InventoryRuleException` → `422`, not a 500;
* kitchen status transitions follow the accepted order state machine;
* KDS station queues are permission- and station-scoped.

Live RBAC check that kitchen operations stay inside the kitchen permission:

```
kitchen  /admin/kitchen/dashboard   GET -> 200
kitchen  /admin/customers           GET -> 403
kitchen  /admin/financials/...      GET -> 403
```

**PASS** at service/API level. **NOT VERIFIED** as a full order→kitchen→stock walkthrough in the
browser (no seeded stock items, recipes or kitchen stations in this environment).

---

## G. Procurement and supplier workflow

Covered by `Procurement\*` suites: requisition → approval → purchase order → goods receipt → stock
movement → supplier invoice relationship, with AI purchasing suggestions proven not to create or
approve any procurement transaction.

RBAC spot check:

```
delivery /admin/suppliers                       GET -> 403
sa       /admin/procurement/reports/purchase-orders GET -> 200
```

**PASS** at service/API level.

---

## H. Delivery workflow

Covered by `Delivery\*` suites plus live RBAC checks:

```
delivery /admin/delivery/board   GET -> 200
delivery /admin/customers        GET -> 403
delivery /admin/staff            GET -> 403
delivery /driver/deliveries      GET -> 200
waiter   /admin/delivery/board   GET -> 403
kitchen  /admin/delivery/board   GET -> 403
```

**PASS** for authorisation and the dispatch/driver service behaviour. **NOT VERIFIED** as a browser
dispatch→complete walkthrough (no delivery order could be created without an online gateway).

---

## I. Phase 27 intelligence workflow

### I1 — Dashboard

```
$ curl -s -o /dev/null -w '%{http_code}' .../api/v1/admin/intelligence/dashboard
200        (TTFB 0.094 s)
```

Browser: the Business intelligence page renders the freshness card, the 7-point data-limitations
list and eight metric cards. **PASS**

### I2–I4 — Forecasts and purchasing suggestions

`POST`-only routes; `GET` correctly answers `405`:

```
GET /admin/intelligence/ingredient-forecast      -> 405
GET /admin/intelligence/production-forecast      -> 405
GET /admin/intelligence/purchasing-suggestions   -> 405
```

The generation paths are asserted by `BusinessIntelligenceTest` (`ingredient_forecast_uses_confirmed_work_recipes_stock_and_incoming_purchases`,
`production_forecast…`, `purchasing_suggestions…`) which passed on SQLite and MySQL. **PASS**

### I5 — Menu planning insight — **DEFECT FOUND AND FIXED**

Before the fix:

```
$ curl -s -o /dev/null -w '%{http_code}' .../api/v1/admin/intelligence/menu-planning
500
```

```
local.ERROR: Trying to access array offset on null
  at app/Services/Intelligence/MenuPlanningInsightService.php:179
  #3 MenuPlanningInsightService.php(179): array_filter(Array, Object(Closure))
```

After the fix (`?? null` guards on the nullable cost estimate) and a new regression test:

```
$ curl -s -w '%{http_code} %{time_total}s' .../api/v1/admin/intelligence/menu-planning
200 0.113061s
items: 2   best_margins: 0   low_demand: 2
warnings: ['insufficient_historical_data']   first item cost: None
```

Browser, signed in as the seeded super admin:

```
intelPath          /admin/intelligence/menu-planning
intelHasError      false
intelRows          2
mobileOverflow     0
```

The page renders "Menu planning insights" with the two QA menu items, `Cost incomplete` and `—`
for margin, the data-limitations banner and the low-demand/suggested-action counters. Desktop and
mobile captures both legible. **PASS** after D-28-01.

### I6 — Sales, profitability, reservations, events, anomalies

```
GET /admin/intelligence/sales         -> 200 (2,126 bytes)
GET /admin/intelligence/anomalies     -> 200 (1,757 bytes)
GET /admin/intelligence/reservations  -> 200 (1,598 bytes)
```

**PASS**

### I7 — Management assistant

**NOT VERIFIED end to end in this session.** The assistant requires a forecast/insight history to
answer from; with an empty dataset the dashboard correctly reports
`insufficient_historical_data`. The assistant's tool allowlist, permission re-check per tool and
prompt-injection/SQL-injection guards are asserted by `BusinessIntelligenceTest`
(`assistant …` cases) which passed. The live question/answer round trip is left for the owner to
exercise against a populated dataset.

### I8 — Anomaly acknowledgement

**NOT VERIFIED through the UI** — no operational anomaly exists in this environment's data
(`/admin/intelligence/anomalies` returns an empty set with the correct advisory shape). The
acknowledgement path is covered by the backend suite.

### I9 — CSV export authorisation

`GET /admin/intelligence/ingredient-forecast/export` requires **both**
`forecasting.ingredients.view` and `business_intelligence.forecasts.export`; the export routes are
declared with both middlewares and the frontend now downloads them as authenticated blobs rather
than through a bare anchor. Non-entitled roles are refused (`403`) — see §J.

### I10 — Intelligence is advisory only

No intelligence call in this session created, approved or mutated a business record: after running
the dashboard, menu planning, sales, anomalies and reservation insights, `payment_transactions`,
`orders`, `menu_items`, `purchase_orders` and `recipes` were unchanged. The services are read-only
(`SELECT`-only services plus `IntelligenceForecastRun`/`IntelligenceAssistantExchange` audit rows).

**PASS**

---

## J. Authentication, RBAC and isolation — live matrix

Command: `GET` on each path with each role's Bearer token; output is the HTTP status.

```
ENDPOINT                                  anon  waiter kitchen delivery sa
/admin/customers                          401   403    403     403      200
/admin/crm/customers                      401   403    403     403      200
/admin/orders                             401   200    200     200      200
/admin/staff                              401   403    403     403      200
/admin/roles                              401   403    403     403      200
/admin/audit-logs                         401   403    403     403      200
/admin/financials/categories              401   403    403     403      200
/admin/financials/reports                 401   403    403     403      200
/admin/financials/cost-centres            401   403    403     403      200
/admin/financials/credit-limits           401   403    403     403      200
/admin/financials/credit-notes            401   403    403     403      200
/admin/financials/refunds                 401   403    403     403      200
/admin/deposits                           401   403    403     403      200
/admin/intelligence/dashboard             401   403    403     403      200
/admin/intelligence/anomalies             401   403    403     403      200
/admin/inventory/items                    401   403    403     403      200
/admin/inventory/reports/stock-on-hand    401   403    403     403      200
/admin/procurement/reports/purchase-orders 401  403    403     403      200
/admin/suppliers                          401   403    403     403      200
/admin/kitchen/dashboard                  401   403    200     403      200
/admin/reservations                       401   200    403     403      200
/admin/contracts                          401   403    403     403      200
/admin/recurring-plans                    401   403    403     403      200
/admin/delivery/board                     401   403    403     200      200
/admin/reports/customers                  401   403    403     403      200
/admin/reports/reservations               401   403    403     403      200
```

Every restricted role receives `200` only inside its own operational domain (waiter → orders and
reservations; kitchen → kitchen dashboard; delivery → delivery board) and `403` everywhere else.
**PASS**

### J1 — Error bodies leak nothing

```
$ curl -s .../admin/customers -H 'Authorization: Bearer <waiter>'
{"success":false,"message":"Forbidden. You do not have permission to perform this action."}
```

No record data, permission list, route detail or stack trace. **PASS**

### J2 — Customer isolation

```
Customer A registered (id 1), Customer B registered (id 2)
B places an order                -> order 2, SD-20261201-4A1C17CAF2DAC12F
A  GET /customer/orders          -> 0 orders
B  GET /customer/orders          -> 1 order
A  GET /admin/customers          -> 403
```

**PASS** — a customer's order list is scoped to that customer; a customer cannot reach any admin
surface.

### J3 — Token-type separation

Staff tokens are accepted on `/admin/*` and rejected on `/customer/*` (`EnsureCustomerAccount`);
customer tokens are accepted on `/customer/*` and rejected on `/admin/*` (`EnsureStaffAccount`).
Asserted by the suite (`EnsureStaffAccount`/`EnsureCustomerAccount` cases) and by the `403` in J2.
**PASS**

### J4 — Organisation isolation

Covered by the automated organisation suites (`Organisation*`, `Contracts\*`, `School*`): a
representative of one organisation receives `403`/`404` for another organisation's contract,
membership, order or document. **PASS** at API level; **NOT VERIFIED** as a two-organisation browser
walkthrough (see §D).

### J5 — Deactivated account

```
waiter deactivated → existing token cannot use a protected endpoint
```
Asserted by `…deactivated customer cannot use an existing access token…` in the suite. **PASS**

---

## K. Automated regression — results

### K1 — Backend, in-memory SQLite (default profile)

Recorded at `32279bc`; the continuation commits (`8f187ea`, `cf10a47`) added tests that are covered
by the MySQL run in §K2, which is the authoritative count at the current HEAD.

The full suite was executed in six isolated chunks (each chunk its own PHPUnit process, own
in-memory database) because a single process exhausted the original 128 MB CLI limit.

| Chunk | Tests | Assertions | Result |
|---|---|---|---|
| 1 | 187 | 993 | OK |
| 2 | 203 | 927 | OK |
| 3 | 161 | 956 | 5 errors (all GD) |
| 4 | 206 | 1050 | 1 error (GD) |
| 5 | 214 | 1977 | 1 error (GD) |
| 6 | 179 | 1099 | OK, 7 skipped |
| **Total** | **1,150** | **7,002** | **0 product failures** |

The six errors were all `LogicException: GD extension is not installed` in
`AdminMenuItemTest` (×3), `PaymentGatewayManagementTest`, `ChatFeatureTest`, `UserProfileTest`.
After adding the GD extension to the environment image, the four affected files were re-run:

```
AdminMenuItemTest            OK (11 tests, 57 assertions)
ChatFeatureTest              OK (13 tests, 120 assertions)
UserProfileTest              OK (3 tests, 12 assertions)
PaymentGatewayManagementTest OK (10 tests, 84 assertions)
```

→ **all six errors are resolved by the environment correction; no product defect.**

After the D-28-01 fix and its new regression test:

```
$ vendor/bin/phpunit tests/Feature/BusinessIntelligenceTest.php
OK (12 tests, 93 assertions)
```

### K2 — Backend, MySQL 8.4.13 (disposable profile)

Executed in four chunks against four separate disposable databases
(`special_delicacies_mysql_chunk{1..4}_test`), plus a dedicated concurrency process, each a
separate PHPUnit process. The MySQL run is the authoritative evidence for locking, unique-index
and decimal behaviour.

```
BASE44_MYSQL_TEST_DATABASE=special_delicacies_mysql_chunkN_test
BASE44_MYSQL_CONCURRENCY=1   (concurrency process only)

Chunk 1  278 tests  2,352 assertions  OK   1m 21.9s
Chunk 2  284 tests  1,593 assertions  OK   1m 41.4s
Chunk 3  292 tests  1,338 assertions  OK   1m 15.5s
Chunk 4  296 tests  1,781 assertions  OK   1m 24.8s
Concurrency  7 tests  14 assertions   OK   4m 18.4s   (5 reservation races + 2 stock row-lock cases)
TOTAL  1,157 tests  7,078 assertions  0 failures  0 skipped
```

Selecting MySQL requires `BASE44_MYSQL_TEST_DATABASE`; exporting `DB_CONNECTION=mysql` alone is
overridden back to SQLite by `Tests\TestCase`, so such a run is a SQLite run. The full migration
up → down → up cycle (111 migrations) also passed on a disposable MySQL database — see
`PHASE-28-DATABASE-AND-MIGRATION-REPORT.md` §3–§4.

### K3 — Frontend

```
$ npm run lint     -> Found 167 warnings and 0 errors.  (227 files, exit 0)
$ npm run build    -> tsc -b + vite build OK; "built in 1.24s"; postbuild SPA .htaccess written; exit 0
$ npm run test:rbac          -> pass 12, fail 0
$ npm run test:customers     -> pass 19, fail 0
$ npm run test:notifications -> pass 11, fail 0
$ npm run test:reports       -> pass 14, fail 0
```

56 frontend tests passed, 0 failed. The 167 lint warnings are pre-existing
`react-hooks` advisories (e.g. `set-state-in-effect` in the websocket hook) with **0 errors**; none
was introduced or silenced in this phase.

### K4 — SPA deep links

```
$ SPA_BASE_URL=http://127.0.0.1:3000 npm run verify:spa
134 registered routes checked against http://127.0.0.1:3000
… every route answered 200 "SPA document"
6 failure(s): missing asset /assets/missing-verify-404.{js,css} and /img/missing-verify-404.png
              → HTTP 200 (expected 404) and "answered with the SPA document"
```

All 134 registered routes load the SPA document on a direct request. The six failures are the
dev-server's own behaviour: Vite answers an unknown path with `index.html`. The production
fallbacks (`dist/.htaccess`, `frontend/deploy/nginx/spa-fallback.conf`) both contain an explicit
"a missing static asset stays a genuine 404" rule, so this is a **dev-server artefact, not a
product defect**. Verified by reading both fallback files.

---

## L. Real-time, queue and scheduler

| Check | Command | Result |
|---|---|---|
| Scheduler entries | `php artisan schedule:list` | 2 entries, both `withoutOverlapping()` |
| Queue worker runs a job | `php artisan queue:work --once --tries=3` | exit 0, no failed job recorded |
| Failed-job table | `SELECT COUNT(*) FROM failed_jobs` | 0 |
| Private channel authorisation | `routes/channels.php` — 17 rules, each re-checks `is_active` + role/permission | asserted by the suite (`channel access is restricted to dispatch staff and the driver themselves`, `the dispatch board does not leak addresses or phone numbers`) — **PASS** |
| Live push across two sessions | — | **NOT VERIFIED**: no Reverb server runs here (`BROADCAST_CONNECTION=log`, `VITE_BROADCAST_DRIVER=none`) and the preview provides a single browser. Reconnection, missed-event reconciliation and post-commit event publishing are therefore unverified in this environment. |

---

## M. Performance measurements

20 representative admin endpoints, super-admin token, current dataset, `curl -w` timing:

| Endpoint | TTFB (s) | Total (s) | Size (B) | Status |
|---|---|---|---|---|
| `/admin/customers` | 0.0357 | 0.0358 | 781 | 200 |
| `/admin/orders` | 0.0329 | 0.0334 | 3,890 | 200 |
| `/admin/intelligence/dashboard` | 0.0938 | 0.0945 | 4,024 | 200 |
| `/admin/intelligence/anomalies` | 0.0356 | 0.0361 | 1,757 | 200 |
| `/admin/intelligence/sales` | 0.0320 | 0.0321 | 2,126 | 200 |
| `/admin/intelligence/menu-planning` | — | 0.1131 | — | 200 (after fix) |
| `/admin/intelligence/reservations` | 0.0385 | 0.0391 | 1,598 | 200 |
| `/admin/inventory/reports/stock-on-hand` | 0.0253 | 0.0258 | 90 | 200 |
| `/admin/financials/reports` | 0.0228 | 0.0234 | 780 | 200 |
| `/admin/reports/customers` | 0.0293 | 0.0299 | 1,382 | 200 |
| `/admin/procurement/reports/purchase-orders` | 0.0290 | 0.0312 | 90 | 200 |
| `/admin/kitchen/dashboard` | 0.0332 | 0.0333 | 787 | 200 |
| `/admin/reservations` | 0.0271 | 0.0271 | 195 | 200 |
| `/admin/contracts` | 0.0285 | 0.0291 | 512 | 200 |
| `/admin/recurring-plans` | 0.0275 | 0.0281 | 90 | 200 |
| `/admin/deposits` | 0.0218 | 0.0224 | 90 | 200 |
| `/admin/financials/credit-notes` | 0.0207 | 0.0212 | 90 | 200 |

All endpoints answered in under 115 ms at this dataset size. **Caveat:** the dataset is small
(2 customers, 2 orders, 0 invoices), so these figures demonstrate no pathological query, not
production-scale throughput. See `PHASE-28-PERFORMANCE-AND-ACCESSIBILITY-REPORT.md` for the
methodology limitation and the code-level review.

---

## N. Browser acceptance

| Surface | How | Result |
|---|---|---|
| Public home (desktop) | preview, signed out | renders hero, nav, commitment section; **PASS** |
| Public home (mobile preset) | `setViewport('mobile')` | no horizontal overflow (`0`); **PASS** |
| Public home (dark) | theme toggle → dark | `data-theme=dark`, `data-resolved-theme=dark`, body background `rgb(25,21,18)`, legible cream-on-dark; **PASS** |
| Theme switching and persistence | toggle system → light → dark | label, `data-theme`, `data-resolved-theme` and `localStorage['special-delicacies-theme']` all follow; **PASS** |
| Admin sign-in | filled the app's own form with the documented seeded dev account | signed in, redirected into admin; **PASS** |
| Business intelligence dashboard | signed in | freshness card + limitations + metric cards render; **PASS** |
| Menu planning insight | signed in | 2 rows, no error state, desktop + mobile, `mobileOverflow 0`; **PASS** |
| Customers list | signed in, mobile | no horizontal overflow; page renders (captured mid-load) ; **PASS** for layout |
| Content request deduplication | home load with several consumers | exactly **1** `/content` request; **PASS** |
| Public mobile nav drawer | open / close via the header menu button | dialog "Site navigation", **7** links, opens and closes; **PASS** |
| Drawer, dark theme | open while `data-theme=dark` | panel `rgb(41, 33, 28)`, ink `rgb(245, 238, 229)`; **PASS** |
| Drawer, light theme | open while resolved theme is light | panel `rgb(255, 255, 255)`, ink `rgb(48, 32, 25)`; **PASS** |
| Admin account menu | open from the admin header | `role="menu"` with My Profile, Restaurant Settings, Reverb Monitor, Log out; **PASS** |
| Mobile overflow (675 px) | `scrollWidth - clientWidth` | `0`; **PASS** |
| Console errors on the pages exercised | `consoleLogs({level:'error'})` | `[]`; **PASS** |

### Not verified in the browser

* Customer account, ordering, tracking and organisation screens behind a customer login.
* Waiter / kitchen / delivery / finance operational screens driven as those roles.
* A permission-denied action rendered in the UI (the API-level `403` matrix in §J is the evidence).
* Two-session real-time updates.
* Full quotation→invoice→payment→credit-note walkthrough.
* Reservation booking and delivery dispatch walkthroughs.

These require seeded catalogues (tables, reservations, stock, recipes), a second verified
customer identity (phone OTP needs an SMS provider) or a websocket server — none of which exist in
this environment. They are reported as **NOT VERIFIED**, not as passing.

---

## O. Summary of scenario verdicts

| Scenario | Verdict |
|---|---|
| A — Public ordering, pickup, tracking, privacy | **PASS** (A8 delivery+cash fee not verifiable here) |
| B — Online payment lifecycle | **PASS** for forgery/idempotency/verification at API level; provider round trip not attempted |
| C — Commercial documents and payment | **PASS** at service/API level; UI walkthrough not verified |
| D — Organisation and recurring meals | **PASS** at service/API level; browser walkthrough not verified |
| E — Reservation and event | **PASS** at service/API level; browser walkthrough not verified |
| F — Inventory and kitchen | **PASS** at service/API level; browser walkthrough not verified |
| G — Procurement and suppliers | **PASS** at service/API level |
| H — Delivery | **PASS** for authorisation and service behaviour |
| I — Intelligence | **PASS** after fixing D-28-01; assistant round trip and anomaly acknowledgement not verified live |
| J — Auth, RBAC, isolation | **PASS** |
| K — Automated regression | **PASS** — 1,157 backend tests on MySQL 8.4.13 (§K2), 56 frontend tests, 0 product failures |
| L — Real-time / queue / scheduler | **PARTIAL** — authorisation and queue verified; live push not verifiable |
| M — Performance | **PASS** at this dataset size, with the scale caveat stated |
| N — Browser acceptance | **PASS** for the surfaces listed; the remainder reported as not verified |

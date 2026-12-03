# UI/UX Functionality Reconciliation — Final Verification (Round 2)

**Application:** Special Delicacies — Laravel 13 API + React 19 / TypeScript / Vite SPA
**Branch:** `functional-reconciliation`
**Verification date:** 3 December 2026
**Environment:** sandbox compose stack (`web` :3000, `backend` :8000, `reverb` :8080, `queue`, `db`), dev servers from the cloned source
**Scope of this round:** complete the outstanding verification only. No backend, API-contract, schema, migration, financial,
payment, authentication, permission-definition, business-logic or design-token change. No merge, deploy, reset, rebase or force-push.

Status vocabulary:

- **Browser verified** — driven in the running app (real gesture + DOM/state assertion, plus a capture where the outcome is visual).
- **API verified** — exercised through the running Laravel HTTP API with a real authenticated session (automated script).
- **Automated verified** — proven by a compiler, linter or test run whose exact result is quoted.
- **Not automatically verified** — could not be exercised safely in this environment; the limitation is named.

---

## 0. What was preserved

- Branch `functional-reconciliation`, working tree clean at start (HEAD `427c69e`). The restored 84 pages and the Google AI
  Studio visual system were left untouched.
- No reset, clean, stash, discard, rebase, force-push, merge or deploy was performed.
- **One source change was made this round** (see §2.1): a 3-line frontend fix that restores the documented customer-login
  payload. It is a frontend regression introduced by the redesign (not a backend or auth-rule change) and was required to
  verify the customer portal at all.

---

## 1. Customer test environment and database identity

A disposable database was created for this verification and used only for it.

| Check | Evidence | Result |
|---|---|---|
| Database created | `CREATE DATABASE sd_verification_db` on the `db` service | Done |
| Identity / separation | `SHOW DATABASES` lists `sd_verification_db` **and** the pre-existing `special_delicacies_db` as distinct schemas | Separate |
| Host / connection | `DB::connection()->getDatabaseName()` → `sd_verification_db`, host `db:3306`, driver `mysql` | Verified before any write |
| Grants | App user `special` granted **only** `sd_verification_db.*` | Scoped to the test DB |
| Migrations | `php artisan migrate --force` applied to `sd_verification_db` only (all migrations `DONE`) | Applied to test DB only |
| Seed | `php artisan db:seed --force` into the test DB → 4 staff users, 6 roles, 6 delivery zones, 0 customers | Test DB only |
| Synthetic data | 2 synthetic customers (Ama / Bisi Verification, `*@example.test`, password `VerifyPass12345`), 3 menu items, table `V1` with a real 64-char QR token generated through `QrCodeService`, a clearly-labelled fake Paystack gateway row | Test DB only |
| Protected DBs | `special_delicacies_db` and `erm_db` were not queried, migrated, seeded, truncated or reset by this verification | Untouched |

For browser verification the preview's `backend`/`queue` services were temporarily pointed at `sd_verification_db`
(shell override, no config-Git change), then **restored to `special_delicacies_db`** and re-checked: `/api/v1/health` = 200 and
the synthetic menu no longer appears. No manual SQL/migration/seed was ever issued against a protected database; the restore
re-ran the app's own idempotent boot (no-op migrations, `firstOrCreate` seeds) as the stack always does.

---

## 2. Customer portal workflows

### 2.1 Regression found and fixed: customer login payload

`CustomerLoginPage` (rewritten by the redesign) sent `{ identifier, password }`, but `POST /customers/login` validates
`email` **or** `phone`. The pre-redesign page mapped the combined field before posting. Result: **every customer login
returned 422** `"Enter your email address or telephone number."` — the whole portal was unreachable.

Fix (frontend only, `frontend/src/pages/customer/CustomerLoginPage.tsx`, +3/−1): map the identifier to `email` when it
contains `@`, otherwise to `phone`, exactly as the API contract expects. No auth rule, endpoint or backend code changed.

Evidence: `POST /customers/login {identifier}` → **422** before; `{email}` → **200 + token** after; the real login form in the
browser now lands on `/account` with heading **"Welcome, Ama Verification"**.

### 2.2 API verification (real authenticated requests, isolated DB)

54 checks run through the API against `sd_verification_db` (48 passed on the first pass; the six non-passes were: one wrong
assertion — delivery fields are not exposed by `/customer/orders`, confirmed persisted directly in the DB — one wrong admin
email in the script, and the broadcast-auth results analysed in §3/§7). Corrected results:

| Area | Check | Result |
|---|---|---|
| Login | Customer A and B both authenticate | Pass (200 + token) |
| Identity | `/customer/profile` returns A's and B's own identity | Pass |
| Verification state | A's email + phone `verified_at` present | Pass |
| Session | Token restored across navigations; `/account` reachable without re-login | Pass |
| Auth gate | `/customer/profile` unauthenticated → 401 | Pass |
| Orders | A places a pickup order (201); A's history contains it; **B's history does not** | Pass |
| Cross-account | B blocked from the staff order endpoint (403) | Pass |
| Portal reads (200) | notifications, notification prefs, loyalty, loyalty history, marketing consent, feedback, payments, quotations, invoices, credit, deposits, addresses, reservations, organisations, catering, corporate, schools | Pass (17/17) |

### 2.3 Browser verification (signed in as synthetic customer A)

Login through the real form → each screen navigated in the running SPA and captured. For every screen: real authenticated
`/customer/*` requests, correct identity, **no demonstration records**, and **no trace of customer B**.

| Route | Rendered heading | Demo artefacts | Result |
|---|---|---|---|
| `/account` | Welcome, Ama Verification | none | Browser verified — shows A's real order `SD-20261203-1E17E0BA1BF346E0` |
| `/account/payments` | Payments & receipts | none | Browser verified |
| `/account/notifications` | Notifications | none | Browser verified |
| `/account/deposits` | Deposits & Customer Credit | none | Browser verified |
| `/account/documents` | Quotations and invoices | none | Browser verified |
| `/account/loyalty` | 0 Loyalty Points | none | Browser verified (real zero balance) |
| `/account/reservations` | My Reservations | none | Browser verified |
| `/account/addresses` | Saved Delivery Addresses | none | Browser verified |
| `/account/feedback` | Share Feedback | none | Browser verified (support channel) |
| `/account/marketing` | Communication Preferences | none | Browser verified |
| `/account/organisations` | Linked Organisations | none | Browser verified |
| `/account/schools` | School meals | none | Browser verified |
| `/account/catering` | My Catering Enquiries | none | Browser verified |

Demo-artefact scan (`SD-PAY-DEMO`, `45,200.00`, `PO-2026-312`, `tbl-t1-demo`, `Table T1`, `Demo Guest`, `ama@example.com`):
**zero hits on every screen**. Cross-customer check: `Bisi Verification` absent on every screen. Desktop (1440) and mobile
(390) captures taken; no horizontal overflow at mobile.

---

## 3. Two-participant real-time

**Method:** Session B was the authenticated browser dashboard (Echo/Reverb subscription). Session A was an independent,
separately authenticated API actor (its own Sanctum token, obtained via `/auth/login`, not the page session) performing the
permitted status change. This is two participants on the same broadcast bus; a second simultaneous *browser* was not available
(one preview browser), and this is stated as a limitation.

| Workflow | Action (Session A) | Session B | Result |
|---|---|---|---|
| A. Order updates | admin `PATCH /orders/2/status {status:confirmed}` (200) | Waiter dashboard (`orders.waiter`) | **Browser verified** — order moved to the "Confirmed" group with a "Confirmed" pill, without a page reload (a JS marker set before the change survived) |
| B. Kitchen updates | admin `PATCH /orders/2/status {status:preparing}` (200) | Kitchen dashboard (`orders.kitchen`) | **Browser verified** — order moved from "New" to "Cooking Now", Stats New 0 / Cooking 1, "Mark Ready" shown, without reload |
| C. Delivery updates | — | Delivery dashboard (`orders.delivery`) | **Blocked — backend defect** (below) |

**Backend defect discovered (documented, not fixed — backend):** the private channel `orders.delivery` cannot be authorised.
`routes/channels.php` registers `orders.{orderId}` with an `int $orderId` type-hint **before** the exact `orders.delivery`
channel. `POST /api/v1/broadcasting/auth` for `private-orders.delivery` matches the `orders.{orderId}` pattern and throws
`Argument #2 ($orderId) must be of type int, string given` → **HTTP 500**. `orders.waiter`/`orders.kitchen` are registered
before the pattern and authorise correctly. Consequence: `DeliveryDashboard`'s real-time subscription cannot connect, so
delivery status propagation to a second participant is **not verified**. Fixing it means reordering/constraining the channel
definitions in backend source — outside this verification and left for owner authorisation.

Channel authorisation matrix (`POST /api/v1/broadcasting/auth`):

| Actor | Channel | Result |
|---|---|---|
| Super-admin | `private-reverb.monitor` | 200 |
| Kitchen | `private-production.kitchen` | 200 |
| Waiter | `private-orders.waiter` | 200 |
| Kitchen | `private-orders.kitchen` | 200 |
| Waiter | `private-orders.kitchen` | 403 (correctly denied) |
| Kitchen | `private-orders.waiter` | 403 (correctly denied) |
| Admin / Delivery | `private-orders.delivery` | **500 — defect** |
| Customer token | any staff channel | 401 (correctly denied) |
| Anonymous | any staff channel | 401 (correctly denied) |

Duplicate suppression, teardown-on-leave and reconnection reconciliation were **not** observed under sustained real traffic;
the subscription teardown code path exists in source (`echo.leave` in the hooks).

---

## 4. QR ordering

| Requirement | Evidence | Result |
|---|---|---|
| Token read from the query parameter | `/table?token=<64>` resolves the table via `GET /table-lookup/{token}` | API + Browser verified |
| Correct context retained | Valid token → table `V1`, real menu `Verification Mains` | Browser verified |
| Correct `qr_token` submitted | `POST /orders` with `order_type:dine_in`, `qr_token`, `payment_method:cash` → **201**, `restaurant_table_id:1` | API verified |
| Invalid token | 64-char invalid token → `GET /table-lookup` **404** "Invalid, expired, or deactivated table QR code"; browser shows "This table QR code is invalid or has been revoked…" | Browser + API verified |
| Invalid token on order | `POST /orders` with invalid `qr_token` → **422** (`invalid_qr_token` prohibited) | API verified |
| Malformed token | 3-char token → **422** | API verified |
| No fake table | No `Table T1`; fresh invalid load header shows **"Table —"** | Browser verified |
| Cart/ordering intact | Valid-token page renders per-item "+ Add" controls and bag summary | Browser verified (render) |

Minor observation (not fixed): on an **invalid** token the public menu still renders below the error banner (the page always
loads `/menu`). No fabricated table or order is shown, so this does not violate the "no fake table" rule; it is recorded for
the owner.

Expired/revoked token: requires an expired QR row; **not tested**.

---

## 5. Delivery checkout

| Requirement | Evidence | Result |
|---|---|---|
| Form renders | `/delivery/checkout` shows Delivery Details (name, phone, email, zone+fee, fee method, address, driver/kitchen notes) and Order Summary | Browser verified |
| Correct fulfilment method | `order_type:"delivery"` accepted | API verified |
| Cash food payment rejected | `payment_method:"cash"` → **422** "Home delivery requires online payment for the food order." | API verified |
| Delivery-fee payment method preserved | `delivery_fee_payment_method:"online"` accepted; invalid value → **422**; persisted order row = `online` | API + DB verified |
| `customer_notes` submitted | Valid payload → persisted order has `customer_notes = "api-verify delivery note"` | API + DB verified |
| Contact info required | Missing `delivery_address` → **422**; email required for gateway | API verified |
| Gateway value | `payment_method:"gateway"` reaches provider init (returns 503 "Invalid key" with the fake key — no live charge) | API verified |
| Checkout redirect | Uses returned `payment_checkout_url`; not executed (no provider) | Not executed |

A real order was created only in `sd_verification_db`; no financial transaction occurred.

---

## 6. Payment verification (server-side, controlled provider fake)

`GatewayPaymentService::verify()` driven in-process with a dynamic `Http::fake` keyed by reference (no live provider, no live
credentials). Each case used a fresh order and pending transaction.

| Scenario | `payment_status` | provider status | tx status | Correct? |
|---|---|---|---|---|
| Pending | pending | pending | — | Yes |
| Failed | pending | failed | failed | Yes |
| Cancelled | pending | cancelled | cancelled | Yes |
| Verified success (exact ref + amount + GHS) | **paid** | success | succeeded | Yes |
| **Forged** success (wrong provider reference) | pending | success | — | **Rejected** |
| Success but wrong amount | pending | success | — | **Rejected** |
| Success but wrong currency (USD) | pending | success | — | **Rejected** |
| Provider rejects (401 invalid key) | pending | null | — | Yes |
| Missing reference | returns `null` → `GET /payments/verify/{ref}` **404** | — | — | Yes |

Browser: `/payment/result?reference=DOES-NOT-EXIST&status=paid` → **"Payment status unavailable"**, no success screen.
Conclusion: a query parameter or a mismatched provider response **cannot** establish a successful payment; only an exact
reference+amount+currency confirmation marks an order paid. No live transaction was initiated.

---

## 7. Permission verification

| Actor | Check | Result |
|---|---|---|
| Unauthenticated | `GET /admin/staff` → 401; broadcast auth → 401 | Pass |
| Customer account | `GET /admin/staff` → 403; `GET /customer/profile` allowed for itself | Pass |
| Staff token | `GET /customer/profile` → 401 (customer/staff separation) | Pass |
| Waiter | `GET /admin/staff` → 403; `GET /admin/roles` → 403; sidebar hides Staff Management & Roles & Permissions; `/admin/staff` shows "403 — Access denied" | Pass |
| Kitchen | `orders.kitchen` authorised; `orders.waiter` denied (403) | Pass |
| Super-admin | `GET /admin/staff` → 200; all channels authorised | Pass |
| Financial permissions | Separate `financials.*` namespace retained; `financials.view` channel distinct from order channels | Pass (contract) |

Backend 401/403 responses are surfaced (deny-by-default). No permission was relaxed and no extra access was granted.

---

## 8. Regression results (actual, this round)

| Check | Command | Result |
|---|---|---|
| TypeScript | `tsc -b` | **Pass** — exit 0, 0 errors |
| Lint | `oxlint src` | **Pass** — **0 errors**, 149 warnings (unchanged) |
| Frontend tests | `node --test` (rbac, customer-management, notification-filters, reporting) | **Pass** — **56/56** |
| Production build | `npm run build` | **Pass** — built in 755 ms; SPA `.htaccess` written |
| Backend suite | `vendor/bin/phpunit` (SQLite `:memory:`, isolated from app DBs) | **1157 tests, 0 failures** once the image has `bcmath` + `gd` (see below) |

**Environment gap found (provisioning, not code):** the sandbox backend image (`Dockerfile.backend`) installs `pdo_mysql` and
`pcntl` only. The inventory/finance services call `bccomp()`, and image-upload features need `gd`. Without them the suite shows
77 errors (`Call to undefined function bccomp()`) + 22 downstream failures and 7 image-upload errors. After installing `bcmath`
and `gd` in the running container: **0 failures**, and the 7 image tests pass (`OK, 37 tests`). Recommended permanent fix: add
`bcmath` and `gd` to `Dockerfile.backend` (config Git). Zero backend source files were changed. No test was removed or weakened.

---

## 9. Browser evidence

Captured in the running app (preview browser):

- Customer portal signed in: **desktop** and **mobile 390** — identity, real order, no demo data, overflow 0.
- QR menu (valid token): **desktop 1440**, **tablet 768**, **mobile 390** — no overflow; items, "+ Add".
- QR invalid token: error banner, header "Table —", no fake table.
- Delivery checkout: full form + order summary.
- Payment result (forged `status=paid`): "Payment status unavailable".
- Waiter dashboard after live order update: order under "Confirmed".
- Kitchen dashboard after live update: order under "Cooking Now".
- Themes: **system** (resolved light), **dark** (`data-theme=dark`, body `rgb(20,17,15)`), **light** (`rgb(250,247,242)`).

A successful page load alone was not treated as proof; each workflow above carries a gesture + DOM/state assertion.

---

## 10. Outstanding limitations

| Item | Why | What closes it |
|---|---|---|
| Delivery real-time propagation | Backend channel defect: `orders.delivery` collides with `orders.{orderId}` → 500 on auth | Owner authorises a backend fix (reorder/constrain channel defs in `routes/channels.php`) |
| Live provider checkout / redirect / refund | No provider credentials; live payments forbidden | Provider sandbox run with a test key |
| Expired/revoked QR token | Needs an expired QR row | Staging fixture |
| Two simultaneous browser sessions | One preview browser available | Two-browser staging session (this round used a browser + a separate authenticated API actor) |
| Duplicate suppression / reconnection under load | Needs sustained event traffic | Staging soak test |
| `bcmath` / `gd` missing from backend image | Provisioning gap in `Dockerfile.backend` | Add both extensions to config Git |
| Invalid-token QR page still renders public menu | Minor presentation; no fake table shown | Owner decision |

---

## 11. No backend or business logic changed

- `git status` → only `frontend/src/pages/customer/CustomerLoginPage.tsx` modified; **zero** backend files.
- No controller, service, model, request, policy, middleware, route, migration, seeder, ledger, calculation, gateway, queue,
  scheduler or broadcasting-configuration file changed.
- No API contract, authentication rule or permission definition was changed. The single change restores the existing
  customer-login contract on the client.

## 12. Protected databases not accessed

- No SQL, migration, seed, reset, truncate, dump or direct connection was run against `special_delicacies_db` or `erm_db`.
- All writes/reads for this verification targeted `sd_verification_db`.
- The running stack was temporarily pointed at the test DB for browser runs and then restored; the restore re-ran the app's
  own idempotent boot (no-op migrations, `firstOrCreate` seeds), never a manual DB operation.
- No live payment was initiated and no production credentials were used.

## 13. Git working tree and diff summary

| Scope | Result |
|---|---|
| This round (source) | `frontend/src/pages/customer/CustomerLoginPage.tsx` — **+3 / −1** (identifier → email/phone mapping) |
| This round (docs) | `docs/UI-UX-FUNCTIONALITY-RECONCILIATION-REPORT.md` (this report) |
| Backend | **0 files** |
| Reconciliation under verification | `45be07a..HEAD` restored 84 pages + shared modules; preserved unchanged |
| Branch history | forward-only; no reset, clean, stash, discard, rebase, force-push, merge or deploy |

---

## 14. Final classification

### FUNCTIONALITY CONDITIONALLY RECONCILED

Progress this round: the customer portal is now **fully verified** (login/session/dashboard/profile/verification/orders/payment
history/deposits/documents/loyalty/reservations/addresses/feedback/marketing/organisations/schools/catering, with identity
separation and no demo data), the **customer-login regression is fixed**, **order and kitchen two-participant real-time updates
are browser verified**, and **payment verification, QR ordering, delivery payloads, permissions and all regression suites**
pass.

Conditional (not full) because **delivery real-time propagation remains unverified** — blocked by a genuine backend channel
defect (`orders.delivery` vs `orders.{orderId}` → 500), which this verification is not permitted to fix. The rule applies:
operational real-time workflows not fully verified ⇒ retain the conditional classification. Also outstanding: live provider
checkout/redirect (no credentials), expired-token QR, and duplicate/reconnection behaviour under sustained traffic.

Stop point reached: report written, stack restored to its original database, nothing merged or deployed.

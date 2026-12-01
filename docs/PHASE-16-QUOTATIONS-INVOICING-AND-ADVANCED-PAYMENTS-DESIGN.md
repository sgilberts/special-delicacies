# PHASE 16 — QUOTATIONS, INVOICING AND ADVANCED PAYMENTS
## P16.1 — Read-only discovery and design

**Status:** discovery complete, design approved for implementation (P16.2–P16.8)
**Baseline:** `main` at `2e8b97b` (merge of PR #29 — `finalize-reservation-policy`)
**Prepared:** 2026-11-30
**Scope authority:** Phase 16 authorisation. Phase 17 not started.

---

## 1. Existing commercial-document architecture (Stage 3)

### 1.1 Tables

| Table | Purpose |
|---|---|
| `commercial_documents` | One row per quotation / invoice / credit note. Holds recipient (`customer_id`, `organisation_id`), `document_type`, `status`, `document_number`, `issue_date`, `expiry_date`, `currency`, `subtotal`, `discount_amount`, `discount_description`, `tax_amount`, `total`, `notes`, `terms`, actor attribution (`created_by`, `updated_by`, `issued_by`), lifecycle timestamps (`issued_at`, `accepted_at`, `declined_at`, `cancelled_at`, `voided_at`, `void_reason`), promotion link (`related_document_id`), and module links (`catering_request_id`/`catering_revision`, `corporate_meal_order_id`/`corporate_revision`, `school_meal_order_id`/`school_revision`). |
| `commercial_document_lines` | Frozen line snapshot: `menu_item_id`, `description`, `detail`, `unit_of_measure`, `quantity` (3 dp), `unit_price`, `discount_amount`, `line_subtotal`, `tax_rate` (4 dp), `tax_amount`, `line_total`, `position`. |
| `commercial_document_histories` | Append-only audit trail: `action`, `from_status`, `to_status`, `metadata` (JSON snapshots), staff actor (`user_id`), customer actor (`customer_id`), IP and user agent. |
| `commercial_document_payment_schedules` | Planned instalments: `position`, `kind` (`deposit`/`instalment`/`balance`), `due_date`, `percentage` (7,4), `amount` (14,2), `notes`, `created_by`. Unique `(commercial_document_id, position)`. |

### 1.2 Numbering

`CommercialDocumentService::numberFor()` produces `QT-<YYYY>-<8-digit id>` for quotations and `INV-<YYYY>-<8-digit id>` for invoices, assigned after the row exists so the number is collision-free without a separate counter table. Credit notes are numbered by `CreditNoteService`.

### 1.3 Money handling

Every calculation runs in integer minor units inside the backend:

- `CommercialDocumentService::replaceLinesAndTotals()` converts quantity to milli-units (3 dp) and price to cents (2 dp) with `scaledInteger()`, computes `roundDivide(unitPriceCents * quantityMilli, 1000)`, applies line discount, then line tax, then document discount, and writes the totals as decimal strings with `money()`.
- `PaymentAllocationService::toMinorUnits()` / `formatMinorUnits()` are the shared conversion helpers used by every financial service.
- No floating-point arithmetic is used for a stored amount. Frontend-submitted totals are ignored: the browser only submits quantities, prices, discounts and tax rates.

### 1.4 Lifecycle

Quotation: `draft → issued → accepted | declined | expired | cancelled`.
Invoice: `draft → issued → voided` (void blocked while active allocations exist).
Credit note: created against an invoice by `CreditNoteService`, linked through `related_document_id`.

Guards already implemented:

- `issue()` requires `draft`, at least one line, and rejects a quotation whose expiry date has passed.
- `updateDraft()` only accepts `draft`.
- `customerTransition()` only accepts an `issued` quotation and marks it `expired` first if the validity date has passed.
- `staffTransition()` restricts cancel to quotations and void to issued invoices.
- `promoteQuotation()` requires an `accepted` quotation, copies line snapshots and totals, sets `related_document_id`, and returns the existing invoice on replay. The quotation itself is untouched.

### 1.5 Immutable snapshots

Issued documents are frozen by construction: the line rows hold the price/description snapshot and drafts cannot be edited after issue. `issue()` additionally appends a `snapshot` (document totals plus every line) to `commercial_document_histories`, so the issued state survives any later change to catalogue prices, delivery rates or tax settings.

### 1.6 Presentation and access

- `CommercialDocumentPresenter` builds the API payload and, for invoices with financial permission, attaches `payment_summary` from `PaymentAllocationService::summaryForDocument()`.
- `CommercialDocumentAccess::allows()` authorises a customer for a document: individual documents require `customer_id` ownership; organisation documents require an active membership **and** the organisation permission (`documents.view` / `documents.accept` / `financials.view`).
- `CommercialDocumentAccess::scopeForCustomer()` restricts list queries to the same rules, so ID manipulation cannot reach another customer's document.
- Printing is browser-native (`window.print()` with a print stylesheet) on the customer document detail page and the catering/corporate/school document surfaces. No PDF library is installed and none is required.

---

## 2. Existing payment and allocation architecture (Stage 4A)

| Table | Purpose |
|---|---|
| `payment_transactions` | Canonical receipt: `order_id`, `reservation_id`, `customer_id` **or** `organisation_id` (exactly one payer), `payment_purpose`, `transaction_reference`, `provider`, `payment_method`, `amount`, `currency`, `status`, `provider_reference`, `verified_at`, `received_at`, `confirmed_by`, `metadata`, `reporting_date`. |
| `payment_allocations` | One row per (payment, invoice, amount) allocation. |
| `payment_allocation_operations` | Groups the allocations produced by one staff operation: `payment_transaction_id`, `operation_reference` (unique → idempotency), `actor`, `reason`. |
| `payment_allocation_reversals` | Compensating record that removes an allocation from the outstanding calculation without deleting it. |

`PaymentAllocationService` is the single authority for balances:

- `invoiceOutstandingMinor()` = invoice total − active allocations − applied credit.
- `eligiblePayments()` lists only `payment_purpose = 'invoice'`, order-less, `succeeded`, verified **and** received receipts that still have uncommitted funds.
- `eligibleInvoices()` restricts candidates to the same payer and the same currency.
- `allocate()` validates the operation reference (`^[A-Za-z0-9._:-]{8,100}$`), rejects duplicate document IDs in one call, rejects non-positive amounts, locks the payment and invoice rows, and refuses over-allocation, cross-payer and cross-currency allocation.
- `reverse()` writes a reversal row and never deletes the original allocation.

Derived payment state (`unpaid` / `partially_paid` / `fully_paid`) is computed from allocations and applied credit only. No invoice carries a stored "paid" flag that a payment initiation could flip.

Gateways: Paystack, Hubtel and Kora, each verified server-side (signature + amount + currency) inside `GatewayPaymentService` / provider-specific controllers, with idempotent callback handling. No new provider is introduced in Phase 16.

---

## 3. Existing deposit and customer-credit architecture (Stage 4B)

| Table | Purpose |
|---|---|
| `payment_receipt_intents` | Classifies a standalone invoice-purpose receipt as `deposit` or `advance`, with actor snapshots and `designated_at`. |
| `staff_deposit_records` | Staff-recorded cash/transfer deposits with verification and audit. |
| `customer_credit_ledger_entries` | Append-only ledger: `designation` (payment → credit) and `application` (credit → invoice), plus `reversal` compensating entries linked by `reverses_entry_id`. |

- `DepositService` creates and verifies deposit intents against the gateway; `DepositReceiptService` is the only path that can turn a pending standalone receipt into a succeeded, credit-eligible one.
- `CustomerCreditService::designateCredit()` moves unallocated receipt funds into credit; `applyCredit()` applies credit to an issued invoice and is refused when the balance is insufficient, the payer differs, the currency differs, or the same operation reference has already been used.
- `balanceMinor()` sums the ledger; nothing is ever updated or deleted.

---

## 4. Existing refund and credit-note architecture (Stage 4C)

- `refund_requests` + `refund_events`: `requested → approved → submitting → submitted → confirmed | failed | rejected`, with provider reference, evidence and idempotency key (`providerIdempotencyKey()`).
- `RefundService::refundableMinor()` derives the refundable amount from verified receipts minus confirmed refunds, so a duplicate refund is refused at the service layer as well as by unique constraints.
- `credit_notes` are `commercial_documents` of type `credit_note` linked to the invoice; `CreditNoteService` issues them and never mutates the invoice.
- `credit_reversal_requests` handle reversal of applied credit through `CustomerCreditReversalService`, again as compensating ledger entries.

---

## 5. Current quotation and invoice workflow per hospitality module

| Module | Quotation creation | Invoice generation | Deposit / schedule | Outstanding balance |
|---|---|---|---|---|
| **Stage 3 / manual** | `POST /admin/commercial-documents` (`CommercialDocumentService::create`) | Direct draft invoice, or `POST /{id}/promote` from an accepted quotation | `PUT /{id}/payment-schedule` (`CommercialDocumentScheduleService::replace`) | `PaymentAllocationService::summaryForDocument()` |
| **Phase 12 — catering** | `CateringQuotationService` builds a quotation from the catering request items | `issueInvoice()` promotes the accepted quotation to an invoice and issues it | `CateringQuotationService::schedule()` sets the deposit/instalment schedule **on the issued invoice**; `CateringOrderService` treats the first `deposit` row as the amount that must be verified before confirmation | `CateringPresenter` exposes `payment_schedule` |
| **Phase 13 — corporate** | `CorporateQuotationService` (bespoke quotation + approval policy) | From the approved corporate order | No schedule rows created; the corporate approval policy decides confirmation | `CorporateOrderPresenter` exposes `payment_state` from the allocation service |
| **Phase 14 — school** | `SchoolQuotationService` | From the approved school order | No schedule rows created | `SchoolOrderPresenter` exposes `payment_state` |
| **Phase 15 — reservations** | `quotation_id` link on the reservation; a negotiated quotation can be attached | Through the linked quotation → promotion | Percentage-based confirmation deposit stored on the reservation (`deposit_percentage`, `deposit_required`, `amount_paid`, `payment_status`) and paid through `ReservationPaymentService`; **no schedule rows** | Derived in `ReservationPresenter::financials` |

Key finding: catering is the only module that writes schedule rows, and it does so **after** the invoice is issued. Any Phase 16 rule that forbids schedule configuration on an issued invoice would break Phase 12.

---

## 6. Existing payment-schedule capabilities

`CommercialDocumentScheduleService`:

- `replace()` replaces the whole schedule inside a transaction with a row lock on the document.
- Each row is either a fixed amount (`amount`) or a percentage of the document total (`percentage`, 4 dp, scaled integer maths). Supplying both is refused.
- Scheduled amounts must currently add up **exactly** to the document total, otherwise the request is rejected.
- `summary()` derives per-milestone `paid_amount`, `outstanding_amount` and `status` (`paid` / `partially_paid` / `overdue` / `pending`) by applying the document's settled amount in order. Schedule rows never record payment.
- Every write appends a `payment_schedule_updated` history row with the prepared rows.

---

## 7. Existing customer and staff interfaces

**Customer (`/api/v1/customer`, `EnsureCustomerAccount` + `EnsureCustomerFullyVerified`)**

- `GET /quotations`, `GET /quotations/{id}`, `/history`, `POST /accept`, `POST /decline`
- `GET /invoices`, `GET /invoices/{id}`, `/history`, `GET /invoices/{id}/payment-schedule`
- `GET /credit`, `GET /deposits`, `/deposits/options`, `POST /deposits`, `/deposits/{reference}`, `/verify`
- Catering, corporate, school and reservation sub-areas
- Frontend: `/account/documents`, `/account/documents/:type/:id` (print, accept/decline, schedule), `/account/deposits`, plus module pages.

**Staff (`/api/v1/admin`, `permission:` middleware)**

- `/admin/commercial-documents` (index, store, show, update, issue, cancel, void, promote, payment-schedule get/put, history)
- `/admin/payment-allocations` (eligible payments/invoices, preview, allocate, reverse, balance)
- `/admin/customer-credit`, `/admin/credit-notes`, `/admin/credit-reversals`, `/admin/refunds`, `/admin/deposits`, `/admin/financials`
- Catering/corporate/school/reservation workspaces
- Frontend: `AdminCommercialDocumentsPage` (create/edit/issue/void/promote + schedule editor), `AdminPaymentAllocationsPage`, `AdminCreditNotesPage`, `AdminRefundsPage`, `AdminFinancialsPage`, …

**Permissions in use (seeded by `RoleAndPermissionSeeder`)**

`commercial_documents.view|manage|issue|void`, `payment_allocations.view|manage|reverse`, `customer_credit.view|manage`, `credit_notes.view|manage`, `refunds.view|manage`, `financials.view`, plus module permissions (`catering.quotations.manage`, `orders.approve`, `reservations.financials.view`, …).

---

## 8. Existing notification and document-delivery mechanisms

- `config/mail.php` defaults to `MAIL_MAILER=log`; the sandbox sets `MAIL_MAILER=log`, and the test harness forces `MAIL_MAILER=array`.
- Two mailables exist (`AccountOtpMail`, `PasswordRecoveryMail`) plus `ReservationNotifier`, which sends plain-text mail through `Mail::raw()` inside a `try/catch` that logs and never blocks the booking.
- There is **no** commercial-document notification, no receipt delivery and no payment-reminder mechanism.
- No SMS provider is configured (`SMS_PROVIDER` empty → SMS OTP delivery refused rather than faked).
- No queue-based notification job is used for documents (`QUEUE_CONNECTION=database`).

---

## 9. Gaps requiring implementation

| # | Gap | Phase 16 requirement | Severity |
|---|---|---|---|
| G1 | Percentage milestones are computed independently and the schedule is rejected when the rounded sum differs from the total by one or two minor units. | §7.3 — "The final milestone should absorb any permitted rounding remainder rather than creating an unexplained balance." | Blocking for percentage schedules on non-divisible totals |
| G2 | A schedule can be replaced on an issued document with only a generic `payment_schedule_updated` event; the previous rows are not preserved and there is no distinction between first configuration and amendment. | §7.5 — issued terms preserved; amendments explicit and auditable; no silent rewrite | High |
| G3 | Customers have no payment history and no receipt for invoice payments; receipts exist only for standalone deposits (`PaymentReceiptIntent`). | §12 — receipts and payment history from canonical transactions | High |
| G4 | No customer delivery of issued quotations/invoices; no notification audit. | §13 | Medium |
| G5 | A reservation exposes deposit amounts but no payment-schedule view, so the shared "deposit + balance" milestone language is absent from Phase 15. | §8.3 | Medium |
| G6 | `CommercialDocument::promotedInvoice()` references `HasOne` without importing it, so the relation throws when used. | Integrity of the document foundation | Low (defect) |

Explicitly **not** gaps (already implemented, must not be rebuilt): quote→invoice promotion, immutable issue snapshots, allocation with over/cross-payer/cross-currency rejection, reversal, customer credit designation/application, refunds, credit notes, gateway verification, document access scoping, schedule derivation of paid amounts.

Out of scope for Phase 16 (later stages): financial reporting/reconciliation dashboards (Stage 4D), production planning (Phase 17), automated reminder scheduling (needs an owner-approved deadline policy), new gateways, new PDF library.

---

## 10. Proposed shared workflows

**W1 — Quotation → invoice (unchanged).** Draft → issue → customer accept/decline → promote → invoice draft → issue. Phase 16 adds a delivery notification at each `issue` step and nothing else; the state machine stays exactly as implemented.

**W2 — Staged payment on a commercial document.** Staff configure milestones (fixed or percentage) on a quotation or invoice. Percentage rows are resolved server-side against the document total in minor units; the final percentage milestone absorbs the rounding remainder. Milestones are planning data: `paid_amount` is always derived from allocations and applied credit. Amendments on a document that already has a schedule are recorded as `payment_schedule_amended` with the previous rows preserved in the history metadata and an optional reason.

**W3 — Payment → allocation → receipt.** An existing gateway receipt is verified (unchanged), then allocated to one or more eligible invoices (unchanged). The customer receipt is a *view* over the canonical payment transaction, its allocations and its credit designations — no new table, no stored receipt row.

**W4 — Reservation confirmation deposit.** Reservation keeps its own percentage-based deposit logic (unchanged). Phase 16 adds a derived two-milestone schedule to the reservation payload (`deposit` + `balance`) so the reservation surface speaks the same milestone language, without creating schedule rows or inventing policy values.

**W5 — Module-specific flows.** Catering keeps its "schedule after issue" behaviour and its first-`deposit`-row rule. Corporate and school keep their approval policies and continue to derive `payment_state` from allocations. None of them gains a new table or a duplicated calculation.

---

## 11. Proposed data-model changes

**None.** Every gap in §9 is closed by extending existing services and presenters:

- G1/G2 → `CommercialDocumentScheduleService` (existing table, existing history table).
- G3 → `CustomerPaymentHistoryService` (read model over `payment_transactions`, `payment_allocations`, `customer_credit_ledger_entries`).
- G4 → `CommercialDocumentNotifier` (existing mail configuration, logged delivery).
- G5 → `ReservationPresenter` (derived payload).
- G6 → import fix in `CommercialDocument`.

No new table, column, enum or duplicate ledger is introduced. No migration is created, so no migration can be applied to a protected database.

---

## 12. Permission requirements

No new permission is introduced; the existing matrix already covers every Phase 16 operation:

| Operation | Enforcement |
|---|---|
| View / create / edit drafts | `commercial_documents.view` / `.manage` |
| Issue documents | `commercial_documents.issue` |
| Void invoices | `commercial_documents.void` |
| Configure / amend a payment schedule | `commercial_documents.manage` (catering: `catering.quotations.manage`) |
| View payment transactions and allocations | `payment_allocations.view` |
| Allocate / reverse | `payment_allocations.manage` / `.reverse` |
| Credit and refunds | `customer_credit.*`, `credit_notes.*`, `refunds.*` |
| Customer invoices and receipts (own account) | document ownership (`customer_id`) |
| Customer invoices and receipts (organisation) | active membership **and** organisation `documents.view` / `financials.view` |
| Reservation financials | `reservations.financials.view` |

The new customer receipt endpoints therefore reuse `CommercialDocumentAccess` semantics (`financials.view` for organisation documents) rather than inventing a rule. Financial access is never implied by customer-management or order-management permission.

---

## 13. Financial-integrity controls

1. All money in integer minor units; percentages scaled to 1e6 or 1e4 integers before division; `roundDivide()` only.
2. `DB::transaction()` with `lockForUpdate()` on every financial mutation (schedule replace, allocation, reversal, credit, refund, reservation deposit).
3. Idempotency: unique `operation_reference` on allocation operations; replay-safe gateway callbacks; replayed schedule writes are ordinary audited updates.
4. Schedule rows are never payments; `paid_amount` derives from allocations and credit.
5. Issued line/total snapshots are frozen at issue; later catalogue or tax changes cannot reach them.
6. Amendments preserve the previous schedule rows in the append-only history.
7. Receipts are readable only for `succeeded` transactions that are both verified and received.
8. No cross-customer, cross-organisation, cross-currency access or allocation.
9. Nothing deletes or rewrites financial history; reversals and compensating entries only.
10. Notifications are best-effort and never mutate document or payment state.

---

## 14. Migration strategy

- No schema change is proposed, so no migration is added and no database is touched by Phase 16.
- Automated tests use in-memory SQLite; `Tests\TestCase` forces `DB_CONNECTION=sqlite` and refuses any MySQL database that is not a disposable `special_delicacies_*_test` name, with `special_delicacies`, `special_delicacies_db`, `special_delicacies_stage4a_test`, `special_delicacies_stage4a_acceptance_test`, `special_delicacies_stage4b_test` and `special_delicacies_preview_test` explicitly protected.
- MySQL 8.4 concurrency verification is opt-in through `BASE44_MYSQL_TEST_DATABASE` against a disposable test database only.
- If a future Phase 16 increment needs a column, it must be additive, indexed, foreign-keyed and reversible; that is recorded here as the standing rule.

---

## 15. Testing and acceptance strategy

| Area | Test |
|---|---|
| Percentage schedule rounding | Percentage rows on a total that is not divisible by the percentages produce milestones that sum exactly to the total, with the remainder in the final milestone |
| Fixed-amount schedule | Exact-sum rule retained; mismatch still rejected |
| Schedule amendment | Second configuration on an issued document writes `payment_schedule_amended` with the previous rows and an optional reason |
| Customer receipts | Only succeeded+verified+received invoice-purpose payments appear; pending/failed/order receipts and other customers' payments do not; organisation receipts require `financials.view` |
| Reservation schedule | Deposit-only, deposit+balance, and zero-deposit reservations produce the correct derived milestones without creating rows |
| Notifications | `Mail::fake()` proves one notification per issue and none for drafts; delivery failure cannot roll back an issue |
| Regression | Existing suites for Stage 3, 4A, 4B, 4C, Phase 12, 13, 14, 15 |
| Frontend | `tsc -b` build, customer payments page rendering, schedule amendment UI |

Acceptance requires the full backend suite plus a production frontend build; the classification in §22 of the completion report is not "accepted" — the owner decides.

---

## 16. Business decisions requiring owner approval

| ID | Decision | Current state |
|---|---|---|
| P16-DEC-01 | Reservation deposit percentages per category | 0.00% preserved as recorded in Phase 15; **not** changed |
| P16-DEC-02 | Catering deposit percentage / default schedule | Catering keeps its per-request custom terms; no default invented |
| P16-DEC-03 | Payment due-date and reminder policy for milestones | Not implemented; milestones may carry a staff-entered due date only |
| P16-DEC-04 | Late-payment or penalty policy | Not implemented |
| P16-DEC-05 | Cancellation / forfeiture of reservation deposits | Not implemented; Stage 4C refunds only |
| P16-DEC-06 | Whether document notifications are emailed automatically on issue | Implemented behind the existing mail configuration (log transport in the sandbox); owner to confirm production delivery and wording |
| P16-DEC-07 | Whether a schedule amendment on an issued document needs a mandatory reason | Optional reason recorded; owner may require it |

None of these blocks the implementation delivered in P16.2–P16.8; each is reported in the completion report.

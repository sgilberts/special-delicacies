# PHASE 11A.1 — OWNER DECISION REGISTER
**Special Delicacies Restaurant Management System**  
**Audit Verification Agent:** Codex / Antigravity  
**Audit Date:** November 30, 2026  
**Status:** Decisions Pending Owner Authorization Prior to Phase 11B

---

## 1. PURPOSE OF THIS REGISTER

In strict accordance with the non-negotiable safety rules of Phase 11A and Phase 11A.1, the audit agents must not make business policy, domain boundary, or structural architecture decisions on behalf of the project owner.

The following decisions require explicit owner review and formal approval before Phase 11B implementation commences.

---

## 2. DECISION REGISTER MATRIX

| Decision Ref | Category | Summary Decision | Recommended Option | Alternatives Considered |
| :--- | :--- | :--- | :--- | :--- |
| **DEC-01** | Routing / Defects | Register Customer & Staff Deposit Routes in `api.php` | **Option A: Register Routes Immediately** (Resolves 42 test failures) | Option B: Defer until Phase 11B core |
| **DEC-02** | Refund Architecture | Select Authoritative Refund Domain Model | **Option A: Standardize on `RefundRequest` (Batch 29)** | Option B: Revert to `Refund` (Batch 28) |
| **DEC-03** | Corporate Ordering | Add `organisation_id` to Orders Schema | **Option A: Add nullable `organisation_id` FK** | Option B: Keep orders individual-only |
| **DEC-04** | Commercial Invoicing | Bridge Orders to Commercial Documents | **Option A: Optional Quote/Invoice link on Orders** | Option B: Create duplicate billing engine |
| **DEC-05** | Food Safety | Structured Allergen & Dietary Information | **Option A: Structured dietary tags & kitchen badges** | Option B: Maintain free-text instructions |
| **DEC-06** | Reservations Scope | Phase 11B Reservation Engine & Deposit Policy | **Option A: Implement half-open interval booking engine** | Option B: Defer reservations to later phase |
| **DEC-07** | Recurring Delivery | Scheduled Delivery Architecture & Idempotency | **Option A: Implement deterministic occurrence engine** | Option B: Defer recurring programmes |
| **DEC-08** | SMS Provider | Production SMS Driver for Account OTP | **Option A: Integrate Hubtel SMS API** | Option B: Twilio / Arkesel / Email only |

---

## 3. DETAILED DECISION PROFILES

### DEC-01: Authorization to Wire Customer and Staff Deposit Routes
- **Context:** `CustomerDepositController.php`, `DepositController.php`, and `DepositService.php` are fully implemented, tested, and ready. They were inadvertently omitted from `backend/routes/api.php`, causing 42 test failures.
- **Decision Required:** Does the owner authorize adding the missing route definitions in `routes/api.php` under the customer and admin route groups as the first action of Phase 11B?
- **Option A (Recommended):** Register the routes in `routes/api.php`. This immediately restores deposit capabilities and turns 42 failing tests to green.
- **Option B:** Redesign the deposit workflow before exposing the endpoints.
- **Owner Action:** [ ] Approve Option A | [ ] Choose Option B | [ ] Other Guidance

---

### DEC-02: Selection of Authoritative Refund Architecture
- **Context:** Two conflicting refund tables exist with zero production records: `refunds` (Batch 28) and `refund_requests` + `refund_events` (Batch 29). The admin UI and `RefundController` operate on `refund_requests`, while `RefundGatewayService` contains a fallback query to `refunds`.
- **Decision Required:** Which refund model should be retained as the single source of truth?
- **Option A (Recommended):** Standardize exclusively on `RefundRequest` & `RefundEvent` (Batch 29). Align `RefundGatewayService` to reference `RefundRequest`, and safely deprecate the unused `refunds` table in a future cleanup migration.
- **Option B:** Migrate `RefundController` back to the Batch 28 `refunds` table and abandon the event-sourced `refund_requests` model.
- **Owner Action:** [ ] Approve Option A | [ ] Choose Option B | [ ] Other Guidance

---

### DEC-03: Corporate Organisation Scoping on Orders
- **Context:** The `orders` table currently only records individual `customer_id`. Corporate accounts, event catering, and school programmes cannot place orders attributable to an organisation.
- **Decision Required:** Should a nullable `organisation_id` foreign key be added to `orders` in Phase 11B?
- **Option A (Recommended):** Add nullable `organisation_id` referencing `organisations.id` on `orders`. When an authenticated customer holds appropriate organisation permissions, they may select their organisation during checkout.
- **Option B:** Maintain `orders` strictly for retail individuals and require all corporate business to be handled exclusively via `commercial_documents` (invoices).
- **Owner Action:** [ ] Approve Option A | [ ] Choose Option B | [ ] Other Guidance

---

### DEC-04: Bridging Orders to Commercial Invoices
- **Context:** High-value corporate catering and school meal contracts require itemized invoicing, payment terms, and credit ledger allocations, but food preparation still requires the kitchen/delivery state machine of the order engine.
- **Decision Required:** How should the platform unify orders with commercial invoices?
- **Option A (Recommended):** Add an optional `commercial_document_id` link to `orders`. An accepted quotation/invoice can automatically spawn kitchen orders, or fulfilled orders can be aggregated onto a monthly corporate invoice.
- **Option B:** Maintain two completely separate systems with duplicate item lines and manual re-entry.
- **Owner Action:** [ ] Approve Option A | [ ] Choose Option B | [ ] Other Guidance

---

### DEC-05: Food Safety & Structured Allergen Data
- **Context:** Currently, food allergies are entered into `order_items.special_instructions` as unformatted text, posing food safety liabilities.
- **Decision Required:** Should Phase 11B introduce structured dietary flags on `menu_items` and structured allergen declarations on `order_items`?
- **Option A (Recommended):** Add structured dietary categories (e.g. Vegetarian, Halal) and allergen flags (e.g. Peanuts, Dairy, Gluten) to `menu_items`, and require explicit customer allergy declarations during checkout that render as high-visibility warnings on the kitchen dashboard.
- **Option B:** Maintain the current unstructured free-text `special_instructions` field.
- **Owner Action:** [ ] Approve Option A | [ ] Choose Option B | [ ] Other Guidance

---

### DEC-06: Phase 11B Reservation Engine Scope & Deposit Policy
- **Context:** The application has physical table records (`restaurant_tables`), but zero reservation booking code. Prior planning recommended half-open interval availability checks and deposit snapshots.
- **Decision Required:** What reservation engine scope should be included in Phase 11B?
- **Option A (Recommended):** Build a comprehensive reservation engine featuring half-open time slots (`start <= t < end`), setup/cleanup buffers, pessimistic row locking (`SELECT ... FOR UPDATE`), and integration with `DepositService` for deposit collection.
- **Option B:** Implement a simple inquiry/request queue without real-time table availability or locking.
- **Option C:** Defer reservations until after corporate orders and recurring deliveries are stabilized.
- **Owner Action:** [ ] Approve Option A | [ ] Choose Option B | [ ] Choose Option C | [ ] Other Guidance

---

### DEC-07: Scheduled & Recurring Delivery Architecture
- **Context:** Recurring school meals and corporate lunch programmes require automated order generation without risk of duplicate billing.
- **Decision Required:** Does the owner authorize introducing a recurring schedule engine in Phase 11B?
- **Option A (Recommended):** Build a recurring schedule engine using deterministic idempotency keys `(delivery_schedule_id, delivery_date)` to prevent duplicate order generation upon job retries.
- **Option B:** Defer recurring orders and rely on manual repeat ordering by customers.
- **Owner Action:** [ ] Approve Option A | [ ] Choose Option B | [ ] Other Guidance

---

### DEC-08: Third-Party SMS Provider Selection
- **Context:** Customer phone verification and phone password resets currently throw an exception because `UnavailableSmsOtpDelivery` is a placeholder stub.
- **Decision Required:** Which production SMS provider should be integrated to handle Ghana phone numbers?
- **Option A (Recommended):** Hubtel SMS API (already widely used in Ghana with high delivery rates and local pricing in GHS).
- **Option B:** Twilio (international rates).
- **Option C:** Arkesel SMS.
- **Option D:** Disable phone OTP and rely exclusively on email verification.
- **Owner Action:** [ ] Approve Option A | [ ] Choose Option B | [ ] Choose Option C | [ ] Choose Option D

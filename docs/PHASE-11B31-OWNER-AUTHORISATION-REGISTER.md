# PHASE 11B.3.1 — OWNER AUTHORISATION REGISTER (RECONCILED)
**Special Delicacies Restaurant Management System**
**Document Type:** Reconciled Owner Authorisation Register
**Author:** Antigravity Verification Agent
**Date:** 30 November 2026
**Status:** ALL ITEMS AWAITING EXPLICIT OWNER APPROVAL

---

> **AUTHORISATION BOUNDARY**
> Previous recommendations in Phase 11A, Phase 11A.1, and Phase 11B.3 are **NOT** approvals.
> Approving **DEC-01 (Scope A)** does **NOT** authorise **Scope B** (`ISS-02`) or **Scope C** (`ISS-03`).
> Each item below requires explicit written owner selection/approval before implementation.

---

## 1. SEPARATED STAGE 11B.4 AUTHORISATION SCOPES (READY NOW)

| Scope / Decision | Exact Scope | Files Affected | DB Changes | Status |
|:---|:---|:---|:---:|:---|
| **DEC-01 / Scope 11B.4A** | Register 5 customer deposit routes (`EnsureCustomerAccount` + `EnsureCustomerFullyVerified`) and 6 staff deposit routes (`EnsureStaffAccount` + `financials.deposits.view` / `financials.deposits.manage`) | `backend/routes/api.php` | None | ⏳ **READY FOR AUTHORISATION** |
| **Scope 11B.4B (`ISS-02`)** | Align ledger immutability test assertion `'immutable'` with `CustomerCreditLedgerEntry::booted()` `'append-only'` message | `backend/tests/Feature/Stage4bRemediationTest.php:149` (or `CustomerCreditLedgerEntry.php:48`) | None | ⏳ **READY FOR SEPARATE AUTHORISATION** |
| **Scope 11B.4C (`ISS-03`)** | Check `operation_reference` uniqueness across receipts in `CustomerCreditService::classifyReceipt()` and throw `DomainException('...already used...')` | `backend/app/Services/CustomerCreditService.php:76-88` | None | ⏳ **READY FOR SEPARATE AUTHORISATION** |

---

## 2. RECONCILED ARCHITECTURAL & BUSINESS DECISIONS (`DEC-02` – `DEC-10`)

| Ref | Decision Summary | Reconciled Verification Notes | Status |
|:---:|:---|:---|:---:|
| **DEC-02** | Standardise on `RefundRequest` + `RefundEvent` (Batch 29) & deprecate `refunds` (Batch 28) | **Verified:** Must also fix `PaymentController::webhook()` (`line 90` calling missing `RefundService::applyGatewayOutcome()`) and `RefundGatewayService::parsePaystackRefundWebhook()` (`lines 117, 123` querying `Refund`). | ⏳ AWAITING APPROVAL |
| **DEC-03** | Add nullable `organisation_id` FK to `orders` | **Verified:** `orders` lacks `organisation_id`; customer/org portals and `EnsureOrganisationPermission` already exist in `api.php`. | ⏳ AWAITING APPROVAL |
| **DEC-04** | Add optional nullable `commercial_document_id` FK to `orders` | **Verified:** `CommercialDocumentService` also needs `promoteQuoteToInvoice()`. | ⏳ AWAITING APPROVAL |
| **DEC-05** | Structured allergen & dietary model (`menu_items`, `order_items`, kitchen badges) | **Verified:** Allergens currently unstructured in `special_instructions`. Recommended before 11B.7/11B.8. | ⏳ AWAITING APPROVAL |
| **DEC-06** | Reservation booking engine scope & deposit policy | **Verified:** Zero reservation schema/code exists. Requires dedicated MySQL test DB for concurrency gate G7. | ⏳ AWAITING APPROVAL |
| **DEC-07** | Recurring delivery / meal schedule engine with deterministic `(schedule_id, delivery_date)` idempotency | **Verified:** Zero recurrence schema/jobs exist. | ⏳ AWAITING APPROVAL |
| **DEC-08** | Production SMS driver selection (Hubtel / Twilio / Arkesel / Email-only) | **Verified:** `UnavailableSmsOtpDelivery` stub currently active. | ⏳ AWAITING APPROVAL |
| **DEC-09** | Retrospective formal documentation of Phase 11B.1 backup & recovery | Backup artefacts confirmed at `C:\ServBay\backups\special-delicacies\`; `PHASE-11B1-*.md` absent. | ⏳ AWAITING APPROVAL |
| **DEC-10** | Designate Phase 11A.1 documents as authoritative architecture baseline (substituting absent Phase 11B.2) | **Verified:** Zero `PHASE-11B2*` files exist anywhere in repo, brain, or backups. | ⏳ AWAITING APPROVAL |

---

## 3. OWNER SIGN-OFF CHECKLIST

Please reply with explicit written approval for whichever independent items you wish to authorise first:
- [ ] **Approve Stage 11B.4A (`DEC-01`)** — Wire customer and staff deposit routes in `backend/routes/api.php`
- [ ] **Approve Stage 11B.4B (`ISS-02`)** — Fix ledger immutability test assertion mismatch
- [ ] **Approve Stage 11B.4C (`ISS-03`)** — Fix duplicate `operation_reference` handling in `CustomerCreditService::classifyReceipt()`
- [ ] **Approve `DEC-02` through `DEC-10`** (specify chosen options)

**No implementation will begin until explicit written approval is received.**

---

*Document: `docs/PHASE-11B31-OWNER-AUTHORISATION-REGISTER.md`*
*Phase: 11B.3.1 — Roadmap Reconciliation and Stage 11B.4 Readiness Verification*

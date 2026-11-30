# Phase 11B — DEC-02 Task 6: Refund-Aware Financial Reporting Implementation Report

**Project:** Special Delicacies  
**Scope:** DEC-02 Task 6 — Refund-Aware Financial Reporting  
**Status:** Complete  
**Backend Test Suite:** 572 passed, 0 failed (3,261 assertions)

---

## 1. Summary

Updated `FinancialController::snapshot()` (`GET /api/v1/admin/financials/snapshot` and `/api/v1/admin/financials/reports`) to aggregate refund amounts directly from the canonical `refund_requests` table (`RefundRequest`) rather than relying solely on `payment_transactions.status = 'refunded'`.

All financial aggregations for confirmed refunds, pending/reserved refunds, and net retained collections are computed using integer minor-unit arithmetic (`amountToMinor()` and `minorToDecimal()`) with zero floating-point arithmetic.

---

## 2. Changes Made

### 2.1 Backend — `app/Http/Controllers/Api/V1/Admin/FinancialController.php`

1. **Canonical Refund Aggregation Subquery (`refundSubquery()`):**
   - Aggregates `refund_requests` grouped by `payment_transaction_id`.
   - `confirmed_refund_amount`: sum of `amount` where `status = 'confirmed'` (`RefundRequest::STATUS_CONFIRMED`).
   - `pending_refund_amount`: sum of `amount` where `status` is in `RefundRequest::RESERVING_STATUSES` excluding `'confirmed'` (`requested`, `approved`, `submitting`, `submitted`).
   - `confirmed_refund_count`: count of confirmed refund requests.
   - Rejected and failed refund requests are excluded from both confirmed and pending totals.
   - Does **not** query the legacy `Refund` model or `refunds` table.

2. **Snapshot Endpoint (`snapshot()`):**
   - Left-joins `refundSubquery()` onto `payment_transactions` in the `$daily` query.
   - Adds snapshot-level `refund_summary` object:
     - `gross_collected`: sum of `collected` across all days.
     - `confirmed_refund_amount`: sum of canonical confirmed refunds.
     - `pending_refund_amount`: sum of canonical pending/reserved refunds.
     - `net_retained_amount`: `max(0, gross_collected - confirmed_refund_amount)` in minor units.
   - Adds canonical fields to each `daily` row:
     - `confirmed_refund_amount`
     - `pending_refund_amount`
     - `confirmed_refund_count`
     - `net_retained` (clamped at `0.00`)
   - Preserves existing legacy fields (`refunded_amount`, `refunded_count`, `collected`, etc.) additively for backward compatibility with existing consumers and `AdminFinancialsPage.tsx`.

3. **Integer Minor-Unit Helpers:**
   - Added `amountToMinor(mixed $amount): int` and `minorToDecimal(int $minor): string` using integer division (`intdiv`) and modulo (`%`) without float arithmetic.

### 2.2 Tests — `tests/Feature/Stage4cRefundAwareFinancialReportingTest.php`

Created a dedicated 16-test feature suite (129 assertions) covering all 14 required scenarios plus structural and legacy-regression checks:
1. Payment with no refund shows zero refund fields and full net retained.
2. Confirmed partial refund reduces `net_retained` accurately.
3. Confirmed full refund yields `0.00` `net_retained`.
4. `requested` refund excluded from `confirmed_refund_amount` and included in `pending_refund_amount`.
5. `approved` refund excluded from `confirmed_refund_amount` and included in `pending_refund_amount`.
6. `submitted` refund excluded from `confirmed_refund_amount` and included in `pending_refund_amount`.
7. `failed` refund excluded from both `confirmed_refund_amount` and `pending_refund_amount`.
8. Multiple confirmed partial refunds against one payment accumulate accurately.
9. `net_retained` is clamped at `0.00` and never goes negative.
10. No double-counting when `payment_transactions.status = 'refunded'`.
11. Refund amounts are attributed to the reporting date of the underlying payment transaction.
12. Mixed confirmed and pending refunds on the same payment are separated accurately.
13. GHS minor-unit precision (e.g. `99.99 - 33.33 = 66.66`) without float rounding drift.
14. Empty snapshot returns `0.00` for all `refund_summary` fields.
15. Snapshot response structure integrity check.
16. Legacy `FinancialManagementTest` snapshot assertions continue to hold.

---

## 3. Verification

- `php artisan test tests/Feature/FinancialManagementTest.php --no-coverage`: **5 passed (22 assertions)**
- `php artisan test tests/Feature/Stage4cRefundAwareFinancialReportingTest.php --no-coverage`: **16 passed (129 assertions)**
- `php artisan test --no-coverage`: **572 passed, 0 failed (3,261 assertions)**

import assert from "node:assert/strict";
import test from "node:test";
import { combinedMoney, financialTone, financialsFromBalance, scheduleLabel } from "../src/lib/serviceFinancials.ts";

const money = (overrides) => ({
  currency: "GHS", invoices: 1, invoiced: "0.00", paid: "0.00", outstanding: "0.00",
  owing: 0, completed_owing: 0, partially_paid: 0, fully_paid: 0, ...overrides,
});

test("a completed service with a balance is never shown as settled", () => {
  const block = financialsFromBalance({ invoice_total: "5000.00", settled_amount: "2000.00", outstanding_balance: "3000.00", payment_state: "partially_paid" }, true, true);
  assert.equal(block.status_label, "Partially paid");
  assert.equal(block.outstanding, "3000.00");
  assert.equal(block.completed_with_balance, true);
  assert.notEqual(financialTone(block.status), "success");
});

test("completion and full payment together raise no balance warning", () => {
  const block = financialsFromBalance({ invoice_total: "10.00", settled_amount: "10.00", outstanding_balance: "0.00", payment_state: "fully_paid" }, true, true);
  assert.equal(block.completed_with_balance, false);
  assert.equal(financialTone(block.status), "success");
});

test("an order without an invoice owes nothing yet", () => {
  const block = financialsFromBalance({ invoice_total: "90.00", outstanding_balance: "90.00", payment_state: "unpaid" }, false, false);
  assert.deepEqual([block.status, block.outstanding], ["not_billed", "0.00"]);
});

test("section totals add up in whole pesewas", () => {
  const total = combinedMoney({
    reservations: { money: money({ paid: "0.10", outstanding: "1999.99", owing: 2 }) },
    bookings: { money: money({ paid: "0.20", outstanding: "0.01" }) },
    bulk: null,
  });
  assert.deepEqual([total.paid, total.outstanding, total.owing, total.invoices], ["0.30", "2000.00", 2, 2]);
});

test("no combined total exists without financial access", () => {
  assert.equal(combinedMoney({ reservations: { money: null }, bookings: null, bulk: null }), null);
});

test("a service date never shifts to a neighbouring day", () => {
  assert.match(scheduleLabel("2026-03-01", "18:00"), /\b1\b.*2026, 18:00/);
  assert.equal(scheduleLabel(null, null), "Not scheduled");
});

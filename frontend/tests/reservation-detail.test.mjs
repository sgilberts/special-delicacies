import assert from "node:assert/strict";
import test from "node:test";
import {
  actorLabel,
  depositChangeSummary,
  eventTypeLabel,
  financialsVisible,
  formatDate,
  formatDuration,
  hasLifecycleHistory,
  paymentStatusLabel,
  paymentStatusTone,
  reservationStatusText,
  resourceLabel,
  statusChangeText,
} from "../src/lib/reservationDetail.ts";

// Phase 15 follow-up — the staff reservation detail surface renders only what
// the API returned. These tests pin the presentation rules the modal relies on.

test("reservation durations come from the stored interval", () => {
  assert.equal(formatDuration("2026-12-08T18:00:00+00:00", "2026-12-08T23:00:00+00:00"), "5 hours");
  assert.equal(formatDuration("2026-12-08T18:00:00+00:00", "2026-12-08T19:00:00+00:00"), "1 hour");
  assert.equal(formatDuration("2026-12-08T18:00:00+00:00", "2026-12-08T19:30:00+00:00"), "1 hr 30 min");
  assert.equal(formatDuration("2026-12-08T18:00:00+00:00", "2026-12-08T18:45:00+00:00"), "45 min");
  assert.equal(formatDuration("2026-12-08T23:00:00+00:00", "2026-12-09T01:00:00+00:00"), "2 hours");
  assert.equal(formatDuration("not-a-date", "2026-12-08T18:45:00+00:00"), "—");
});

test("dates render from the stored timestamp and never from a guess", () => {
  assert.equal(formatDate(null), "—");
  assert.equal(formatDate("not-a-date"), "—");
  assert.match(formatDate("2026-12-08T18:00:00+00:00"), /2026/);
});

test("lifecycle event types use the recorded transition vocabulary", () => {
  assert.equal(eventTypeLabel("submitted"), "Booking submitted");
  assert.equal(eventTypeLabel("approved"), "Approved");
  assert.equal(eventTypeLabel("hold_expired"), "Hold expired");
  assert.equal(eventTypeLabel("deposit_changed"), "Deposit changed");
  assert.equal(eventTypeLabel("some_future_event"), "Some Future Event");
  assert.equal(eventTypeLabel(null), "Event");
});

test("an actor is only shown when the API recorded one", () => {
  assert.equal(actorLabel("staff", 7), "Staff #7");
  assert.equal(actorLabel("customer", 4), "Customer #4");
  assert.equal(actorLabel("system", null), "System");
  assert.equal(actorLabel(null, null), "Not recorded");
  assert.equal(actorLabel("", 12), "Not recorded");
});

test("status changes describe the recorded from and to statuses", () => {
  assert.equal(statusChangeText("pending", "confirmed"), "Awaiting review → Confirmed");
  assert.equal(statusChangeText(null, "confirmed"), "Confirmed");
  assert.equal(statusChangeText("pending", null), "Awaiting review");
  assert.equal(statusChangeText("confirmed", "confirmed"), "Confirmed");
  assert.equal(statusChangeText(null, null), null);
  assert.equal(reservationStatusText("awaiting_payment"), "Awaiting deposit");
  assert.equal(reservationStatusText("unmapped_status"), "Unmapped Status");
  assert.equal(reservationStatusText(null), "—");
});

test("pending and failed payments are never presented as successful", () => {
  assert.equal(paymentStatusTone("pending"), "warning");
  assert.equal(paymentStatusTone("processing"), "warning");
  assert.equal(paymentStatusTone("failed"), "danger");
  assert.equal(paymentStatusTone("reversed"), "danger");
  assert.equal(paymentStatusTone("succeeded"), "success");
  assert.equal(paymentStatusTone("verified"), "success");
  assert.equal(paymentStatusTone("mystery"), "neutral");
  assert.equal(paymentStatusLabel("requires_action"), "Requires Action");
});

test("an empty history is distinguishable from a loaded one", () => {
  assert.equal(hasLifecycleHistory({ events: [] }), false);
  assert.equal(hasLifecycleHistory({}), false);
  assert.equal(hasLifecycleHistory({ events: [{ event_type: "submitted" }] }), true);
});

test("financial sections render only when the API returned them for this role", () => {
  const financials = {
    currency: "GHS",
    price_total: "400.00",
    deposit_percentage: "25.00",
    deposit_required: "100.00",
    amount_paid: "0.00",
    deposit_outstanding: "100.00",
    balance: "400.00",
  };

  assert.equal(financialsVisible({ financials }), true);
  assert.equal(financialsVisible({ financials, financials_restricted: true }), false);
  assert.equal(financialsVisible({}), false);
});

test("deposit changes report both the old and the new policy", () => {
  assert.equal(
    depositChangeSummary(
      {
        old_percentage: "0.00",
        new_percentage: "25.00",
        old_deposit_required: "0.00",
        new_deposit_required: "100.00",
        old_price_total: "400.00",
        new_price_total: "400.00",
        reason: "Large party policy",
        actor_user_id: 3,
        created_at: "2026-12-06T10:00:00+00:00",
      },
      "GHS",
    ),
    "0.00% (GHS 0.00) → 25.00% (GHS 100.00)",
  );
});

test("the seating designation reflects the reservation mode", () => {
  assert.equal(resourceLabel({ resource_mode: "venue", tables: [], seating_areas: [] }), "Whole venue");
  assert.equal(
    resourceLabel({ resource_mode: "table", tables: [{ display_name: "Table 4" }], seating_areas: [] }),
    "Table 4",
  );
  assert.equal(resourceLabel({ resource_mode: "table", tables: [], seating_areas: [] }), "Tables");
  assert.equal(
    resourceLabel({ resource_mode: "seating_area", tables: [], seating_areas: [{ name: "Terrace" }] }),
    "Terrace",
  );
  assert.equal(resourceLabel({ resource_mode: "seating_area", tables: [], seating_areas: [] }), "Seating area");
});

import assert from "node:assert/strict";
import test from "node:test";
import { apiErrorMessage } from "../src/lib/apiErrorMessage.ts";
import { hasAnyPermission } from "../src/lib/permissionAccess.ts";
import {
  formatReservationWindow,
  reservationStatusColor,
  reservationStatusLabel,
} from "../src/lib/reservationStatus.ts";

test("a lost table allocation surfaces the backend's conflict message", () => {
  const cause = {
    response: {
      status: 409,
      data: {
        success: false,
        code: "reservation_conflict",
        message: "Table is already allocated to an overlapping reservation.",
      },
    },
  };

  assert.equal(
    apiErrorMessage(cause, "The reservation could not be saved."),
    "Table is already allocated to an overlapping reservation.",
  );
});

test("an invalid transition is reported with the backend's own wording", () => {
  const cause = {
    response: {
      status: 422,
      data: {
        success: false,
        code: "invalid_transition",
        message: "A cancelled reservation cannot be changed to confirmed.",
      },
    },
  };

  assert.equal(
    apiErrorMessage(cause, "The reservation could not be updated."),
    "A cancelled reservation cannot be changed to confirmed.",
  );
});

test("every lifecycle status has a label and a distinct tone", () => {
  const statuses = ["requested", "under_review", "confirmed", "cancelled", "completed", "no_show"];

  const labels = statuses.map((status) => reservationStatusLabel(status));
  const colours = statuses.map((status) => reservationStatusColor(status));

  assert.deepEqual(labels, ["Requested", "Under review", "Confirmed", "Cancelled", "Completed", "No-show"]);
  assert.equal(new Set(colours).size, statuses.length, "each status must be visually distinguishable");
  assert.equal(reservationStatusLabel("unknown"), "unknown");
  assert.equal(reservationStatusColor("unknown"), "var(--color-text-secondary)");
});

test("the register shows the half-open period exactly as booked", () => {
  const window = formatReservationWindow("2026-12-24", "19:00:00", "21:00:00");

  assert.match(window, /19:00–21:00$/);
  assert.match(window, /2026/);
  assert.equal(formatReservationWindow(null, null, null), "—");
});

test("reservation navigation requires a reservation permission, with super admin unrestricted", () => {
  const required = ["reservations.view", "reservations.create"];

  assert.equal(hasAnyPermission(["reservations.view"], required), true);
  assert.equal(hasAnyPermission(["reservations.create"], required), true);
  assert.equal(hasAnyPermission(["tables.view", "venues.view"], required), false);
  assert.equal(hasAnyPermission([], required), false);
  assert.equal(hasAnyPermission([], required, ["super-admin"]), true);
});

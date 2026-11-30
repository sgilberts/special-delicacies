import assert from "node:assert/strict";
import test from "node:test";
import { apiErrorMessage } from "../src/lib/apiErrorMessage.ts";
import { hasAnyPermission } from "../src/lib/permissionAccess.ts";

test("a refused venue delete surfaces the backend's own message", () => {
  const cause = {
    response: {
      status: 422,
      data: {
        success: false,
        message: "This venue cannot be deleted while it has tables or reservations. Deactivate it instead.",
      },
    },
  };

  assert.equal(
    apiErrorMessage(cause, "Failed to delete venue."),
    "This venue cannot be deleted while it has tables or reservations. Deactivate it instead.",
  );
});

test("field validation errors take precedence over the generic message", () => {
  const cause = {
    response: {
      status: 422,
      data: {
        message: "The given data was invalid.",
        errors: {
          "hours.0.closes_at": [
            "The closing time must be later than the opening time. Overnight opening hours are not supported.",
          ],
        },
      },
    },
  };

  assert.equal(
    apiErrorMessage(cause, "Failed to save operating hours."),
    "The closing time must be later than the opening time. Overnight opening hours are not supported.",
  );
});

test("an unexplained failure falls back to the caller's copy", () => {
  assert.equal(apiErrorMessage(new Error("network error"), "Failed to delete venue."), "Failed to delete venue.");
  assert.equal(
    apiErrorMessage({ response: { data: { message: "   " } } }, "Failed to delete venue."),
    "Failed to delete venue.",
  );
  assert.equal(apiErrorMessage(undefined, "Failed to delete venue."), "Failed to delete venue.");
});

test("venue navigation requires a venue permission, with super admin unrestricted", () => {
  const required = ["venues.view", "venues.create", "venues.update", "venues.configuration.manage"];

  assert.equal(hasAnyPermission(["venues.view"], required), true);
  assert.equal(hasAnyPermission(["venues.configuration.manage"], required), true);
  assert.equal(hasAnyPermission(["tables.view", "tables.manage"], required), false);
  assert.equal(hasAnyPermission([], required), false);
  assert.equal(hasAnyPermission([], required, ["super-admin"]), true);
});

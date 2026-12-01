import assert from "node:assert/strict";
import test from "node:test";
import {
  NOTIFICATION_CATEGORIES,
  NOTIFICATION_CATEGORY_LABELS,
  notificationCategoryLabel,
  notificationFilterParams,
} from "../src/lib/notificationFilters.ts";

// The categories the backend accepts (App\Models\CustomerNotification::CATEGORIES).
const BACKEND_CATEGORIES = [
  "order",
  "catering",
  "corporate",
  "school",
  "reservation",
  "document",
  "payment",
  "production",
];

const options = () => NOTIFICATION_CATEGORIES.filter((option) => option.value !== "");

// --------------------------------------------------------------- new options

test("the filter offers Payments mapped to the payment category", () => {
  const option = NOTIFICATION_CATEGORIES.find((entry) => entry.value === "payment");

  assert.equal(option?.label, "Payments");
  assert.equal(notificationFilterParams({ category: "payment", onlyUnread: false }).category, "payment");
});

test("the filter offers Kitchen & production mapped to the production category", () => {
  const option = NOTIFICATION_CATEGORIES.find((entry) => entry.value === "production");

  assert.equal(option?.label, "Kitchen & production");
  assert.equal(notificationFilterParams({ category: "production", onlyUnread: false }).category, "production");
});

// ------------------------------------------------------- category integrity

test("every option uses a category the backend already stores", () => {
  for (const option of options()) {
    assert.ok(BACKEND_CATEGORIES.includes(option.value), `unknown category: ${option.value}`);
  }
});

test("every backend category is selectable and offered only once", () => {
  const values = options().map((option) => option.value);

  assert.deepEqual([...values].sort(), [...BACKEND_CATEGORIES].sort());
  assert.equal(new Set(values).size, values.length);
});

test("payment and production notifications render their own badge labels", () => {
  assert.equal(notificationCategoryLabel("payment"), "Payment");
  assert.equal(notificationCategoryLabel("production"), "Production");
  assert.equal(notificationCategoryLabel("order"), "Order");
  assert.equal(NOTIFICATION_CATEGORY_LABELS.payment, "Payment");
});

test("an unknown category falls back to its raw value", () => {
  assert.equal(notificationCategoryLabel("unexpected"), "unexpected");
});

// ---------------------------------------------------------- query behaviour

test("All categories sends no category parameter so every notification loads", () => {
  assert.deepEqual(notificationFilterParams({ category: "", onlyUnread: false }), {
    category: undefined,
    unread: undefined,
  });
});

test("a chosen category is sent as its exact backend value", () => {
  assert.deepEqual(notificationFilterParams({ category: "payment", onlyUnread: false }), {
    category: "payment",
    unread: undefined,
  });
  assert.deepEqual(notificationFilterParams({ category: "document", onlyUnread: false }), {
    category: "document",
    unread: undefined,
  });
});

test("unread only alone keeps every category in scope", () => {
  assert.deepEqual(notificationFilterParams({ category: "", onlyUnread: true }), {
    category: undefined,
    unread: 1,
  });
});

test("unread only combines with the new category filters", () => {
  assert.deepEqual(notificationFilterParams({ category: "payment", onlyUnread: true }), {
    category: "payment",
    unread: 1,
  });
  assert.deepEqual(notificationFilterParams({ category: "production", onlyUnread: true }), {
    category: "production",
    unread: 1,
  });
});

test("unread only combines with the existing category filters", () => {
  for (const category of ["order", "catering", "corporate", "school", "reservation", "document"]) {
    assert.deepEqual(notificationFilterParams({ category, onlyUnread: true }), { category, unread: 1 });
  }
});

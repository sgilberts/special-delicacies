import assert from "node:assert/strict";
import test from "node:test";
import { CustomerAccountStore } from "../src/lib/customerAccountCore.ts";

// The customer account cache is loaded once at sign-in and then serves account
// pages from memory. These tests pin the invariants: one request per dataset,
// cache-hit navigation, per-customer isolation, logout clearing, background
// refresh and the verification gate.

function verified(id, overrides = {}) {
  return {
    id,
    name: `Customer ${id}`,
    email: `customer${id}@example.test`,
    phone: `02060000${id}`,
    email_verified_at: "2026-01-01T00:00:00Z",
    phone_verified_at: "2026-01-01T00:00:00Z",
    ...overrides,
  };
}

function harness({ profile = verified(1), fail = {}, verifiedAccount = true } = {}) {
  const calls = [];
  const store = new CustomerAccountStore(async (key) => {
    calls.push(key);
    if (fail[key]) throw fail[key];
    if (key === "profile") return verifiedAccount ? profile : { ...profile, email_verified_at: null, phone_verified_at: null };
    return { dataset: key };
  });

  return { store, calls };
}

test("bootstrap loads the account once and a second visit is a cache hit", async () => {
  const { store, calls } = harness();
  store.start(1);
  await store.bootstrap();

  const afterBootstrap = calls.length;
  assert.ok(afterBootstrap > 0);

  // Visiting an account page reads the same dataset again.
  const profile = await store.ensure("profile");
  const invoices = await store.ensure("invoices");

  assert.equal(profile.id, 1);
  assert.deepEqual(invoices, { dataset: "invoices" });
  assert.equal(calls.length, afterBootstrap, "a cached dataset must not be requested again");
  assert.equal(store.getStats().cacheHits >= 2, true);
});

test("concurrent reads of one dataset share a single request", async () => {
  let resolveFetch;
  const calls = [];
  const store = new CustomerAccountStore((key) => {
    calls.push(key);
    return new Promise((resolve) => {
      resolveFetch = () => resolve({ id: 1, name: "A", email: null, phone: "1" });
    });
  });

  store.start(1);
  const first = store.ensure("profile");
  const second = store.ensure("profile");

  assert.equal(calls.length, 1, "the second read must join the in-flight request");
  resolveFetch();
  await Promise.all([first, second]);
  assert.equal(calls.length, 1);
  assert.equal(store.getStats().deduped, 1);
});

test("a background refresh keeps the current data until the new copy arrives", async () => {
  let version = 1;
  const store = new CustomerAccountStore(async (key) => ({ key, version }));

  store.start(1);
  await store.ensure("orders");
  assert.equal(store.get("orders").version, 1);

  version = 2;
  const pending = store.ensure("orders", true);
  // The old copy is still visible while the refresh runs.
  assert.equal(store.get("orders").version, 1);
  await pending;
  assert.equal(store.get("orders").version, 2);
});

test("switching customer resets the cache so records never leak", async () => {
  const { store, calls } = harness({ profile: verified(1) });
  store.start(1);
  await store.ensure("profile");
  await store.ensure("invoices");
  assert.equal(store.get("profile").id, 1);

  // A different customer signs in: everything is discarded first.
  const before = calls.length;
  store.start(2);
  assert.equal(store.get("profile"), undefined);
  assert.equal(store.get("invoices"), undefined);

  await store.ensure("profile");
  assert.equal(calls.length, before + 1);
  assert.equal(store.getSnapshot().customerId, 2);
});

test("signing out clears every dataset", async () => {
  const { store } = harness();
  store.start(1);
  await store.bootstrap();
  assert.ok(store.get("invoices"));

  store.reset();

  assert.equal(store.getSnapshot().customerId, null);
  assert.equal(store.get("profile"), undefined);
  assert.equal(store.get("invoices"), undefined);
  assert.equal(store.get("notifications"), undefined);
});

test("a real-time signal refreshes only the dataset it names", async () => {
  const { store, calls } = harness();
  store.start(1);
  await store.bootstrap();
  calls.length = 0;

  store.applyRealtime("invoices");
  await new Promise((resolve) => setTimeout(resolve, 0));

  assert.deepEqual(calls, ["invoices"]);
});

test("a verification-gated dataset is reported as restricted, not as an error", async () => {
  const restricted = Object.assign(new Error("Forbidden"), {
    response: { status: 403, data: { code: "VERIFICATION_REQUIRED", message: "Verify your account." } },
  });
  const { store } = harness({ fail: { invoices: restricted } });

  store.start(1);
  await store.ensure("invoices").catch(() => undefined);

  const state = store.getSnapshot().datasets.invoices;
  assert.equal(state.restricted, true);
  assert.equal(state.error, "");
});

test("a transient failure keeps the last good copy on screen", async () => {
  let failNext = false;
  const store = new CustomerAccountStore(async (key) => {
    if (failNext) throw new Error("network down");
    return { key, value: "kept" };
  });

  store.start(1);
  await store.ensure("orders");

  failNext = true;
  await store.ensure("orders", true).catch(() => undefined);

  assert.deepEqual(store.get("orders"), { key: "orders", value: "kept" });
  assert.equal(store.getSnapshot().datasets.orders.status, "error");
});

test("an unverified account does not load the gated financial datasets", async () => {
  const { store, calls } = harness({ verifiedAccount: false });
  store.start(1);
  await store.bootstrap();

  for (const key of ["quotations", "invoices", "payments", "deposits", "credit"]) {
    assert.equal(calls.includes(key), false, `${key} must not be requested before verification`);
  }
  assert.equal(calls.includes("addresses"), true);
});

test("an unverified account reports the gate without spending a request", async () => {
  const calls = [];
  const store = new CustomerAccountStore(async (key) => {
    calls.push(key);
    if (key === "profile") return { ...verified(1), email_verified_at: null, phone_verified_at: null };
    return { dataset: key };
  });

  store.start(1);
  await store.ensure("profile");
  calls.length = 0;

  await store.ensure("invoices");

  assert.deepEqual(calls, [], "the gated dataset must not be requested");
  assert.equal(store.getSnapshot().datasets.invoices.restricted, true);
});

test("becoming verified loads the gated datasets through the profile signal", async () => {
  let profile = { ...verified(1), email_verified_at: null, phone_verified_at: null };
  const calls = [];
  const store = new CustomerAccountStore(async (key) => {
    calls.push(key);
    if (key === "profile") return profile;
    return { dataset: key };
  });

  store.start(1);
  await store.bootstrap();
  assert.equal(calls.includes("invoices"), false);

  // Verification completes elsewhere; the profile signal now re-reads the
  // gated datasets without a full account reload.
  profile = verified(1);
  store.applyRealtime("profile");
  await new Promise((resolve) => setTimeout(resolve, 0));
  await new Promise((resolve) => setTimeout(resolve, 0));

  assert.equal(calls.includes("invoices"), true);
});

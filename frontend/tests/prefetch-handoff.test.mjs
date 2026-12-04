import assert from "node:assert/strict";
import test from "node:test";
import { installPrefetch } from "../src/lib/prefetch.ts";

// The branded loader prepares a route's critical GET; the page that mounts when
// the loader hides must consume that response instead of fetching it again.

function fakeClient() {
  const calls = [];
  const client = {
    calls,
    get(url, config) {
      calls.push({ url, params: config?.params ?? null });
      return Promise.resolve({ data: { url, params: config?.params ?? null } });
    },
  };
  const { prefetch } = installPrefetch(client, () => "identity");
  return { client, calls, prefetch };
}

test("the page consumes the prefetched response without a second request", async () => {
  const { client, calls, prefetch } = fakeClient();

  await prefetch("/reservations/config");
  assert.equal(calls.length, 1);

  const response = await client.get("/reservations/config");
  assert.equal(calls.length, 1, "the page must not re-request the prepared read");
  assert.equal(response.data.url, "/reservations/config");
});

test("an immediate remount (Strict Mode) reuses the same response", async () => {
  const { client, calls, prefetch } = fakeClient();

  await prefetch("/customer/profile");
  await client.get("/customer/profile");
  await client.get("/customer/profile");

  assert.equal(calls.length, 1);
});

test("a different query is never served from the prepared read", async () => {
  const { client, calls, prefetch } = fakeClient();

  await prefetch("/admin/orders", { params: { page: 1, per_page: 20 } });
  assert.equal(calls.length, 1);

  await client.get("/admin/orders", { params: { page: 2, per_page: 20 } });
  assert.equal(calls.length, 2, "page 2 is a different request and must reach the network");
});

test("an unrelated URL is unaffected", async () => {
  const { client, calls, prefetch } = fakeClient();

  await prefetch("/reservations/config");
  await client.get("/menu");

  assert.deepEqual(
    calls.map((call) => call.url),
    ["/reservations/config", "/menu"],
  );
});

test("a failed prefetch is not handed to the page", async () => {
  const calls = [];
  const client = {
    get(url) {
      calls.push(url);
      return Promise.reject(new Error("offline"));
    },
  };
  const { prefetch } = installPrefetch(client, () => "identity");

  await prefetch("/reservations/config").catch(() => undefined);
  await client.get("/reservations/config").catch(() => undefined);

  assert.equal(calls.length, 2, "the page retries a failed prepared read");
});

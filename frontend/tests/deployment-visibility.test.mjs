import assert from "node:assert/strict";
import test from "node:test";
import { DEPLOYMENT_ROUTE, deploymentAvailable, isSuperAdmin } from "../src/lib/deploymentVisibility.ts";
import { PAGE_SIZE_OPTIONS } from "../src/lib/tableModel.ts";

// Deployment management is an administrator-controlled feature. These tests
// pin the two conditions that must both hold before the link or the page is
// offered: the feature is switched on, and the viewer is a Super Administrator.
// The backend applies the same two checks.

test("a super administrator sees deployment only while it is enabled", () => {
  assert.equal(deploymentAvailable(true, ["super-admin"]), true);
  assert.equal(deploymentAvailable(false, ["super-admin"]), false);
});

test("an enabled feature is still hidden from every other role", () => {
  assert.equal(deploymentAvailable(true, ["waiter-waitress"]), false);
  assert.equal(deploymentAvailable(true, ["admin"]), false);
  assert.equal(deploymentAvailable(true, []), false);
  assert.equal(deploymentAvailable(true, null), false);
  assert.equal(deploymentAvailable(true, undefined), false);
});

test("an unknown or not-yet-loaded flag never offers the page", () => {
  assert.equal(deploymentAvailable(undefined, ["super-admin"]), false);
  assert.equal(deploymentAvailable(null, ["super-admin"]), false);
});

test("role detection is exact", () => {
  assert.equal(isSuperAdmin(["super-admin"]), true);
  assert.equal(isSuperAdmin(["super-administrator"]), false);
  assert.equal(isSuperAdmin(undefined), false);
});

test("the deployment workspace lives behind the administrator shell", () => {
  assert.equal(DEPLOYMENT_ROUTE, "/admin/deployment");
  assert.ok(DEPLOYMENT_ROUTE.startsWith("/admin/"));
});

// The shared table offers a 100-rows page size; the dashboard service endpoint
// accepts up to 100. If the largest option ever exceeds the API cap, choosing it
// turns the reservation list into a 422 — the defect this contract guards.
test("the largest shared page size stays within the dashboard API limit", () => {
  assert.equal(Math.max(...PAGE_SIZE_OPTIONS), 100);
});

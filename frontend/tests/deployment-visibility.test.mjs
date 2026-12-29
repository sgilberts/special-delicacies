import assert from "node:assert/strict";
import test from "node:test";
import {
  DEPLOYMENT_ROUTE,
  canOperateDeployment,
  deploymentAvailable,
  isSuperAdmin,
} from "../src/lib/deploymentVisibility.ts";
import { PAGE_SIZE_OPTIONS } from "../src/lib/tableModel.ts";

// Deployment Settings is part of the public website: the page and its footer
// link exist whenever the backend reports the feature enabled, for every
// visitor. Operating it still needs a Super Administrator, which the backend
// enforces on every endpoint — hiding a button is never the authorisation.

test("the public page and footer link follow the backend availability flag", () => {
  assert.equal(deploymentAvailable(true), true);
  assert.equal(deploymentAvailable(false), false);
});

test("an unknown or not-yet-loaded flag never offers the page", () => {
  assert.equal(deploymentAvailable(undefined), false);
  assert.equal(deploymentAvailable(null), false);
});

test("only a super administrator may operate the page", () => {
  assert.equal(canOperateDeployment(true, ["super-admin"]), true);
  assert.equal(canOperateDeployment(true, ["admin"]), false);
  assert.equal(canOperateDeployment(true, ["waiter-waitress"]), false);
  assert.equal(canOperateDeployment(true, []), false);
  assert.equal(canOperateDeployment(true, null), false);
  assert.equal(canOperateDeployment(false, ["super-admin"]), false);
});

test("role detection is exact", () => {
  assert.equal(isSuperAdmin(["super-admin"]), true);
  assert.equal(isSuperAdmin(["super-administrator"]), false);
  assert.equal(isSuperAdmin(undefined), false);
});

test("the deployment workspace is a public route, not an admin one", () => {
  assert.equal(DEPLOYMENT_ROUTE, "/deployment-settings");
  assert.ok(!DEPLOYMENT_ROUTE.startsWith("/admin"));
});

// The shared table offers a 100-rows page size; the dashboard service endpoint
// accepts up to 100. If the largest option ever exceeds the API cap, choosing it
// turns the reservation list into a 422 — the defect this contract guards.
test("the largest shared page size stays within the dashboard API limit", () => {
  assert.equal(Math.max(...PAGE_SIZE_OPTIONS), 100);
});

import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const frontendRoot = path.resolve(__dirname, "..");

const adminLayoutSource = fs.readFileSync(
  path.join(frontendRoot, "src/components/admin/AdminLayout.tsx"),
  "utf8",
);
const appSource = fs.readFileSync(
  path.join(frontendRoot, "src/App.tsx"),
  "utf8",
);
const postbuildSource = fs.readFileSync(
  path.join(frontendRoot, "scripts/postbuild.js"),
  "utf8",
);

const sidebarDestinations = [
  "/admin",
  "/admin/financials",
  "/admin/payment-allocations",
  "/admin/customer-credit",
  "/admin/refunds",
  "/admin/credit-notes",
  "/admin/credit-reversals",
  "/admin/commercial-documents",
  "/admin/chat",
  "/admin/chat/settings",
  "/admin/customers",
  "/admin/waiter",
  "/admin/kitchen",
  "/admin/delivery",
  "/admin/orders",
  "/admin/reverb",
  "/admin/categories",
  "/admin/items",
  "/admin/tables",
  "/admin/qr-codes",
  "/admin/delivery-zones",
  "/admin/staff",
  "/admin/roles",
  "/admin/settings",
  "/admin/content",
  "/admin/audit-logs",
  "/admin/profile",
];

test("every admin sidebar destination is declared in AdminLayout.tsx", () => {
  for (const dest of sidebarDestinations) {
    assert.ok(
      adminLayoutSource.includes(`to: "${dest}"`),
      `Expected AdminLayout.tsx to contain sidebar link to ${dest}`,
    );
  }
});

test("every admin sidebar destination has a matching Route in App.tsx", () => {
  for (const dest of sidebarDestinations) {
    if (dest === "/admin") {
      assert.ok(appSource.includes("<Route index element={<AdminDashboardPage />} />"));
      continue;
    }
    const relativePath = dest.replace(/^\/admin\//, "");
    assert.ok(
      appSource.includes(`path="${relativePath}"`),
      `Expected App.tsx to declare <Route path="${relativePath}" ...>`,
    );
  }
});

test("every admin sidebar destination has a static fallback directory in scripts/postbuild.js", () => {
  for (const dest of sidebarDestinations) {
    const postbuildRoute = dest.replace(/^\//, "");
    assert.ok(
      postbuildSource.includes(`'${postbuildRoute}'`),
      `Expected scripts/postbuild.js to include '${postbuildRoute}' so direct navigation & refresh do not 404`,
    );
  }
});

test("AdminCustomersPage component exists and targets /admin/customers API", () => {
  const pagePath = path.join(frontendRoot, "src/pages/admin/AdminCustomersPage.tsx");
  assert.ok(fs.existsSync(pagePath), "AdminCustomersPage.tsx must exist");
  const pageSource = fs.readFileSync(pagePath, "utf8");
  assert.ok(pageSource.includes('"/admin/customers"'));
});

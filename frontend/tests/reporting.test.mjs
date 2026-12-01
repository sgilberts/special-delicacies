import assert from "node:assert/strict";
import test from "node:test";
import {
  REPORT_TABS,
  canExportReports,
  describeChange,
  formatCurrencyTotals,
  formatMoney,
  formatNumber,
  humanStatus,
  reportExportPath,
  reportQueryParams,
  statusTone,
  visibleReportTabs,
} from "../src/lib/reports.ts";

// ------------------------------------------------------------ tab integrity

test("every report tab is guarded by a granular reporting permission", () => {
  const keys = REPORT_TABS.map((tab) => tab.key);
  assert.equal(new Set(keys).size, keys.length, "report tabs must be unique");

  for (const tab of REPORT_TABS) {
    assert.match(tab.permission, /^reports\.[a-z_]+\.view$/, `${tab.key} needs a reports.*.view permission`);
  }
});

test("only permitted tabs are offered and super admin sees them all", () => {
  const cateringOnly = visibleReportTabs(["reports.catering.view"]);
  assert.deepEqual(cateringOnly.map((tab) => tab.key), ["catering"]);

  const operational = visibleReportTabs(["reports.production.view", "reports.delivery.view"]);
  assert.deepEqual(operational.map((tab) => tab.key), ["production", "delivery"]);

  assert.equal(visibleReportTabs([], ["super-admin"]).length, REPORT_TABS.length);
  assert.equal(visibleReportTabs([]).length, 0);
});

test("export requires the reports.export permission", () => {
  assert.equal(canExportReports(["reports.catering.view"]), false);
  assert.equal(canExportReports(["reports.catering.view", "reports.export"]), true);
  assert.equal(canExportReports([], ["super-admin"]), true);
});

// ------------------------------------------------------------- query params

test("preset periods send only the preset", () => {
  const params = reportQueryParams({ preset: "this_month", from: "2026-01-01", to: "2026-01-31" });

  assert.deepEqual(params, { preset: "this_month" });
});

test("custom periods send inclusive from and to dates", () => {
  const params = reportQueryParams({ preset: "custom", from: "2026-03-01", to: "2026-03-31" });

  assert.deepEqual(params, { preset: "custom", from: "2026-03-01", to: "2026-03-31" });
});

test("search is trimmed, the first page is implicit and empty filters are dropped", () => {
  const params = reportQueryParams({
    preset: "today",
    search: "  ACC-100  ",
    page: 1,
    perPage: 25,
    filters: { status: "issued", payment_method: "" },
  });

  assert.equal(params.search, "ACC-100");
  assert.equal(params.page, undefined);
  assert.equal(params.per_page, "25");
  assert.equal(params.filters, undefined);
  assert.equal(params.status, "issued");
  assert.equal(params.payment_method, undefined);
});

test("the export path carries the report filters but never the pagination", () => {
  const path = reportExportPath("receivables", {
    preset: "custom",
    from: "2026-03-01",
    to: "2026-03-31",
    search: "INV",
    page: 3,
    perPage: 25,
    filters: { only_outstanding: "true" },
  });

  assert.ok(path.startsWith("/admin/reports/receivables/export.csv?"));
  assert.match(path, /preset=custom/);
  assert.match(path, /from=2026-03-01/);
  assert.match(path, /to=2026-03-31/);
  assert.match(path, /search=INV/);
  assert.match(path, /only_outstanding=true/);
  assert.doesNotMatch(path, /page=/);
  assert.doesNotMatch(path, /per_page=/);
});

// ---------------------------------------------------------------- formatting

test("money keeps the row's own currency", () => {
  assert.equal(formatMoney("1234.5", "GHS"), "GH₵1,234.50");
  assert.equal(formatMoney(300, "USD"), "USD 300.00");
  assert.equal(formatMoney(null), "—");
  assert.equal(formatMoney("not-a-number"), "—");
});

test("currency totals are listed separately and never added together", () => {
  const totals = formatCurrencyTotals([
    { currency: "GHS", amount: "1200.00" },
    { currency: "USD", amount: "300.00" },
  ]);

  assert.equal(totals, "GH₵1,200.00 · USD 300.00");
  assert.equal(formatCurrencyTotals([]), "—");
});

test("counts use thousands separators", () => {
  assert.equal(formatNumber(12345), "12,345");
  assert.equal(formatNumber(null), "—");
});

// ------------------------------------------------------------- comparison UX

test("a zero baseline is described as new, not as an infinite percentage", () => {
  assert.deepEqual(describeChange({ percent: null, absolute: 4, direction: "new" }), { label: "New this period", tone: "new" });
  assert.deepEqual(describeChange({ percent: 0, absolute: 0, direction: "flat" }), { label: "No change", tone: "flat" });
});

test("a previous period produces a signed percentage", () => {
  assert.deepEqual(describeChange({ percent: 12.5, absolute: 5, direction: "up" }), { label: "+12.5%", tone: "up" });
  assert.deepEqual(describeChange({ percent: -8.25, absolute: -3, direction: "down" }), { label: "-8.3%", tone: "down" });
  assert.deepEqual(describeChange(undefined), { label: "No previous data", tone: "flat" });
});

// ------------------------------------------------------------------- labels

test("stored statuses read naturally", () => {
  assert.equal(humanStatus("pending_approval"), "Pending approval");
  assert.equal(humanStatus("collected_by_driver"), "Collected by delivery staff");
  assert.equal(humanStatus("in_transit"), "In transit");
  assert.equal(humanStatus("weird_state"), "Weird state");
  assert.equal(humanStatus(null), "—");
});

test("status tones keep settled, failed and pending states visually distinct", () => {
  assert.match(statusTone("completed"), /emerald/);
  assert.match(statusTone("failed"), /red/);
  assert.match(statusTone("requested"), /amber/);
  assert.notEqual(statusTone("completed"), statusTone("failed"));
});

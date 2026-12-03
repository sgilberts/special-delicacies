/**
 * Phase 19 — management reporting helpers.
 *
 * Pure formatting, period and permission helpers shared by the reports area.
 * They are unit-tested in tests/reporting.test.mjs.
 */

export type ReportPreset = "today" | "this_week" | "this_month" | "this_quarter" | "custom";

export const REPORT_PRESETS: ReadonlyArray<{ value: ReportPreset; label: string }> = [
  { value: "today", label: "Today" },
  { value: "this_week", label: "This week" },
  { value: "this_month", label: "This month" },
  { value: "this_quarter", label: "This quarter" },
  { value: "custom", label: "Custom" },
];

export type ReportKey =
  | "overview"
  | "catering"
  | "corporate"
  | "school"
  | "production"
  | "delivery"
  | "reservations"
  | "quotations"
  | "receivables"
  | "payments"
  | "refunds"
  | "customers"
  | "exceptions";

export type ReportTab = {
  key: ReportKey;
  label: string;
  permission: string;
  exportable: boolean;
};

/** Reporting areas, each behind its own permission. Overview and exceptions are read-only summaries. */
export const REPORT_TABS: ReadonlyArray<ReportTab> = [
  { key: "overview", label: "Overview", permission: "reports.dashboard.view", exportable: false },
  { key: "catering", label: "Event catering", permission: "reports.catering.view", exportable: true },
  { key: "corporate", label: "Corporate programmes", permission: "reports.corporate.view", exportable: true },
  { key: "school", label: "School programmes", permission: "reports.school.view", exportable: true },
  { key: "production", label: "Production", permission: "reports.production.view", exportable: true },
  { key: "delivery", label: "Delivery", permission: "reports.delivery.view", exportable: true },
  { key: "reservations", label: "Reservations", permission: "reports.reservations.view", exportable: true },
  { key: "quotations", label: "Quotations", permission: "reports.quotations.view", exportable: true },
  { key: "receivables", label: "Invoices & receivables", permission: "reports.receivables.view", exportable: true },
  { key: "payments", label: "Payments & allocations", permission: "reports.payments.view", exportable: true },
  { key: "refunds", label: "Refunds & adjustments", permission: "reports.refunds.view", exportable: true },
  { key: "customers", label: "Customer activity", permission: "reports.customers.view", exportable: true },
  { key: "exceptions", label: "Operational exceptions", permission: "reports.exceptions.view", exportable: false },
];

/** Tabs the current user may open. Super Admin sees every tab. */
export function visibleReportTabs(
  permissions: readonly string[] | null | undefined,
  roles: readonly string[] | null | undefined = [],
): ReportTab[] {
  if (roles?.includes("super-admin")) return [...REPORT_TABS];
  const granted = permissions ?? [];
  return REPORT_TABS.filter((tab) => granted.includes(tab.permission));
}

export function canExportReports(
  permissions: readonly string[] | null | undefined,
  roles: readonly string[] | null | undefined = [],
): boolean {
  return roles?.includes("super-admin") === true || (permissions ?? []).includes("reports.export");
}

export type ReportQueryState = {
  preset: ReportPreset;
  from?: string;
  to?: string;
  search?: string;
  page?: number;
  perPage?: number;
  filters?: Record<string, string | undefined>;
};

/** Query string values shared by every report endpoint. */
export function reportQueryParams(state: ReportQueryState): Record<string, string> {
  const params: Record<string, string> = { preset: state.preset };

  if (state.preset === "custom") {
    if (state.from) params.from = state.from;
    if (state.to) params.to = state.to;
  }
  if (state.search?.trim()) params.search = state.search.trim();
  if (state.page && state.page > 1) params.page = String(state.page);
  if (state.perPage) params.per_page = String(state.perPage);

  for (const [key, value] of Object.entries(state.filters ?? {})) {
    if (value) params[key] = value;
  }

  return params;
}

/** API path of a report's CSV export, using the same filters as the visible report. */
export function reportExportPath(report: ReportKey, state: ReportQueryState): string {
  const query = new URLSearchParams(reportQueryParams({ ...state, page: undefined, perPage: undefined })).toString();

  return `/admin/reports/${report}/export.csv${query ? `?${query}` : ""}`;
}

export type CurrencyRow = { currency: string; amount: string };

export type MetricChange = {
  percent: number | null;
  absolute: number;
  direction: "up" | "down" | "flat" | "new";
};

export type OverviewMetric = {
  key: string;
  label: string;
  definition: string;
  format: "count" | "money";
  value: number | CurrencyRow[];
  previous: number | CurrencyRow[];
  change?: MetricChange;
};

export type ReportPagination = { page: number; per_page: number; total: number; last_page: number };

export type PeriodMeta = {
  preset: string;
  from: string;
  to: string;
  label: string;
  days: number;
  timezone: string;
  previous: { from: string; to: string; label: string };
};

const CURRENCY_SYMBOLS: Record<string, string> = { GHS: "GH₵" };

/** Two-decimal money in the row's own currency. Never converts. */
export function formatMoney(amount: string | number | null | undefined, currency = "GHS"): string {
  if (amount === null || amount === undefined || amount === "") return "—";
  const value = typeof amount === "number" ? amount : Number(amount);
  if (!Number.isFinite(value)) return "—";

  const symbol = CURRENCY_SYMBOLS[currency.toUpperCase()];
  const formatted = new Intl.NumberFormat("en-GH", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(value);

  return symbol ? `${symbol}${formatted}` : `${currency.toUpperCase()} ${formatted}`;
}

/** Currency-separated totals as one readable line; separate currencies stay separate. */
export function formatCurrencyTotals(rows: ReadonlyArray<CurrencyRow> | null | undefined): string {
  if (!rows || rows.length === 0) return "—";

  return rows.map((row) => formatMoney(row.amount, row.currency)).join(" · ");
}

export function formatNumber(value: number | string | null | undefined): string {
  if (value === null || value === undefined || value === "") return "—";
  const parsed = typeof value === "number" ? value : Number(value);

  return Number.isFinite(parsed) ? new Intl.NumberFormat("en-GH").format(parsed) : "—";
}

/** Previous-period change, with an explicit zero-baseline case instead of an infinite percentage. */
export function describeChange(change: MetricChange | null | undefined): { label: string; tone: "up" | "down" | "flat" | "new" } {
  if (!change) return { label: "No previous data", tone: "flat" };
  if (change.direction === "new") return { label: "New this period", tone: "new" };
  if (change.direction === "flat") return { label: "No change", tone: "flat" };

  const sign = change.direction === "up" ? "+" : "";
  const percent = change.percent === null ? "—" : `${sign}${change.percent.toFixed(1)}%`;

  return { label: percent, tone: change.direction };
}

const STATUS_LABELS: Record<string, string> = {
  pending_approval: "Pending approval",
  awaiting_payment: "Awaiting payment",
  awaiting_clarification: "Awaiting clarification",
  quotation_preparation: "Quotation in preparation",
  quotation_issued: "Quotation issued",
  under_review: "Under review",
  partially_paid: "Partially paid",
  fully_paid: "Fully paid",
  collected_by_driver: "Collected by delivery staff",
  ready_for_collection: "Ready for collection",
  ready_for_dispatch: "Ready for dispatch",
  ready_for_packaging: "Ready for packaging",
  preparation_completed: "Preparation completed",
  awaiting_dispatch: "Awaiting dispatch",
  in_transit: "In transit",
};

/** Readable label for a stored status value. */
export function humanStatus(status: string | null | undefined): string {
  if (!status) return "—";
  if (STATUS_LABELS[status]) return STATUS_LABELS[status];

  const words = status.replace(/_/g, " ");

  return words.charAt(0).toUpperCase() + words.slice(1);
}

export function formatReportDate(value: string | null | undefined): string {
  if (!value) return "—";
  const parsed = new Date(value.length <= 10 ? `${value}T00:00:00Z` : value);
  if (Number.isNaN(parsed.getTime())) return "—";

  return new Intl.DateTimeFormat("en-GH", { dateStyle: "medium", timeZone: "UTC" }).format(parsed);
}

/** Tone classes for a status pill, kept within the app's existing palette. */
export function statusTone(status: string | null | undefined): string {
  if (!status) return "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]";
  if (["completed", "confirmed", "delivered", "accepted", "succeeded", "fully_paid", "approved"].includes(status)) {
    return "bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200";
  }
  if (["cancelled", "declined", "rejected", "failed", "expired", "voided"].includes(status)) {
    return "bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200";
  }
  if (["pending", "pending_approval", "awaiting_payment", "requested", "submitted", "partially_paid"].includes(status)) {
    return "bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-100";
  }

  return "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]";
}

export function asNumber(value: unknown): number {
  return typeof value === "number" && Number.isFinite(value) ? value : 0;
}

export function asString(value: unknown): string {
  return typeof value === "string" ? value : "";
}

export function asCurrencyRows(value: unknown): CurrencyRow[] {
  return Array.isArray(value)
    ? value.filter((row): row is CurrencyRow => typeof row === "object" && row !== null && "currency" in row && "amount" in row)
    : [];
}

export function asRecord(value: unknown): Record<string, unknown> {
  return typeof value === "object" && value !== null ? (value as Record<string, unknown>) : {};
}

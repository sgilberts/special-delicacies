export type ReportPreset = "today" | "this_week" | "this_month" | "this_quarter" | "custom";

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

export const REPORT_PRESETS: Array<{ value: ReportPreset; label: string }> = [
  { value: "today", label: "Today" },
  { value: "this_week", label: "This week" },
  { value: "this_month", label: "This month" },
  { value: "this_quarter", label: "This quarter" },
  { value: "custom", label: "Custom" },
];

export interface PeriodMeta {
  preset: ReportPreset;
  label: string;
  from: string;
  to: string;
  timezone: string;
  previous: {
    label: string;
    from: string;
    to: string;
  };
}

export interface ReportPagination {
  page: number;
  last_page: number;
  total: number;
  per_page: number;
}

export interface OverviewMetric {
  key: string;
  label: string;
  definition: string;
  format: "number" | "money";
  value: unknown;
  previous: unknown;
  change: number | null;
}

export function asRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === "object" && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : {};
}

export function asString(value: unknown): string {
  return typeof value === "string" ? value : value === null || value === undefined ? "" : String(value);
}

export function asNumber(value: unknown): number {
  const n = Number(value);
  return Number.isFinite(n) ? n : 0;
}

export function asCurrencyRows(value: unknown): Array<{ currency: string; amount: string }> {
  if (!Array.isArray(value)) return [];
  return value
    .filter((item): item is Record<string, unknown> => Boolean(item && typeof item === "object"))
    .map((item) => ({
      currency: asString(item.currency) || "GHS",
      amount: asString(item.amount) || "0.00",
    }));
}

export function formatNumber(value: number): string {
  return Number.isFinite(value) ? value.toLocaleString() : "0";
}

export function formatMoney(amount: string | number, currency = "GHS"): string {
  const num = Number(amount ?? 0);
  const symbol = currency === "GHS" ? "GH₵" : currency;
  return `${symbol} ${Number.isFinite(num) ? num.toFixed(2) : "0.00"}`;
}

export function formatCurrencyTotals(rows: Array<{ currency: string; amount: string }>): string {
  if (rows.length === 0) return "GH₵ 0.00";
  return rows.map((row) => formatMoney(row.amount, row.currency)).join(" · ");
}

export function formatReportDate(value: string | null | undefined): string {
  if (!value) return "—";
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? "—" : d.toLocaleDateString(undefined, { day: "2-digit", month: "short", year: "numeric" });
}

export function humanStatus(status: string): string {
  return status ? status.replace(/[_-]+/g, " ").replace(/\b\w/g, (m) => m.toUpperCase()) : "—";
}

export function statusTone(status: string): string {
  const s = status.toLowerCase();
  if (["active", "paid", "completed", "approved", "accepted", "confirmed"].includes(s)) {
    return "bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200";
  }
  if (["pending", "awaiting", "issued", "quoted", "preparing"].includes(s)) {
    return "bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200";
  }
  if (["cancelled", "declined", "failed", "overdue"].includes(s)) {
    return "bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-200";
  }
  return "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]";
}

export function describeChange(change: number | null | undefined): {
  label: string;
  tone: "up" | "down" | "flat" | "new";
} {
  if (change === null || change === undefined) return { label: "New", tone: "new" };
  if (change > 0) return { label: `+${change.toFixed(1)}%`, tone: "up" };
  if (change < 0) return { label: `${change.toFixed(1)}%`, tone: "down" };
  return { label: "0.0%", tone: "flat" };
}

export function reportQueryParams(opts: {
  preset: ReportPreset;
  from?: string;
  to?: string;
  search?: string;
  page?: number;
  perPage?: number;
  filters?: Record<string, string>;
}): Record<string, string | number> {
  const params: Record<string, string | number> = { preset: opts.preset };
  if (opts.preset === "custom") {
    if (opts.from) params.from = opts.from;
    if (opts.to) params.to = opts.to;
  }
  if (opts.search) params.search = opts.search;
  if (opts.page) params.page = opts.page;
  if (opts.perPage) params.per_page = opts.perPage;
  if (opts.filters) {
    for (const [k, v] of Object.entries(opts.filters)) {
      if (v) params[k] = v;
    }
  }
  return params;
}

export function reportExportPath(
  report: ReportKey,
  opts: {
    preset: ReportPreset;
    from?: string;
    to?: string;
    search?: string;
    filters?: Record<string, string>;
  },
): string {
  const qs = new URLSearchParams();
  const params = reportQueryParams(opts);
  for (const [k, v] of Object.entries(params)) {
    qs.set(k, String(v));
  }
  return `/admin/reports/${report}/export?${qs.toString()}`;
}

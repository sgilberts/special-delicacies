export type Tone = "neutral" | "success" | "warning" | "danger" | "info";

export interface PageMeta {
  current_page: number;
  last_page: number;
  total: number;
  per_page?: number;
}

export function formatMoney(amount: string | number | null | undefined, currency = "GHS"): string {
  const num = Number(amount ?? 0);
  const symbol = currency === "GHS" ? "GH₵" : currency;
  return `${symbol} ${Number.isFinite(num) ? num.toFixed(2) : "0.00"}`;
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return "—";
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? "—" : d.toLocaleDateString(undefined, { day: "2-digit", month: "short", year: "numeric" });
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return "—";
  const d = new Date(value);
  return Number.isNaN(d.getTime())
    ? "—"
    : d.toLocaleString(undefined, { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
}

export function humanize(value: string | null | undefined): string {
  if (!value) return "—";
  return value.replace(/[_-]+/g, " ").replace(/\b\w/g, (m) => m.toUpperCase());
}

export function statusTone(status: string | null | undefined): Tone {
  const normalized = (status ?? "").toLowerCase();
  if (["active", "approved", "completed", "paid", "verified", "succeeded", "confirmed", "posted"].includes(normalized)) {
    return "success";
  }
  if (["pending", "draft", "awaiting", "processing", "preparing", "in_progress"].includes(normalized)) {
    return "warning";
  }
  if (["cancelled", "rejected", "failed", "overdue", "expired", "low", "critical"].includes(normalized)) {
    return "danger";
  }
  if (["dispatched", "out_for_delivery", "ready", "issued"].includes(normalized)) {
    return "info";
  }
  return "neutral";
}

export function apiMessage(cause: unknown, fallback = "An unexpected error occurred."): string {
  const response = (cause as { response?: { data?: { message?: string } } })?.response;
  return response?.data?.message ?? fallback;
}

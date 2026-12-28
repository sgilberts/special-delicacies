import type { FinancialStatus, ServiceFinancials, ServiceKind, ServiceMoney, ServiceSummary } from "../types/services.ts";

type Tone = "neutral" | "success" | "warning" | "danger";

export const FINANCIAL_LABELS: Record<FinancialStatus, string> = {
  not_billed: "Not billed yet",
  unpaid: "Unpaid",
  deposit_paid: "Deposit paid",
  partially_paid: "Partially paid",
  fully_paid: "Fully paid",
  refunded: "Refunded",
};

export function financialTone(status: FinancialStatus): Tone {
  if (status === "fully_paid") return "success";
  if (status === "unpaid") return "danger";
  if (status === "deposit_paid" || status === "partially_paid") return "warning";
  return "neutral";
}

/** The invoice balance block of a corporate or school order, in the shared shape. */
export function financialsFromBalance(
  balance: { invoice_total: string; settled_amount?: string; outstanding_balance: string; payment_state: string },
  invoiced: boolean,
  completed: boolean,
): ServiceFinancials {
  const status = (invoiced ? balance.payment_state : "not_billed") as FinancialStatus;
  return {
    currency: "GHS",
    status,
    status_label: FINANCIAL_LABELS[status] ?? status,
    total: balance.invoice_total,
    deposit: "0.00",
    paid: balance.settled_amount ?? "0.00",
    refunded: "0.00",
    outstanding: invoiced ? balance.outstanding_balance : "0.00",
    service_completed: completed,
    completed_with_balance: completed && invoiced && Number(balance.outstanding_balance) > 0,
  };
}

const minor = (amount: string): number => {
  const [whole, fraction = ""] = amount.split(".");
  return Number(whole) * 100 + Number(fraction.padEnd(2, "0").slice(0, 2));
};

/** Add the server's section totals together, in whole pesewas. */
export function combinedMoney(sections: ServiceSummary["sections"]): ServiceMoney | null {
  const parts = (Object.keys(sections) as ServiceKind[]).map((kind) => sections[kind]?.money).filter((money): money is ServiceMoney => Boolean(money));
  if (parts.length === 0) return null;
  const amount = (field: "invoiced" | "paid" | "outstanding") => {
    const total = parts.reduce((sum, part) => sum + minor(part[field]), 0);
    return `${Math.floor(total / 100)}.${String(total % 100).padStart(2, "0")}`;
  };
  const count = (field: "invoices" | "owing" | "completed_owing" | "partially_paid" | "fully_paid") =>
    parts.reduce((sum, part) => sum + part[field], 0);
  return {
    currency: parts[0].currency,
    invoiced: amount("invoiced"),
    paid: amount("paid"),
    outstanding: amount("outstanding"),
    invoices: count("invoices"),
    owing: count("owing"),
    completed_owing: count("completed_owing"),
    partially_paid: count("partially_paid"),
    fully_paid: count("fully_paid"),
  };
}

export function scheduleLabel(date: string | null, time: string | null): string {
  if (!date) return "Not scheduled";
  // The date has no time zone; build it from parts so it never shifts a day.
  const [year, month, day] = date.split("-").map(Number);
  const label = new Date(year, month - 1, day).toLocaleDateString(undefined, { day: "numeric", month: "short", year: "numeric" });
  return time ? `${label}, ${time}` : label;
}

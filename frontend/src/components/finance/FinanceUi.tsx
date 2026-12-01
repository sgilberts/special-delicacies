import type { ReactNode } from "react";
import { AlertTriangle } from "lucide-react";
import { formatMoney } from "@/lib/inventory";

// Phase 25 — presentation-only helpers shared by the financial management
// screens. The generic primitives come from the established administrative UI
// kit so the pages inherit the universal design system.

export {
  buttonPrimary,
  buttonSecondary,
  buttonDanger,
  inputClass,
  EmptyState,
  ErrorBanner,
  Field,
  LoadingState,
  Modal,
  PageHeader,
  Pager,
  Panel,
  StatCard,
  StatusPill,
  Tabs,
  TableShell,
  Td,
  Th,
} from "@/components/inventory/InventoryUi";

export { formatDate, formatDateTime, humanize, statusTone, apiMessage, formatMoney } from "@/lib/inventory";

/** Currency-aware totals. Currencies are never added together. */
export function CurrencyTotals({
  rows,
  label,
  empty = "No amounts recorded",
}: {
  rows: { currency: string; amount: string }[];
  label?: string;
  empty?: string;
}) {
  if (rows.length === 0) {
    return <p className="text-sm text-[var(--color-text-secondary)]">{empty}</p>;
  }

  return (
    <div className="space-y-1">
      {label && <p className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">{label}</p>}
      {rows.map((row) => (
        <p key={row.currency} className="text-lg font-semibold text-[var(--color-text)]">
          {formatMoney(row.amount, row.currency)}
        </p>
      ))}
    </div>
  );
}

/** A policy or definition note that must stay visible next to the figures. */
export function PolicyBanner({ title, lines, tone = "warning" }: { title: string; lines: string[]; tone?: "warning" | "info" }) {
  const palette =
    tone === "warning"
      ? "border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100"
      : "border-sky-300 bg-sky-50 text-sky-900 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-100";

  return (
    <div className={`rounded-2xl border p-4 ${palette}`} role="note">
      <p className="flex items-center gap-2 text-sm font-semibold">
        <AlertTriangle className="h-4 w-4 shrink-0" aria-hidden="true" />
        {title}
      </p>
      <ul className="mt-2 space-y-1 text-xs leading-relaxed">
        {lines.map((line) => (
          <li key={line}>{line}</li>
        ))}
      </ul>
    </div>
  );
}

/** Calculation definitions returned by the backend, shown with the report. */
export function Definitions({ definitions }: { definitions: Record<string, string> }) {
  const entries = Object.entries(definitions ?? {});
  if (entries.length === 0) return null;

  return (
    <details className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-4">
      <summary className="cursor-pointer text-sm font-semibold text-[var(--color-text)]">How these figures are calculated</summary>
      <dl className="mt-3 space-y-2 text-xs text-[var(--color-text-secondary)]">
        {entries.map(([key, value]) => (
          <div key={key}>
            <dt className="font-semibold text-[var(--color-text)]">{key.replace(/_/g, " ")}</dt>
            <dd>{value}</dd>
          </div>
        ))}
      </dl>
    </details>
  );
}

/** Small labelled figure used inside panels. */
export function Figure({ label, value, hint }: { label: string; value: ReactNode; hint?: string }) {
  return (
    <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3">
      <p className="text-[11px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">{label}</p>
      <p className="mt-1 text-lg font-semibold text-[var(--color-text)]">{value}</p>
      {hint && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{hint}</p>}
    </div>
  );
}

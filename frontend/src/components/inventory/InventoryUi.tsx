import type { ReactNode } from "react";
import { AlertCircle, Loader2, X } from "lucide-react";
import type { PageMeta, Tone } from "@/lib/inventory";

// Phase 21 — shared presentation primitives for the inventory, procurement and
// supplier screens. Layout only: no business logic lives here.

export const inputClass = "sd-input";

export const buttonPrimary = "sd-btn sd-btn--primary sd-btn--sm";

export const buttonSecondary = "sd-btn sd-btn--secondary sd-btn--sm";

export const buttonDanger = "sd-btn sd-btn--danger sd-btn--sm";

const TONE_CLASSES: Record<Tone, string> = {
  neutral: "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]",
  success: "bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]",
  warning: "bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] text-[var(--color-warning)]",
  danger: "bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]",
  info: "bg-[color-mix(in_srgb,var(--color-receipt-read)_12%,transparent)] text-[var(--color-receipt-read)]",
};

export function StatusPill({ label, tone = "neutral" }: { label: string; tone?: Tone }) {
  return (
    <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide ${TONE_CLASSES[tone]}`}>
      <span className="h-1.5 w-1.5 rounded-full bg-current" aria-hidden="true" />
      {label}
    </span>
  );
}

export function PageHeader({ title, subtitle, actions }: { title: string; subtitle?: string; actions?: ReactNode }) {
  return (
    <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
      <div className="min-w-0">
        <h1 className="sd-headline-lg text-[var(--color-text)]">{title}</h1>
        {subtitle && <p className="sd-body mt-1 text-[var(--color-text-secondary)]">{subtitle}</p>}
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>
  );
}

export function Panel({ children, className = "" }: { children: ReactNode; className?: string }) {
  return <section className={`sd-panel ${className}`}>{children}</section>;
}

export function Tabs<T extends string>({ tabs, active, onChange }: { tabs: { key: T; label: string }[]; active: T; onChange: (key: T) => void }) {
  return (
    <div className="sd-tabs mb-4" role="tablist">
      {tabs.map((tab) => (
        <button
          key={tab.key}
          type="button"
          role="tab"
          aria-selected={active === tab.key}
          onClick={() => onChange(tab.key)}
          className="sd-tab"
        >
          {tab.label}
        </button>
      ))}
    </div>
  );
}

export function Field({ label, children, hint }: { label: string; children: ReactNode; hint?: string }) {
  return (
    <label className="block">
      <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</span>
      {children}
      {hint && <span className="mt-1 block text-xs text-[var(--color-text-secondary)]">{hint}</span>}
    </label>
  );
}

export function ErrorBanner({ message }: { message: string }) {
  if (!message) return null;
  return (
    <div
      role="alert"
      className="mb-4 flex items-start gap-2 rounded-[var(--radius-md)] border border-[color-mix(in_srgb,var(--color-danger)_35%,transparent)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] px-4 py-3 text-sm text-[var(--color-danger)]"
    >
      <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
      <span>{message}</span>
    </div>
  );
}

export function EmptyState({ message }: { message: string }) {
  return <p className="py-8 text-center text-sm text-[var(--color-text-secondary)]">{message}</p>;
}

export function LoadingState({ label = "Loading…" }: { label?: string }) {
  return (
    <div className="flex items-center justify-center gap-2 py-8 text-sm text-[var(--color-text-secondary)]">
      <Loader2 className="h-4 w-4 animate-spin" />
      {label}
    </div>
  );
}

export function Pager({ meta, onPage }: { meta: PageMeta | null; onPage: (page: number) => void }) {
  if (!meta || meta.last_page <= 1) return null;
  return (
    <div className="mt-3 flex items-center justify-between gap-2 text-xs text-[var(--color-text-secondary)]">
      <span>
        Page {meta.current_page} of {meta.last_page} · {meta.total} record{meta.total === 1 ? "" : "s"}
      </span>
      <div className="flex gap-2">
        <button type="button" className={buttonSecondary} disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)}>
          Previous
        </button>
        <button type="button" className={buttonSecondary} disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)}>
          Next
        </button>
      </div>
    </div>
  );
}

export function TableShell({ children }: { children: ReactNode }) {
  return (
    <div className="sd-table-wrap">
      <table className="sd-table">{children}</table>
    </div>
  );
}

export function Th({ children, className = "" }: { children?: ReactNode; className?: string }) {
  return <th className={className}>{children}</th>;
}

export function Td({ children, className = "", label }: { children?: ReactNode; className?: string; label?: string }) {
  return (
    <td className={className} data-label={label}>
      {children}
    </td>
  );
}

export function Modal({ title, onClose, children, footer, wide = false }: { title: string; onClose: () => void; children: ReactNode; footer?: ReactNode; wide?: boolean }) {
  return (
    <div className="sd-overlay" role="presentation" onClick={onClose}>
      <div
        role="dialog"
        aria-modal="true"
        aria-label={title}
        className={`sd-sheet ${wide ? "sd-sheet--wide" : ""}`}
        onClick={(event) => event.stopPropagation()}
      >
        <div className="sd-sheet__handle" aria-hidden="true" />
        <div className="sd-sheet__header">
          <h2 className="sd-headline-sm flex-1 text-[var(--color-text)]">{title}</h2>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close"
            className="grid h-11 w-11 place-items-center rounded-full bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
          >
            <X className="h-4 w-4" />
          </button>
        </div>
        <div className="sd-sheet__body">{children}</div>
        {footer && <div className="sd-sheet__footer">{footer}</div>}
      </div>
    </div>
  );
}

export function StatCard({ label, value, hint, tone = "neutral" }: { label: string; value: string | number; hint?: string; tone?: Tone }) {
  return (
    <div className="sd-card p-4">
      <p className="sd-label-sm uppercase tracking-[0.1em] text-[var(--color-text-secondary)]">{label}</p>
      <p className="mt-1 font-display text-2xl font-extrabold tracking-[-0.5px] text-[var(--color-text)]">{value}</p>
      {hint && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{hint}</p>}
      <span className={`mt-3 block h-1 w-10 rounded-full ${TONE_CLASSES[tone]}`} />
    </div>
  );
}

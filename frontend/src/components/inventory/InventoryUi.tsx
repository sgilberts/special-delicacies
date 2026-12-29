import { useEffect, useRef, type ReactNode } from "react";
import { AlertCircle, Loader2, X } from "lucide-react";
import type { PageMeta, Tone } from "@/lib/inventory";
import { FOCUSABLE_SELECTOR, nextFocusIndex } from "@/lib/dialogFocus";
import Tooltip from "@/components/ui/Tooltip";

export const inputClass =
  "w-full min-h-[42px] rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] px-3.5 py-2 text-sm text-[var(--color-text)] outline-none transition-colors focus:border-[var(--color-accent)] focus:ring-2 focus:ring-[var(--color-focus-ring)]";

export const buttonPrimary =
  "inline-flex min-h-[42px] items-center justify-center gap-2 rounded-xl bg-[var(--color-accent)] px-4 py-2 text-sm font-bold text-[var(--color-on-accent)] shadow-sm transition-all hover:bg-[var(--color-accent-hover)] active:scale-[0.98] disabled:opacity-50";

export const buttonSecondary =
  "inline-flex min-h-[42px] items-center justify-center gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-4 py-2 text-sm font-semibold text-[var(--color-text)] transition-colors hover:bg-[var(--color-surface-secondary)] active:scale-[0.98] disabled:opacity-50";

export const buttonDanger =
  "inline-flex min-h-[42px] items-center justify-center gap-2 rounded-xl bg-[var(--color-danger)] px-4 py-2 text-sm font-bold text-white transition-opacity hover:opacity-90 active:scale-[0.98] disabled:opacity-50";

const TONE_CLASSES: Record<Tone, { badge: string; dot: string; bar: string }> = {
  neutral: {
    badge: "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)] border-[var(--color-border)]",
    dot: "bg-[var(--color-text-secondary)]",
    bar: "bg-[var(--color-accent)]",
  },
  success: {
    badge: "bg-emerald-500/12 text-emerald-700 dark:text-emerald-300 border-emerald-500/25",
    dot: "bg-emerald-500",
    bar: "bg-emerald-500",
  },
  warning: {
    badge: "bg-amber-500/12 text-amber-800 dark:text-amber-300 border-amber-500/25",
    dot: "bg-amber-500",
    bar: "bg-amber-500",
  },
  danger: {
    badge: "bg-rose-500/12 text-rose-700 dark:text-rose-300 border-rose-500/25",
    dot: "bg-rose-500",
    bar: "bg-rose-500",
  },
  info: {
    badge: "bg-cyan-500/12 text-cyan-800 dark:text-cyan-300 border-cyan-500/25",
    dot: "bg-cyan-500",
    bar: "bg-cyan-500",
  },
};

export function StatusPill({ label, tone = "neutral" }: { label: string; tone?: Tone }) {
  const style = TONE_CLASSES[tone];
  return (
    <span className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-bold uppercase tracking-wider ${style.badge}`}>
      <span className={`h-1.5 w-1.5 rounded-full ${style.dot}`} aria-hidden="true" />
      {label}
    </span>
  );
}

export function PageHeader({ title, subtitle, actions }: { title: string; subtitle?: string; actions?: ReactNode }) {
  return (
    <div className="mb-6 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <h1 className="font-display text-2xl sm:text-[1.75rem] font-extrabold tracking-tight text-[var(--color-text)]">
          {title}
        </h1>
        {subtitle && (
          <p className="mt-1 text-sm leading-relaxed text-[var(--color-text-secondary)]">
            {subtitle}
          </p>
        )}
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>
  );
}

export function Panel({ children, className = "" }: { children: ReactNode; className?: string }) {
  return (
    <section className={`rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 shadow-[var(--shadow-sm)] sm:p-5 ${className}`}>
      {children}
    </section>
  );
}

export function Tabs<T extends string>({ tabs, active, onChange }: { tabs: { key: T; label: string }[]; active: T; onChange: (key: T) => void }) {
  return (
    <div className="mb-5 flex gap-1.5 overflow-x-auto no-scrollbar rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-1.5">
      {tabs.map((tab) => (
        <button
          key={tab.key}
          type="button"
          onClick={() => onChange(tab.key)}
          className={`whitespace-nowrap rounded-xl px-3.5 py-2 text-xs sm:text-sm font-bold transition-all ${
            active === tab.key
              ? "bg-[var(--color-surface)] text-[var(--color-accent)] shadow-sm"
              : "text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
          }`}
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
      <span className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
        {label}
      </span>
      {children}
      {hint && <span className="mt-1 block text-xs text-[var(--color-text-secondary)]">{hint}</span>}
    </label>
  );
}

export function ErrorBanner({ message }: { message: string }) {
  if (!message) return null;
  return (
    <div className="mb-4 flex items-start gap-2.5 rounded-2xl border border-rose-500/30 bg-rose-500/10 px-4 py-3 text-sm text-rose-700 dark:text-rose-300">
      <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
      <span>{message}</span>
    </div>
  );
}

export function EmptyState({ message }: { message: string }) {
  return (
    <div className="py-10 text-center">
      <p className="text-sm font-medium text-[var(--color-text-secondary)]">{message}</p>
    </div>
  );
}

export function LoadingState({ label = "Loading…" }: { label?: string }) {
  return (
    <div className="flex items-center justify-center gap-2.5 py-10 text-sm font-medium text-[var(--color-text-secondary)]">
      <Loader2 className="h-4 w-4 animate-spin text-[var(--color-accent)]" />
      {label}
    </div>
  );
}

export function Pager({ meta, onPage }: { meta: PageMeta | null; onPage: (page: number) => void }) {
  if (!meta || meta.last_page <= 1) return null;
  return (
    <div className="mt-4 flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--color-text-secondary)]">
      <span>
        Page {meta.current_page} of {meta.last_page} · {meta.total} record{meta.total === 1 ? "" : "s"}
      </span>
      <div className="flex gap-2">
        <Tooltip label="Go to previous page">
          <button type="button" aria-label="Go to previous page" className={`${buttonSecondary} !min-h-9 !px-3 !text-xs`} disabled={meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)}>
            Previous
          </button>
        </Tooltip>
        <Tooltip label="Go to next page">
          <button type="button" aria-label="Go to next page" className={`${buttonSecondary} !min-h-9 !px-3 !text-xs`} disabled={meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)}>
            Next
          </button>
        </Tooltip>
      </div>
    </div>
  );
}

export function TableShell({ children }: { children: ReactNode }) {
  return (
    <div className="-mx-4 overflow-x-auto sm:mx-0">
      <div className="inline-block min-w-full align-middle">
        <table className="min-w-full divide-y divide-[var(--color-border)] text-sm">{children}</table>
      </div>
    </div>
  );
}

export function Th({ children, className = "" }: { children?: ReactNode; className?: string }) {
  return (
    <th className={`whitespace-nowrap px-3.5 py-2.5 text-left text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)] ${className}`}>
      {children}
    </th>
  );
}

export function Td({ children, className = "" }: { children?: ReactNode; className?: string }) {
  return <td className={`px-3.5 py-3 align-middle text-[var(--color-text)] ${className}`}>{children}</td>;
}

export function Modal({ title, onClose, children, footer, wide = false }: { title: string; onClose: () => void; children: ReactNode; footer?: ReactNode; wide?: boolean }) {
  const panelRef = useRef<HTMLDivElement>(null);
  const onCloseRef = useRef(onClose);
  useEffect(() => {
    onCloseRef.current = onClose;
  }, [onClose]);

  // Focus moves into the dialog on open, Tab stays inside it, and the element
  // that opened it gets focus back when the dialog closes.
  useEffect(() => {
    const previouslyFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const panel = panelRef.current;
    panel?.focus({ preventScroll: true });

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        onCloseRef.current();
        return;
      }
      if (event.key !== "Tab" || !panel) return;
      const focusable = Array.from(panel.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR))
        .filter((element) => element.offsetParent !== null);
      if (focusable.length === 0) {
        event.preventDefault();
        panel.focus({ preventScroll: true });
        return;
      }
      const current = focusable.indexOf(document.activeElement as HTMLElement);
      event.preventDefault();
      focusable[nextFocusIndex(focusable.length, current, event.shiftKey)]?.focus();
    };

    window.addEventListener("keydown", onKeyDown);
    return () => {
      window.removeEventListener("keydown", onKeyDown);
      previouslyFocused?.focus({ preventScroll: true });
    };
  }, []);

  return (
    <div
      role="dialog"
      aria-modal="true"
      aria-label={title}
      className="fixed inset-0 z-50 flex items-end sm:items-center justify-center overflow-y-auto p-0 sm:p-4"
    >
      <div className="sd-fade-in fixed inset-0 bg-black/55 backdrop-blur-xs" onClick={onClose} />
      <div
        ref={panelRef}
        tabIndex={-1}
        className={`sd-sheet-up relative z-10 flex max-h-[92vh] sm:max-h-[88vh] w-full flex-col rounded-t-3xl sm:rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-2xl outline-none ${wide ? "sm:max-w-3xl" : "sm:max-w-lg"}`}
        style={{ paddingBottom: "env(safe-area-inset-bottom, 0px)" }}
      >
        <div className="flex justify-center pt-2.5 sm:hidden" aria-hidden="true">
          <span className="h-1 w-10 rounded-full bg-[var(--color-border)]" />
        </div>
        <div className="flex items-center gap-3 border-b border-[var(--color-border)] px-5 py-4 shrink-0">
          <h2 className="font-display flex-1 text-base font-extrabold text-[var(--color-text)]">{title}</h2>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close modal"
            className="grid h-9 w-9 place-items-center rounded-full bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
          >
            <X className="h-4 w-4" />
          </button>
        </div>
        <div className="overflow-y-auto px-5 py-4">{children}</div>
        {footer && (
          <div className="flex flex-wrap justify-end gap-2 border-t border-[var(--color-border)] bg-[var(--color-surface)] px-5 py-4 shrink-0">
            {footer}
          </div>
        )}
      </div>
    </div>
  );
}

export function StatCard({ label, value, hint, tone = "neutral" }: { label: string; value: string | number; hint?: string; tone?: Tone }) {
  const style = TONE_CLASSES[tone];
  return (
    <div className="group relative overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 sm:p-5 shadow-[var(--shadow-sm)] transition-all hover:shadow-[var(--shadow)]">
      <div className="flex items-center justify-between gap-2">
        <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</p>
        <span className={`h-2 w-2 rounded-full ${style.dot}`} aria-hidden="true" />
      </div>
      <p className="font-display tabular-nums mt-2 text-2xl sm:text-[1.75rem] font-extrabold text-[var(--color-text)]">
        {value}
      </p>
      {hint && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{hint}</p>}
      <span className={`mt-3.5 block h-1 w-12 rounded-full transition-all group-hover:w-20 ${style.bar}`} />
    </div>
  );
}

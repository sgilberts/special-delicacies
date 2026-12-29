import type { ReactNode } from "react";
import { RefreshCw } from "lucide-react";

type Props = {
  title: string;
  description: string;
  actions?: ReactNode;
  loading: boolean;
  error: string;
  onRetry: () => void;
  /** Outcome of the last row action. */
  notice?: string;
  /** Filter controls; they stay mounted whatever the table is showing. */
  filters?: ReactNode;
  /** The panel's DataTable. */
  children: ReactNode;
};

/**
 * The titled frame shared by every administrative security panel: heading,
 * refresh, filters, action notice and error with retry. The DataTable inside
 * owns the rows, the loading and empty states and the only pager.
 */
export default function SecurityTableShell({
  title,
  description,
  actions,
  loading,
  error,
  onRetry,
  notice,
  filters,
  children,
}: Props) {
  return (
    <section
      className="overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-xs"
      aria-label={title}
    >
      <div className="flex flex-col gap-3 border-b border-[var(--color-border)] p-4 sm:flex-row sm:items-start sm:justify-between sm:p-5">
        <div className="min-w-0">
          <h2 className="text-base font-bold text-[var(--color-text)]">{title}</h2>
          <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{description}</p>
        </div>
        <div className="flex shrink-0 flex-wrap items-center gap-2">
          {actions}
          <button
            type="button"
            onClick={onRetry}
            disabled={loading}
            className="inline-flex items-center gap-1.5 rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-xs font-semibold text-[var(--color-text-secondary)] transition-colors hover:border-[var(--brand-copper)] hover:text-[var(--color-text)] disabled:opacity-50"
          >
            <RefreshCw size={13} className={loading ? "animate-spin" : ""} aria-hidden="true" /> Refresh
          </button>
        </div>
      </div>

      {filters}

      {notice && (
        <p role="status" className="bg-emerald-500/10 p-3 text-xs font-semibold text-emerald-700 dark:text-emerald-300">{notice}</p>
      )}

      {error && (
        <div role="alert" className="m-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700 dark:border-rose-900/50 dark:bg-rose-950/30 dark:text-rose-300">
          <p>{error}</p>
          <button type="button" onClick={onRetry} className="mt-2 text-xs font-semibold underline">
            Try again
          </button>
        </div>
      )}

      {children && <div className="p-4 sm:p-5">{children}</div>}
    </section>
  );
}

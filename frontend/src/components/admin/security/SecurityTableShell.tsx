import type { ReactNode } from "react";
import { ChevronLeft, ChevronRight, RefreshCw, ShieldAlert } from "lucide-react";
import type { PaginationMeta } from "@/lib/loginDevices";

type Props = {
  title: string;
  description: string;
  actions?: ReactNode;
  loading: boolean;
  error: string;
  onRetry: () => void;
  empty: boolean;
  emptyTitle: string;
  emptyHint?: string;
  meta?: PaginationMeta | null;
  page: number;
  onPage: (page: number) => void;
  children: ReactNode;
};

/**
 * The loading, empty, error and paging frame shared by every administrative
 * security panel. Records are rendered as responsive rows rather than a wide
 * table so nothing needs horizontal scrolling on a tablet or a phone.
 */
export default function SecurityTableShell({
  title,
  description,
  actions,
  loading,
  error,
  onRetry,
  empty,
  emptyTitle,
  emptyHint,
  meta,
  page,
  onPage,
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

      {error && (
        <div role="alert" className="m-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700 dark:border-rose-900/50 dark:bg-rose-950/30 dark:text-rose-300">
          <p>{error}</p>
          <button type="button" onClick={onRetry} className="mt-2 text-xs font-semibold underline">
            Try again
          </button>
        </div>
      )}

      {loading && (
        <div className="space-y-3 p-10 text-center text-[var(--color-text-secondary)]">
          <RefreshCw size={22} className="mx-auto animate-spin text-[var(--brand-copper)]" aria-hidden="true" />
          <p className="text-sm font-medium">Loading…</p>
        </div>
      )}

      {!loading && !error && empty && (
        <div className="space-y-2 p-10 text-center text-[var(--color-text-secondary)]">
          <ShieldAlert size={28} className="mx-auto opacity-50" aria-hidden="true" />
          <p className="text-sm font-semibold text-[var(--color-text)]">{emptyTitle}</p>
          {emptyHint && <p className="text-xs">{emptyHint}</p>}
        </div>
      )}

      {!loading && !error && !empty && <div className="divide-y divide-[var(--color-border)]">{children}</div>}

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between gap-2 border-t border-[var(--color-border)] p-3">
          <button
            type="button"
            disabled={page <= 1}
            onClick={() => onPage(Math.max(1, page - 1))}
            className="inline-flex items-center gap-1 rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-xs font-semibold text-[var(--color-text)] disabled:opacity-40"
          >
            <ChevronLeft size={13} aria-hidden="true" /> Previous
          </button>
          <span className="text-xs text-[var(--color-text-secondary)]">
            Page {meta.current_page} of {meta.last_page} · {meta.total} record{meta.total === 1 ? "" : "s"}
          </span>
          <button
            type="button"
            disabled={page >= meta.last_page}
            onClick={() => onPage(page + 1)}
            className="inline-flex items-center gap-1 rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-xs font-semibold text-[var(--color-text)] disabled:opacity-40"
          >
            Next <ChevronRight size={13} aria-hidden="true" />
          </button>
        </div>
      )}
    </section>
  );
}

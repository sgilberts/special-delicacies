import type { ReactNode } from "react";
import type { ReportPagination } from "@/lib/reports";

export type ReportColumn = {
  key: string;
  label: string;
  align?: "left" | "right";
  render: (row: Record<string, unknown>) => ReactNode;
};

type Props = {
  columns: ReportColumn[];
  rows: Record<string, unknown>[];
  loading: boolean;
  error: string;
  emptyLabel: string;
  pagination?: ReportPagination;
  onPage?: (page: number) => void;
  rowKey?: string;
};

/** Server-paginated report table: a table on desktop, labelled cards on mobile. */
export default function DataTable({
  columns,
  rows,
  loading,
  error,
  emptyLabel,
  pagination,
  onPage,
  rowKey = "id",
}: Props) {
  return (
    <section className="overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-sm">
      {error && (
        <p role="alert" className="m-4 rounded-xl border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950/30 dark:text-red-200">
          {error}
        </p>
      )}

      {loading ? (
        <div className="space-y-3 p-5" aria-busy="true">
          {Array.from({ length: 4 }).map((_, index) => (
            <div key={index} className="h-10 animate-pulse rounded-lg bg-[var(--color-surface-secondary)]" />
          ))}
        </div>
      ) : rows.length === 0 && !error ? (
        <p className="p-6 text-sm text-[var(--color-text-secondary)]">{emptyLabel}</p>
      ) : (
        <>
          <div className="hidden overflow-x-auto md:block">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead className="bg-[var(--color-background)] text-xs uppercase tracking-wide text-[var(--color-text-secondary)]">
                <tr>
                  {columns.map((column) => (
                    <th key={column.key} scope="col" className={`px-4 py-3 font-bold ${column.align === "right" ? "text-right" : ""}`}>
                      {column.label}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-[var(--color-border)]">
                {rows.map((row, index) => (
                  <tr key={String(row[rowKey] ?? index)} className="text-[var(--color-text)]">
                    {columns.map((column) => (
                      <td key={column.key} className={`px-4 py-3 ${column.align === "right" ? "text-right tabular-nums" : ""}`}>
                        {column.render(row)}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <ul className="divide-y divide-[var(--color-border)] md:hidden">
            {rows.map((row, index) => (
              <li key={String(row[rowKey] ?? index)} className="space-y-2 p-4">
                {columns.map((column) => (
                  <div key={column.key} className="flex items-start justify-between gap-3 text-sm">
                    <span className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">{column.label}</span>
                    <span className="text-right text-[var(--color-text)]">{column.render(row)}</span>
                  </div>
                ))}
              </li>
            ))}
          </ul>
        </>
      )}

      {pagination && pagination.total > 0 && (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--color-border)] px-4 py-3 text-sm text-[var(--color-text-secondary)]">
          <p>
            Page {pagination.page} of {pagination.last_page} · {pagination.total} rows
          </p>
          {onPage && (
            <div className="flex gap-2">
              <button
                type="button"
                onClick={() => onPage(pagination.page - 1)}
                disabled={pagination.page <= 1 || loading}
                className="min-h-10 rounded-xl border border-[var(--color-border)] px-3 font-semibold text-[var(--color-text)] disabled:opacity-50"
              >
                Previous
              </button>
              <button
                type="button"
                onClick={() => onPage(pagination.page + 1)}
                disabled={pagination.page >= pagination.last_page || loading}
                className="min-h-10 rounded-xl border border-[var(--color-border)] px-3 font-semibold text-[var(--color-text)] disabled:opacity-50"
              >
                Next
              </button>
            </div>
          )}
        </div>
      )}
    </section>
  );
}

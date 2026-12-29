import type { ReactNode } from "react";
import SharedDataTable from "@/components/ui/DataTable";
import type { ReportPagination } from "@/lib/reports";
import type { PageSizeOption } from "@/lib/tableModel";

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
  onPageSizeChange?: (pageSize: PageSizeOption) => void;
  rowKey?: string;
  caption?: string;
};

/**
 * Report rows on the shared table: server pagination and page size come from
 * the report endpoint, and the rows become labelled cards on a phone.
 *
 * Report columns are deliberately not sortable here: the endpoint pages on the
 * server, so sorting a single page in the browser would claim an order the
 * dataset does not have.
 */
export default function DataTable({
  columns,
  rows,
  loading,
  error,
  emptyLabel,
  pagination,
  onPage,
  onPageSizeChange,
  rowKey = "id",
  caption = "Report rows",
}: Props) {
  const sharedColumns = columns.map((column, index) => ({
    key: column.key,
    label: column.label,
    align: column.align,
    cardTitle: index === 0,
    render: (row: Record<string, unknown>) => column.render(row),
  }));

  return (
    <SharedDataTable
      columns={sharedColumns}
      rows={rows}
      rowKey={(row, index) => String(row[rowKey] ?? index)}
      caption={caption}
      loading={loading}
      error={error}
      emptyLabel={emptyLabel}
      server={
        pagination && onPage
          ? {
              page: pagination.page,
              pageCount: Math.max(1, pagination.last_page),
              total: pagination.total,
              pageSize: pagination.per_page,
              sort: null,
              onPage,
              onPageSizeChange: onPageSizeChange ?? (() => undefined),
              onSort: () => undefined,
              busy: loading,
            }
          : undefined
      }
    />
  );
}

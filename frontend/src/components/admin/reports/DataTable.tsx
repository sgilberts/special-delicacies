import type { ReactNode } from "react";
import SharedDataTable from "@/components/ui/DataTable";
import type { ReportPagination } from "@/lib/reports";
import type { PageSizeOption, SortState, SortType, SortValue } from "@/lib/tableModel";

export type ReportColumn = {
  key: string;
  label: string;
  align?: "left" | "right";
  render: (row: Record<string, unknown>) => ReactNode;
  /** Set only when the report endpoint whitelists `key` as a sort key. */
  sortType?: SortType;
  /** The endpoint only sorts on this column when the viewer may see its figures. */
  financial?: boolean;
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
  sort?: SortState;
  onSort?: (sort: SortState) => void;
  rowKey?: string;
  caption?: string;
};

const sortValueOf = (row: Record<string, unknown>, key: string): SortValue => {
  const value = row[key];

  return typeof value === "string" || typeof value === "number" ? value : null;
};

/**
 * Report rows on the shared table: server pagination, page size and sorting come
 * from the report endpoint, and the rows become labelled cards on a phone. A
 * column is sortable only when it names a sort type, which mirrors the keys the
 * endpoint whitelists.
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
  sort = null,
  onSort,
  rowKey = "id",
  caption = "Report rows",
}: Props) {
  const sharedColumns = columns.map((column, index) => ({
    key: column.key,
    label: column.label,
    align: column.align,
    cardTitle: index === 0,
    sortValue: column.sortType && onSort ? (row: Record<string, unknown>) => sortValueOf(row, column.key) : undefined,
    sortType: column.sortType,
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
              sort,
              onPage,
              onPageSizeChange: onPageSizeChange ?? (() => undefined),
              onSort: onSort ?? (() => undefined),
              busy: loading,
            }
          : undefined
      }
    />
  );
}

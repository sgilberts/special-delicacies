import { Fragment, useEffect, useId, useMemo, useState, type ReactNode } from "react";
import { ArrowDown, ArrowUp, ChevronDown, ChevronLeft, ChevronRight, ChevronsUpDown, Loader2 } from "lucide-react";
import Tooltip from "@/components/ui/Tooltip";
import {
  DEFAULT_PAGE_SIZE,
  PAGE_SIZE_OPTIONS,
  ariaSortFor,
  clampPage,
  nextSort,
  paginateRows,
  rangeLabel,
  sortRows,
  widestHideBelow,
  type HideBelow,
  type PageSizeOption,
  type SortState,
  type SortType,
  type SortValue,
} from "@/lib/tableModel";

export interface DataTableColumn<T> {
  key: string;
  label: string;
  /** Return the raw value to sort on. Omit it to make the column unsortable. */
  sortValue?: (row: T) => SortValue;
  sortType?: SortType;
  render: (row: T) => ReactNode;
  align?: "left" | "right";
  /**
   * Hide the column below this breakpoint, phone cards included. The value is
   * not lost: each row gains a "details" control that reveals what is hidden.
   */
  hideBelow?: HideBelow;
  /** The cell becomes the card heading when the table stacks on a phone. */
  cardTitle?: boolean;
  /** Row action cell: no label, right aligned on phones. */
  cardActions?: boolean;
  headerClassName?: string;
  cellClassName?: string;
}

export interface DataTableServer {
  page: number;
  pageCount: number;
  total: number;
  pageSize: number;
  sort: SortState;
  onPage: (page: number) => void;
  onPageSizeChange: (pageSize: PageSizeOption) => void;
  onSort: (sort: SortState) => void;
  /** A request is in flight; controls stay usable but the table dims. */
  busy?: boolean;
}

interface Props<T> {
  columns: DataTableColumn<T>[];
  rows: T[];
  rowKey: (row: T, index: number) => string | number;
  /** Accessible name for the table. */
  caption: string;
  loading?: boolean;
  error?: string;
  emptyLabel?: string;
  /** Filter/search controls rendered above the table; they stay mounted. */
  toolbar?: ReactNode;
  footer?: ReactNode;
  initialSort?: SortState;
  defaultPageSize?: PageSizeOption;
  /** Server-side pagination and sorting; omit for client-side tables. */
  server?: DataTableServer;
  rowClassName?: (row: T) => string;
  /** Table density: `compact` is used inside dense staff workspaces. */
  density?: "comfortable" | "compact";
}

/**
 * The one table used across the application.
 *
 * Client tables sort and paginate the rows they are given; server tables keep
 * their existing API pagination and hand the validated sort key and direction
 * to the backend. Either way the page-size selector, the "Showing …" summary,
 * sortable headers and the phone card layout behave identically, and every
 * colour comes from the shared theme tokens.
 */
export default function DataTable<T>({
  columns,
  rows,
  rowKey,
  caption,
  loading = false,
  error = "",
  emptyLabel = "No records to show.",
  toolbar,
  footer,
  initialSort = null,
  defaultPageSize = DEFAULT_PAGE_SIZE,
  server,
  rowClassName,
  density = "comfortable",
}: Props<T>) {
  const [clientSort, setClientSort] = useState<SortState>(initialSort);
  const [clientPage, setClientPage] = useState(1);
  const [clientPageSize, setClientPageSize] = useState<PageSizeOption>(defaultPageSize);
  const [expandedRows, setExpandedRows] = useState<ReadonlySet<string | number>>(() => new Set());
  const tableId = useId();

  const hideableColumns = columns.filter((column) => column.hideBelow);
  const sortableColumns = columns.filter((column) => column.sortValue);
  const detailsBelow = widestHideBelow(columns);

  const sort = server ? server.sort : clientSort;
  const pageSize = server ? server.pageSize : clientPageSize;

  const accessors = useMemo(() => {
    const map: Record<string, { accessor: (row: T) => SortValue; type?: SortType }> = {};
    for (const column of columns) {
      if (column.sortValue) map[column.key] = { accessor: column.sortValue, type: column.sortType };
    }
    return map;
  }, [columns]);

  const clientSlice = useMemo(() => {
    if (server) return null;
    const sorted = sortRows(rows, sort, accessors);
    return paginateRows(sorted, clientPage, clientPageSize);
  }, [server, rows, sort, accessors, clientPage, clientPageSize]);

  // A shorter dataset must never leave the user on a page that no longer exists.
  useEffect(() => {
    if (server || !clientSlice) return;
    if (clientSlice.page !== clientPage) setClientPage(clientSlice.page);
  }, [server, clientSlice, clientPage]);

  const visibleRows = server ? rows : (clientSlice?.rows ?? []);
  const total = server ? server.total : (clientSlice?.total ?? 0);
  const page = server ? server.page : (clientSlice?.page ?? 1);
  const pageCount = server ? server.pageCount : (clientSlice?.pageCount ?? 1);
  const from = total === 0 ? 0 : (page - 1) * pageSize + 1;
  const to = Math.min(total, from + visibleRows.length - 1);
  const busy = Boolean(server?.busy) || loading;

  const applySort = (next: SortState) => {
    if (server) server.onSort(next);
    else {
      setClientSort(next);
      setClientPage(1);
    }
  };

  const handleSort = (key: string) => applySort(nextSort(sort, key));

  const toggleDetails = (key: string | number) => {
    setExpandedRows((current) => {
      const next = new Set(current);
      if (!next.delete(key)) next.add(key);
      return next;
    });
  };

  const changePageSize = (size: PageSizeOption) => {
    if (server) server.onPageSizeChange(size);
    else {
      setClientPageSize(size);
      setClientPage(1);
    }
  };

  const goToPage = (target: number) => {
    const safe = clampPage(target, pageCount);
    if (server) server.onPage(target === safe ? target : safe);
    else setClientPage(safe);
  };

  return (
    <section className="sd-datatable">
      {toolbar ? <div className="sd-datatable__toolbar">{toolbar}</div> : null}

      {error ? (
        <p role="alert" className="sd-datatable__error">
          {error}
        </p>
      ) : null}

      {loading && visibleRows.length === 0 ? (
        <div className="sd-datatable__loading" aria-busy="true">
          <Loader2 className="h-4 w-4 animate-spin text-[var(--color-accent)]" aria-hidden="true" />
          <span>Loading records…</span>
        </div>
      ) : visibleRows.length === 0 ? (
        error ? null : <p className="sd-datatable__empty">{emptyLabel}</p>
      ) : (
        <>
        {sortableColumns.length > 0 ? (
          <div className="sd-table-sortbar">
            <label className="sd-table-sortbar__field">
              <span>Sort by</span>
              <select
                className="sd-select"
                value={sort && sortableColumns.some((column) => column.key === sort.key) ? sort.key : ""}
                onChange={(event) =>
                  applySort(event.target.value ? { key: event.target.value, direction: sort?.direction ?? "asc" } : null)
                }
              >
                <option value="">Default order</option>
                {sortableColumns.map((column) => (
                  <option key={column.key} value={column.key}>
                    {column.label}
                  </option>
                ))}
              </select>
            </label>
            <button
              type="button"
              className="sd-table-pager__button"
              disabled={!sort}
              onClick={() => sort && applySort({ key: sort.key, direction: sort.direction === "asc" ? "desc" : "asc" })}
              aria-label={sort?.direction === "desc" ? "Sorted descending, switch to ascending" : "Sorted ascending, switch to descending"}
            >
              {sort?.direction === "desc" ? <ArrowDown size={16} aria-hidden="true" /> : <ArrowUp size={16} aria-hidden="true" />}
            </button>
          </div>
        ) : null}
        <div className={`sd-table-wrap ${busy ? "sd-datatable__busy" : ""}`} aria-busy={busy}>
          <table className={`sd-table ${density === "compact" ? "sd-table--compact" : ""}`}>
            <caption className="sr-only">{caption}</caption>
            <thead>
              <tr>
                {detailsBelow ? (
                  <th scope="col" data-show-below={detailsBelow}>
                    <span className="sr-only">More details</span>
                  </th>
                ) : null}
                {columns.map((column) => {
                  const sortable = Boolean(column.sortValue);
                  const ariaSort = ariaSortFor(sort, column.key);
                  return (
                    <th
                      key={column.key}
                      scope="col"
                      aria-sort={sortable ? ariaSort : undefined}
                      data-hide-below={column.hideBelow}
                      className={`${column.align === "right" ? "sd-table__cell--right" : ""} ${column.headerClassName ?? ""}`.trim()}
                    >
                      {sortable ? (
                        <Tooltip
                          label={
                            ariaSort === "ascending"
                              ? `Sort by ${column.label} descending`
                              : ariaSort === "descending"
                                ? `Clear sorting for ${column.label}`
                                : `Sort by ${column.label}`
                          }
                        >
                          <button
                            type="button"
                            className="sd-table__sort"
                            data-direction={ariaSort}
                            onClick={() => handleSort(column.key)}
                            aria-label={
                              ariaSort === "ascending"
                                ? `Sort by ${column.label}, currently ascending`
                                : ariaSort === "descending"
                                  ? `Sort by ${column.label}, currently descending`
                                  : `Sort by ${column.label}`
                            }
                          >
                            <span>{column.label}</span>
                            {ariaSort === "ascending" ? (
                              <ArrowUp size={13} aria-hidden="true" />
                            ) : ariaSort === "descending" ? (
                              <ArrowDown size={13} aria-hidden="true" />
                            ) : (
                              <ChevronsUpDown size={13} aria-hidden="true" className="sd-table__sort-idle" />
                            )}
                          </button>
                        </Tooltip>
                      ) : (
                        column.label
                      )}
                    </th>
                  );
                })}
              </tr>
            </thead>
            <tbody>
              {visibleRows.map((row, index) => {
                const key = rowKey(row, index);
                const expanded = detailsBelow !== null && expandedRows.has(key);
                const detailsId = `${tableId}-details-${key}`;
                const detailsLabel = expanded ? "Hide extra details" : "Show more details";
                return (
                  <Fragment key={key}>
                  <tr className={rowClassName?.(row) ?? undefined} data-expanded={expanded ? "" : undefined}>
                    {detailsBelow ? (
                      <td data-card-details="" data-show-below={detailsBelow}>
                        <Tooltip label={detailsLabel}>
                          <button
                            type="button"
                            className="sd-table__details-toggle"
                            aria-expanded={expanded}
                            aria-controls={expanded ? detailsId : undefined}
                            aria-label={detailsLabel}
                            onClick={() => toggleDetails(key)}
                          >
                            <span className="sd-table__details-text">{expanded ? "Hide details" : "More details"}</span>
                            <ChevronDown size={16} aria-hidden="true" />
                          </button>
                        </Tooltip>
                      </td>
                    ) : null}
                    {columns.map((column) => {
                      return (
                        <td
                          key={column.key}
                          data-label={column.cardTitle || column.cardActions ? undefined : column.label}
                          data-card-title={column.cardTitle ? "" : undefined}
                          data-card-actions={column.cardActions ? "" : undefined}
                          data-hide-below={column.hideBelow}
                          className={`${column.align === "right" ? "sd-table__cell--right" : ""} ${column.cellClassName ?? ""}`.trim()}
                        >
                          {column.cardActions ? column.render(row) : <div className="sd-table__value">{column.render(row)}</div>}
                        </td>
                      );
                    })}
                  </tr>
                  {expanded ? (
                    <tr id={detailsId} className="sd-table__details" data-show-below={detailsBelow}>
                      <td colSpan={columns.length + 1}>
                        <dl>
                          {hideableColumns.map((column) => (
                            <div key={column.key} data-show-below={column.hideBelow}>
                              <dt>{column.label}</dt>
                              <dd>{column.render(row)}</dd>
                            </div>
                          ))}
                        </dl>
                      </td>
                    </tr>
                  ) : null}
                  </Fragment>
                );
              })}
            </tbody>
          </table>
        </div>
        </>
      )}

      {footer}

      {!error && total > 0 ? (
        <div className="sd-table-pager">
          <p className="sd-table-pager__summary" aria-live="polite">
            {rangeLabel({ from, to, total })}
          </p>

          <div className="sd-table-pager__controls">
            <label className="sd-table-pager__size">
              <span className="sd-table-pager__size-label">Rows per page</span>
              <Tooltip label="Change number of rows per page">
                <select
                  className="sd-select sd-table-pager__select"
                  value={pageSize}
                  onChange={(event) => changePageSize(Number(event.target.value) as PageSizeOption)}
                  aria-label="Rows per page"
                >
                  {PAGE_SIZE_OPTIONS.map((size) => (
                    <option key={size} value={size}>
                      {size}
                    </option>
                  ))}
                </select>
              </Tooltip>
            </label>

            <nav className="sd-table-pager__pages" aria-label={`${caption} pagination`}>
              <Tooltip label="Go to previous page">
                <button
                  type="button"
                  className="sd-table-pager__button"
                  onClick={() => goToPage(page - 1)}
                  disabled={page <= 1 || busy}
                  aria-label="Go to previous page"
                >
                  <ChevronLeft size={16} aria-hidden="true" />
                </button>
              </Tooltip>
              <span className="sd-table-pager__position">
                Page {page} of {pageCount}
              </span>
              <Tooltip label="Go to next page">
                <button
                  type="button"
                  className="sd-table-pager__button"
                  onClick={() => goToPage(page + 1)}
                  disabled={page >= pageCount || busy}
                  aria-label="Go to next page"
                >
                  <ChevronRight size={16} aria-hidden="true" />
                </button>
              </Tooltip>
            </nav>
          </div>
        </div>
      ) : null}
    </section>
  );
}

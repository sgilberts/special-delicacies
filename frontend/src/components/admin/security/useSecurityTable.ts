import { useCallback, useMemo, useState } from "react";
import type { DataTableServer } from "@/components/ui/DataTable";
import type { PaginationMeta } from "@/lib/loginDevices";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";

/**
 * Page, page size and sort state for a server-paginated security table.
 * Every change other than turning the page starts again from page 1.
 */
export function useSecurityTable() {
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);

  /** Stable until the page, page size or sort changes, so it can drive a fetch effect. */
  const listParams = useMemo<Record<string, string | number>>(
    () => ({ page, per_page: pageSize, ...serverSortParams(sort) }),
    [page, pageSize, sort],
  );

  const resetPage = useCallback(() => setPage(1), []);

  /** Record the response totals; a shorter list never strands the user past its last page. */
  const applyMeta = useCallback((next: PaginationMeta | null) => {
    setMeta(next);
    if (next) setPage((current) => Math.min(current, Math.max(1, next.last_page)));
  }, []);

  const serverProps = (busy: boolean): DataTableServer => ({
    page,
    pageCount: Math.max(1, meta?.last_page ?? 1),
    total: meta?.total ?? 0,
    pageSize,
    sort,
    onPage: setPage,
    onPageSizeChange: (size) => { setPageSize(size); setPage(1); },
    onSort: (next) => { setSort(next); setPage(1); },
    busy,
  });

  return { meta, listParams, resetPage, applyMeta, serverProps };
}

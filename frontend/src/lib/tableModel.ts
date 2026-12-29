/**
 * Sorting and pagination rules shared by every data table in the app.
 *
 * Kept free of React so the rules can be unit-tested directly: page sizes,
 * the ten-per-page default, type-aware comparison (text, number, currency,
 * date, status, reference) and the range label the tables announce.
 */

export const PAGE_SIZE_OPTIONS = [5, 10, 20, 25, 50, 100] as const;
export type PageSizeOption = (typeof PAGE_SIZE_OPTIONS)[number];
export const DEFAULT_PAGE_SIZE: PageSizeOption = 10;

/** Breakpoints a column may be hidden below; the CSS in index.css uses the same widths. */
export const HIDE_BELOW_WIDTHS = { sm: 640, md: 768, lg: 1024, xl: 1280 } as const;
export type HideBelow = keyof typeof HIDE_BELOW_WIDTHS;

/** The widest breakpoint at which any of these columns is still hidden. */
export function widestHideBelow(columns: readonly { hideBelow?: HideBelow }[]): HideBelow | null {
  return columns.reduce<HideBelow | null>((widest, { hideBelow }) => {
    if (!hideBelow) return widest;
    return widest === null || HIDE_BELOW_WIDTHS[hideBelow] > HIDE_BELOW_WIDTHS[widest] ? hideBelow : widest;
  }, null);
}

export type SortDirection = "asc" | "desc";
export type SortType = "text" | "number" | "currency" | "date" | "status" | "reference";
export type SortState = { key: string; direction: SortDirection } | null;

export type SortValue = string | number | Date | null | undefined;
export type SortAccessor<T> = (row: T) => SortValue;

/** Strip currency symbols, spaces and thousands separators so money sorts numerically. */
export function toSortableNumber(value: SortValue): number | null {
  if (value === null || value === undefined || value === "") return null;
  if (typeof value === "number") return Number.isFinite(value) ? value : null;
  if (value instanceof Date) return value.getTime();
  const cleaned = String(value).replace(/[^0-9.,-]/g, "").replace(/,/g, "");
  if (cleaned === "" || cleaned === "-" || cleaned === ".") return null;
  const parsed = Number(cleaned);
  return Number.isFinite(parsed) ? parsed : null;
}

/** Parse dates and date-times; ISO strings, `Y-m-d H:i:s` and Date objects all work. */
export function toSortableTimestamp(value: SortValue): number | null {
  if (value === null || value === undefined || value === "") return null;
  if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : value.getTime();
  if (typeof value === "number") return Number.isFinite(value) ? value : null;
  const text = String(value).trim();
  const normalised = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(text) ? text.replace(" ", "T") : text;
  const parsed = Date.parse(normalised);
  return Number.isNaN(parsed) ? null : parsed;
}

function compareText(a: string, b: string): number {
  return a.localeCompare(b, undefined, { numeric: true, sensitivity: "base" });
}

export function isEmptyValue(value: SortValue): boolean {
  return value === null || value === undefined || value === "";
}

/** Type-aware comparison. Empty values always sort last, in both directions. */
export function compareValues(a: SortValue, b: SortValue, type: SortType): number {
  const aEmpty = isEmptyValue(a);
  const bEmpty = isEmptyValue(b);
  if (aEmpty && bEmpty) return 0;
  if (aEmpty) return 1;
  if (bEmpty) return -1;

  switch (type) {
    case "number":
    case "currency": {
      const left = toSortableNumber(a);
      const right = toSortableNumber(b);
      if (left === null && right === null) return 0;
      if (left === null) return 1;
      if (right === null) return -1;
      return left - right;
    }
    case "date": {
      const left = toSortableTimestamp(a);
      const right = toSortableTimestamp(b);
      if (left === null && right === null) return 0;
      if (left === null) return 1;
      if (right === null) return -1;
      return left - right;
    }
    case "reference":
      // References such as INV-9 and INV-10 must order by their number, not the string.
      return compareText(String(a), String(b));
    case "status":
    case "text":
    default:
      return compareText(String(a), String(b));
  }
}

/**
 * Sort a copy of the rows. An unknown or unsortable column leaves the order
 * untouched so the caller's own ordering stays authoritative.
 */
export function sortRows<T>(
  rows: readonly T[],
  sort: SortState,
  accessors: Record<string, { accessor: SortAccessor<T>; type?: SortType }>,
): T[] {
  if (!sort) return [...rows];
  const column = accessors[sort.key];
  if (!column) return [...rows];
  const type = column.type ?? "text";
  const factor = sort.direction === "desc" ? -1 : 1;
  return rows
    .map((row, index) => ({ row, index }))
    .sort((left, right) => {
      const leftValue = column.accessor(left.row);
      const rightValue = column.accessor(right.row);
      const result = compareValues(leftValue, rightValue, type);
      // Keep the original order for equal values so sorting is stable, and
      // leave blank values at the end whichever direction is chosen.
      if (result === 0) return left.index - right.index;
      if (isEmptyValue(leftValue) || isEmptyValue(rightValue)) return result;
      return result * factor;
    })
    .map((entry) => entry.row);
}

/** A page number that is always inside the available pages. */
export function clampPage(page: number, pageCount: number): number {
  if (!Number.isFinite(page) || page < 1) return 1;
  const highest = Math.max(1, pageCount);
  return Math.min(Math.round(page), highest);
}

export interface PageSlice<T> {
  rows: T[];
  page: number;
  pageCount: number;
  pageSize: number;
  from: number;
  to: number;
  total: number;
}

export function paginateRows<T>(rows: readonly T[], page: number, pageSize: number): PageSlice<T> {
  const size = PAGE_SIZE_OPTIONS.includes(pageSize as PageSizeOption) ? pageSize : DEFAULT_PAGE_SIZE;
  const total = rows.length;
  const pageCount = Math.max(1, Math.ceil(total / size));
  const safePage = clampPage(page, pageCount);
  const start = (safePage - 1) * size;
  const slice = rows.slice(start, start + size);
  return {
    rows: slice,
    page: safePage,
    pageCount,
    pageSize: size,
    from: total === 0 ? 0 : start + 1,
    to: start + slice.length,
    total,
  };
}

/** "Showing 1–10 of 125 records" — also read out by screen readers. */
export function rangeLabel(slice: Pick<PageSlice<unknown>, "from" | "to" | "total">): string {
  const noun = slice.total === 1 ? "record" : "records";
  if (slice.total === 0) return `Showing 0 of 0 ${noun}`;
  return `Showing ${slice.from}–${slice.to} of ${slice.total} ${noun}`;
}

/** asc → desc → unsorted, so a table can always return to its natural order. */
export function nextSort(current: SortState, key: string): SortState {
  if (!current || current.key !== key) return { key, direction: "asc" };
  if (current.direction === "asc") return { key, direction: "desc" };
  return null;
}

/** The `aria-sort` value a sortable header must announce. */
export function ariaSortFor(sort: SortState, key: string): "ascending" | "descending" | "none" {
  if (!sort || sort.key !== key) return "none";
  return sort.direction === "asc" ? "ascending" : "descending";
}

/** Sort parameters for a server-side request; the backend validates them again. */
export function serverSortParams(sort: SortState): { sort: string; direction: SortDirection } | Record<string, never> {
  return sort ? { sort: sort.key, direction: sort.direction } : {};
}

import api from "@/lib/api";
import type { PaginationMeta } from "@/types/api";

/** A selector must offer every eligible record, so read each page rather than only the first. */
export async function loadAllPages<T>(url: string): Promise<T[]> {
  const rows: T[] = [];
  for (let page = 1, lastPage = 1; page <= lastPage; page += 1) {
    const response = await api.get<{ data: T[]; meta: PaginationMeta }>(url, { params: { page, per_page: 100 } });
    rows.push(...response.data.data);
    lastPage = response.data.meta.last_page;
  }
  return rows;
}

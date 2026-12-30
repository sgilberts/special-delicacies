import api from "@/lib/api";

/**
 * Browser-side record cache for the admin tables.
 *
 * A table's complete record set is read once, kept in memory for the session
 * and answered from there: paging, rows-per-page, sorting and filtering never
 * send another list request. Realtime events patch the one row they name, so
 * the table keeps its page, sort and scroll position while a record changes.
 *
 * The cache is keyed by endpoint plus the fixed filters a page always applies
 * (never by page number, page size or sort — those are local), and by the
 * signed-in identity so two accounts never share rows.
 */

/** The API's largest page; every page is walked once at load. */
export const COLLECTION_PAGE_SIZE = 100;

type Listener = () => void;

export interface CollectionStore<T> {
  rows: T[];
  loaded: boolean;
  loading: boolean;
  error: string;
  listeners: Set<Listener>;
  inflight: Promise<T[]> | null;
}

const stores = new Map<string, CollectionStore<unknown>>();

function identity(): string {
  if (typeof window === "undefined") return "server";
  const token = window.sessionStorage.getItem("special_delicacies_token") || "cookie";
  const user = window.localStorage.getItem("special_delicacies_user") || "";
  return `${token}:${user}`;
}

export type CollectionParams = Record<string, string | number | undefined>;

/** Stable key for an endpoint and the filters that are fixed for the page. */
export function collectionKey(url: string, params: CollectionParams = {}): string {
  const entries = Object.entries(params)
    .filter(([, value]) => value !== undefined && value !== null && value !== "")
    .sort(([left], [right]) => left.localeCompare(right));
  return `${identity()}|${url}|${JSON.stringify(entries)}`;
}

export function getStore<T>(key: string): CollectionStore<T> {
  let store = stores.get(key) as CollectionStore<T> | undefined;
  if (!store) {
    store = { rows: [], loaded: false, loading: false, error: "", listeners: new Set(), inflight: null };
    stores.set(key, store as CollectionStore<unknown>);
  }
  return store;
}

function notify<T>(store: CollectionStore<T>): void {
  for (const listener of store.listeners) listener();
}

export function subscribeToCollection(key: string, listener: Listener): () => void {
  const store = getStore(key);
  store.listeners.add(listener);
  return () => {
    store.listeners.delete(listener);
  };
}

/** The rows already cached for a key, without starting a request. */
export function peekCollection<T>(key: string): T[] {
  return getStore<T>(key).rows;
}

function messageFrom(cause: unknown): string {
  const response = (cause as { response?: { data?: { message?: string } } } | null)?.response;
  const message = response?.data?.message;
  if (typeof message === "string" && message.trim() !== "") return message;
  return "These records could not be loaded. Check your connection and try again.";
}

/** Every page of a list endpoint, in one pass. */
export async function fetchAllPages<T>(
  url: string,
  params: CollectionParams = {},
  pageSize: number = COLLECTION_PAGE_SIZE,
): Promise<T[]> {
  const rows: T[] = [];
  let page = 1;
  let lastPage = 1;

  do {
    const response = await api.get<{ data?: T[]; meta?: { last_page?: number } }>(url, {
      params: { ...params, page, per_page: pageSize },
    });
    const batch = Array.isArray(response.data?.data) ? (response.data.data as T[]) : [];
    rows.push(...batch);
    lastPage = Number(response.data?.meta?.last_page ?? 1) || 1;
    page += 1;
    if (batch.length === 0) break;
  } while (page <= lastPage);

  return rows;
}

/**
 * Read the whole collection once and publish it to every mounted table using
 * the same key. Concurrent callers share the one in-flight request.
 */
export function loadCollection<T>(
  key: string,
  url: string,
  params: CollectionParams = {},
  pageSize: number = COLLECTION_PAGE_SIZE,
): Promise<T[]> {
  const store = getStore<T>(key);
  if (store.inflight) return store.inflight;

  store.loading = true;
  store.error = "";
  notify(store);

  const request = fetchAllPages<T>(url, params, pageSize)
    .then((rows) => {
      store.rows = rows;
      store.loaded = true;
      return rows;
    })
    .catch((cause: unknown) => {
      store.error = messageFrom(cause);
      throw cause;
    })
    .finally(() => {
      store.loading = false;
      store.inflight = null;
      notify(store);
    });

  store.inflight = request;
  return request;
}

/** Replace one cached row — used by realtime updates and save responses. */
export function patchCollectionRow<T extends { id: number }>(
  key: string,
  id: number,
  updater: (row: T) => T,
): void {
  const store = getStore<T>(key);
  let changed = false;
  store.rows = store.rows.map((row) => {
    if (row.id !== id) return row;
    const next = updater(row);
    if (next !== row) changed = true;
    return next;
  });
  if (changed) notify(store);
}

/** Merge fields into one cached row without disturbing the rest of the set. */
export function mergeCollectionRow<T extends { id: number }>(key: string, id: number, fields: Partial<T>): void {
  patchCollectionRow<T>(key, id, (row) => ({ ...row, ...fields }));
}

export function prependCollectionRow<T>(key: string, row: T): void {
  const store = getStore<T>(key);
  store.rows = [row, ...store.rows];
  notify(store);
}

export function removeCollectionRow<T extends { id: number }>(key: string, id: number): void {
  const store = getStore<T>(key);
  const next = store.rows.filter((row) => row.id !== id);
  if (next.length === store.rows.length) return;
  store.rows = next;
  notify(store);
}

/** Forget cached sets, e.g. when the signed-in account changes. */
export function clearCollections(prefix?: string): void {
  for (const key of [...stores.keys()]) {
    if (prefix === undefined || key.includes(prefix)) stores.delete(key);
  }
}

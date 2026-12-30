import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  collectionKey,
  getStore,
  loadCollection,
  mergeCollectionRow,
  patchCollectionRow,
  prependCollectionRow,
  removeCollectionRow,
  subscribeToCollection,
  type CollectionParams,
} from "@/lib/collectionCache";

export interface CollectionState<T> {
  /** Every cached row; paging, sorting and filtering happen in the browser. */
  rows: T[];
  /** True only while the very first read for this table is in flight. */
  loading: boolean;
  error: string;
  /** Re-read the whole set from the API — only for an explicit refresh. */
  refresh: () => Promise<void>;
  /** Replace one row in place, e.g. from a realtime event or a save response. */
  patch: (id: number, updater: (row: T) => T) => void;
  merge: (id: number, fields: Partial<T>) => void;
  add: (row: T) => void;
  remove: (id: number) => void;
  key: string;
}

/**
 * Read a table's records once into the browser cache and serve the table from
 * it. The first mount fetches every page; every later mount, and every page,
 * page-size, sort or filter change, is answered from memory.
 */
export function useCollection<T extends { id: number }>(
  url: string,
  params: CollectionParams = {},
  options: { pageSize?: number } = {},
): CollectionState<T> {
  const key = collectionKey(url, params);
  const pageSize = options.pageSize;
  const paramsRef = useRef(params);
  paramsRef.current = params;

  const snapshot = useCallback(() => {
    const store = getStore<T>(key);
    return { rows: store.rows, loading: store.loading || !store.loaded, error: store.error };
  }, [key]);

  const [state, setState] = useState(snapshot);

  useEffect(() => {
    const sync = () => setState(snapshot());
    sync();
    return subscribeToCollection(key, sync);
  }, [key, snapshot]);

  const refresh = useCallback(async () => {
    try {
      await loadCollection<T>(key, url, paramsRef.current, pageSize);
    } catch {
      // The store holds the message; the table renders it.
    }
  }, [key, url, pageSize]);

  useEffect(() => {
    const store = getStore<T>(key);
    if (store.loaded || store.loading) return;
    void refresh();
  }, [key, refresh]);

  const patch = useCallback((id: number, updater: (row: T) => T) => patchCollectionRow<T>(key, id, updater), [key]);
  const merge = useCallback((id: number, fields: Partial<T>) => mergeCollectionRow<T>(key, id, fields), [key]);
  const add = useCallback((row: T) => prependCollectionRow<T>(key, row), [key]);
  const remove = useCallback((id: number) => removeCollectionRow<T>(key, id), [key]);

  return useMemo(
    () => ({ ...state, refresh, patch, merge, add, remove, key }),
    [state, refresh, patch, merge, add, remove, key],
  );
}

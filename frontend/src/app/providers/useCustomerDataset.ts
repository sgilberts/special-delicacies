import { useCallback, useEffect } from "react";
import type { DatasetKey, DatasetStatus } from "@/lib/customerAccountCache";
import { useCustomerAccount } from "./useCustomerAccount";

export interface CustomerDataset<T> {
  data: T | undefined;
  status: DatasetStatus;
  error: string;
  restricted: boolean;
  updatedAt: number;
  refresh: () => Promise<T | undefined>;
}

/**
 * Read one account dataset from the cache.
 *
 * A loaded dataset renders immediately and triggers no request; an unloaded one
 * is fetched once (shared with any other reader of the same dataset).
 */
export function useCustomerDataset<T = unknown>(key: DatasetKey): CustomerDataset<T> {
  const account = useCustomerAccount();
  const state = account.datasets[key];
  const { ensure, refresh } = account;

  useEffect(() => {
    void ensure(key).catch(() => undefined);
  }, [key, ensure]);

  const reload = useCallback(() => refresh(key) as Promise<T | undefined>, [key, refresh]);

  return {
    data: state.data as T | undefined,
    status: state.status,
    error: state.error,
    restricted: state.restricted,
    updatedAt: state.updatedAt,
    refresh: reload,
  };
}

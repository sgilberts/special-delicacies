import { createContext } from "react";
import type { CustomerAccountSnapshot, DatasetKey } from "@/lib/customerAccountCache";

export interface CustomerAccountContextValue extends CustomerAccountSnapshot {
  bootstrap: () => Promise<void>;
  ensure: <T = unknown>(key: DatasetKey, force?: boolean) => Promise<T | undefined>;
  refresh: (key: DatasetKey) => Promise<unknown>;
  setDataset: <T>(key: DatasetKey, data: T) => void;
  signOut: () => void;
}

export const CustomerAccountContext = createContext<CustomerAccountContextValue | null>(null);

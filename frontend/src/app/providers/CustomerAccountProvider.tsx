import React, { useCallback, useEffect, useMemo, useSyncExternalStore } from "react";
import { customerAccount, restoreCustomerAccount, type DatasetKey } from "@/lib/customerAccountCache";
import { getCustomerEcho, resetCustomerEcho } from "@/lib/customerEcho";
import { customerToken } from "@/lib/customerProfile";
import { CustomerAccountContext, type CustomerAccountContextValue } from "./CustomerAccountContext";

/**
 * Holds the signed-in customer's account cache for the whole app.
 *
 * On a reload it restores the session's identity and bootstraps the account
 * once, so a page visit reads the cache instead of re-requesting the same
 * records. It also subscribes to the customer's own private account channel and
 * re-reads only the dataset a server event names.
 */
export const CustomerAccountProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const snapshot = useSyncExternalStore(customerAccount.subscribe, customerAccount.getSnapshot);

  useEffect(() => {
    if (!customerToken()) return;
    restoreCustomerAccount();
    void customerAccount.bootstrap();
  }, []);

  useEffect(() => {
    const customerId = snapshot.customerId;
    if (!customerId) return;
    const echo = getCustomerEcho();
    if (!echo) return;

    const channelName = `customer.account.${customerId}`;
    const channel = echo.private(channelName);
    channel.listen(".account.updated", (payload: { resource?: string }) => {
      if (payload?.resource) customerAccount.applyRealtime(payload.resource);
    });

    return () => {
      echo.leave(channelName);
    };
  }, [snapshot.customerId]);

  const bootstrap = useCallback(() => customerAccount.bootstrap(), []);
  const ensure = useCallback(
    <T = unknown,>(key: DatasetKey, force = false) => customerAccount.ensure<T>(key, force),
    [],
  );
  const refresh = useCallback((key: DatasetKey) => customerAccount.ensure(key, true), []);
  const setDataset = useCallback(<T,>(key: DatasetKey, data: T) => customerAccount.set(key, data), []);
  const signOut = useCallback(() => {
    customerAccount.reset();
    resetCustomerEcho();
  }, []);

  const value = useMemo<CustomerAccountContextValue>(
    () => ({ ...snapshot, bootstrap, ensure, refresh, setDataset, signOut }),
    [snapshot, bootstrap, ensure, refresh, setDataset, signOut],
  );

  return <CustomerAccountContext.Provider value={value}>{children}</CustomerAccountContext.Provider>;
};

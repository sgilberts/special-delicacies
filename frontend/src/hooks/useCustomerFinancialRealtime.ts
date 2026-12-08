import { useEffect, useRef, useState } from "react";
import customerApi from "@/lib/customerApi";
import customerEcho from "@/lib/customerEcho";

/** Minimal, server-authoritative payload of one document's financial change. */
export type CustomerFinancialEvent = {
  kind: "invoice" | "quotation";
  document_id: number;
  document_number: string;
  status: string;
  payment_state: string;
  settled_amount: string;
  outstanding_balance: string;
  currency: string;
  occurred_at: string;
};

export type CustomerWalletEvent = { currency: string; available_balance: string; occurred_at: string };

type Handlers = {
  onDocument?: (event: CustomerFinancialEvent) => void;
  onWallet?: (event: CustomerWalletEvent) => void;
};

let cachedCustomerId: number | null = null;
let pendingCustomerId: Promise<number | null> | null = null;

/** The signed-in customer's own id, resolved once per page load. */
function loadCustomerId(): Promise<number | null> {
  if (cachedCustomerId !== null) return Promise.resolve(cachedCustomerId);
  pendingCustomerId ??= customerApi
    .get<{ data: { id: number } }>("/customer/profile")
    .then((response) => (cachedCustomerId = response.data.data.id))
    .catch(() => null)
    .finally(() => {
      pendingCustomerId = null;
    });
  return pendingCustomerId;
}

export function useCustomerId(): number | null {
  const [id, setId] = useState<number | null>(cachedCustomerId);
  useEffect(() => {
    let active = true;
    void loadCustomerId().then((value) => {
      if (active && value !== null) setId(value);
    });
    return () => {
      active = false;
    };
  }, []);
  return id;
}

/**
 * Subscribes to this customer's own private financial channel.
 *
 * Handlers are read from a ref so a re-render never re-subscribes (a changing
 * callback identity used to tear the channel down and rebuild it, which is the
 * classic realtime request loop). The subscription is created once per
 * customer id and removed on unmount.
 */
export function useCustomerFinancialRealtime(customerId: number | null | undefined, handlers: Handlers): void {
  const handlersRef = useRef(handlers);
  useEffect(() => { handlersRef.current = handlers; });

  useEffect(() => {
    if (!customerId) return;
    const name = `customer.${customerId}`;
    const channel = customerEcho.private(name);
    const onDocument = (payload: CustomerFinancialEvent) => handlersRef.current.onDocument?.(payload);
    const onWallet = (payload: CustomerWalletEvent) => handlersRef.current.onWallet?.(payload);
    channel.listen(".financial.updated", onDocument);
    channel.listen(".wallet.updated", onWallet);

    return () => {
      channel.stopListening(".financial.updated", onDocument);
      channel.stopListening(".wallet.updated", onWallet);
      customerEcho.leave(name);
    };
  }, [customerId]);
}

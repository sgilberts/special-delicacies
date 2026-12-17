import { useEffect, useRef, useState } from "react";
import customerEcho from "@/lib/customerEcho";
import echo from "@/lib/echo";
import { readStoredCustomer } from "@/lib/customerProfile";
import type { SecurityAccountType } from "@/lib/loginDevices";

type Changed = (resource: string, id: number | null) => void;

function staffId(): number | null {
  if (typeof window === "undefined") return null;
  try {
    const raw = localStorage.getItem("special_delicacies_user");
    if (!raw) return null;
    const parsed = JSON.parse(raw) as { id?: number };
    return typeof parsed.id === "number" ? parsed.id : null;
  } catch {
    return null;
  }
}

/**
 * Subscribe to this account's own private login-security channel.
 *
 * Only the resource name and a record id travel on the wire; the panel re-reads
 * its own data through the authenticated API. The subscription is created once
 * per account id and torn down on unmount, so a re-render never rebuilds it.
 */
export function useLoginSecurityRealtime(
  accountType: SecurityAccountType,
  onChange: Changed,
  accountId?: number | null,
): void {
  const handler = useRef(onChange);
  useEffect(() => { handler.current = onChange; });

  const [resolvedId, setResolvedId] = useState<number | null>(() =>
    accountId ?? (accountType === "customer" ? readStoredCustomer()?.id ?? null : staffId()),
  );

  useEffect(() => {
    if (accountId) setResolvedId(accountId);
  }, [accountId]);

  useEffect(() => {
    if (!resolvedId) return;

    const channelName = accountType === "customer"
      ? `customer.security.${resolvedId}`
      : `staff.security.${resolvedId}`;
    const client = accountType === "customer" ? customerEcho : echo;

    try {
      client.private(channelName).listen(".security.updated", (payload: { resource?: string; id?: number | null }) => {
        handler.current(payload?.resource ?? "alerts", payload?.id ?? null);
      });
    } catch {
      // A realtime socket that cannot connect leaves the panel working through
      // its own refresh control.
    }

    return () => {
      try {
        client.leave(channelName);
      } catch {
        // Nothing to leave.
      }
    };
  }, [accountType, resolvedId]);
}

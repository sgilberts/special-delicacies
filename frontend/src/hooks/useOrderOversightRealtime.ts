import { useEffect, useRef, useState } from "react";
import echo from "@/lib/echo";
import { invalidateCachedGets } from "@/lib/api";

export interface OrderStatusEvent {
  event_id: string;
  order_id: number;
  order_number: string;
  order_type: string;
  previous_status: string | null;
  status: string;
  payment_status: string;
  table_number: string | null;
  updated_at: string | null;
  actor: string | null;
  actor_id: number | null;
  note: string | null;
}

type Connection = {
  bind?: (event: string, cb: () => void) => void;
  unbind?: (event: string, cb: () => void) => void;
  state?: string;
};

/**
 * Subscribes an Order Oversight dashboard to committed status transitions.
 *
 * Returns whether the socket is actually connected. When it is not (no
 * broadcaster configured, blocked websocket, dropped connection) the caller
 * falls back to a periodic reconciliation read, so the dashboard still
 * converges without a manual refresh — and it never claims to be live when it
 * is polling. A reconnect triggers the same reconciliation.
 */
export function useOrderOversightRealtime(onEvent: (event: OrderStatusEvent) => void, onReconnect?: () => void) {
  const handlers = useRef({ onEvent, onReconnect });
  handlers.current = { onEvent, onReconnect };
  const [live, setLive] = useState(false);

  useEffect(() => {
    const channel = echo.private("orders.oversight");

    channel.listen(".order.status.changed", (payload: OrderStatusEvent) => {
      invalidateCachedGets("/admin/orders");
      handlers.current.onEvent(payload);
    });

    const connection = (echo as unknown as { connector?: { pusher?: { connection?: Connection } } }).connector?.pusher?.connection;

    const onConnected = () => {
      setLive(true);
      handlers.current.onReconnect?.();
    };
    const onDisconnected = () => setLive(false);

    connection?.bind?.("connected", onConnected);
    connection?.bind?.("disconnected", onDisconnected);
    connection?.bind?.("unavailable", onDisconnected);
    connection?.bind?.("failed", onDisconnected);
    setLive(connection?.state === "connected");

    return () => {
      connection?.unbind?.("connected", onConnected);
      connection?.unbind?.("disconnected", onDisconnected);
      connection?.unbind?.("unavailable", onDisconnected);
      connection?.unbind?.("failed", onDisconnected);
      echo.leave("orders.oversight");
    };
  }, []);

  return { live };
}

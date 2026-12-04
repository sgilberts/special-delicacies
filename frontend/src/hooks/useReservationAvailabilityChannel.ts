import { useEffect, useRef } from "react";
import echo from "@/lib/echo";

type AvailabilityListener = (payload: { date?: string } | null) => void;

interface MinimalChannel {
  listen: (event: string, callback: AvailabilityListener) => void;
  stopListening: (event: string, callback?: AvailabilityListener) => void;
}

interface MinimalConnection {
  bind: (event: string, callback: () => void) => void;
  unbind: (event: string, callback: () => void) => void;
}

const CHANNEL = "reservations.availability";
const EVENT = ".availability.changed";

/**
 * Subscribes the public reservation page to the availability channel, so a
 * booking made by someone else refreshes the visible availability. The event
 * carries only the affected date; the API stays the source of truth. On
 * reconnect the current selection is reconciled once.
 */
export function useReservationAvailabilityChannel(onChange: (date: string | null) => void): void {
  const handler = useRef(onChange);
  handler.current = onChange;

  useEffect(() => {
    let channel: MinimalChannel | null = null;
    let connection: MinimalConnection | null = null;

    const onEvent: AvailabilityListener = (payload) => handler.current(payload?.date ?? null);
    const onReconnect = () => handler.current(null);

    try {
      const client = echo as unknown as {
        channel: (name: string) => MinimalChannel;
        leave: (name: string) => void;
        connector?: { pusher?: { connection?: MinimalConnection } };
      };
      channel = client.channel(CHANNEL);
      channel.listen(EVENT, onEvent);
      connection = client.connector?.pusher?.connection ?? null;
      connection?.bind("connected", onReconnect);
    } catch {
      // Realtime is optional; the page keeps working without the socket.
    }

    return () => {
      try {
        channel?.stopListening(EVENT, onEvent);
        connection?.unbind("connected", onReconnect);
        (echo as unknown as { leave: (name: string) => void }).leave(CHANNEL);
      } catch {
        // Ignore teardown errors from an already closed socket.
      }
    };
  }, []);
}

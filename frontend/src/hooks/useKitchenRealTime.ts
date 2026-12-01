import { useEffect, useRef, useState } from "react";
import echo from "@/lib/echo";

type EchoConnection = {
  connector?: { pusher?: { connection?: { state?: string } } };
};

function connectionState(): string {
  return (echo as unknown as EchoConnection)?.connector?.pusher?.connection?.state ?? "unavailable";
}

/**
 * Phase 23 — kitchen display real-time subscription.
 *
 * Subscribes to the private kitchen channels and reports the live connection
 * state. An event is only a notification that persisted state changed, so every
 * event triggers an authoritative re-fetch through the API instead of being
 * applied to local state.
 */
export function useKitchenRealTime(onChange: () => void, stationIds: number[] = []) {
  const handlerRef = useRef(onChange);
  handlerRef.current = onChange;

  const [state, setState] = useState<string>(() => connectionState());

  useEffect(() => {
    const poll = window.setInterval(() => {
      const next = connectionState();
      setState((current) => (current === next ? current : next));
    }, 4000);

    return () => window.clearInterval(poll);
  }, []);

  const channelKey = stationIds.join(",");

  useEffect(() => {
    const channels = ["production.kitchen", "kitchen.operations", ...stationIds.map((id) => `kitchen.station.${id}`)];
    const subscriptions = channels.map((name) => echo.private(name));

    subscriptions.forEach((channel) => {
      channel.listen(".production.job.created", () => handlerRef.current());
      channel.listen(".production.job.updated", () => handlerRef.current());
      channel.listen(".kitchen.queue.updated", () => handlerRef.current());
    });

    return () => {
      channels.forEach((name) => echo.leave(name));
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [channelKey]);

  return { connected: state === "connected", state };
}

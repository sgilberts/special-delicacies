import { useEffect, useRef } from "react";
import echo from "@/lib/echo";
import { invalidateCachedGets } from "@/lib/api";

/**
 * Re-read staff-facing records when a profile is saved elsewhere.
 *
 * The private channel carries only the record id. Without a socket the page
 * still re-reads whenever its tab becomes visible again.
 */
export function useProfileRealtime(kind: "customers" | "staff", onChanged: (id: number | null) => void): void {
  const handler = useRef(onChanged);
  useEffect(() => { handler.current = onChanged; });

  useEffect(() => {
    const channel = `profiles.${kind}`;
    const changed = (id: number | null) => {
      invalidateCachedGets();
      handler.current(id);
    };
    const onVisible = () => { if (document.visibilityState === "visible") changed(null); };

    echo.private(channel).listen(".profile.updated", (payload: { id: number }) => changed(payload.id));
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      echo.leave(channel);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [kind]);
}

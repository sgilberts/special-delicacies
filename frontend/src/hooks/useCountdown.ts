import { useEffect, useState } from "react";
import { secondsLeft } from "@/lib/passwordRecovery";

/**
 * Seconds until an absolute deadline. Each tick re-reads the clock, so a
 * throttled background tab shows the right value as soon as it is visible.
 */
export function useCountdown(deadline: number): number {
  const [, tick] = useState(0);
  const remaining = secondsLeft(deadline);
  const running = remaining > 0;

  useEffect(() => {
    if (!running) return;
    const refresh = () => tick((count) => count + 1);
    const timer = window.setInterval(refresh, 1000);
    document.addEventListener("visibilitychange", refresh);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener("visibilitychange", refresh);
    };
  }, [deadline, running]);

  return remaining;
}

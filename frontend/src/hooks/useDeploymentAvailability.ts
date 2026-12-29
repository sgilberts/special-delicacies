import { useCallback, useEffect, useState } from "react";
import api from "@/lib/api";
import { DEPLOYMENT_AVAILABILITY_EVENT } from "@/lib/deploymentVisibility";

/**
 * The backend's deployment management availability, read from the public
 * endpoint so the footer never guesses. `null` means "not known yet" and hides
 * the link; the page treats it as loading rather than as a state of its own.
 */
export function useDeploymentAvailability(): boolean | null {
  const [enabled, setEnabled] = useState<boolean | null>(null);

  const load = useCallback(() => {
    api.get<{ data: { enabled: boolean } }>("/deployment/availability")
      .then((response) => setEnabled(Boolean(response.data.data.enabled)))
      .catch(() => setEnabled(null));
  }, []);

  useEffect(() => {
    load();
    // The switch on the deployment page and on the admin Settings page both
    // broadcast; refocusing also re-reads, so a tab left open cannot show a
    // stale link after another administrator changed the setting.
    const onUpdate = () => load();
    window.addEventListener(DEPLOYMENT_AVAILABILITY_EVENT, onUpdate);
    window.addEventListener("focus", onUpdate);
    return () => {
      window.removeEventListener(DEPLOYMENT_AVAILABILITY_EVENT, onUpdate);
      window.removeEventListener("focus", onUpdate);
    };
  }, [load]);

  return enabled;
}

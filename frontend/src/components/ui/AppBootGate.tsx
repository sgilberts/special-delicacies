import { useEffect, useRef, useState, type ReactNode } from "react";
import { useLocation } from "react-router-dom";
import { useAuth } from "@/app/providers/useAuth";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { prepareRoute } from "@/app/loader/routePreparation";
import { markInitialEntryComplete } from "@/app/loader/initialEntry";
import BrandedLoader from "./BrandedLoader";

/** The destination never waits longer than this for optional preparation. */
const PREPARE_TIMEOUT_MS = 9_000;
const SLOW_AFTER_MS = 6_000;

/**
 * Holds the first paint until the session, the brand configuration and the
 * destination route's critical data and assets are ready.
 *
 * The loader shows the configured logo from the cache the moment the brand is
 * known, and a neutral placeholder before that — never the shipped default mark.
 * Only the first document entry waits this way; later SPA navigation keeps its
 * quiet route feedback.
 */
export default function AppBootGate({ children }: { children: ReactNode }) {
  const { loading: authLoading, refreshUser } = useAuth();
  const { content, loading: contentLoading, resolved } = useRestaurantContent();
  const location = useLocation();
  const [slow, setSlow] = useState(false);
  const [retrying, setRetrying] = useState(false);
  const [routeReady, setRouteReady] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const prepared = useRef(false);

  const booting = authLoading || contentLoading;
  const gating = booting || !routeReady;

  // Prepare the destination route once the session and brand are known. The
  // prepared reads are consumed by the page that mounts when the loader hides.
  useEffect(() => {
    if (booting || prepared.current) return;
    prepared.current = true;

    let cancelled = false;
    const timeout = new Promise<void>((resolve) => {
      window.setTimeout(resolve, PREPARE_TIMEOUT_MS);
    });

    void Promise.race([prepareRoute(location.pathname), timeout]).finally(() => {
      if (cancelled) return;
      setRouteReady(true);
      markInitialEntryComplete();
    });

    return () => {
      cancelled = true;
    };
    // location.pathname is read once: the first route cannot change before the
    // gate opens, and later navigation must not re-gate.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [booting, attempt]);

  useEffect(() => {
    if (!gating) {
      setSlow(false);
      return;
    }

    const timer = window.setTimeout(() => setSlow(true), SLOW_AFTER_MS);
    return () => window.clearTimeout(timer);
  }, [gating]);

  const retry = () => {
    setRetrying(true);
    setSlow(false);
    prepared.current = false;
    setRouteReady(false);
    setAttempt((value) => value + 1);
    // Both sources are re-requested: the session and the brand payload.
    window.dispatchEvent(new Event("restaurant-content-updated"));
    void refreshUser().finally(() => setRetrying(false));
  };

  if (!gating) return <>{children}</>;

  // With the branded loader switched off the first paint stays plain, but a
  // boot that stalls must never leave an empty document: after the slow
  // threshold the loader (and its retry) takes over.
  if (content.page_loader_enabled === false && !slow) {
    return <div className="min-h-screen bg-[var(--color-background)]" role="status" aria-label="Loading" />;
  }

  return (
    <BrandedLoader
      logoUrl={content.restaurant_logo}
      brandName={content.restaurant_name}
      brandingResolved={resolved}
      slow={slow}
      onRetry={retry}
      retrying={retrying}
    />
  );
}

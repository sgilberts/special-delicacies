import { useEffect, useState, type ReactNode } from "react";
import { useAuth } from "@/app/providers/useAuth";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import BrandedLoader from "./BrandedLoader";

/**
 * Holds the first paint until the session and the brand configuration are
 * known, so the app never flashes the wrong theme, the wrong navigation or a
 * signed-out shell before the visitor's identity arrives.
 *
 * The branded composition is an administrator setting: when it is switched
 * off, the same wait shows the plain theme surface instead. After a slow start
 * the loader offers a retry rather than leaving the visitor on a silent screen.
 */
export default function AppBootGate({ children }: { children: ReactNode }) {
  const { loading: authLoading, refreshUser } = useAuth();
  const { content, loading: contentLoading } = useRestaurantContent();
  const [slow, setSlow] = useState(false);
  const [retrying, setRetrying] = useState(false);

  const booting = authLoading || contentLoading;

  useEffect(() => {
    if (!booting) {
      setSlow(false);
      return;
    }

    const timer = window.setTimeout(() => setSlow(true), 6000);
    return () => window.clearTimeout(timer);
  }, [booting]);

  const retry = () => {
    setRetrying(true);
    setSlow(false);
    // Both sources are re-requested: the session and the brand payload.
    window.dispatchEvent(new Event("restaurant-content-updated"));
    void refreshUser().finally(() => setRetrying(false));
  };

  if (!booting) return <>{children}</>;

  if (content.page_loader_enabled === false) {
    return <div className="min-h-screen bg-[var(--color-background)]" role="status" aria-label="Loading" />;
  }

  return (
    <BrandedLoader
      logoUrl={content.restaurant_logo}
      brandName={content.restaurant_name}
      slow={slow}
      onRetry={retry}
      retrying={retrying}
    />
  );
}

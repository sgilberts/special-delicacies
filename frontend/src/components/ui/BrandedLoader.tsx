import { useEffect, useState } from "react";
import { RefreshCw, Utensils } from "lucide-react";
import { assetUrl } from "@/lib/assetUrl";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { isInitialEntry } from "@/app/loader/initialEntry";

export interface BrandedLoaderProps {
  /** The restaurant's own configured logo; a brand tile is shown when there is none. */
  logoUrl?: string | null;
  brandName?: string;
  /** Short line under the brand name. */
  caption?: string;
  /** `full` covers the viewport for the bootstrap; `preview` sits inside a card. */
  variant?: "full" | "preview";
  /** Shown after a slow start so the visitor is never stuck on a silent screen. */
  slow?: boolean;
  /**
   * False until the configured brand is known. While false the loader shows a
   * neutral placeholder — never the shipped default mark — so a configured
   * logo can never be preceded by a different one.
   */
  brandingResolved?: boolean;
  onRetry?: () => void;
  retrying?: boolean;
}

type LogoStatus = "idle" | "loading" | "ready" | "failed";

/**
 * The administrator-controlled branded loader.
 *
 * It shows the restaurant's actual logo in a quiet composition built entirely
 * from the global theme tokens, so it follows Light / Dark / System and the
 * configured brand accent. The logo is decoded before it is revealed and the
 * frame is fixed, so the loader never reflows when it arrives. Motion stops for
 * reduced-motion visitors.
 */
export default function BrandedLoader({
  logoUrl,
  brandName: brandNameProp,
  caption = "Preparing your table…",
  variant = "full",
  slow = false,
  brandingResolved = true,
  onRetry,
  retrying = false,
}: BrandedLoaderProps) {
  // The name comes from the restaurant record; the prop only lets a caller
  // reuse the loader with an explicit brand, never a hard-coded one.
  const restaurantName = useRestaurantName();
  const brandName = brandNameProp ?? restaurantName;
  const resolvedLogo = assetUrl(logoUrl) ?? null;
  const [logoStatus, setLogoStatus] = useState<LogoStatus>("idle");

  useEffect(() => {
    if (!resolvedLogo) {
      setLogoStatus("idle");
      return;
    }

    let active = true;
    setLogoStatus("loading");
    const image = new Image();
    image.decoding = "async";
    image.onload = () => {
      if (active) setLogoStatus("ready");
    };
    image.onerror = () => {
      if (active) setLogoStatus("failed");
    };
    image.src = resolvedLogo;
    if (image.complete && image.naturalWidth > 0) setLogoStatus("ready");

    return () => {
      active = false;
      image.onload = null;
      image.onerror = null;
    };
  }, [resolvedLogo]);

  const showLogo = brandingResolved && resolvedLogo !== null && logoStatus !== "failed";
  const showBrandTile = brandingResolved && (!resolvedLogo || logoStatus === "failed");

  return (
    <div
      className={
        variant === "full"
          ? "fixed inset-0 z-[80] flex items-center justify-center bg-[var(--color-background)]"
          : "flex min-h-full items-center justify-center"
      }
      role="status"
      aria-live="polite"
      aria-label={brandingResolved ? `${brandName} is loading` : "Loading"}
    >
      <div className={`sd-loader${variant === "preview" ? " sd-loader--preview" : ""}`}>
        <div className="sd-loader__halo" aria-hidden="true">
          <div className={`sd-loader__mark ${showBrandTile ? "sd-loader__mark--brand" : ""}`}>
            {showLogo ? (
              <>
                <img
                  src={resolvedLogo}
                  alt=""
                  decoding="async"
                  fetchPriority="high"
                  style={{ opacity: logoStatus === "ready" ? 1 : 0 }}
                />
                {logoStatus !== "ready" ? <span className="sd-loader__skeleton" /> : null}
              </>
            ) : showBrandTile ? (
              <Utensils className="h-8 w-8" />
            ) : (
              <span className="sd-loader__skeleton" />
            )}
          </div>
        </div>

        <div>
          {brandingResolved ? <p className="sd-loader__title">{brandName}</p> : null}
          <p className="sd-loader__caption">{slow ? "This is taking longer than usual." : caption}</p>
        </div>

        <div className="sd-loader__track" aria-hidden="true">
          <span />
        </div>

        {slow && onRetry ? (
          <button
            type="button"
            onClick={onRetry}
            disabled={retrying}
            className="inline-flex items-center gap-2 rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] px-4 py-2 text-xs font-bold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)] disabled:opacity-60"
          >
            <RefreshCw className={`h-3.5 w-3.5 ${retrying ? "animate-spin" : ""}`} aria-hidden="true" />
            {retrying ? "Retrying…" : "Retry now"}
          </button>
        ) : null}
      </div>
    </div>
  );
}

/** Subtle feedback for a route chunk that is still arriving — never a full-screen cover. */
export function RouteLoading({ label = "Opening…" }: { label?: string }) {
  return (
    <div className="sd-route-loader" role="status" aria-live="polite">
      <span className="sd-route-loader__bar" aria-hidden="true">
        <span />
      </span>
      {label}
    </div>
  );
}

/**
 * Suspense fallback for lazy routes. On the first document entry the branded
 * loader stays up (the destination is still being prepared); ordinary SPA
 * navigation keeps the quiet line.
 */
export function RouteTransitionFallback() {
  const { content, resolved } = useRestaurantContent();
  const restaurantName = useRestaurantName();

  if (!isInitialEntry()) return <RouteLoading />;

  return (
    <BrandedLoader
      logoUrl={content.restaurant_logo}
      brandName={restaurantName}
      brandingResolved={resolved}
    />
  );
}

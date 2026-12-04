import { RefreshCw, Utensils } from "lucide-react";
import { assetUrl } from "@/lib/assetUrl";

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
  onRetry?: () => void;
  retrying?: boolean;
}

/**
 * The administrator-controlled branded loader.
 *
 * It shows the restaurant's actual logo in a quiet composition built entirely
 * from the global theme tokens, so it follows Light / Dark / System and the
 * configured brand accent. Motion stops for reduced-motion visitors.
 */
export default function BrandedLoader({
  logoUrl,
  brandName = "Special Delicacies",
  caption = "Preparing your table…",
  variant = "full",
  slow = false,
  onRetry,
  retrying = false,
}: BrandedLoaderProps) {
  const resolvedLogo = assetUrl(logoUrl) ?? null;

  return (
    <div
      className={
        variant === "full"
          ? "fixed inset-0 z-[80] flex items-center justify-center bg-[var(--color-background)]"
          : "flex min-h-full items-center justify-center"
      }
      role="status"
      aria-live="polite"
      aria-label={`${brandName} is loading`}
    >
      <div className={`sd-loader${variant === "preview" ? " sd-loader--preview" : ""}`}>
        <div className="sd-loader__halo" aria-hidden="true">
          <div className={`sd-loader__mark ${resolvedLogo ? "" : "sd-loader__mark--brand"}`}>
            {resolvedLogo ? <img src={resolvedLogo} alt="" /> : <Utensils className="h-8 w-8" />}
          </div>
        </div>

        <div>
          <p className="sd-loader__title">{brandName}</p>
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

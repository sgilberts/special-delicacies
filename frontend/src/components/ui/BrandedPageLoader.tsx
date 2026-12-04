import { RefreshCw, Utensils } from "lucide-react";
import { assetUrl } from "@/lib/assetUrl";

interface BrandedPageLoaderProps {
  /** The restaurant's own logo from the branding settings. */
  logoUrl?: string | null;
  restaurantName?: string;
  /** `stalled` offers a retry instead of pretending the app is still loading. */
  state?: "loading" | "stalled";
  message?: string;
  onRetry?: () => void;
}

/**
 * The administrator-controlled branded loader.
 *
 * Shown only while the application is genuinely bootstrapping (restaurant
 * content and session). It uses the configured logo and the global theme
 * tokens, so it follows the brand colours and the light/dark/system mode.
 * Motion is decorative and removed for reduced-motion users.
 */
export default function BrandedPageLoader({
  logoUrl,
  restaurantName = "Special Delicacies",
  state = "loading",
  message,
  onRetry,
}: BrandedPageLoaderProps) {
  const logo = assetUrl(logoUrl) ?? null;
  const stalled = state === "stalled";

  return (
    <div
      className="fixed inset-0 z-[100] flex flex-col items-center justify-center gap-6 px-6 text-center"
      style={{ background: "var(--color-background)", color: "var(--color-text)" }}
      role="status"
      aria-live="polite"
      aria-busy={!stalled}
    >
      <div className="sd-loader-mark relative grid h-28 w-28 place-items-center">
        <span
          className="sd-loader-ring absolute inset-0 rounded-full"
          style={{
            background:
              "conic-gradient(from 0deg, transparent 0deg, var(--color-accent) 90deg, var(--color-highlight) 180deg, transparent 300deg)",
          }}
          aria-hidden="true"
        />
        <span
          className="absolute inset-[3px] rounded-full"
          style={{ background: "var(--color-background)" }}
          aria-hidden="true"
        />
        <span
          className="relative grid h-[86px] w-[86px] place-items-center overflow-hidden rounded-full border shadow-sm"
          style={{
            background: "var(--color-surface)",
            borderColor: "var(--color-border)",
          }}
        >
          {logo ? (
            <img src={logo} alt="" className="h-full w-full object-contain p-2" />
          ) : (
            <Utensils className="h-8 w-8" style={{ color: "var(--color-accent)" }} aria-hidden="true" />
          )}
        </span>
      </div>

      <div className="space-y-1.5">
        <p className="font-display text-xl font-extrabold tracking-tight sm:text-2xl">{restaurantName}</p>
        <p
          className="text-[10px] font-bold uppercase tracking-[0.24em]"
          style={{ color: "var(--color-accent)" }}
        >
          {stalled ? "Taking longer than expected" : "Preparing your table"}
        </p>
      </div>

      {stalled ? (
        <div className="max-w-sm space-y-3">
          <p className="text-sm" style={{ color: "var(--color-text-secondary)" }}>
            {message ?? "The restaurant configuration did not load. Check your connection and try again."}
          </p>
          <button
            type="button"
            onClick={onRetry}
            className="inline-flex items-center gap-2 rounded-full px-5 py-2.5 text-sm font-bold shadow-sm transition-transform hover:-translate-y-0.5 focus-visible:outline-none focus-visible:ring-2"
            style={{
              background: "var(--color-accent)",
              color: "var(--color-on-accent)",
            }}
          >
            <RefreshCw className="h-4 w-4" aria-hidden="true" />
            Try again
          </button>
        </div>
      ) : (
        <div className="w-56 max-w-full space-y-2">
          <div
            className="h-1.5 w-full overflow-hidden rounded-full"
            style={{ background: "var(--color-surface-secondary)" }}
          >
            <span
              className="sd-loader-bar block h-full w-1/3 rounded-full"
              style={{ background: "var(--gradient-sunset-spice)" }}
            />
          </div>
          <p className="text-xs" style={{ color: "var(--color-text-secondary)" }}>
            {message ?? "Loading your workspace"}
          </p>
        </div>
      )}
    </div>
  );
}

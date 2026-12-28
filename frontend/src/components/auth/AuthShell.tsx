import type { ReactNode } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Utensils } from "lucide-react";
import ThemeToggle from "@/components/public/ThemeToggle";
import { assetUrl } from "@/lib/assetUrl";

type AuthShellProps = {
  backTo: string;
  backLabel: string;
  brandName: string;
  brandLogo?: string | null;
  children: ReactNode;
};

/**
 * Shared chrome for the authentication screens: frosted app bar, brand lockup
 * and the theme control. Purely presentational — navigation targets and the
 * theme handler are supplied by the pages.
 */
export default function AuthShell({
  backTo,
  backLabel,
  brandName,
  brandLogo,
  children,
}: AuthShellProps) {
  const logo = brandLogo ? assetUrl(brandLogo) : null;

  return (
    <div className="flex min-h-dvh flex-col bg-[var(--color-background)] text-[var(--color-text)]">
      <header className="sd-glass-bar sticky top-0 z-30">
        <div className="sd-container flex min-h-14 items-center justify-between gap-3">
          <div className="flex min-w-0 items-center gap-2">
            <Link
              to={backTo}
              aria-label={backLabel}
              className="inline-flex min-h-11 min-w-11 items-center justify-center gap-2 rounded-full px-2 text-[var(--color-text-secondary)] transition-colors hover:bg-[var(--color-surface-secondary)] hover:text-[var(--color-text)]"
            >
              <ArrowLeft size={20} />
              <span className="hidden text-xs font-semibold sm:inline">{backLabel}</span>
            </Link>
            <span className="hidden h-5 w-px bg-[var(--color-border)] sm:block" aria-hidden="true" />
            <div className="flex min-w-0 items-center gap-2">
              {logo ? (
                <img
                  src={logo}
                  alt=""
                  className="h-8 w-8 shrink-0 rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] object-contain p-0.5"
                />
              ) : (
                <span className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_14%,transparent)] text-[var(--color-accent)]">
                  <Utensils size={16} />
                </span>
              )}
              <span className="truncate text-sm font-bold text-[var(--color-primary)]" style={{ fontFamily: "var(--font-display)" }}>
                {brandName}
              </span>
            </div>
          </div>
          <ThemeToggle />
        </div>
      </header>
      <main className="relative flex-1 overflow-hidden">{children}</main>
    </div>
  );
}

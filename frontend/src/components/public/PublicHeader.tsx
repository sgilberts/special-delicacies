import { NavLink, Link } from "react-router-dom";
import { Menu, UserRound } from "lucide-react";
import ThemeToggle from "./ThemeToggle";
import NotificationBell from "./NotificationBell";
import { publicNavLinks } from "./publicNavLinks";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";

interface PublicHeaderProps {
  /** Opens the shared mobile navigation drawer (owned by PublicLayout). */
  onOpenNav: () => void;
}

export default function PublicHeader({ onOpenNav }: PublicHeaderProps) {
  const { content } = useRestaurantContent();
  const logoUrl = assetUrl(content.restaurant_logo);

  const navLinkClass = ({ isActive }: { isActive: boolean }) =>
    `sd-label-sm inline-flex min-h-10 items-center rounded-full px-4 transition-colors ${
      isActive
        ? "bg-[var(--color-surface-secondary)] text-[var(--color-text)]"
        : "text-[var(--color-text-secondary)] hover:bg-[var(--color-surface-secondary)] hover:text-[var(--color-text)]"
    }`;

  const brand = (
    <Link to="/" className="flex min-w-0 items-center gap-2.5 no-underline" style={{ color: "inherit" }} aria-label={content.restaurant_name || "Special Delicacies home"}>
      {logoUrl ? (
        <img src={logoUrl} alt="" className="h-9 w-9 flex-shrink-0 rounded-[var(--radius-md)] object-contain" />
      ) : (
        <span
          className="grid h-9 w-9 flex-shrink-0 place-items-center rounded-[var(--radius-md)] font-display text-sm font-extrabold"
          style={{ backgroundImage: "var(--gradient-sunset-spice)", color: "var(--color-on-accent)" }}
          aria-hidden="true"
        >
          SD
        </span>
      )}
      <span className="flex min-w-0 flex-col leading-none">
        <span className="sd-eyebrow" style={{ fontSize: "9px", letterSpacing: "0.22em" }}>Special</span>
        <span className="truncate font-display text-[17px] font-extrabold tracking-[-0.4px]" style={{ color: "var(--color-text)" }}>
          {content.restaurant_name || "Delicacies"}
        </span>
      </span>
    </Link>
  );

  return (
    <header className="sd-glass sticky top-0 z-40 w-full sd-safe-top">
      <div className="sd-container">
        {/* Mobile header — native app proportions */}
        <div className="flex h-14 items-center justify-between gap-2 lg:hidden">
          {brand}
          <div className="flex flex-shrink-0 items-center gap-1.5">
            <NotificationBell />
            <Link
              to="/account"
              aria-label="Customer account"
              className="grid h-10 w-10 place-items-center rounded-full text-[var(--color-text-secondary)] transition-colors hover:bg-[var(--color-surface-secondary)] hover:text-[var(--color-text)]"
            >
              <UserRound size={18} />
            </Link>
            <ThemeToggle />
            <button
              type="button"
              onClick={onOpenNav}
              className="grid h-10 w-10 place-items-center rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-text)]"
              aria-label="Open navigation menu"
              aria-haspopup="dialog"
            >
              <Menu size={18} />
            </button>
          </div>
        </div>

        {/* Desktop header */}
        <div className="hidden h-[72px] items-center justify-between gap-6 lg:flex">
          {brand}

          <nav className="flex flex-1 items-center justify-center gap-1" aria-label="Main navigation">
            {publicNavLinks.map(({ to, label, end }) => (
              <NavLink key={to} to={to} end={end} className={navLinkClass}>
                {label}
              </NavLink>
            ))}
          </nav>

          <div className="flex flex-shrink-0 items-center gap-2">
            <NotificationBell />
            <Link
              to="/account"
              className="sd-btn sd-btn--secondary sd-btn--sm min-h-10"
              aria-label="Customer account"
            >
              <UserRound size={16} />
              Account
            </Link>
            <ThemeToggle />
          </div>
        </div>
      </div>
    </header>
  );
}

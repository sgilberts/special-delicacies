import { useEffect, useRef } from "react";
import { Link, NavLink, useLocation } from "react-router-dom";
import { UserRound, X } from "lucide-react";
import ThemeToggle from "./ThemeToggle";
import { publicNavLinks } from "./publicNavLinks";

interface PublicNavDrawerProps {
  open: boolean;
  onClose: () => void;
}

/**
 * Mobile navigation drawer. It is the always-available public menu: the bottom
 * bar carries the four most-used destinations and hands everything else to
 * this drawer, so Catering and Reservations are never unreachable on a phone.
 * It presents as a native bottom sheet with grouped destination tiles.
 */
export default function PublicNavDrawer({ open, onClose }: PublicNavDrawerProps) {
  const closeButtonRef = useRef<HTMLButtonElement | null>(null);
  const restoreFocusRef = useRef<HTMLElement | null>(null);
  const { pathname } = useLocation();

  // Any navigation — including one not started by a drawer link — closes it.
  const previousPathRef = useRef(pathname);
  useEffect(() => {
    if (previousPathRef.current === pathname) return;
    previousPathRef.current = pathname;
    if (open) onClose();
  }, [pathname, open, onClose]);

  useEffect(() => {
    if (!open) return;

    restoreFocusRef.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    closeButtonRef.current?.focus();

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        onClose();
      }
    };
    document.addEventListener("keydown", onKeyDown);

    return () => {
      document.removeEventListener("keydown", onKeyDown);
      document.body.style.overflow = previousOverflow;
      restoreFocusRef.current?.focus?.();
    };
  }, [open, onClose]);

  if (!open) return null;

  return (
    <div className="sd-overlay lg:hidden" role="presentation" onClick={onClose}>
      <div
        role="dialog"
        aria-modal="true"
        aria-label="Site navigation"
        className="sd-sheet max-h-[85dvh]"
        onClick={(event) => event.stopPropagation()}
      >
        <div className="sd-sheet__handle" aria-hidden="true" />
        <div className="sd-sheet__header">
          <span className="sd-eyebrow flex-1">Explore</span>
          <button
            ref={closeButtonRef}
            type="button"
            onClick={onClose}
            aria-label="Close navigation menu"
            className="grid h-11 w-11 place-items-center rounded-full bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)] transition-colors hover:text-[var(--color-text)]"
          >
            <X size={18} />
          </button>
        </div>

        <nav aria-label="Public site" className="flex-1 overflow-y-auto overscroll-contain p-4">
          <ul className="grid grid-cols-2 gap-2.5">
            {publicNavLinks.map(({ to, label, icon: Icon, end }) => (
              <li key={to}>
                <NavLink
                  to={to}
                  end={end}
                  onClick={onClose}
                  className="flex min-h-[64px] flex-col justify-between gap-3 rounded-[var(--radius-lg)] border border-[var(--color-border)] bg-[var(--color-surface)] p-3.5 text-sm font-semibold no-underline transition-colors hover:border-[var(--color-accent)]"
                  style={({ isActive }) => ({
                    color: isActive ? "var(--color-accent)" : "var(--color-text)",
                    background: isActive ? "var(--color-surface-secondary)" : undefined,
                  })}
                >
                  <Icon size={20} strokeWidth={1.9} aria-hidden="true" />
                  <span>{label}</span>
                </NavLink>
              </li>
            ))}
          </ul>
        </nav>

        <div className="flex items-center justify-between gap-2 border-t border-[var(--color-border)] px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
          <Link
            to="/account"
            onClick={onClose}
            className="inline-flex min-h-11 items-center gap-2 rounded-full px-3 text-sm font-semibold no-underline"
            style={{ color: "var(--color-text-secondary)" }}
          >
            <UserRound size={18} aria-hidden="true" />
            My account
          </Link>
          <ThemeToggle />
        </div>
      </div>
    </div>
  );
}

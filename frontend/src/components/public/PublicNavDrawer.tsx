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
    <div className="fixed inset-0 z-[60] lg:hidden" role="presentation">
      <div
        className="absolute inset-0 bg-black/50"
        onClick={onClose}
        aria-hidden="true"
      />
      <div
        role="dialog"
        aria-modal="true"
        aria-label="Site navigation"
        className="absolute right-0 top-0 flex h-full w-[min(20rem,85vw)] flex-col border-l shadow-2xl transition-transform motion-reduce:transition-none"
        style={{
          background: "var(--color-surface)",
          borderColor: "var(--color-border)",
          paddingBottom: "env(safe-area-inset-bottom, 0px)",
        }}
      >
        <div
          className="flex items-center justify-between border-b px-4 py-3"
          style={{ borderColor: "var(--color-border)" }}
        >
          <span className="text-xs font-bold uppercase tracking-widest" style={{ color: "var(--color-accent)" }}>
            Menu
          </span>
          <button
            ref={closeButtonRef}
            type="button"
            onClick={onClose}
            aria-label="Close navigation menu"
            className="grid h-11 w-11 place-items-center rounded-full transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
            style={{
              color: "var(--color-text-secondary)",
              background: "var(--color-surface-secondary)",
              outlineColor: "var(--color-accent)",
            }}
          >
            <X size={18} />
          </button>
        </div>

        <nav aria-label="Public site" className="flex-1 overflow-y-auto overscroll-contain px-2 py-3">
          <ul className="space-y-1">
            {publicNavLinks.map(({ to, label, icon: Icon, end }) => (
              <li key={to}>
                <NavLink
                  to={to}
                  end={end}
                  onClick={onClose}
                  className="flex min-h-[48px] items-center gap-3 rounded-xl px-3 text-sm font-semibold no-underline transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                  style={({ isActive }) => ({
                    color: isActive ? "var(--color-accent)" : "var(--color-text)",
                    background: isActive ? "var(--color-surface-secondary)" : "transparent",
                    outlineColor: "var(--color-accent)",
                  })}
                >
                  <Icon size={19} strokeWidth={1.9} aria-hidden="true" />
                  <span>{label}</span>
                </NavLink>
              </li>
            ))}
          </ul>
        </nav>

        <div
          className="flex items-center justify-between gap-2 border-t px-3 py-3"
          style={{ borderColor: "var(--color-border)" }}
        >
          <Link
            to="/account"
            onClick={onClose}
            className="inline-flex min-h-[44px] items-center gap-2 rounded-lg px-2 text-sm font-semibold no-underline"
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

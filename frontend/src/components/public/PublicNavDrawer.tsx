import { useEffect, useRef } from "react";
import { Link, NavLink, useLocation } from "react-router-dom";
import { ChevronRight, PackageSearch, ShoppingBag, UserRound, X } from "lucide-react";
import { motion, useReducedMotion } from "framer-motion";
import ThemeToggle from "./ThemeToggle";
import { publicNavLinks } from "./publicNavLinks";
import { getSpiceTileAccent } from "@/lib/hospitality";
import { SD_EASE_OUT, useSwipeDismiss } from "@/components/ui/MotionPrimitives";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import Tooltip from "@/components/ui/Tooltip";

interface PublicNavDrawerProps {
  open: boolean;
  onClose: () => void;
}

/**
 * Mobile navigation drawer / bottom sheet. Carries every public destination,
 * quick actions for Delivery & Order Tracking, customer account, and theme mode.
 */
export default function PublicNavDrawer({ open, onClose }: PublicNavDrawerProps) {
  const closeButtonRef = useRef<HTMLButtonElement | null>(null);
  const restoreFocusRef = useRef<HTMLElement | null>(null);
  const { pathname } = useLocation();
  const restaurantName = useRestaurantName();
  const reduce = useReducedMotion();
  const onDragEnd = useSwipeDismiss("y", onClose);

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
    <div className="fixed inset-0 z-[60] lg:hidden flex items-end sm:items-stretch sm:justify-end" role="presentation">
      <div
        className="sd-fade-in absolute inset-0 bg-black/55 backdrop-blur-xs"
        onClick={onClose}
        aria-hidden="true"
      />
      <motion.div
        role="dialog"
        aria-modal="true"
        aria-label="Site navigation"
        initial={reduce ? false : { y: 36, opacity: 0.85 }}
        animate={{ y: 0, opacity: 1 }}
        transition={reduce ? { duration: 0 } : { duration: 0.24, ease: SD_EASE_OUT }}
        drag={reduce ? false : "y"}
        dragConstraints={{ top: 0, bottom: 0 }}
        dragElastic={{ top: 0, bottom: 0.25 }}
        onDragEnd={onDragEnd}
        className="relative flex max-h-[88vh] sm:max-h-none w-full sm:w-[min(22rem,88vw)] sm:h-full flex-col rounded-t-3xl sm:rounded-none border-t sm:border-t-0 sm:border-l shadow-2xl"
        style={{
          background: "var(--color-surface)",
          borderColor: "var(--color-border)",
          paddingBottom: "env(safe-area-inset-bottom, 0px)",
        }}
      >
        {/* Mobile grab handle */}
        <div className="flex justify-center pt-2.5 pb-1 sm:hidden" aria-hidden="true">
          <span className="h-1 w-10 rounded-full bg-[var(--color-border)]" />
        </div>

        <div
          className="flex items-center justify-between border-b px-5 py-3.5"
          style={{ borderColor: "var(--color-border)" }}
        >
          <div>
            <span className="text-[10px] font-bold uppercase tracking-[0.18em]" style={{ color: "var(--color-accent)" }}>
              {restaurantName}
            </span>
            <p className="font-display text-base font-extrabold text-[var(--color-text)]">Explore &amp; Order</p>
          </div>
          <Tooltip label="Close navigation menu">
            <button
              ref={closeButtonRef}
              type="button"
              onClick={onClose}
              aria-label="Close navigation menu"
              className="grid h-10 w-10 place-items-center rounded-full transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
              style={{
                color: "var(--color-text-secondary)",
                background: "var(--color-surface-secondary)",
                outlineColor: "var(--color-accent)",
              }}
            >
              <X size={18} />
            </button>
          </Tooltip>
        </div>

        {/* Quick service CTAs */}
        <div className="grid grid-cols-2 gap-2.5 px-4 pt-4">
          <Link
            to="/delivery"
            onClick={onClose}
            className="btn-accent !rounded-2xl !px-3 !py-2.5 !text-xs justify-center"
          >
            <ShoppingBag size={15} />
            Order Delivery
          </Link>
          <Link
            to="/track-order"
            onClick={onClose}
            className="btn-ghost !rounded-2xl !px-3 !py-2.5 !text-xs justify-center"
          >
            <PackageSearch size={15} />
            Track Order
          </Link>
        </div>

        <nav aria-label="Public site" className="flex-1 overflow-y-auto overscroll-contain px-4 py-4">
          <ul className="space-y-1.5">
            {publicNavLinks.map(({ to, label, icon: Icon, end }, index) => {
              const tile = getSpiceTileAccent(index);
              return (
                <li key={to}>
                  <NavLink
                    to={to}
                    end={end}
                    onClick={onClose}
                    className="flex min-h-[50px] items-center justify-between gap-3 rounded-2xl px-3 py-1.5 text-sm font-semibold no-underline transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                    style={({ isActive }) => ({
                      color: isActive ? "var(--color-accent)" : "var(--color-text)",
                      background: isActive ? "var(--accent-bg)" : "transparent",
                      outlineColor: "var(--color-accent)",
                    })}
                  >
                    <span className="flex items-center gap-3">
                      <span className={`grid h-9 w-9 place-items-center rounded-xl border ${tile.bg} ${tile.text} ${tile.border}`}>
                        <Icon size={17} strokeWidth={2} aria-hidden="true" />
                      </span>
                      <span>{label}</span>
                    </span>
                    <ChevronRight size={16} className="opacity-45" />
                  </NavLink>
                </li>
              );
            })}
          </ul>
        </nav>

        <div
          className="flex items-center justify-between gap-2 border-t px-4 py-3.5"
          style={{ borderColor: "var(--color-border)" }}
        >
          <Link
            to="/account"
            onClick={onClose}
            className="inline-flex min-h-[44px] items-center gap-2.5 rounded-xl bg-[var(--color-surface-secondary)] px-3.5 text-sm font-semibold no-underline text-[var(--color-text)]"
          >
            <UserRound size={17} className="text-[var(--color-accent)]" aria-hidden="true" />
            My Account
          </Link>
          <ThemeToggle />
        </div>
      </motion.div>
    </div>
  );
}

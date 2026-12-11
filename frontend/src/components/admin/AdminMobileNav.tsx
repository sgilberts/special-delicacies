import { useCallback, useEffect, useState } from "react";
import { NavLink, useLocation } from "react-router-dom";
import { Grid2X2, LayoutDashboard, MessageCircle, MoreHorizontal, ShoppingBag, X } from "lucide-react";
import { motion, useReducedMotion } from "framer-motion";
import type { NavSection } from "./adminNavigation";
import { SD_EASE_OUT, useSwipeDismiss } from "@/components/ui/MotionPrimitives";

interface AdminMobileNavProps {
  sections: NavSection[];
}

/**
 * Native-style admin navigation for phones and tablets (<1024px).
 * The bottom bar carries the four most-used destinations and the "More"
 * sheet renders every remaining entry from getNavSections(user) — so no
 * permission-gated route ever becomes unreachable on a small screen.
 */
export default function AdminMobileNav({ sections }: AdminMobileNavProps) {
  const [open, setOpen] = useState(false);
  const { pathname } = useLocation();

  // Navigating (including via the sheet) closes it.
  useEffect(() => {
    setOpen(false);
  }, [pathname]);

  useEffect(() => {
    if (!open) return;
    const previous = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setOpen(false);
    };
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("keydown", onKey);
      document.body.style.overflow = previous;
    };
  }, [open]);

  const allItems = sections.flatMap((section) => section.items);
  const find = (to: string) => allItems.find((item) => item.to === to);
  const dashboard = find("/admin");
  const orders = find("/admin/orders");
  const chat = allItems.find((item) => item.to === "/admin/chat");

  const close = useCallback(() => setOpen(false), []);
  const reduce = useReducedMotion();
  const onDragEnd = useSwipeDismiss("y", close);

  return (
    <>
      <nav aria-label="Admin mobile navigation" className="sd-bottom-nav" data-admin>
        {dashboard && (
          <NavLink to={dashboard.to} end className="sd-bottom-nav__item">
            <LayoutDashboard size={21} strokeWidth={1.9} aria-hidden="true" />
            <span>Dashboard</span>
          </NavLink>
        )}
        {orders && (
          <NavLink to={orders.to} className="sd-bottom-nav__item">
            <ShoppingBag size={21} strokeWidth={1.9} aria-hidden="true" />
            <span>Orders</span>
          </NavLink>
        )}
        {chat && (
          <NavLink to={chat.to} className="sd-bottom-nav__item">
            <MessageCircle size={21} strokeWidth={1.9} aria-hidden="true" />
            <span>Chat</span>
          </NavLink>
        )}
        <button
          type="button"
          onClick={() => setOpen(true)}
          className="sd-bottom-nav__item"
          aria-haspopup="dialog"
          aria-expanded={open}
        >
          <MoreHorizontal size={21} strokeWidth={1.9} aria-hidden="true" />
          <span>More</span>
        </button>
      </nav>

      {open && (
        <div className="sd-overlay lg:hidden" role="presentation" onClick={close}>
          <motion.div
            role="dialog"
            aria-modal="true"
            aria-label="All admin destinations"
            initial={reduce ? false : { y: 40, opacity: 0.9 }}
            animate={{ y: 0, opacity: 1 }}
            transition={reduce ? { duration: 0 } : { duration: 0.24, ease: SD_EASE_OUT }}
            drag={reduce ? false : "y"}
            dragConstraints={{ top: 0, bottom: 0 }}
            dragElastic={{ top: 0, bottom: 0.25 }}
            onDragEnd={onDragEnd}
            className="sd-sheet max-h-[88dvh]"
            onClick={(event) => event.stopPropagation()}
          >
            <div className="sd-sheet__handle" aria-hidden="true" />
            <div className="sd-sheet__header">
              <Grid2X2 size={18} className="text-[var(--color-accent)]" aria-hidden="true" />
              <span className="sd-headline-sm flex-1">All destinations</span>
              <button
                type="button"
                onClick={close}
                aria-label="Close navigation"
                className="grid h-11 w-11 place-items-center rounded-full bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]"
              >
                <X size={18} />
              </button>
            </div>

            <div className="sd-sheet__body space-y-6">
              {sections.map((section) => (
                <div key={section.heading}>
                  <h3 className="sd-label-sm mb-2 uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">
                    {section.heading}
                  </h3>
                  <ul className="grid grid-cols-2 gap-2">
                    {section.items.map((item) => {
                      const Icon = item.icon;
                      return (
                        <li key={item.to}>
                          <NavLink
                            to={item.to}
                            end={item.end}
                            onClick={close}
                            className="flex min-h-[68px] flex-col justify-between gap-2 rounded-[var(--radius-lg)] border border-[var(--color-border)] bg-[var(--color-surface)] p-3 text-xs font-semibold no-underline transition-colors hover:border-[var(--color-accent)]"
                            style={({ isActive }) => ({
                              color: isActive ? "var(--color-accent)" : "var(--color-text)",
                              background: isActive ? "var(--color-surface-secondary)" : undefined,
                            })}
                          >
                            <Icon size={18} strokeWidth={1.9} aria-hidden="true" />
                            <span className="leading-snug">{item.label}</span>
                          </NavLink>
                        </li>
                      );
                    })}
                  </ul>
                </div>
              ))}
            </div>
          </motion.div>
        </div>
      )}
    </>
  );
}

import { NavLink } from "react-router-dom";
import { MoreHorizontal } from "lucide-react";
import { motion, useReducedMotion } from "framer-motion";
import { publicNavLinks } from "./publicNavLinks";
import { SD_SPRING } from "@/components/ui/MotionPrimitives";

/** The four most-used destinations; everything else lives behind "More". */
const BOTTOM_BAR_ROUTES = ["/", "/menu", "/catering", "/reservations"];

interface MobileBottomNavProps {
  /** Opens the shared navigation drawer that carries the remaining links. */
  onOpenMore: () => void;
}

/**
 * Floating glass pill navigation for phones — the same locked shell the
 * staff console uses (`.sd-bottom-nav`), upgraded with haptic-style spring
 * tap physics and a shared active indicator pill.
 */
export default function MobileBottomNav({ onOpenMore }: MobileBottomNavProps) {
  const items = publicNavLinks.filter((link) => BOTTOM_BAR_ROUTES.includes(link.to));
  const reduce = useReducedMotion();

  return (
    <nav aria-label="Mobile navigation" className="sd-bottom-nav" data-public>
      {items.map(({ to, label, bottomLabel, icon: Icon, end }) => (
        <NavLink key={to} to={to} end={end} className="sd-bottom-nav__item relative overflow-hidden" aria-label={label}>
          {({ isActive }) => (
            <motion.span
              whileTap={reduce ? undefined : { scale: 0.9 }}
              transition={SD_SPRING}
              className="relative z-10 flex w-full flex-col items-center justify-center gap-0.5 py-0.5"
            >
              {isActive && !reduce && (
                <motion.span
                  layoutId="public-bottom-nav-pill"
                  transition={SD_SPRING}
                  className="absolute inset-0 -z-10 rounded-full"
                  style={{ background: "var(--gradient-sunset-spice)" }}
                  aria-hidden="true"
                />
              )}
              <Icon size={21} strokeWidth={isActive ? 2.2 : 1.9} aria-hidden="true" />
              <span>{bottomLabel ?? label}</span>
            </motion.span>
          )}
        </NavLink>
      ))}
      <motion.button
        type="button"
        onClick={onOpenMore}
        whileTap={reduce ? undefined : { scale: 0.9 }}
        transition={SD_SPRING}
        className="sd-bottom-nav__item"
        aria-label="More navigation options"
        aria-haspopup="dialog"
      >
        <MoreHorizontal size={21} strokeWidth={1.9} aria-hidden="true" />
        <span>More</span>
      </motion.button>
    </nav>
  );
}

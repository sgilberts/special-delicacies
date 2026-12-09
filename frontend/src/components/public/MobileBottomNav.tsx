import { NavLink } from "react-router-dom";
import { MoreHorizontal } from "lucide-react";
import { publicNavLinks } from "./publicNavLinks";

/** The four most-used destinations; everything else lives behind "More". */
const BOTTOM_BAR_ROUTES = ["/", "/menu", "/catering", "/reservations"];

interface MobileBottomNavProps {
  /** Opens the shared navigation drawer that carries the remaining links. */
  onOpenMore: () => void;
}

/**
 * Floating glass pill navigation for phones — the same locked shell the
 * staff console uses (`.sd-bottom-nav`), so the public site and the
 * administration console share one bottom bar.
 */
export default function MobileBottomNav({ onOpenMore }: MobileBottomNavProps) {
  const items = publicNavLinks.filter((link) => BOTTOM_BAR_ROUTES.includes(link.to));

  return (
    <nav aria-label="Mobile navigation" className="sd-bottom-nav" data-public>
      {items.map(({ to, label, bottomLabel, icon: Icon, end }) => (
        <NavLink key={to} to={to} end={end} className="sd-bottom-nav__item" aria-label={label}>
          <Icon size={21} strokeWidth={1.9} aria-hidden="true" />
          <span>{bottomLabel ?? label}</span>
        </NavLink>
      ))}
      <button
        type="button"
        onClick={onOpenMore}
        className="sd-bottom-nav__item"
        aria-label="More navigation options"
        aria-haspopup="dialog"
      >
        <MoreHorizontal size={21} strokeWidth={1.9} aria-hidden="true" />
        <span>More</span>
      </button>
    </nav>
  );
}

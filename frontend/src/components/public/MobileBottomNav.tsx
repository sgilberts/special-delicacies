import { NavLink } from "react-router-dom";
import { MoreHorizontal } from "lucide-react";
import { publicNavLinks } from "./publicNavLinks";

/** The four most-used destinations; everything else lives behind "More". */
const BOTTOM_BAR_ROUTES = ["/", "/menu", "/catering", "/reservations"];

interface MobileBottomNavProps {
  /** Opens the shared navigation drawer that carries the remaining links. */
  onOpenMore: () => void;
}

export default function MobileBottomNav({ onOpenMore }: MobileBottomNavProps) {
  const items = publicNavLinks.filter((link) => BOTTOM_BAR_ROUTES.includes(link.to));

  return (
    <nav aria-label="Mobile navigation" className="sd-bottom-nav" data-public>
      {items.map(({ to, label, icon: Icon, end }) => (
        <NavLink
          key={to}
          to={to}
          end={end}
          className="sd-bottom-nav__item"
          aria-label={label}
        >
          {({ isActive }) => (
            <>
              <Icon size={21} strokeWidth={isActive ? 2.2 : 1.8} aria-hidden="true" />
              <span>{label}</span>
            </>
          )}
        </NavLink>
      ))}
      <button
        type="button"
        onClick={onOpenMore}
        className="sd-bottom-nav__item"
        aria-label="More navigation options"
        aria-haspopup="dialog"
      >
        <MoreHorizontal size={21} strokeWidth={1.8} aria-hidden="true" />
        <span>More</span>
      </button>
    </nav>
  );
}

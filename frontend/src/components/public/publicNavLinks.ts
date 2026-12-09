import type { ElementType } from "react";
import { Home, UtensilsCrossed, Images, ChefHat, CalendarDays, Info, Phone } from "lucide-react";

export interface PublicNavLink {
  to: string;
  label: string;
  /** Shorter label for the cramped five-slot mobile bottom bar. */
  bottomLabel?: string;
  icon: ElementType;
  end?: boolean;
}

/**
 * The single source of truth for public site navigation, shared by the desktop
 * header, the mobile drawer and the mobile bottom bar so a page can never be
 * reachable in one place and missing from another.
 */
export const publicNavLinks: PublicNavLink[] = [
  { to: "/", label: "Home", icon: Home, end: true },
  { to: "/menu", label: "Menu", icon: UtensilsCrossed },
  { to: "/gallery", label: "Gallery", icon: Images },
  { to: "/catering", label: "Catering", icon: ChefHat },
  { to: "/reservations", label: "Reservations", bottomLabel: "Book", icon: CalendarDays },
  { to: "/about", label: "About", icon: Info },
  { to: "/contact", label: "Contact", icon: Phone },
];

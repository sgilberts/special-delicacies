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
    <nav
      aria-label="Mobile navigation"
      className="fixed bottom-0 left-0 right-0 md:hidden z-50 border-t backdrop-blur-xl shadow-[0_-8px_24px_rgba(30,23,19,0.08)]"
      style={{
        background: "color-mix(in srgb, var(--color-surface) 92%, transparent)",
        borderColor: "var(--color-border)",
        paddingBottom: "env(safe-area-inset-bottom, 0px)",
      }}
    >
      <div className="flex items-stretch h-[64px] px-1">
        {items.map(({ to, label, icon: Icon, end }) => (
          <NavLink
            key={to}
            to={to}
            end={end}
            className="flex-1 flex flex-col items-center justify-center gap-1 no-underline transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
            style={({ isActive }) => ({
              color: isActive ? "var(--color-accent)" : "var(--color-text-secondary)",
              outlineColor: "var(--color-accent)",
            })}
            aria-label={label}
          >
            {({ isActive }) => (
              <>
                <span
                  className={`flex h-7 w-11 items-center justify-center rounded-full transition-all ${
                    isActive ? "bg-[var(--accent-bg)] scale-105" : ""
                  }`}
                >
                  <Icon size={20} strokeWidth={isActive ? 2.3 : 1.8} aria-hidden="true" />
                </span>
                <span className={`text-[10px] leading-none ${isActive ? "font-bold" : "font-semibold"}`}>
                  {label}
                </span>
              </>
            )}
          </NavLink>
        ))}
        <button
          type="button"
          onClick={onOpenMore}
          className="flex-1 flex flex-col items-center justify-center gap-1 transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
          style={{ color: "var(--color-text-secondary)", outlineColor: "var(--color-accent)" }}
          aria-label="More navigation options"
          aria-haspopup="dialog"
        >
          <span className="flex h-7 w-11 items-center justify-center rounded-full">
            <MoreHorizontal size={20} strokeWidth={1.8} aria-hidden="true" />
          </span>
          <span className="text-[10px] font-semibold leading-none">More</span>
        </button>
      </div>
    </nav>
  );
}

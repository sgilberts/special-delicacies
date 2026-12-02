import { useState, useEffect, useCallback } from "react";
import { NavLink, Outlet, useLocation } from "react-router-dom";
import { ChevronDown, Menu, Palette, User, Utensils, X } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import ThemeToggle from "@/components/public/ThemeToggle";
import type { AuthUser } from "@/types/api";
import type { PublicContentResponse } from "@/types/api";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";
import { cachedGet } from "@/lib/api";
import ProfileMenu from "./ProfileMenu";
import AppearanceCustomizer from "./AppearanceCustomizer";
import FullscreenToggle from "./FullscreenToggle";
import AdminMobileNav from "./AdminMobileNav";
import { headerControlClass } from "./headerControlStyles";
import { getNavSections } from "./adminNavigation";

const COLLAPSE_KEY = "sd_admin_sidebar_collapsed";


export default function AdminLayout() {
  const { user } = useAuth();
  const { content } = useRestaurantContent();
  const sections = getNavSections(user);

  const [collapsed, setCollapsed] = useState<boolean>(() => {
    try {
      return localStorage.getItem(COLLAPSE_KEY) === "true";
    } catch {
      return false;
    }
  });
  const [mobileOpen, setMobileOpen] = useState(false);
  const [customizeOpen, setCustomizeOpen] = useState(false);

  const toggleCollapse = useCallback(() => {
    setCollapsed((prev) => {
      const next = !prev;
      try {
        localStorage.setItem(COLLAPSE_KEY, String(next));
      } catch {
        // ignore
      }
      return next;
    });
  }, []);

  // Close mobile drawer on resize to desktop
  useEffect(() => {
    const onResize = () => {
      if (window.innerWidth >= 1024) setMobileOpen(false);
    };
    window.addEventListener("resize", onResize);
    return () => window.removeEventListener("resize", onResize);
  }, []);

  const sidebarWidth = collapsed ? 64 : 256;

  return (
    <div className="h-screen flex overflow-hidden bg-[var(--color-background)] text-[var(--color-text)]">
      {/* ── Mobile backdrop ── */}
      {mobileOpen && (
        <div
          className="fixed inset-0 z-40 bg-black/50 lg:hidden"
          onClick={() => setMobileOpen(false)}
          aria-hidden="true"
        />
      )}

      {/* ── SIDEBAR (desktop: flex item; mobile: fixed drawer) ── */}
      {/* Desktop sidebar */}
      <aside
        className="hidden lg:flex flex-col flex-shrink-0 h-full border-r border-[var(--color-border)] bg-[var(--color-surface)] transition-all duration-300 overflow-hidden"
        style={{ width: sidebarWidth }}
        aria-label="Admin Sidebar"
      >
        <SidebarContent
          collapsed={collapsed}
          onNavClick={() => {}}
          user={user}
          content={content}
        />
      </aside>

      {/* Mobile drawer */}
      <aside
        className={`fixed inset-y-0 left-0 z-50 flex flex-col w-64 h-full border-r border-[var(--color-border)] bg-[var(--color-surface)] transition-transform duration-300 lg:hidden ${
          mobileOpen ? "translate-x-0" : "-translate-x-full"
        }`}
        aria-label="Admin Sidebar Mobile"
      >
        {/* Mobile close button */}
        <div className="absolute top-3 right-3 z-10">
          <button
            type="button"
            onClick={() => setMobileOpen(false)}
            className="p-1.5 rounded-lg text-[var(--color-text-secondary)] hover:bg-[var(--color-surface-secondary)] transition-colors"
            aria-label="Close menu"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        <SidebarContent
          collapsed={false}
          onNavClick={() => setMobileOpen(false)}
          user={user}
          content={content}
        />
      </aside>

      {/* ── MAIN AREA ── */}
      <div className="flex-1 flex flex-col min-w-0 overflow-hidden">
        {/* Top header */}
        <header className="sd-glass sticky top-0 z-30 flex h-14 flex-shrink-0 items-center gap-2 px-3 sm:gap-3 sm:px-4 lg:h-16">
          {/* Hamburger / collapse toggle */}
          <button
            type="button"
            onClick={() => {
              if (window.innerWidth >= 1024) {
                toggleCollapse();
              } else {
                setMobileOpen(true);
              }
            }}
            className="p-2 rounded-lg text-[var(--color-text-secondary)] hover:text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] transition-colors min-h-[44px] min-w-[44px] flex items-center justify-center"
            aria-label="Toggle sidebar"
          >
            <Menu className="w-5 h-5" />
          </button>

          {/* Title */}
          <div className="flex-1 min-w-0">
            <span className="flex items-center gap-2 truncate font-display text-sm font-bold tracking-[-0.2px] text-[var(--color-text)]">
              {content.restaurant_logo && <img src={assetUrl(content.restaurant_logo) ?? undefined} alt="" className="h-8 w-8 rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] object-contain p-0.5" />}
              {content.restaurant_name || "Special Delicacies"} Admin
            </span>
          </div>

          {/* Right controls — the account menu carries profile, settings,
              Reverb Monitor and log out, so they are not duplicated in the sidebar. */}
          <div className="flex items-center gap-2">
            <ThemeToggle />
            <button
              type="button"
              onClick={() => setCustomizeOpen(true)}
              className={headerControlClass}
              style={{
                background: "var(--color-surface-secondary)",
                borderColor: "var(--color-border)",
                color: "var(--color-text-secondary)",
              }}
              aria-haspopup="dialog"
              aria-expanded={customizeOpen}
              aria-label="Customize appearance"
              title="Customize"
              data-testid="appearance-trigger"
            >
              <Palette className="h-5 w-5" aria-hidden="true" />
            </button>
            <FullscreenToggle />
            <ProfileMenu />
          </div>
        </header>

        {/* Page content — bottom padding clears the floating mobile bar */}
        <main className="flex-1 overflow-y-auto p-4 pb-[calc(92px+env(safe-area-inset-bottom,0px))] sm:p-6 lg:p-8 lg:pb-8">
          <Outlet />
        </main>
      </div>

      <AdminMobileNav sections={sections} />
      <AppearanceCustomizer open={customizeOpen} onClose={() => setCustomizeOpen(false)} />
    </div>
  );
}

// ── Sidebar inner content ──────────────────────────────────────────────────────

interface SidebarContentProps {
  collapsed: boolean;
  onNavClick: () => void;
  user: AuthUser | null | undefined;
  content: PublicContentResponse;
}

const GROUPS_KEY = "sd_admin_sidebar_collapsed_groups";

function readCollapsedGroups(): string[] {
  try {
    const raw = localStorage.getItem(GROUPS_KEY);
    const parsed = raw ? JSON.parse(raw) : [];
    return Array.isArray(parsed) ? parsed.filter((value): value is string => typeof value === "string") : [];
  } catch {
    return [];
  }
}

function SidebarContent({ collapsed, onNavClick, user, content }: SidebarContentProps) {
  const location = useLocation();
  // Groups start expanded; the user's collapses are remembered across sessions.
  const [collapsedGroups, setCollapsedGroups] = useState<string[]>(readCollapsedGroups);

  const toggleGroup = useCallback((heading: string) => {
    setCollapsedGroups((previous) => {
      const next = previous.includes(heading)
        ? previous.filter((entry) => entry !== heading)
        : [...previous, heading];
      try {
        localStorage.setItem(GROUPS_KEY, JSON.stringify(next));
      } catch {
        // ignore unavailable storage
      }
      return next;
    });
  }, []);

  const sections = getNavSections(user);

  return (
    <div className="flex flex-col h-full overflow-hidden">
      {/* Brand header */}
      <div
        className={`flex items-center gap-3 px-4 py-5 border-b border-[var(--color-border)] flex-shrink-0 ${
          collapsed ? "justify-center" : ""
        }`}
      >
        {content.restaurant_logo ? <img src={assetUrl(content.restaurant_logo) ?? undefined} alt="" className="w-10 h-10 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] object-contain p-1 flex-shrink-0 shadow-sm" /> : <div className="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0 shadow-sm bg-[var(--color-primary)]"><Utensils className="w-5 h-5 text-[var(--color-background)]" /></div>}
        {!collapsed && (
          <div className="min-w-0">
            <span className="font-extrabold text-sm tracking-tight block leading-tight text-[var(--color-text)] truncate">
              {content.restaurant_name || "Special Delicacies"}
            </span>
            <span className="text-[10px] font-semibold uppercase tracking-wider text-[var(--color-accent)]">
              Administration
            </span>
          </div>
        )}
      </div>

      {/* Nav sections */}
      <nav className="flex-1 overflow-y-auto py-4 px-2 space-y-3" aria-label="Sidebar navigation">
        {sections.map((section) => {
          const containsActive = section.items.some((item) =>
            item.end
              ? location.pathname === item.to
              : location.pathname === item.to || location.pathname.startsWith(`${item.to}/`),
          );
          // A collapsed group never hides the page you are on.
          const groupCollapsed = !collapsed && collapsedGroups.includes(section.heading) && !containsActive;
          const contentId = `admin-nav-${section.heading.toLowerCase().replace(/[^a-z0-9]+/g, "-")}`;

          return (
            <div key={section.heading}>
              {!collapsed && (
                <button
                  type="button"
                  onClick={() => toggleGroup(section.heading)}
                  aria-expanded={!groupCollapsed}
                  aria-controls={contentId}
                  className="w-full flex items-center justify-between gap-2 rounded-lg px-3 py-1.5 text-[10px] font-bold uppercase tracking-widest text-[var(--color-text-secondary)] hover:text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)]/60 transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                  style={{ outlineColor: "var(--color-accent)" }}
                >
                  <span className="truncate">{section.heading}</span>
                  <ChevronDown
                    className={`w-3.5 h-3.5 shrink-0 transition-transform motion-reduce:transition-none ${
                      groupCollapsed ? "-rotate-90" : ""
                    }`}
                    aria-hidden="true"
                  />
                </button>
              )}
              <div id={contentId} className="space-y-0.5" hidden={groupCollapsed}>
                {section.items.map((item) => {
                  const Icon = item.icon;
                  const prefetch = () => {
                    const routes: Record<string, string> = {
                      "/admin": "/admin/dashboard/stats?period=today",
                      "/admin/orders": "/admin/orders?page=1&per_page=20",
                      "/admin/financials": "/admin/financials/snapshot",
                      "/admin/categories": "/admin/menu/categories",
                      "/admin/menu-overview": "/admin/menu/overview",
                      "/admin/settings": "/admin/settings",
                      "/admin/delivery-zones": "/admin/delivery-zones",
                    };
                    const endpoint = routes[item.to];
                    if (endpoint) void cachedGet(endpoint, 10_000).catch(() => undefined);
                  };
                  return (
                    <NavLink
                      key={item.to}
                      to={item.to}
                      end={item.end}
                      onClick={onNavClick}
                      onMouseEnter={prefetch}
                      title={collapsed ? item.label : undefined}
                      className={({ isActive }) =>
                        `flex items-center gap-3 rounded-lg text-sm font-semibold transition-all min-h-[42px] ${
                          collapsed ? "justify-center px-0" : "px-3"
                        } ${
                          isActive
                            ? "bg-[var(--color-accent)] bg-[image:var(--gradient-sunset-spice)] text-[var(--color-on-accent)] font-bold shadow-[var(--shadow-sm)]"
                            : "text-[var(--color-text-secondary)] hover:text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)]/60"
                        }`
                      }
                    >
                      <Icon className="w-5 h-5 shrink-0" />
                      {!collapsed && <span className="truncate">{item.label}</span>}
                    </NavLink>
                  );
                })}
              </div>
            </div>
          );
        })}
      </nav>

      {/* Bottom: signed-in identity. Account actions live in the header profile menu. */}
      <div className="border-t border-[var(--color-border)] p-3 flex-shrink-0">
        <div className={`flex items-center gap-2 px-2 py-1 ${collapsed ? "justify-center px-0" : ""}`}>
          <span
            className="w-7 h-7 rounded-full flex items-center justify-center flex-shrink-0 overflow-hidden"
            style={{ background: "var(--color-surface-secondary)", color: "var(--color-accent)" }}
          >
            {user?.profile_photo_url ? <img src={assetUrl(user.profile_photo_url) ?? undefined} alt="" className="h-full w-full object-cover" /> : <User className="w-3.5 h-3.5" />}
          </span>
          {!collapsed && (
            <div className="min-w-0">
              <p className="text-xs font-bold truncate">{user?.name || "Admin"}</p>
              <p className="text-[10px] text-[var(--color-text-secondary)] truncate">{user?.email}</p>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}

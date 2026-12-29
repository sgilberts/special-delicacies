import { Fragment, useState, useEffect, useCallback } from "react";
import { NavLink, Outlet, useLocation } from "react-router-dom";
import {
  ChefHat,
  ChevronDown,
  LayoutDashboard,
  Menu,
  MoreHorizontal,
  Palette,
  ShoppingBag,
  User,
  Utensils,
  X,
} from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import ThemeToggle from "@/components/public/ThemeToggle";
import Tooltip, { TooltipHint } from "@/components/ui/Tooltip";
import type { AuthUser, PublicContentResponse } from "@/types/api";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { assetUrl } from "@/lib/assetUrl";
import { preloadAuthorisedRoutes, preloadDestination } from "@/lib/routePreload";
import { getSpiceTileAccent } from "@/lib/hospitality";
import ProfileMenu from "./ProfileMenu";
import AdminNotificationBell from "./AdminNotificationBell";
import AppearanceCustomizer from "./AppearanceCustomizer";
import FullscreenToggle from "./FullscreenToggle";
import { headerControlClass } from "./headerControlStyles";
import { getNavSections } from "./adminNavigation";
import api from "@/lib/api";

const COLLAPSE_KEY = "sd_admin_sidebar_collapsed";

export default function AdminLayout() {
  const { user } = useAuth();
  const { content } = useRestaurantContent();
  const restaurantName = useRestaurantName();
  const location = useLocation();

  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;
  // Deployment management is opt-in: the link exists only while an
  // administrator has the feature switched on. The page and its API enforce
  // the same state, so hiding the link is presentation, never authorisation.
  const [deploymentEnabled, setDeploymentEnabled] = useState(false);
  useEffect(() => {
    if (!isSuperAdmin) {
      setDeploymentEnabled(false);
      return;
    }
    let current = true;
    const read = () => {
      api.get<{ data: { enabled: boolean } }>("/admin/deployment-management")
        .then((response) => { if (current) setDeploymentEnabled(Boolean(response.data.data.enabled)); })
        .catch(() => { if (current) setDeploymentEnabled(false); });
    };
    read();
    const onUpdate = () => read();
    window.addEventListener("deployment-management-updated", onUpdate);
    return () => {
      current = false;
      window.removeEventListener("deployment-management-updated", onUpdate);
    };
  }, [isSuperAdmin]);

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

  useEffect(() => {
    setMobileOpen(false);
  }, [location.pathname]);

  // Once the workspace has painted, warm the pages this user may actually open
  // so their first visit to each one does not wait for a download. Only the
  // destinations already in their navigation are considered.
  useEffect(() => {
    const permitted = getNavSections(user, { deploymentEnabled }).flatMap((section) => section.items.map((item) => item.to));
    preloadAuthorisedRoutes(["/admin", ...permitted], 14);
  }, [user, deploymentEnabled]);

  useEffect(() => {
    const onResize = () => {
      if (window.innerWidth >= 1024) setMobileOpen(false);
    };
    window.addEventListener("resize", onResize);
    return () => window.removeEventListener("resize", onResize);
  }, []);

  const sidebarWidth = collapsed ? 72 : 264;
  const sections = getNavSections(user, { deploymentEnabled });

  // Top mobile primary tabs derived cleanly from permitted links
  const allPermittedLinks = sections.flatMap((section) => section.items);
  const mobileQuickTabs = [
    { label: "Home", to: "/admin", icon: LayoutDashboard, end: true },
    allPermittedLinks.find((item) => item.to === "/admin/orders") ?? null,
    allPermittedLinks.find((item) => item.to === "/admin/kitchen") ?? allPermittedLinks.find((item) => item.to === "/admin/waiter") ?? null,
    allPermittedLinks.find((item) => item.to === "/admin/items") ?? allPermittedLinks.find((item) => item.to === "/admin/financials") ?? null,
  ].filter((item): item is NonNullable<typeof item> => Boolean(item));

  return (
    <div className="h-screen flex overflow-hidden bg-[var(--color-background)] text-[var(--color-text)]">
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
          deploymentEnabled={deploymentEnabled}
        />
      </aside>

      {/* Mobile full workspace bottom-sheet / launcher */}
      {mobileOpen && (
        <div className="fixed inset-0 z-50 lg:hidden flex flex-col justify-end">
          <div
            className="sd-fade-in absolute inset-0 bg-black/55 backdrop-blur-xs"
            onClick={() => setMobileOpen(false)}
            aria-hidden="true"
          />
          <div
            role="dialog"
            aria-modal="true"
            aria-label="Admin Workspaces"
            className="sd-sheet-up relative z-10 flex max-h-[88vh] flex-col rounded-t-3xl border-t border-[var(--color-border)] bg-[var(--color-surface)] shadow-2xl"
            style={{ paddingBottom: "env(safe-area-inset-bottom, 0px)" }}
          >
            <div className="flex justify-center pt-2.5 pb-1">
              <span className="h-1 w-10 rounded-full bg-[var(--color-border)]" />
            </div>
            <div className="flex items-center justify-between border-b border-[var(--color-border)] px-5 py-3">
              <div>
                <p className="text-[10px] font-bold uppercase tracking-[0.18em] text-[var(--color-accent)]">
                  Staff Workspace
                </p>
                <p className="font-display text-base font-extrabold">{restaurantName} Modules</p>
              </div>
              <Tooltip label="Close the modules sheet">
                <button
                  type="button"
                  onClick={() => setMobileOpen(false)}
                  className="grid h-10 w-10 place-items-center rounded-full bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]"
                  aria-label="Close modules sheet"
                >
                  <X size={18} />
                </button>
              </Tooltip>
            </div>
            <div className="flex-1 overflow-y-auto p-4 space-y-5">
              {sections.map((section, sIdx) => (
                <div key={section.heading}>
                  <p className="mb-2.5 px-1 text-[11px] font-bold uppercase tracking-[0.16em] text-[var(--color-text-secondary)]">
                    {section.heading}
                  </p>
                  <div className="grid grid-cols-2 sm:grid-cols-3 gap-2.5">
                    {section.items.map((item, iIdx) => {
                      const Icon = item.icon;
                      const tile = getSpiceTileAccent(sIdx + iIdx);
                      return (
                        <NavLink
                          key={item.to}
                          to={item.to}
                          end={item.end}
                          onClick={() => setMobileOpen(false)}
                          className={({ isActive }) =>
                            `flex items-center gap-2.5 rounded-2xl border p-3 text-left transition-all no-underline ${
                              isActive
                                ? "border-[var(--color-accent)] bg-[var(--accent-bg)]"
                                : "border-[var(--color-border)] bg-[var(--color-background)] hover:border-[var(--color-accent)]/40"
                            }`
                          }
                        >
                          <span className={`grid h-9 w-9 shrink-0 place-items-center rounded-xl border ${tile.bg} ${tile.text} ${tile.border}`}>
                            <Icon className="h-4 w-4" />
                          </span>
                          <span className="text-xs font-bold leading-tight text-[var(--color-text)] line-clamp-2">
                            {item.label}
                          </span>
                        </NavLink>
                      );
                    })}
                  </div>
                </div>
              ))}
            </div>
          </div>
        </div>
      )}

      {/* Main area */}
      <div className="flex-1 flex flex-col min-w-0 overflow-hidden">
        <header
          className="sticky top-0 z-30 h-[60px] lg:h-16 flex items-center gap-3 px-4 border-b border-[var(--color-border)] backdrop-blur-md flex-shrink-0"
          style={{ background: "color-mix(in srgb, var(--color-surface) 90%, transparent)" }}
        >
          <Tooltip label={collapsed ? "Expand sidebar" : "Collapse sidebar"}>
            <button
              type="button"
              onClick={() => {
                if (window.innerWidth >= 1024) {
                  toggleCollapse();
                } else {
                  setMobileOpen(true);
                }
              }}
              className="p-2 rounded-xl text-[var(--color-text-secondary)] hover:text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] transition-colors min-h-[42px] min-w-[42px] flex items-center justify-center"
              aria-label="Toggle navigation"
            >
              <Menu className="w-5 h-5" />
            </button>
          </Tooltip>

          <div className="flex-1 min-w-0 flex items-center gap-2.5">
            {content.restaurant_logo ? (
              <img
                src={assetUrl(content.restaurant_logo) ?? undefined}
                alt=""
                className="h-8 w-8 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] object-cover lg:hidden"
              />
            ) : (
              <span
                className="grid h-8 w-8 shrink-0 place-items-center rounded-xl text-white lg:hidden"
                style={{ background: "var(--gradient-sunset-spice)" }}
              >
                <Utensils className="h-4 w-4" />
              </span>
            )}
            <div className="min-w-0">
              <span className="font-display block text-sm font-extrabold truncate text-[var(--color-text)]">
                {restaurantName} Operations
              </span>
              <span className="hidden sm:block text-[10px] font-semibold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Staff &amp; Management Console
              </span>
            </div>
          </div>

          <div className="flex items-center gap-2">
            <TooltipHint label="Open notifications">
              <AdminNotificationBell />
            </TooltipHint>
            <TooltipHint label="Switch colour theme">
              <ThemeToggle />
            </TooltipHint>
            <Tooltip label="Customize appearance">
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
                <Palette className="h-4 w-4" aria-hidden="true" />
              </button>
            </Tooltip>
            <div className="hidden sm:block">
              <FullscreenToggle />
            </div>
            <TooltipHint label="Account menu and sign out">
              <ProfileMenu />
            </TooltipHint>
          </div>
        </header>

        <main className="flex-1 overflow-y-auto p-4 sm:p-6 lg:p-8 pb-[calc(5.25rem+env(safe-area-inset-bottom,0px))] lg:pb-8">
          <Outlet />
        </main>
      </div>

      {/* Mobile Native Admin Tab Bar (< lg) */}
      <nav
        aria-label="Mobile admin navigation"
        className="fixed bottom-0 left-0 right-0 z-40 border-t border-[var(--color-border)] backdrop-blur-xl lg:hidden"
        style={{
          background: "color-mix(in srgb, var(--color-surface) 92%, transparent)",
          paddingBottom: "env(safe-area-inset-bottom, 0px)",
        }}
      >
        <div className="flex items-stretch h-[62px] px-1">
          {mobileQuickTabs.map((item) => {
            const Icon = item.icon || ShoppingBag;
            const shortLabel =
              item.to === "/admin"
                ? "Home"
                : item.to.includes("order")
                  ? "Orders"
                  : item.to.includes("kitchen")
                    ? "Kitchen"
                    : item.to.includes("waiter")
                      ? "Waiter"
                      : item.to.includes("item")
                        ? "Menu"
                        : "Finance";
            return (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                className="flex-1 flex flex-col items-center justify-center gap-1 no-underline transition-colors"
                style={({ isActive }) => ({
                  color: isActive ? "var(--color-accent)" : "var(--color-text-secondary)",
                })}
              >
                {({ isActive }) => (
                  <>
                    <span className={`flex h-7 w-11 items-center justify-center rounded-full ${isActive ? "bg-[var(--accent-bg)]" : ""}`}>
                      {shortLabel === "Kitchen" ? <ChefHat size={19} /> : <Icon size={19} />}
                    </span>
                    <span className={`text-[10px] leading-none ${isActive ? "font-bold" : "font-semibold"}`}>
                      {shortLabel}
                    </span>
                  </>
                )}
              </NavLink>
            );
          })}
          <Tooltip label="Open all admin modules">
            <button
              type="button"
              onClick={() => setMobileOpen(true)}
              className="flex-1 flex flex-col items-center justify-center gap-1 text-[var(--color-text-secondary)]"
              aria-label="All admin modules"
            >
              <span className="flex h-7 w-11 items-center justify-center rounded-full">
                <MoreHorizontal size={19} />
              </span>
              <span className="text-[10px] font-semibold leading-none">More</span>
            </button>
          </Tooltip>
        </div>
      </nav>

      <AppearanceCustomizer open={customizeOpen} onClose={() => setCustomizeOpen(false)} />
    </div>
  );
}

interface SidebarContentProps {
  collapsed: boolean;
  onNavClick: () => void;
  user: AuthUser | null | undefined;
  content: PublicContentResponse;
  deploymentEnabled: boolean;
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

function SidebarContent({ collapsed, onNavClick, user, content, deploymentEnabled }: SidebarContentProps) {
  const location = useLocation();
  const restaurantName = useRestaurantName();
  const [collapsedGroups, setCollapsedGroups] = useState<string[]>(readCollapsedGroups);

  const toggleGroup = useCallback((heading: string) => {
    setCollapsedGroups((previous) => {
      const next = previous.includes(heading)
        ? previous.filter((entry) => entry !== heading)
        : [...previous, heading];
      try {
        localStorage.setItem(GROUPS_KEY, JSON.stringify(next));
      } catch {
        // ignore
      }
      return next;
    });
  }, []);

  const sections = getNavSections(user, { deploymentEnabled });

  return (
    <div className="flex flex-col h-full overflow-hidden">
      <div
        className={`flex items-center gap-3 px-4 py-4 border-b border-[var(--color-border)] flex-shrink-0 ${
          collapsed ? "justify-center" : ""
        }`}
      >
        {content.restaurant_logo ? (
          <img
            src={assetUrl(content.restaurant_logo) ?? undefined}
            alt=""
            className="w-10 h-10 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] object-cover flex-shrink-0 shadow-sm"
          />
        ) : (
          <div
            className="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0 shadow-sm text-white"
            style={{ background: "var(--gradient-sunset-spice)" }}
          >
            <Utensils className="w-5 h-5" />
          </div>
        )}
        {!collapsed && (
          <div className="min-w-0">
            <span className="font-display font-extrabold text-sm tracking-tight block leading-tight text-[var(--color-text)] truncate">
              {restaurantName}
            </span>
            <span className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--color-accent)]">
              Operations Suite
            </span>
          </div>
        )}
      </div>

      <nav className="flex-1 overflow-y-auto py-4 px-2.5 space-y-3" aria-label="Sidebar navigation">
        {sections.map((section) => {
          const containsActive = section.items.some((item) =>
            item.end
              ? location.pathname === item.to
              : location.pathname === item.to || location.pathname.startsWith(`${item.to}/`),
          );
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
                  className="w-full flex items-center justify-between gap-2 rounded-lg px-3 py-1.5 text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--color-text-secondary)] hover:text-[var(--color-text)] transition-colors"
                >
                  <span className="truncate">{section.heading}</span>
                  <ChevronDown
                    className={`w-3.5 h-3.5 shrink-0 transition-transform ${groupCollapsed ? "-rotate-90" : ""}`}
                    aria-hidden="true"
                  />
                </button>
              )}
              <div id={contentId} className="space-y-0.5 mt-0.5" hidden={groupCollapsed}>
                {section.items.map((item) => {
                  const Icon = item.icon;
                  const prefetch = () => preloadDestination(item.to);
                  const navLink = (
                    <NavLink
                      to={item.to}
                      end={item.end}
                      onClick={onNavClick}
                      onMouseEnter={prefetch}
                      onFocus={prefetch}
                      className={({ isActive }) =>
                        `relative flex items-center gap-3 rounded-xl text-sm transition-all min-h-[40px] no-underline ${
                          collapsed ? "justify-center px-0" : "px-3"
                        } ${
                          isActive
                            ? "bg-[var(--accent-bg)] text-[var(--color-accent)] font-bold"
                            : "text-[var(--color-text-secondary)] font-medium hover:text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)]"
                        }`
                      }
                    >
                      {({ isActive }) => (
                        <>
                          {isActive && !collapsed && (
                            <span
                              className="absolute left-0 top-2 bottom-2 w-1 rounded-r-full"
                              style={{ background: "var(--color-accent)" }}
                            />
                          )}
                          <Icon className="w-[18px] h-[18px] shrink-0" />
                          {!collapsed && <span className="truncate">{item.label}</span>}
                        </>
                      )}
                    </NavLink>
                  );
                  return (
                    <Fragment key={item.to}>
                      {collapsed ? (
                        <Tooltip label={item.label} side="bottom">
                          {navLink}
                        </Tooltip>
                      ) : (
                        navLink
                      )}
                    </Fragment>
                  );
                })}
              </div>
            </div>
          );
        })}
      </nav>

      <div className="border-t border-[var(--color-border)] p-3 flex-shrink-0">
        <div className={`flex items-center gap-2.5 rounded-xl bg-[var(--color-surface-secondary)]/70 px-2.5 py-2 ${collapsed ? "justify-center px-0 bg-transparent" : ""}`}>
          <span
            className="w-8 h-8 rounded-full flex items-center justify-center flex-shrink-0 overflow-hidden bg-[var(--accent-bg)] text-[var(--color-accent)]"
          >
            {user?.profile_photo_url ? (
              <img src={assetUrl(user.profile_photo_url) ?? undefined} alt="" className="h-full w-full object-cover" />
            ) : (
              <User className="w-4 h-4" />
            )}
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

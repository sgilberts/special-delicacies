import { useCallback, useEffect, useId, useRef, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { ChevronDown, LogOut, Radio, ShieldCheck, Sliders, User } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { assetUrl } from "@/lib/assetUrl";
import { hasAnyPermission } from "@/lib/permissionAccess";

/**
 * Header account menu. It carries the account-level destinations — My Profile,
 * Restaurant Settings and Reverb Monitor — plus Log out, so the sidebar stays
 * reserved for the work of running the restaurant. Every entry keeps the
 * permission gate the sidebar entry it replaces had.
 */
export default function ProfileMenu() {
  const { user, logout } = useAuth();
  const confirm = useConfirm();
  const navigate = useNavigate();
  const [open, setOpen] = useState(false);
  const containerRef = useRef<HTMLDivElement | null>(null);
  const buttonRef = useRef<HTMLButtonElement | null>(null);
  const menuRef = useRef<HTMLDivElement | null>(null);
  const menuId = useId();

  const permissions = user?.permissions ?? [];
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;
  const canSeeSettings =
    isSuperAdmin || hasAnyPermission(permissions, ["settings.view", "settings.manage"], user?.roles);
  const canSeeReverb = isSuperAdmin || permissions.includes("reverb.monitor");

  const close = useCallback((restoreFocus = true) => {
    setOpen(false);
    if (restoreFocus) buttonRef.current?.focus();
  }, []);

  // Outside click closes the menu.
  useEffect(() => {
    if (!open) return;
    const onPointerDown = (event: PointerEvent) => {
      if (!containerRef.current?.contains(event.target as Node)) setOpen(false);
    };
    document.addEventListener("pointerdown", onPointerDown);
    return () => document.removeEventListener("pointerdown", onPointerDown);
  }, [open]);

  // Escape closes it and returns focus to the trigger; arrow keys move between items.
  useEffect(() => {
    if (!open) return;
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        close();
        return;
      }
      if (event.key !== "ArrowDown" && event.key !== "ArrowUp") return;
      const items = Array.from(
        menuRef.current?.querySelectorAll<HTMLElement>('[role="menuitem"]') ?? [],
      );
      if (items.length === 0) return;
      event.preventDefault();
      const currentIndex = items.findIndex((item) => item === document.activeElement);
      const nextIndex =
        event.key === "ArrowDown"
          ? (currentIndex + 1) % items.length
          : (currentIndex - 1 + items.length) % items.length;
      items[nextIndex]?.focus();
    };
    document.addEventListener("keydown", onKeyDown);
    return () => document.removeEventListener("keydown", onKeyDown);
  }, [open, close]);

  const handleLogout = async () => {
    setOpen(false);
    if (!await confirm({
      title: "Log out?",
      message: "You will need to sign in again to access the staff workspace.",
      confirmLabel: "Log out",
      tone: "danger",
    })) return;
    await logout();
    navigate("/admin/login");
  };

  const itemClass =
    "flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm font-semibold no-underline transition-colors hover:bg-[var(--color-surface-secondary)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2";

  return (
    <div className="relative" ref={containerRef}>
      <button
        ref={buttonRef}
        type="button"
        onClick={() => setOpen((value) => !value)}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-controls={open ? menuId : undefined}
        aria-label="Account menu"
        className="flex min-h-[44px] items-center gap-2 rounded-full py-1 pl-1 pr-2 transition-colors hover:bg-[var(--color-surface-secondary)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
        style={{ outlineColor: "var(--color-accent)" }}
      >
        <span
          className="flex h-8 w-8 items-center justify-center overflow-hidden rounded-full text-xs font-bold"
          style={{ background: "var(--color-surface-secondary)", color: "var(--color-accent)" }}
        >
          {user?.profile_photo_url
            ? <img src={assetUrl(user.profile_photo_url) ?? undefined} alt="" className="h-full w-full rounded-full object-cover" />
            : <User className="h-4 w-4" />}
        </span>
        <span className="hidden flex-col text-left sm:flex">
          <span className="max-w-[120px] truncate text-xs font-bold leading-tight">{user?.name || "Admin"}</span>
          <span className="flex items-center gap-1 text-[10px] uppercase tracking-wider" style={{ color: "var(--color-text-secondary)" }}>
            <ShieldCheck className="h-3 w-3" style={{ color: "var(--color-success)" }} />
            {user?.roles?.[0]?.replaceAll("-", " ") || "Staff"}
          </span>
        </span>
        <ChevronDown
          className={`h-4 w-4 transition-transform motion-reduce:transition-none ${open ? "rotate-180" : ""}`}
          style={{ color: "var(--color-text-secondary)" }}
          aria-hidden="true"
        />
      </button>

      {open && (
        <div
          ref={menuRef}
          id={menuId}
          role="menu"
          aria-label="Account"
          className="absolute right-0 z-50 mt-2 w-72 max-w-[calc(100vw-1.5rem)] overflow-hidden rounded-xl border shadow-xl"
          style={{ background: "var(--color-surface)", borderColor: "var(--color-border)" }}
        >
          <div className="flex items-center gap-3 border-b px-4 py-3" style={{ borderColor: "var(--color-border)" }}>
            <span
              className="flex h-10 w-10 flex-shrink-0 items-center justify-center overflow-hidden rounded-full text-sm font-bold"
              style={{ background: "var(--color-surface-secondary)", color: "var(--color-accent)" }}
            >
              {user?.profile_photo_url
                ? <img src={assetUrl(user.profile_photo_url) ?? undefined} alt="" className="h-full w-full rounded-full object-cover" />
                : <User className="h-5 w-5" />}
            </span>
            <div className="min-w-0">
              <p className="truncate text-sm font-bold" style={{ color: "var(--color-text)" }}>{user?.name || "Admin"}</p>
              <p className="truncate text-[11px] uppercase tracking-wider" style={{ color: "var(--color-text-secondary)" }}>
                {user?.roles?.[0]?.replaceAll("-", " ") || "Staff"}
              </p>
              <p className="truncate text-[11px]" style={{ color: "var(--color-text-secondary)" }}>{user?.email}</p>
            </div>
          </div>

          <div className="p-1.5">
            <Link
              to="/admin/profile"
              role="menuitem"
              onClick={() => close(false)}
              className={itemClass}
              style={{ color: "var(--color-text)" }}
            >
              <User className="h-4 w-4" aria-hidden="true" />
              My Profile
            </Link>
            <Link
              to="/admin/profile/security"
              role="menuitem"
              onClick={() => close(false)}
              className={itemClass}
              style={{ color: "var(--color-text)" }}
            >
              <ShieldCheck className="h-4 w-4" aria-hidden="true" />
              Login &amp; Security
            </Link>
            {canSeeSettings && (
              <Link
                to="/admin/settings"
                role="menuitem"
                onClick={() => close(false)}
                className={itemClass}
                style={{ color: "var(--color-text)" }}
              >
                <Sliders className="h-4 w-4" aria-hidden="true" />
                Restaurant Settings
              </Link>
            )}
            {canSeeReverb && (
              <Link
                to="/admin/reverb"
                role="menuitem"
                onClick={() => close(false)}
                className={itemClass}
                style={{ color: "var(--color-text)" }}
              >
                <Radio className="h-4 w-4" aria-hidden="true" />
                Reverb Monitor
              </Link>
            )}
          </div>

          <div className="border-t p-1.5" style={{ borderColor: "var(--color-border)" }}>
            <button
              type="button"
              role="menuitem"
              onClick={handleLogout}
              className={`${itemClass} hover:text-[var(--color-danger)]`}
              style={{ color: "var(--color-text-secondary)" }}
            >
              <LogOut className="h-4 w-4" aria-hidden="true" />
              Log out
            </button>
          </div>
        </div>
      )}
    </div>
  );
}

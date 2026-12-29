import { useEffect, useState } from "react";
import { Link, useLocation } from "react-router-dom";
import { Bell } from "lucide-react";
import customerApi from "@/lib/customerApi";

export function hasCustomerSession(): boolean {
  if (typeof window === "undefined") return false;
  return Boolean(
    sessionStorage.getItem("special_delicacies_customer_token") ||
      localStorage.getItem("special_delicacies_customer_token"),
  );
}

/**
 * Phase 18 — unread badge for the customer notification centre. It renders
 * nothing for a signed-out visitor, so the public header stays unchanged, and
 * it re-reads the session on every navigation so signing in reveals it at once.
 */
export default function NotificationBell({ className = "" }: { className?: string }) {
  const location = useLocation();
  const signedIn = hasCustomerSession();
  const [unread, setUnread] = useState(0);

  useEffect(() => {
    if (!signedIn) {
      setUnread(0);
      return;
    }
    let active = true;

    const load = () => {
      customerApi
        .get<{ data: { unread_count: number } }>("/customer/notifications", { params: { per_page: 5 } })
        .then((response) => {
          if (active) setUnread(response.data.data.unread_count ?? 0);
        })
        .catch(() => {
          // A signed-out or expired session simply shows no badge.
        });
    };

    load();
    window.addEventListener("focus", load);
    window.addEventListener("special-delicacies:notifications-updated", load);
    return () => {
      active = false;
      window.removeEventListener("focus", load);
      window.removeEventListener("special-delicacies:notifications-updated", load);
    };
  }, [signedIn, location.pathname]);

  if (!signedIn) return null;

  return (
    <Link
      to="/account/notifications"
      aria-label={unread > 0 ? `Notifications, ${unread} unread` : "Notifications"}
      className={`relative inline-flex min-h-10 min-w-10 items-center justify-center rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)] hover:border-[var(--color-accent)] transition-colors ${className}`}
    >
      <Bell size={18} />
      {unread > 0 ? (
        <span
          aria-hidden="true"
          className="absolute -right-0.5 -top-0.5 inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1 text-[10px] font-bold text-[var(--color-on-accent)]"
          style={{ background: "var(--color-accent)" }}
        >
          {unread > 9 ? "9+" : unread}
        </span>
      ) : null}
    </Link>
  );
}

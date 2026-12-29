import { useEffect, useMemo } from "react";
import { useSearchParams } from "react-router-dom";
import { AlertTriangle, MonitorSmartphone, ShieldCheck, Users } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import LoginActivityPanel from "@/components/admin/security/LoginActivityPanel";
import SecurityAlertsPanel from "@/components/admin/security/SecurityAlertsPanel";
import SessionsPanel from "@/components/admin/security/SessionsPanel";
import DevicesPanel from "@/components/admin/security/DevicesPanel";
import BlockedDevicesPanel from "@/components/admin/security/BlockedDevicesPanel";

type TabKey = "login-activity" | "alerts" | "sessions" | "devices" | "blocked-devices";

const TAB_ORDER: TabKey[] = ["login-activity", "alerts", "sessions", "devices", "blocked-devices"];

const TAB_LABELS: Record<TabKey, string> = {
  "login-activity": "Login activity",
  alerts: "Security alerts",
  sessions: "Active sessions",
  devices: "Devices",
  "blocked-devices": "Device blocks",
};

/**
 * Central administrative security monitoring.
 *
 * Every tab is rendered only when the signed-in staff member holds the
 * permission its endpoint requires, and the API enforces the same permission
 * again. Raw IP addresses are whatever the backend chose to send.
 */
export default function AdminSecurityPage() {
  const { user } = useAuth();
  const restaurantName = useRestaurantName();
  const [params, setParams] = useSearchParams();
  const permissions = user?.permissions ?? [];
  const roles = user?.roles ?? [];

  const can = (required: string[]) => hasAnyPermission(permissions, required, roles);

  const allowedTabs = useMemo(() => {
    const available: TabKey[] = [];
    if (can(["security.login_activity.view"])) available.push("login-activity");
    if (can(["security.alerts.view"])) available.push("alerts");
    if (can(["security.active_sessions.view"])) available.push("sessions");
    if (can(["security.devices.view"])) available.push("devices", "blocked-devices");
    return available;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [permissions.join("|"), roles.join("|")]);

  const requested = params.get("tab");
  const activeTab: TabKey | null =
    requested && allowedTabs.includes(requested as TabKey)
      ? (requested as TabKey)
      : allowedTabs[0] ?? null;

  useEffect(() => {
    document.title = `Security Monitoring | ${restaurantName} Admin`;
  }, [restaurantName]);

  const selectTab = (tab: TabKey) => {
    const next = new URLSearchParams(params);
    next.set("tab", tab);
    setParams(next, { replace: true });
  };

  const canManageAlerts = can(["security.alerts.manage"]);
  const canRevokeSessions = can(["security.sessions.revoke"]);

  return (
    <div className="space-y-6">
      <header className="flex flex-col justify-between gap-4 border-b border-[var(--color-border)] pb-2 sm:flex-row sm:items-center">
        <div>
          <h1 className="text-2xl font-extrabold tracking-tight text-[var(--color-text)] sm:text-3xl">Security Monitoring</h1>
          <p className="mt-1 max-w-2xl text-sm text-[var(--color-text-secondary)]">
            Sign-in activity, unusual-access alerts, active sessions and recognised devices. Alerts describe detected
            risk from approximate network data; they are not proof that an account was compromised.
          </p>
        </div>
        <span className="inline-flex shrink-0 items-center gap-1.5 self-start rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text-secondary)]">
          <ShieldCheck size={13} aria-hidden="true" /> Permission-controlled
        </span>
      </header>

      {activeTab === null ? (
        <section
          role="alert"
          className="flex flex-col items-center gap-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-10 text-center"
        >
          <AlertTriangle size={32} className="text-[var(--color-danger)]" aria-hidden="true" />
          <h2 className="text-base font-bold text-[var(--color-text)]">No security-monitoring permission</h2>
          <p className="max-w-md text-sm text-[var(--color-text-secondary)]">
            Your role does not include login-activity, alert, session or device monitoring. Ask a Super Administrator to
            grant the specific security permission you need in Roles &amp; Permissions.
          </p>
        </section>
      ) : (
        <>
          <div role="tablist" aria-label="Security monitoring sections" className="flex flex-wrap gap-2">
            {TAB_ORDER.filter((tab) => allowedTabs.includes(tab)).map((tab) => (
              <button
                key={tab}
                type="button"
                role="tab"
                aria-selected={activeTab === tab}
                onClick={() => selectTab(tab)}
                className={`inline-flex items-center gap-1.5 rounded-xl border px-3 py-2 text-xs font-semibold transition-colors ${
                  activeTab === tab
                    ? "border-[var(--brand-copper)] bg-[var(--brand-copper)] text-white"
                    : "border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
                }`}
              >
                {tab === "login-activity" && <Users size={13} aria-hidden="true" />}
                {tab === "alerts" && <AlertTriangle size={13} aria-hidden="true" />}
                {tab === "sessions" && <MonitorSmartphone size={13} aria-hidden="true" />}
                {tab === "devices" && <MonitorSmartphone size={13} aria-hidden="true" />}
                {tab === "blocked-devices" && <ShieldCheck size={13} aria-hidden="true" />}
                {TAB_LABELS[tab]}
              </button>
            ))}
          </div>

          {activeTab === "login-activity" && <LoginActivityPanel />}
          {activeTab === "alerts" && <SecurityAlertsPanel canManage={canManageAlerts} />}
          {activeTab === "sessions" && <SessionsPanel canRevoke={canRevokeSessions} />}
          {activeTab === "devices" && <DevicesPanel />}
          {activeTab === "blocked-devices" && <BlockedDevicesPanel />}
        </>
      )}
    </div>
  );
}

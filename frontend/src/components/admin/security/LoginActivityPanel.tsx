import { useCallback, useEffect, useState } from "react";
import { Search } from "lucide-react";
import api from "@/lib/api";
import { formatSecurityMoment } from "@/lib/twoFactor";
import {
  confirmationLabel,
  locationSummary,
  riskLabel,
  type PaginationMeta,
} from "@/lib/loginDevices";
import SecurityTableShell from "@/components/admin/security/SecurityTableShell";
import {
  accountKindLabel,
  accountLabel,
  ipNotice,
  riskClassName,
  securityErrorMessage,
  type AdminLoginEvent,
  type AdminSecurityEnvelope,
} from "@/components/admin/security/securityAdmin";

type Filters = { result: "" | "success" | "failure"; risk_level: "" | "low" | "medium" | "high" | "critical"; q: string };

const EMPTY_FILTERS: Filters = { result: "", risk_level: "", q: "" };

/**
 * Administrative login activity. Guarded by `security.login_activity.view`;
 * the IP address is whatever the backend chose to send (masked unless the
 * viewer holds the sensitive permission).
 */
export default function LoginActivityPanel() {
  const [events, setEvents] = useState<AdminLoginEvent[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [canViewSensitive, setCanViewSensitive] = useState(false);
  const [page, setPage] = useState(1);
  const [filters, setFilters] = useState<Filters>(EMPTY_FILTERS);
  const [suspiciousOnly, setSuspiciousOnly] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page, per_page: 20 };
      if (filters.result) params.result = filters.result;
      if (filters.risk_level) params.risk_level = filters.risk_level;
      if (filters.q.trim()) params.q = filters.q.trim();
      if (suspiciousOnly) params.suspicious = 1;

      const response = await api.get<AdminSecurityEnvelope<{ events: AdminLoginEvent[]; can_view_sensitive: boolean }>>(
        "/admin/security/login-activity",
        { params },
      );
      setEvents(response.data.data.events ?? []);
      setCanViewSensitive(Boolean(response.data.data.can_view_sensitive));
      setMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(securityErrorMessage(cause, "Login activity could not be loaded."));
      setEvents([]);
    } finally {
      setLoading(false);
    }
  }, [filters, page, suspiciousOnly]);

  useEffect(() => { void load(); }, [load]);

  const update = <K extends keyof Filters>(key: K, value: Filters[K]) => {
    setPage(1);
    setFilters((current) => ({ ...current, [key]: value }));
  };

  return (
    <SecurityTableShell
      title="Recent login activity"
      description="Every sign-in attempt recorded for customers and staff, with its device, approximate location and risk classification."
      loading={loading}
      error={error}
      onRetry={() => void load()}
      empty={events.length === 0}
      emptyTitle="No login activity matches these filters"
      emptyHint="Clear the filters to see every recorded attempt."
      meta={meta}
      page={page}
      onPage={setPage}
      actions={
        <span className="rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-2.5 py-1.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
          {meta ? `${meta.total} attempt${meta.total === 1 ? "" : "s"}` : "—"}
        </span>
      }
    >
      <div className="grid gap-2 border-b border-[var(--color-border)] bg-[var(--color-background)]/40 p-4 sm:grid-cols-2 lg:grid-cols-4">
        <label className="relative block sm:col-span-2">
          <span className="sr-only">Search by account or identifier</span>
          <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
          <input
            value={filters.q}
            onChange={(event) => update("q", event.target.value)}
            placeholder="Search name, email or identifier"
            className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] py-2 pl-9 pr-3 text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
          />
        </label>

        <label className="block">
          <span className="sr-only">Result</span>
          <select
            value={filters.result}
            onChange={(event) => update("result", event.target.value as Filters["result"])}
            className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm font-semibold text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
          >
            <option value="">All results</option>
            <option value="success">Successful</option>
            <option value="failure">Failed</option>
          </select>
        </label>

        <label className="block">
          <span className="sr-only">Risk level</span>
          <select
            value={filters.risk_level}
            onChange={(event) => update("risk_level", event.target.value as Filters["risk_level"])}
            className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm font-semibold text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
          >
            <option value="">All risk levels</option>
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
            <option value="critical">Critical</option>
          </select>
        </label>

        <label className="flex items-center gap-2 text-xs font-semibold text-[var(--color-text-secondary)] sm:col-span-2 lg:col-span-4">
          <input
            type="checkbox"
            checked={suspiciousOnly}
            onChange={(event) => { setPage(1); setSuspiciousOnly(event.target.checked); }}
            className="h-4 w-4 rounded border-[var(--color-border)]"
          />
          Show only unusual sign-ins (medium risk and above)
        </label>
      </div>

      {events.map((event) => (
        <article key={event.id} className="p-4 sm:p-5">
          <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
            <div className="min-w-0 space-y-1">
              <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
                {event.result === "success" ? "Signed in" : "Failed sign-in"}
                <span className="font-normal text-[var(--color-text-secondary)]">· {accountLabel(event.account)}</span>
                <span className="rounded-md bg-[var(--color-surface-secondary)] px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
                  {accountKindLabel(event.account)}
                </span>
                {event.is_new_device && (
                  <span className="sd-chip sd-chip--accent text-[10px] uppercase tracking-[0.12em]">New device</span>
                )}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {formatSecurityMoment(event.occurred_at)} · {event.auth_method_label}
                {event.failure_label ? ` · ${event.failure_label}` : ""}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {event.device_label} · {event.os} · {event.browser} · {event.client_type}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {locationSummary(event.location)} · {event.ip ? `IP ${event.ip}` : "IP unavailable"}
              </p>
              {event.risk_signals.length > 0 && (
                <p className="text-xs text-[var(--color-text-secondary)]">
                  Why flagged: {event.risk_signals.map((signal) => signal.label).filter(Boolean).join("; ")}
                </p>
              )}
            </div>
            <div className="flex shrink-0 flex-wrap items-center gap-2 lg:flex-col lg:items-end">
              <span className={riskClassName(event.risk_level)}>{riskLabel(event.risk_level)} risk</span>
              <span className="text-[11px] text-[var(--color-text-secondary)]">{confirmationLabel(event.confirmation_status)}</span>
              {event.session_status && (
                <span className="text-[11px] text-[var(--color-text-secondary)]">Session {event.session_status}</span>
              )}
            </div>
          </div>
        </article>
      ))}

      <p className="p-4 text-[11px] text-[var(--color-text-secondary)]">{ipNotice(canViewSensitive)}</p>
    </SecurityTableShell>
  );
}

import { useCallback, useEffect, useState } from "react";
import { ChevronLeft, ChevronRight, Filter, LoaderCircle, RefreshCw, ShieldAlert } from "lucide-react";
import { formatSecurityMoment } from "@/lib/twoFactor";
import {
  confirmationLabel,
  historyQuery,
  isSuspicious,
  locationSummary,
  riskLabel,
  riskTone,
  securityClient,
  type LoginHistoryFilters,
  type PaginationMeta,
  type SecurityAccountType,
  type SecurityLoginEvent,
} from "@/lib/loginDevices";

type Props = {
  accountType: SecurityAccountType;
  deviceId?: number | null;
  refreshToken?: number;
};

/**
 * Paginated login history. The server owns the paging and filtering; the
 * component never loads an unbounded history.
 */
export default function LoginHistoryList({ accountType, deviceId = null, refreshToken = 0 }: Props) {
  const client = securityClient(accountType);
  const [events, setEvents] = useState<SecurityLoginEvent[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [page, setPage] = useState(1);
  const [filters, setFilters] = useState<LoginHistoryFilters>({ result: "", suspicious: false, device_id: deviceId });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await client.get<{ data: { events: SecurityLoginEvent[] }; meta: PaginationMeta }>(
        `${accountType === "staff" ? "/auth/security" : "/customer/security"}/login-events`,
        { params: historyQuery({ ...filters, device_id: deviceId ?? filters.device_id }, page) },
      );
      setEvents(response.data.data.events ?? []);
      setMeta(response.data.meta ?? null);
    } catch {
      setError("We could not load your login history. Try again.");
    } finally {
      setLoading(false);
    }
  }, [accountType, client, deviceId, filters, page]);

  useEffect(() => { void load(); }, [load, refreshToken]);

  const setFilter = <K extends keyof LoginHistoryFilters>(key: K, value: LoginHistoryFilters[K]) => {
    setPage(1);
    setFilters((current) => ({ ...current, [key]: value }));
  };

  return (
    <section className="sd-panel" aria-labelledby="login-history-heading">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h3 id="login-history-heading" className="sd-headline-sm flex items-center gap-2">
            <Filter size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Login history
          </h3>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
            Every sign-in attempt, successful or not, with its device, approximate location and risk classification.
          </p>
        </div>
        <button type="button" onClick={() => void load()} className="sd-btn sd-btn--ghost sd-btn--sm" aria-label="Refresh login history">
          <RefreshCw size={15} aria-hidden="true" /> Refresh
        </button>
      </div>

      <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <label className="sd-field">
          <span className="sd-field-label">Result</span>
          <select
            value={filters.result ?? ""}
            onChange={(event) => setFilter("result", event.target.value as LoginHistoryFilters["result"])}
            className="sd-select"
          >
            <option value="">All attempts</option>
            <option value="success">Successful</option>
            <option value="failure">Failed</option>
          </select>
        </label>

        <label className="sd-field">
          <span className="sd-field-label">Risk</span>
          <select
            value={filters.suspicious ? "suspicious" : "all"}
            onChange={(event) => setFilter("suspicious", event.target.value === "suspicious")}
            className="sd-select"
          >
            <option value="all">All risk levels</option>
            <option value="suspicious">Unusual only</option>
          </select>
        </label>

        <label className="sd-field">
          <span className="sd-field-label">From</span>
          <input type="date" value={filters.from ?? ""} onChange={(event) => setFilter("from", event.target.value)} className="sd-input" />
        </label>

        <label className="sd-field">
          <span className="sd-field-label">To</span>
          <input type="date" value={filters.to ?? ""} onChange={(event) => setFilter("to", event.target.value)} className="sd-input" />
        </label>
      </div>

      {loading && (
        <p className="mt-4 flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
          <LoaderCircle size={16} className="animate-spin" aria-hidden="true" /> Loading your login history…
        </p>
      )}

      {error && <p role="alert" className="mt-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

      {!loading && !error && events.length === 0 && (
        <p className="mt-4 rounded-[var(--radius-md)] bg-[var(--color-surface-muted)] p-4 text-sm text-[var(--color-text-secondary)]">
          No sign-in attempts match these filters.
        </p>
      )}

      {!loading && events.length > 0 && (
        <ul className="mt-4 divide-y divide-[var(--color-border)]">
          {events.map((event) => (
            <li key={event.id} className="py-3">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
                    {event.result === "success" ? "Signed in" : "Failed sign-in"}
                    <span className="font-normal text-[var(--color-text-secondary)]">· {event.device_label}</span>
                    {event.is_new_device && (
                      <span className="sd-chip sd-chip--accent text-[10px] uppercase tracking-[0.12em]">New device</span>
                    )}
                  </p>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                    {formatSecurityMoment(event.occurred_at)} · {event.auth_method_label}
                    {event.failure_label ? ` · ${event.failure_label}` : ""}
                  </p>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                    {event.os} · {event.browser} · {event.client_type} · {locationSummary(event.location)}
                  </p>
                  {event.risk_signals.length > 0 && (
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                      Why flagged: {event.risk_signals.map((signal) => signal.label).filter(Boolean).join("; ")}
                    </p>
                  )}
                </div>
                <div className="flex shrink-0 flex-col items-end gap-1">
                  <span className={riskTone(event.risk_level) === "neutral" ? "sd-status sd-status--completed" : riskTone(event.risk_level) === "warning" ? "sd-status sd-status--pending" : "sd-status sd-status--cancelled"}>
                    {isSuspicious(event.risk_level) ? `${riskLabel(event.risk_level)} risk` : "Low risk"}
                  </span>
                  <span className="text-[11px] text-[var(--color-text-secondary)]">{confirmationLabel(event.confirmation_status)}</span>
                  {event.ip && <span className="text-[11px] text-[var(--color-text-secondary)]">IP {event.ip}</span>}
                </div>
              </div>
            </li>
          ))}
        </ul>
      )}

      {meta && meta.last_page > 1 && (
        <div className="mt-4 flex items-center justify-between gap-2">
          <button
            type="button"
            disabled={page <= 1}
            onClick={() => setPage((current) => Math.max(1, current - 1))}
            className="sd-btn sd-btn--secondary sd-btn--sm"
          >
            <ChevronLeft size={15} aria-hidden="true" /> Previous
          </button>
          <span className="text-xs text-[var(--color-text-secondary)]">
            Page {meta.current_page} of {meta.last_page} · {meta.total} attempt{meta.total === 1 ? "" : "s"}
          </span>
          <button
            type="button"
            disabled={page >= meta.last_page}
            onClick={() => setPage((current) => current + 1)}
            className="sd-btn sd-btn--secondary sd-btn--sm"
          >
            Next <ChevronRight size={15} aria-hidden="true" />
          </button>
        </div>
      )}

      <p className="mt-4 flex items-start gap-2 text-[11px] text-[var(--color-text-secondary)]">
        <ShieldAlert size={13} className="mt-0.5 shrink-0" aria-hidden="true" />
        A different IP location is not proof of compromise. Location is approximate and can be affected by mobile carriers, VPNs and corporate networks.
      </p>
    </section>
  );
}

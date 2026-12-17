import { useCallback, useEffect, useState } from "react";
import { CheckCircle2, Search, ShieldAlert } from "lucide-react";
import api from "@/lib/api";
import { formatSecurityMoment } from "@/lib/twoFactor";
import { locationSummary, riskLabel, type PaginationMeta } from "@/lib/loginDevices";
import SecurityTableShell from "@/components/admin/security/SecurityTableShell";
import {
  accountKindLabel,
  accountLabel,
  riskClassName,
  securityErrorMessage,
  type AdminAlert,
  type AdminSecurityEnvelope,
} from "@/components/admin/security/securityAdmin";

type Props = { canManage: boolean };

type Status = "" | "open" | "acknowledged" | "reviewed";

/**
 * The security team's alert queue. Reading needs `security.alerts.view`;
 * recording an outcome needs `security.alerts.manage`.
 */
export default function SecurityAlertsPanel({ canManage }: Props) {
  const [alerts, setAlerts] = useState<AdminAlert[]>([]);
  const [summary, setSummary] = useState<{ open: number; reviewed: number }>({ open: 0, reviewed: 0 });
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState<Status>("open");
  const [riskLevel, setRiskLevel] = useState("");
  const [query, setQuery] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState<number | null>(null);
  const [notes, setNotes] = useState<Record<number, string>>({});

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page, per_page: 20 };
      if (status) params.status = status;
      if (riskLevel) params.risk_level = riskLevel;
      if (query.trim()) params.q = query.trim();

      const response = await api.get<AdminSecurityEnvelope<{ alerts: AdminAlert[]; summary: { open: number; reviewed: number } }>>(
        "/admin/security/alerts",
        { params },
      );
      setAlerts(response.data.data.alerts ?? []);
      setSummary(response.data.data.summary ?? { open: 0, reviewed: 0 });
      setMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(securityErrorMessage(cause, "Security alerts could not be loaded."));
      setAlerts([]);
    } finally {
      setLoading(false);
    }
  }, [page, query, riskLevel, status]);

  useEffect(() => { void load(); }, [load]);

  const review = async (alert: AdminAlert, outcome: "acknowledged" | "reviewed") => {
    setBusy(alert.id);
    setError("");
    setNotice("");
    try {
      await api.post(`/admin/security/alerts/${alert.id}/review`, {
        status: outcome,
        notes: notes[alert.id]?.trim() || undefined,
      });
      setNotice(outcome === "reviewed" ? "Alert marked as reviewed." : "Alert acknowledged.");
      await load();
    } catch (cause) {
      setError(securityErrorMessage(cause, "That alert could not be updated."));
    } finally {
      setBusy(null);
    }
  };

  return (
    <SecurityTableShell
      title="Security alerts"
      description="New devices, unusual sign-ins, impossible travel and sign-ins reported as not recognised. An alert records detected risk — it is not proof of compromise."
      loading={loading}
      error={error}
      onRetry={() => void load()}
      empty={alerts.length === 0}
      emptyTitle="No alerts in this view"
      emptyHint="Switch the status filter to see acknowledged or reviewed alerts."
      meta={meta}
      page={page}
      onPage={setPage}
      actions={
        <span className="rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-2.5 py-1.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
          {summary.open} open · {summary.reviewed} reviewed
        </span>
      }
    >
      <div className="grid gap-2 border-b border-[var(--color-border)] bg-[var(--color-background)]/40 p-4 sm:grid-cols-2 lg:grid-cols-3">
        <label className="relative block">
          <span className="sr-only">Search by account</span>
          <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
          <input
            value={query}
            onChange={(event) => { setPage(1); setQuery(event.target.value); }}
            placeholder="Search name or email"
            className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] py-2 pl-9 pr-3 text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
          />
        </label>
        <label className="block">
          <span className="sr-only">Status</span>
          <select
            value={status}
            onChange={(event) => { setPage(1); setStatus(event.target.value as Status); }}
            className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm font-semibold text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
          >
            <option value="">All statuses</option>
            <option value="open">Open</option>
            <option value="acknowledged">Acknowledged</option>
            <option value="reviewed">Reviewed</option>
          </select>
        </label>
        <label className="block">
          <span className="sr-only">Risk level</span>
          <select
            value={riskLevel}
            onChange={(event) => { setPage(1); setRiskLevel(event.target.value); }}
            className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm font-semibold text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
          >
            <option value="">All risk levels</option>
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
            <option value="critical">Critical</option>
          </select>
        </label>
      </div>

      {notice && (
        <p role="status" className="bg-emerald-500/10 p-3 text-xs font-semibold text-emerald-700 dark:text-emerald-300">{notice}</p>
      )}

      {alerts.map((alert) => (
        <article key={alert.id} className="p-4 sm:p-5">
          <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
            <div className="min-w-0 space-y-1">
              <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
                <ShieldAlert size={15} className="text-[var(--brand-copper)]" aria-hidden="true" />
                {alert.title}
                <span className="rounded-md bg-[var(--color-surface-secondary)] px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
                  {alert.type_label}
                </span>
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {accountLabel(alert.account)} · {accountKindLabel(alert.account)} · {formatSecurityMoment(alert.created_at)}
              </p>
              {alert.message && <p className="text-xs text-[var(--color-text-secondary)]">{alert.message}</p>}
              <p className="text-xs text-[var(--color-text-secondary)]">
                {alert.device_label ?? "Unknown device"}
                {alert.location ? ` · ${locationSummary(alert.location)}` : ""}
                {alert.notified_at ? ` · owner notified ${formatSecurityMoment(alert.notified_at)}` : " · owner not notified"}
              </p>
              {alert.risk_reasons.length > 0 && (
                <p className="text-xs text-[var(--color-text-secondary)]">Detected: {alert.risk_reasons.join("; ")}</p>
              )}
              {alert.review_notes && (
                <p className="text-xs text-[var(--color-text-secondary)]">Investigation note: {alert.review_notes}</p>
              )}
              {alert.notification_error && (
                <p className="text-[11px] text-[var(--color-text-secondary)]">Email not delivered: {alert.notification_error}</p>
              )}
            </div>

            <div className="flex shrink-0 flex-col items-stretch gap-2 lg:items-end">
              <span className={riskClassName(alert.risk_level)}>{riskLabel(alert.risk_level)} risk</span>
              <span className="text-[11px] text-[var(--color-text-secondary)] lg:text-right">
                {alert.status === "open" ? "Open" : alert.status === "acknowledged" ? "Acknowledged" : "Reviewed"}
                {alert.reviewed_at ? ` · ${formatSecurityMoment(alert.reviewed_at)}` : ""}
              </span>

              {canManage && alert.status !== "reviewed" && (
                <div className="w-full space-y-2 lg:w-64">
                  <label className="block">
                    <span className="sr-only">Investigation note</span>
                    <textarea
                      value={notes[alert.id] ?? ""}
                      onChange={(event) => setNotes((current) => ({ ...current, [alert.id]: event.target.value }))}
                      maxLength={2000}
                      rows={2}
                      placeholder="Investigation note (optional)"
                      className="w-full rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-2.5 py-2 text-xs text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
                    />
                  </label>
                  <div className="flex flex-wrap gap-2">
                    {alert.status === "open" && (
                      <button
                        type="button"
                        disabled={busy !== null}
                        onClick={() => void review(alert, "acknowledged")}
                        className="inline-flex items-center gap-1.5 rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-xs font-semibold text-[var(--color-text)] disabled:opacity-50"
                      >
                        <CheckCircle2 size={13} aria-hidden="true" /> Acknowledge
                      </button>
                    )}
                    <button
                      type="button"
                      disabled={busy !== null}
                      onClick={() => void review(alert, "reviewed")}
                      className="inline-flex items-center gap-1.5 rounded-lg bg-[var(--brand-copper)] px-2.5 py-1.5 text-xs font-semibold text-white disabled:opacity-50"
                    >
                      {busy === alert.id ? "Saving…" : "Mark reviewed"}
                    </button>
                  </div>
                </div>
              )}
            </div>
          </div>
        </article>
      ))}
    </SecurityTableShell>
  );
}

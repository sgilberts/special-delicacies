import { useCallback, useEffect, useState } from "react";
import { CheckCircle2, Search, ShieldAlert } from "lucide-react";
import api from "@/lib/api";
import { formatSecurityMoment } from "@/lib/twoFactor";
import { locationSummary } from "@/lib/loginDevices";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { AccountCell, CellDetail, CellTag, RiskBadge } from "@/components/admin/security/SecurityCells";
import SecurityTableShell from "@/components/admin/security/SecurityTableShell";
import {
  accountLabel,
  securityErrorMessage,
  type AdminAlert,
  type AdminSecurityEnvelope,
} from "@/components/admin/security/securityAdmin";
import { useSecurityTable } from "@/components/admin/security/useSecurityTable";

type Props = { canManage: boolean };

type Status = "" | "open" | "acknowledged" | "reviewed";

/**
 * The security team's alert queue. Reading needs `security.alerts.view`;
 * recording an outcome needs `security.alerts.manage`.
 */
export default function SecurityAlertsPanel({ canManage }: Props) {
  const [alerts, setAlerts] = useState<AdminAlert[]>([]);
  const [summary, setSummary] = useState<{ open: number; reviewed: number }>({ open: 0, reviewed: 0 });
  const { listParams, resetPage, applyMeta, serverProps } = useSecurityTable();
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
      const params: Record<string, string | number> = { ...listParams };
      if (status) params.status = status;
      if (riskLevel) params.risk_level = riskLevel;
      if (query.trim()) params.q = query.trim();

      const response = await api.get<AdminSecurityEnvelope<{ alerts: AdminAlert[]; summary: { open: number; reviewed: number } }>>(
        "/admin/security/alerts",
        { params },
      );
      setAlerts(response.data.data.alerts ?? []);
      setSummary(response.data.data.summary ?? { open: 0, reviewed: 0 });
      applyMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(securityErrorMessage(cause, "Security alerts could not be loaded."));
      setAlerts([]);
    } finally {
      setLoading(false);
    }
  }, [applyMeta, listParams, query, riskLevel, status]);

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

  const columns: DataTableColumn<AdminAlert>[] = [
    {
      key: "title",
      label: "Alert",
      cardTitle: true,
      sortValue: (alert) => alert.title,
      sortType: "text",
      render: (alert) => (
        <div className="space-y-1">
          <p className="flex flex-wrap items-center gap-2 font-semibold">
            <ShieldAlert size={15} className="shrink-0 text-[var(--brand-copper)]" aria-hidden="true" />
            {alert.title}
            <CellTag>{alert.type_label}</CellTag>
          </p>
          {alert.message && <CellDetail>{alert.message}</CellDetail>}
        </div>
      ),
    },
    {
      key: "account",
      label: "Account",
      render: (alert) => <AccountCell account={alert.account} />,
    },
    {
      key: "created_at",
      label: "Raised",
      sortValue: (alert) => alert.created_at,
      sortType: "date",
      render: (alert) => formatSecurityMoment(alert.created_at),
    },
    {
      key: "details",
      label: "Details",
      hideBelow: "xl",
      render: (alert) => (
        <div className="space-y-1">
          <p>
            {alert.device_label ?? "Unknown device"}
            {alert.location ? ` · ${locationSummary(alert.location)}` : ""}
          </p>
          <CellDetail>
            {alert.notified_at ? `Owner notified ${formatSecurityMoment(alert.notified_at)}` : "Owner not notified"}
          </CellDetail>
          {alert.notification_error && <CellDetail>Email not delivered: {alert.notification_error}</CellDetail>}
          {alert.review_notes && <CellDetail>Investigation note: {alert.review_notes}</CellDetail>}
        </div>
      ),
    },
    {
      key: "risk_level",
      label: "Risk",
      sortValue: (alert) => alert.risk_level,
      sortType: "status",
      render: (alert) => (
        <div className="space-y-1">
          <RiskBadge level={alert.risk_level} />
          {alert.risk_reasons.length > 0 && <CellDetail>Detected: {alert.risk_reasons.join("; ")}</CellDetail>}
        </div>
      ),
    },
    {
      key: "status",
      label: "Status",
      sortValue: (alert) => alert.status,
      sortType: "status",
      render: (alert) => (
        <div>
          <p>{alert.status === "open" ? "Open" : alert.status === "acknowledged" ? "Acknowledged" : "Reviewed"}</p>
          {alert.reviewed_at && <CellDetail>{formatSecurityMoment(alert.reviewed_at)}</CellDetail>}
        </div>
      ),
    },
  ];

  if (canManage) {
    columns.push({
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (alert) =>
        alert.status === "reviewed" ? null : (
          <div className="w-full space-y-2 md:w-56">
            <textarea
              value={notes[alert.id] ?? ""}
              onChange={(event) => setNotes((current) => ({ ...current, [alert.id]: event.target.value }))}
              maxLength={2000}
              rows={2}
              aria-label={`Investigation note for ${alert.title}, ${accountLabel(alert.account)}`}
              placeholder="Investigation note (optional)"
              className="w-full rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-2.5 py-2 text-xs text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
            />
            <div className="flex flex-wrap justify-end gap-2">
              {alert.status === "open" && (
                <Tooltip label="Acknowledge this alert and keep it for review">
                  <button
                    type="button"
                    disabled={busy !== null}
                    onClick={() => void review(alert, "acknowledged")}
                    aria-label={`Acknowledge ${alert.title} for ${accountLabel(alert.account)}`}
                    className="inline-flex items-center gap-1.5 rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-xs font-semibold text-[var(--color-text)] disabled:opacity-50"
                  >
                    <CheckCircle2 size={13} aria-hidden="true" /> Acknowledge
                  </button>
                </Tooltip>
              )}
              <Tooltip label="Close this alert as reviewed">
                <button
                  type="button"
                  disabled={busy !== null}
                  onClick={() => void review(alert, "reviewed")}
                  aria-label={`Mark reviewed: ${alert.title} for ${accountLabel(alert.account)}`}
                  className="inline-flex items-center gap-1.5 rounded-lg bg-[var(--brand-copper)] px-2.5 py-1.5 text-xs font-semibold text-white disabled:opacity-50"
                >
                  {busy === alert.id ? "Saving…" : "Mark reviewed"}
                </button>
              </Tooltip>
            </div>
          </div>
        ),
    });
  }

  return (
    <SecurityTableShell
      title="Security alerts"
      description="New devices, unusual sign-ins, impossible travel and sign-ins reported as not recognised. An alert records detected risk — it is not proof of compromise."
      loading={loading}
      error={error}
      onRetry={() => void load()}
      actions={
        <span className="rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-2.5 py-1.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
          {summary.open} open · {summary.reviewed} reviewed
        </span>
      }
      notice={notice}
      filters={
        <div className="grid gap-2 border-b border-[var(--color-border)] bg-[var(--color-background)]/40 p-4 sm:grid-cols-2 lg:grid-cols-3">
          <label className="relative block">
            <span className="sr-only">Search by account</span>
            <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
            <input
              value={query}
              onChange={(event) => { resetPage(); setQuery(event.target.value); }}
              placeholder="Search name or email"
              className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] py-2 pl-9 pr-3 text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
            />
          </label>
          <label className="block">
            <span className="sr-only">Status</span>
            <select
              value={status}
              onChange={(event) => { resetPage(); setStatus(event.target.value as Status); }}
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
              onChange={(event) => { resetPage(); setRiskLevel(event.target.value); }}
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
      }
    >
      {error && alerts.length === 0 ? null : (
        <DataTable
          columns={columns}
          rows={alerts}
          rowKey={(row) => row.id}
          caption="Security alerts"
          loading={loading}
          emptyLabel={"No alerts in this view. Switch the status filter to see acknowledged or reviewed alerts."}
          server={serverProps(loading)}
        />
      )}
    </SecurityTableShell>
  );
}

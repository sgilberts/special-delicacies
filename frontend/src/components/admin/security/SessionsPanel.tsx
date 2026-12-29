import { useCallback, useEffect, useState } from "react";
import { LogOut, Search } from "lucide-react";
import api from "@/lib/api";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { formatSecurityMoment } from "@/lib/twoFactor";
import { locationSummary, sessionStatusLabel } from "@/lib/loginDevices";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { AccountCell, CellDetail, RiskBadge } from "@/components/admin/security/SecurityCells";
import SecurityTableShell from "@/components/admin/security/SecurityTableShell";
import {
  accountLabel,
  ipNotice,
  securityErrorMessage,
  type AdminSecurityEnvelope,
  type AdminSession,
} from "@/components/admin/security/securityAdmin";
import { useSecurityTable } from "@/components/admin/security/useSecurityTable";

type Props = { canRevoke: boolean };

/**
 * Active authentication sessions across every account. Revocation requires
 * `security.sessions.revoke`; without it the rows are read-only.
 */
export default function SessionsPanel({ canRevoke }: Props) {
  const confirm = useConfirm();
  const [sessions, setSessions] = useState<AdminSession[]>([]);
  const [canViewSensitive, setCanViewSensitive] = useState(false);
  const { listParams, resetPage, applyMeta, serverProps } = useSecurityTable();
  const [query, setQuery] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { ...listParams };
      if (query.trim()) params.q = query.trim();
      const response = await api.get<AdminSecurityEnvelope<{ sessions: AdminSession[]; can_view_sensitive: boolean }>>(
        "/admin/security/sessions",
        { params },
      );
      setSessions(response.data.data.sessions ?? []);
      setCanViewSensitive(Boolean(response.data.data.can_view_sensitive));
      applyMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(securityErrorMessage(cause, "Active sessions could not be loaded."));
      setSessions([]);
    } finally {
      setLoading(false);
    }
  }, [applyMeta, listParams, query]);

  useEffect(() => { void load(); }, [load]);

  const revoke = async (session: AdminSession) => {
    const approved = await confirm({
      title: "Revoke this session?",
      message: `${accountLabel(session.account)} will be signed out of ${session.device?.label ?? "this device"} immediately. The backend rejects the revoked token on its next request.`,
      confirmLabel: "Revoke session",
      tone: "danger",
    });
    if (!approved) return;

    setBusy(session.id);
    setError("");
    setNotice("");
    try {
      await api.delete(`/admin/security/sessions/${session.id}`);
      setNotice("The session was revoked and the account was notified.");
      await load();
    } catch (cause) {
      setError(securityErrorMessage(cause, "That session could not be revoked."));
    } finally {
      setBusy(null);
    }
  };

  const columns: DataTableColumn<AdminSession>[] = [
    {
      key: "account",
      label: "Account",
      cardTitle: true,
      render: (session) => (
        <AccountCell account={session.account}>
          {session.is_current && (
            <span className="sd-chip sd-chip--accent text-[10px] uppercase tracking-[0.12em]">Your session</span>
          )}
        </AccountCell>
      ),
    },
    {
      key: "device",
      label: "Device",
      hideBelow: "lg",
      render: (session) => (
        <div>
          <p>{session.device?.label ?? "Unknown device"}</p>
          <CellDetail>{session.device?.os ?? "Unknown OS"} · {session.device?.browser ?? "Unknown browser"}</CellDetail>
        </div>
      ),
    },
    {
      key: "authenticated_at",
      label: "Signed in",
      hideBelow: "xl",
      sortValue: (session) => session.authenticated_at,
      sortType: "date",
      render: (session) => (
        <div>
          <p>{formatSecurityMoment(session.authenticated_at)}</p>
          <CellDetail>
            {session.auth_method_label}
            {session.remember_me ? " · remembered" : ""}
            {session.mfa_satisfied ? " · second factor satisfied" : ""}
          </CellDetail>
        </div>
      ),
    },
    {
      key: "last_activity_at",
      label: "Last active",
      sortValue: (session) => session.last_activity_at,
      sortType: "date",
      render: (session) => formatSecurityMoment(session.last_activity_at),
    },
    {
      key: "location",
      label: "Location and IP",
      hideBelow: "xl",
      render: (session) => (
        <div>
          <p>{locationSummary(session.location)}</p>
          <CellDetail>{session.ip ? `IP ${session.ip}` : "IP unavailable"}</CellDetail>
        </div>
      ),
    },
    {
      key: "risk_level",
      label: "Risk and status",
      sortValue: (session) => session.risk_level,
      sortType: "status",
      render: (session) => (
        <div className="space-y-1">
          <RiskBadge level={session.risk_level} />
          <CellDetail>{sessionStatusLabel(session.status)}</CellDetail>
        </div>
      ),
    },
  ];

  if (canRevoke) {
    columns.push({
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (session) =>
        session.status === "active" ? (
          <Tooltip label="Sign this session out immediately">
            <button
              type="button"
              onClick={() => void revoke(session)}
              disabled={busy !== null}
              aria-label={`Revoke the session for ${accountLabel(session.account)} on ${session.device?.label ?? "an unknown device"}`}
              className="inline-flex items-center gap-1.5 rounded-lg border border-rose-200 px-2.5 py-1.5 text-xs font-semibold text-rose-600 transition-colors hover:bg-rose-50 disabled:opacity-50 dark:border-rose-900/50 dark:text-rose-300 dark:hover:bg-rose-950/40"
            >
              <LogOut size={13} aria-hidden="true" /> {busy === session.id ? "Revoking…" : "Revoke"}
            </button>
          </Tooltip>
        ) : null,
    });
  }

  return (
    <SecurityTableShell
      title="Active sessions"
      description="Signed-in sessions across the platform. Revoking one ends that authentication immediately and is written to the account's security event stream."
      loading={loading}
      error={error}
      onRetry={() => void load()}
      actions={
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
      }
      notice={notice}
    >
      {error && sessions.length === 0 ? null : (
        <DataTable
          columns={columns}
          rows={sessions}
          rowKey={(row) => row.id}
          caption="Active sessions"
          loading={loading}
          emptyLabel={"No active sessions. A session appears here while its sign-in token is still valid."}
          server={serverProps(loading)}
          footer={sessions.length > 0 ? <p className="text-[11px] text-[var(--color-text-secondary)]">{ipNotice(canViewSensitive)}</p> : null}
        />
      )}
    </SecurityTableShell>
  );
}

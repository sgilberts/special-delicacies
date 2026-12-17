import { useCallback, useEffect, useState } from "react";
import { LogOut, Search } from "lucide-react";
import api from "@/lib/api";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { formatSecurityMoment } from "@/lib/twoFactor";
import { locationSummary, riskLabel, sessionStatusLabel, type PaginationMeta } from "@/lib/loginDevices";
import SecurityTableShell from "@/components/admin/security/SecurityTableShell";
import {
  accountKindLabel,
  accountLabel,
  ipNotice,
  riskClassName,
  securityErrorMessage,
  type AdminSecurityEnvelope,
  type AdminSession,
} from "@/components/admin/security/securityAdmin";

type Props = { canRevoke: boolean };

/**
 * Active authentication sessions across every account. Revocation requires
 * `security.sessions.revoke`; without it the rows are read-only.
 */
export default function SessionsPanel({ canRevoke }: Props) {
  const confirm = useConfirm();
  const [sessions, setSessions] = useState<AdminSession[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [canViewSensitive, setCanViewSensitive] = useState(false);
  const [page, setPage] = useState(1);
  const [query, setQuery] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page, per_page: 20 };
      if (query.trim()) params.q = query.trim();
      const response = await api.get<AdminSecurityEnvelope<{ sessions: AdminSession[]; can_view_sensitive: boolean }>>(
        "/admin/security/sessions",
        { params },
      );
      setSessions(response.data.data.sessions ?? []);
      setCanViewSensitive(Boolean(response.data.data.can_view_sensitive));
      setMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(securityErrorMessage(cause, "Active sessions could not be loaded."));
      setSessions([]);
    } finally {
      setLoading(false);
    }
  }, [page, query]);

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

  return (
    <SecurityTableShell
      title="Active sessions"
      description="Signed-in sessions across the platform. Revoking one ends that authentication immediately and is written to the account's security event stream."
      loading={loading}
      error={error}
      onRetry={() => void load()}
      empty={sessions.length === 0}
      emptyTitle="No active sessions"
      emptyHint="A session appears here while its sign-in token is still valid."
      meta={meta}
      page={page}
      onPage={setPage}
      actions={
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
      }
    >
      {notice && (
        <p role="status" className="bg-emerald-500/10 p-3 text-xs font-semibold text-emerald-700 dark:text-emerald-300">{notice}</p>
      )}

      {sessions.map((session) => (
        <article key={session.id} className="p-4 sm:p-5">
          <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
            <div className="min-w-0 space-y-1">
              <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
                {accountLabel(session.account)}
                <span className="rounded-md bg-[var(--color-surface-secondary)] px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
                  {accountKindLabel(session.account)}
                </span>
                {session.is_current && (
                  <span className="sd-chip sd-chip--accent text-[10px] uppercase tracking-[0.12em]">Your session</span>
                )}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {session.device?.label ?? "Unknown device"} · {session.device?.os ?? "Unknown OS"} · {session.device?.browser ?? "Unknown browser"}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {session.auth_method_label} · signed in {formatSecurityMoment(session.authenticated_at)}
                {session.remember_me ? " · remembered" : ""}
                {session.mfa_satisfied ? " · second factor satisfied" : ""}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {locationSummary(session.location)} · last active {formatSecurityMoment(session.last_activity_at)} · {session.ip ? `IP ${session.ip}` : "IP unavailable"}
              </p>
            </div>
            <div className="flex shrink-0 flex-wrap items-center gap-2 lg:flex-col lg:items-end">
              <span className={riskClassName(session.risk_level)}>{riskLabel(session.risk_level)} risk</span>
              <span className="text-[11px] text-[var(--color-text-secondary)]">{sessionStatusLabel(session.status)}</span>
              {canRevoke && session.status === "active" && (
                <button
                  type="button"
                  onClick={() => void revoke(session)}
                  disabled={busy !== null}
                  className="inline-flex items-center gap-1.5 rounded-lg border border-rose-200 px-2.5 py-1.5 text-xs font-semibold text-rose-600 transition-colors hover:bg-rose-50 disabled:opacity-50 dark:border-rose-900/50 dark:text-rose-300 dark:hover:bg-rose-950/40"
                >
                  <LogOut size={13} aria-hidden="true" /> {busy === session.id ? "Revoking…" : "Revoke"}
                </button>
              )}
            </div>
          </div>
        </article>
      ))}

      <p className="p-4 text-[11px] text-[var(--color-text-secondary)]">{ipNotice(canViewSensitive)}</p>
    </SecurityTableShell>
  );
}

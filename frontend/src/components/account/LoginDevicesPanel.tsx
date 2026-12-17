import { useCallback, useEffect, useMemo, useState } from "react";
import { useNavigate } from "react-router-dom";
import {
  AlertTriangle,
  Ban,
  CheckCircle2,
  Clock,
  Globe2,
  LoaderCircle,
  LogOut,
  Monitor,
  Pencil,
  RefreshCw,
  ShieldAlert,
  ShieldCheck,
  Smartphone,
  Tablet,
} from "lucide-react";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { clearCustomerSession } from "@/lib/customerApi";
import { formatSecurityMoment } from "@/lib/twoFactor";
import { useLoginSecurityRealtime } from "@/hooks/useLoginSecurityRealtime";
import LoginHistoryList from "@/components/account/LoginHistoryList";
import {
  deviceKind,
  deviceStatusLabel,
  locationAccuracyNote,
  locationSummary,
  reauthenticationPayload,
  riskLabel,
  riskTone,
  securityBase,
  securityClient,
  sessionStatusLabel,
  type DeviceOverview,
  type SecurityAccountType,
  type SecurityAlert,
  type SecurityDevice,
  type SecuritySession,
} from "@/lib/loginDevices";

type Props = { accountType: SecurityAccountType };

type Tab = "overview" | "devices" | "history" | "alerts";

type ReauthTarget = { action: "block" | "unblock"; device: SecurityDevice } | null;

const STATUS_CLASS: Record<string, string> = {
  completed: "sd-status sd-status--completed",
  pending: "sd-status sd-status--pending",
  danger: "sd-status sd-status--cancelled",
};

function errorMessage(cause: unknown, fallback: string): string {
  const data = (cause as { response?: { data?: { message?: string } } })?.response?.data;
  return data?.message || fallback;
}

function fieldErrors(cause: unknown): Record<string, string> {
  const errors = (cause as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data?.errors;
  if (!errors) return {};
  return Object.fromEntries(Object.entries(errors).map(([key, value]) => [key, value[0] ?? ""]));
}

function DeviceIcon({ device, size = 18 }: { device: Pick<SecurityDevice, "category_key">; size?: number }) {
  const kind = deviceKind(device.category_key);
  if (kind === "phone") return <Smartphone size={size} aria-hidden="true" />;
  if (kind === "tablet") return <Tablet size={size} aria-hidden="true" />;
  return <Monitor size={size} aria-hidden="true" />;
}

/**
 * "Login devices and security" for the signed-in customer or staff account.
 *
 * Everything shown is read from the backend for this account only. Sensitive
 * actions (blocking, unblocking, signing every device out) ask for the account
 * password and, when the account has one, a current second factor.
 */
export default function LoginDevicesPanel({ accountType }: Props) {
  const client = securityClient(accountType);
  const base = securityBase(accountType);
  const navigate = useNavigate();
  const confirm = useConfirm();
  const loginPath = accountType === "staff" ? "/admin/login" : "/account/login";

  const [tab, setTab] = useState<Tab>("overview");
  const [overview, setOverview] = useState<DeviceOverview | null>(null);
  const [sessions, setSessions] = useState<SecuritySession[]>([]);
  const [alerts, setAlerts] = useState<SecurityAlert[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState<string | null>(null);
  const [refreshToken, setRefreshToken] = useState(0);
  const [secondFactorRequired, setSecondFactorRequired] = useState(accountType === "staff");

  const [renaming, setRenaming] = useState<number | null>(null);
  const [renameValue, setRenameValue] = useState("");

  const [reauth, setReauth] = useState<ReauthTarget>(null);
  const [password, setPassword] = useState("");
  const [code, setCode] = useState("");
  const [reason, setReason] = useState("");
  const [reauthErrors, setReauthErrors] = useState<Record<string, string>>({});

  const [historyDeviceId, setHistoryDeviceId] = useState<number | null>(null);

  const load = useCallback(async () => {
    setError("");
    try {
      const [overviewResponse, sessionsResponse, alertsResponse, twoFactorResponse] = await Promise.all([
        client.get<{ data: DeviceOverview }>(`${base}/devices`),
        client.get<{ data: { sessions: SecuritySession[] } }>(`${base}/sessions`),
        client.get<{ data: { alerts: SecurityAlert[] } }>(`${base}/alerts`, { params: { per_page: 8 } }),
        client
          .get<{ data: { enabled?: boolean } }>(accountType === "staff" ? "/auth/two-factor" : "/customer/security/two-factor")
          .catch(() => null),
      ]);

      setOverview(overviewResponse.data.data);
      setSessions(sessionsResponse.data.data.sessions ?? []);
      setAlerts(alertsResponse.data.data.alerts ?? []);
      if (twoFactorResponse) setSecondFactorRequired(Boolean(twoFactorResponse.data.data?.enabled));
    } catch (cause) {
      // An expired or revoked session must not leave stale device data on
      // screen: drop the local session and send the account back to sign-in.
      if ((cause as { response?: { status?: number } })?.response?.status === 401) {
        signOutLocally();
        navigate(loginPath, { replace: true });
        return;
      }
      setError("We could not load your login devices. Refresh the page to try again.");
    } finally {
      setLoading(false);
    }
  }, [accountType, base, client, loginPath, navigate]);

  useEffect(() => { void load(); }, [load]);

  // Reconcile after the tab was in the background: a socket that dropped while
  // the device slept would otherwise leave this list out of date.
  useEffect(() => {
    const onFocus = () => { void load(); };
    window.addEventListener("focus", onFocus);
    return () => window.removeEventListener("focus", onFocus);
  }, [load]);

  useLoginSecurityRealtime(accountType, () => {
    void load();
    setRefreshToken((value) => value + 1);
  });

  const devices = overview?.devices ?? [];
  const summary = overview?.summary;

  const signOutSession = async (session: SecuritySession) => {
    const confirmed = await confirm({
      title: session.is_current ? "Sign out this device?" : "Sign out this device?",
      message: session.is_current
        ? "This is the device you are using. You will be signed out here and must sign in again."
        : `${session.device?.label ?? "This device"} will be signed out immediately and its session will stop working.`,
      confirmLabel: "Sign out",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusy(`session-${session.id}`);
    setError("");
    try {
      await client.delete(`${base}/sessions/${session.id}`);

      if (session.is_current) {
        signOutLocally();
        navigate(loginPath, { replace: true });
        return;
      }

      setNotice("That device has been signed out.");
      await load();
      setRefreshToken((value) => value + 1);
    } catch (cause) {
      setError(errorMessage(cause, "We could not sign that device out. Try again."));
    } finally {
      setBusy(null);
    }
  };

  const signOutEverywhere = async () => {
    const confirmed = await confirm({
      title: "Sign out all devices?",
      message: "Every device signed in to this account will be signed out, including this one. You will need to sign in again.",
      confirmLabel: "Sign out everywhere",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusy("revoke-all");
    setError("");
    try {
      await client.post(`${base}/sessions/revoke-all`);
      signOutLocally();
      navigate(loginPath, { replace: true });
    } catch (cause) {
      setError(errorMessage(cause, "We could not sign every device out. Try again."));
      setBusy(null);
    }
  };

  const signOutOthers = async () => {
    const confirmed = await confirm({
      title: "Sign out all other devices?",
      message: "Every other active session will end. This device stays signed in.",
      confirmLabel: "Sign out other devices",
      tone: "danger",
    });
    if (!confirmed) return;

    setBusy("revoke-others");
    setError("");
    setNotice("");
    try {
      const response = await client.post<{ message?: string }>(`${base}/sessions/revoke-others`);
      setNotice(response.data.message ?? "Other devices have been signed out.");
      await load();
      setRefreshToken((value) => value + 1);
    } catch (cause) {
      setError(errorMessage(cause, "We could not sign the other devices out. Try again."));
    } finally {
      setBusy(null);
    }
  };

  const saveLabel = async (device: SecurityDevice) => {
    setBusy(`rename-${device.id}`);
    setError("");
    setNotice("");
    try {
      await client.patch(`${base}/devices/${device.id}`, { label: renameValue.trim() || null });
      setRenaming(null);
      setRenameValue("");
      setNotice("Device name saved.");
      await load();
    } catch (cause) {
      setError(errorMessage(cause, "We could not rename that device."));
    } finally {
      setBusy(null);
    }
  };

  const submitReauth = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!reauth) return;

    setBusy(`reauth-${reauth.device.id}`);
    setError("");
    setNotice("");
    setReauthErrors({});

    try {
      if (reauth.action === "block") {
        await client.post(`${base}/devices/${reauth.device.id}/block`, {
          ...reauthenticationPayload(password, code, secondFactorRequired),
          reason: reason.trim() || undefined,
        });
        setNotice("Device blocked and its active sessions ended.");
      } else {
        await client.post(`${base}/devices/${reauth.device.id}/unblock`, reauthenticationPayload(password, code, secondFactorRequired));
        setNotice("Device unblocked. It will be asked for your full sign-in details again.");
      }

      setReauth(null);
      setPassword("");
      setCode("");
      setReason("");
      await load();
      setRefreshToken((value) => value + 1);
    } catch (cause) {
      const fields = fieldErrors(cause);
      if (Object.keys(fields).length > 0) setReauthErrors(fields);
      else setError(errorMessage(cause, "We could not complete that change."));
    } finally {
      setBusy(null);
    }
  };

  const acknowledgeAlert = async (alert: SecurityAlert) => {
    setBusy(`alert-${alert.id}`);
    try {
      await client.post(`${base}/alerts/${alert.id}/acknowledge`);
      setAlerts((current) => current.map((item) => (item.id === alert.id ? { ...item, status: "acknowledged" } : item)));
    } catch (cause) {
      setError(errorMessage(cause, "We could not update that alert."));
    } finally {
      setBusy(null);
    }
  };

  const openHistoryFor = (device: SecurityDevice) => {
    setHistoryDeviceId(device.id);
    setTab("history");
  };

  const openAlerts = useMemo(
    () => alerts.filter((alert) => alert.status !== "reviewed"),
    [alerts],
  );

  if (loading) {
    return (
      <section className="sd-panel flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
        <LoaderCircle size={16} className="animate-spin" aria-hidden="true" /> Loading your login devices…
      </section>
    );
  }

  return (
    <section className="space-y-4" aria-labelledby="login-devices-heading">
      <div className="sd-panel">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 id="login-devices-heading" className="sd-headline-sm flex items-center gap-2">
              <ShieldCheck size={18} className="text-[var(--color-accent)]" aria-hidden="true" /> Login devices and security
            </h2>
            <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
              Review where your account is signed in, confirm sign-ins you recognise and end anything you do not.
            </p>
          </div>
          <button type="button" onClick={() => { setLoading(true); void load().finally(() => setLoading(false)); }} className="sd-btn sd-btn--ghost sd-btn--sm">
            <RefreshCw size={15} aria-hidden="true" /> Refresh
          </button>
        </div>

        {summary && (
          <div className="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
            {[
              { label: "Recognised devices", value: summary.recognized_devices, icon: ShieldCheck },
              { label: "Active sessions", value: summary.active_sessions, icon: Globe2 },
              { label: "Blocked devices", value: summary.blocked_devices, icon: Ban },
              { label: "Open alerts", value: summary.open_alerts, icon: AlertTriangle },
            ].map((card) => (
              <div key={card.label} className="rounded-[var(--radius-md)] bg-[var(--color-surface-muted)] p-3">
                <p className="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-[0.12em] text-[var(--color-text-secondary)]">
                  <card.icon size={13} aria-hidden="true" /> {card.label}
                </p>
                <p className="mt-1 font-display text-2xl font-extrabold text-[var(--color-text)]">{card.value}</p>
              </div>
            ))}
          </div>
        )}

        {summary?.last_login_at && (
          <p className="mt-3 text-xs text-[var(--color-text-secondary)]">
            Last successful sign-in: {formatSecurityMoment(summary.last_login_at)}
          </p>
        )}
      </div>

      {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
      {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

      <div className="flex flex-wrap gap-2" role="tablist" aria-label="Login device sections">
        {([
          ["overview", "Active sessions"],
          ["devices", "Devices"],
          ["history", "Login history"],
          ["alerts", `Alerts${openAlerts.length > 0 ? ` (${openAlerts.length})` : ""}`],
        ] as const).map(([value, label]) => (
          <button
            key={value}
            type="button"
            role="tab"
            aria-selected={tab === value}
            onClick={() => { setTab(value); if (value === "history") setHistoryDeviceId(null); }}
            className={`sd-btn sd-btn--sm ${tab === value ? "sd-btn--primary" : "sd-btn--secondary"}`}
          >
            {label}
          </button>
        ))}
      </div>

      {tab === "overview" && (
        <section className="sd-panel" aria-labelledby="active-sessions-heading">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h3 id="active-sessions-heading" className="sd-headline-sm flex items-center gap-2">
                <Globe2 size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Active sessions
              </h3>
              <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Signing a device out ends that session immediately.</p>
            </div>
            {sessions.length > 1 && (
              <button type="button" onClick={() => void signOutOthers()} disabled={busy !== null} className="sd-btn sd-btn--secondary sd-btn--sm">
                <LogOut size={15} aria-hidden="true" /> Sign out all other devices
              </button>
            )}
          </div>

          {sessions.length === 0 ? (
            <p className="mt-4 rounded-[var(--radius-md)] bg-[var(--color-surface-muted)] p-4 text-sm text-[var(--color-text-secondary)]">
              No active sessions were found.
            </p>
          ) : (
            <ul className="mt-4 space-y-3">
              {sessions.map((session) => (
                <li key={session.id} className="rounded-[var(--radius-md)] border border-[var(--color-border)] p-3">
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                      <p className="flex flex-wrap items-center gap-2 text-sm font-semibold">
                        {session.device?.label ?? "Unknown device"}
                        {session.is_current && <span className="sd-chip sd-chip--accent text-[10px] uppercase tracking-[0.12em]">This device</span>}
                      </p>
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                        {session.device?.os ?? "Unknown"} · {session.device?.browser ?? "Unknown"} · {session.device?.client_type ?? "Unknown client"}
                      </p>
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                        Signed in {formatSecurityMoment(session.authenticated_at)} · {session.auth_method_label}
                        {session.remember_me ? " · remembered device" : ""}
                      </p>
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                        {locationSummary(session.location)} · last active {formatSecurityMoment(session.last_activity_at)}
                      </p>
                    </div>
                    <div className="flex shrink-0 flex-col items-end gap-2">
                      <span className={session.status === "active" ? STATUS_CLASS.completed : STATUS_CLASS.pending}>{sessionStatusLabel(session.status)}</span>
                      <button
                        type="button"
                        onClick={() => void signOutSession(session)}
                        disabled={busy !== null}
                        className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]"
                      >
                        {busy === `session-${session.id}` ? <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> : <LogOut size={15} aria-hidden="true" />}
                        Sign out
                      </button>
                    </div>
                  </div>
                </li>
              ))}
            </ul>
          )}

          <div className="mt-4">
            <button type="button" onClick={() => void signOutEverywhere()} disabled={busy !== null} className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]">
              <LogOut size={15} aria-hidden="true" /> Sign out all devices
            </button>
          </div>
        </section>
      )}

      {tab === "devices" && (
        <section className="space-y-3" aria-labelledby="devices-heading">
          <div className="sd-panel">
            <h3 id="devices-heading" className="sd-headline-sm flex items-center gap-2">
              <Monitor size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Your devices
            </h3>
            <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
              A device is recognised by a random identifier stored in this browser, never by a fingerprint. Blocking a device
              affects this account only.
            </p>
          </div>

          {devices.length === 0 ? (
            <p className="sd-panel text-sm text-[var(--color-text-secondary)]">No devices have signed in to this account yet.</p>
          ) : (
            <ul className="space-y-3">
              {devices.map((device) => (
                <li key={device.id} className="sd-panel">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="flex flex-wrap items-center gap-2 font-semibold">
                        <span className="grid h-9 w-9 place-items-center rounded-full bg-[var(--color-surface-muted)] text-[var(--color-accent)]">
                          <DeviceIcon device={device} />
                        </span>
                        {device.label}
                        {device.is_current && <span className="sd-chip sd-chip--accent text-[10px] uppercase tracking-[0.12em]">This device</span>}
                        {device.is_blocked && <span className={STATUS_CLASS.danger}>Blocked</span>}
                      </p>
                      <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
                        {device.category} · {device.os}{device.os_version ? ` ${device.os_version}` : ""} · {device.browser}
                        {device.browser_version ? ` ${device.browser_version}` : ""} · {device.client_type}
                      </p>
                      {device.app_name && (
                        <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{device.app_name} {device.app_version ?? ""}</p>
                      )}
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                        {locationSummary(device.location)} · first seen {formatSecurityMoment(device.first_seen_at)} · last seen {formatSecurityMoment(device.last_seen_at)}
                      </p>
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                        {device.is_recognized ? "Recognised device" : "New device"} · {device.active_sessions} active session{device.active_sessions === 1 ? "" : "s"}
                        {device.last_ip ? ` · IP ${device.last_ip}` : ""}
                      </p>
                      <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">{locationAccuracyNote(device.location)}</p>
                    </div>
                    <div className="flex shrink-0 flex-col items-end gap-1">
                      <span className={riskTone(device.risk_level) === "neutral" ? STATUS_CLASS.completed : riskTone(device.risk_level) === "warning" ? STATUS_CLASS.pending : STATUS_CLASS.danger}>
                        {deviceStatusLabel(device)}
                      </span>
                      <span className="text-[11px] text-[var(--color-text-secondary)]">{riskLabel(device.risk_level)} risk</span>
                    </div>
                  </div>

                  {renaming === device.id ? (
                    <form
                      className="mt-3 flex flex-wrap items-end gap-2"
                      onSubmit={(event) => { event.preventDefault(); void saveLabel(device); }}
                    >
                      <label className="sd-field min-w-[220px] flex-1">
                        <span className="sd-field-label">Device name</span>
                        <input
                          value={renameValue}
                          onChange={(event) => setRenameValue(event.target.value)}
                          maxLength={60}
                          placeholder="My office laptop"
                          className="sd-input"
                        />
                      </label>
                      <button type="submit" disabled={busy !== null} className="sd-btn sd-btn--primary sd-btn--sm">
                        {busy === `rename-${device.id}` ? "Saving…" : "Save name"}
                      </button>
                      <button type="button" onClick={() => { setRenaming(null); setRenameValue(""); }} className="sd-btn sd-btn--ghost sd-btn--sm">Cancel</button>
                    </form>
                  ) : (
                    <div className="mt-3 flex flex-wrap gap-2">
                      <button
                        type="button"
                        onClick={() => { setRenaming(device.id); setRenameValue(device.custom_label ?? device.label); }}
                        className="sd-btn sd-btn--ghost sd-btn--sm"
                      >
                        <Pencil size={15} aria-hidden="true" /> Rename
                      </button>
                      <button type="button" onClick={() => openHistoryFor(device)} className="sd-btn sd-btn--ghost sd-btn--sm">
                        <Clock size={15} aria-hidden="true" /> Login history
                      </button>
                      {device.is_blocked ? (
                        <button
                          type="button"
                          onClick={() => { setReauth({ action: "unblock", device }); setPassword(""); setCode(""); setReason(""); setReauthErrors({}); }}
                          className="sd-btn sd-btn--secondary sd-btn--sm"
                        >
                          <ShieldCheck size={15} aria-hidden="true" /> Unblock device
                        </button>
                      ) : (
                        <button
                          type="button"
                          onClick={() => { setReauth({ action: "block", device }); setPassword(""); setCode(""); setReason(""); setReauthErrors({}); }}
                          className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]"
                        >
                          <Ban size={15} aria-hidden="true" /> Block device
                        </button>
                      )}
                    </div>
                  )}

                  {reauth && reauth.device.id === device.id && (
                    <form onSubmit={submitReauth} className="mt-3 space-y-3 rounded-[var(--radius-md)] bg-[var(--color-surface-muted)] p-3">
                      <p className="text-sm text-[var(--color-text-secondary)]">
                        {reauth.action === "block"
                          ? "Blocking ends this device's active sessions and refuses its next sign-in until you lift the block."
                          : "Confirm your identity to lift this block."}
                      </p>
                      {reauth.action === "block" && (
                        <label className="sd-field">
                          <span className="sd-field-label">Reason (optional)</span>
                          <input value={reason} onChange={(event) => setReason(event.target.value)} maxLength={255} className="sd-input" placeholder="Not my device" />
                        </label>
                      )}
                      <label className="sd-field">
                        <span className="sd-field-label">Current password</span>
                        <input
                          required
                          type="password"
                          autoComplete="current-password"
                          value={password}
                          onChange={(event) => setPassword(event.target.value)}
                          className="sd-input"
                        />
                        {reauthErrors.password && <p className="mt-1 text-xs text-[var(--color-danger)]">{reauthErrors.password}</p>}
                      </label>
                      {secondFactorRequired && (
                        <label className="sd-field">
                          <span className="sd-field-label">Authenticator code</span>
                          <input
                            required
                            value={code}
                            onChange={(event) => setCode(event.target.value)}
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={12}
                            placeholder="000000"
                            className="sd-input w-40 text-center tracking-[0.3em]"
                          />
                          {reauthErrors.code && <p className="mt-1 text-xs text-[var(--color-danger)]">{reauthErrors.code}</p>}
                        </label>
                      )}
                      <div className="flex flex-wrap gap-2">
                        <button type="submit" disabled={busy !== null} className="sd-btn sd-btn--primary sd-btn--sm">
                          {busy === `reauth-${device.id}` ? "Working…" : reauth.action === "block" ? "Block this device" : "Unblock this device"}
                        </button>
                        <button type="button" onClick={() => { setReauth(null); setReauthErrors({}); }} className="sd-btn sd-btn--ghost sd-btn--sm">Cancel</button>
                      </div>
                    </form>
                  )}
                </li>
              ))}
            </ul>
          )}
        </section>
      )}

      {tab === "history" && (
        <LoginHistoryList accountType={accountType} deviceId={historyDeviceId} refreshToken={refreshToken} />
      )}

      {tab === "alerts" && (
        <section className="sd-panel" aria-labelledby="security-alerts-heading">
          <h3 id="security-alerts-heading" className="sd-headline-sm flex items-center gap-2">
            <ShieldAlert size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Security alerts
          </h3>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
            New devices, unusual sign-ins and sign-ins you reported appear here.
          </p>

          {alerts.length === 0 ? (
            <p className="mt-4 rounded-[var(--radius-md)] bg-[var(--color-surface-muted)] p-4 text-sm text-[var(--color-text-secondary)]">
              No security alerts. That is expected for normal activity.
            </p>
          ) : (
            <ul className="mt-4 divide-y divide-[var(--color-border)]">
              {alerts.map((alert) => (
                <li key={alert.id} className="py-3">
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                      <p className="flex flex-wrap items-center gap-2 text-sm font-semibold">
                        {alert.title}
                        <span className="sd-chip text-[10px] uppercase tracking-[0.12em]">{alert.type_label}</span>
                      </p>
                      {alert.message && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{alert.message}</p>}
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                        {formatSecurityMoment(alert.created_at)}
                        {alert.device_label ? ` · ${alert.device_label}` : ""}
                        {alert.location ? ` · ${locationSummary(alert.location)}` : ""}
                      </p>
                      {alert.notification_error && (
                        <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">Email not delivered: {alert.notification_error}</p>
                      )}
                    </div>
                    <div className="flex shrink-0 flex-col items-end gap-1">
                      <span className={riskTone(alert.risk_level) === "danger" ? STATUS_CLASS.danger : riskTone(alert.risk_level) === "warning" ? STATUS_CLASS.pending : STATUS_CLASS.completed}>
                        {riskLabel(alert.risk_level)} risk
                      </span>
                      {alert.status === "open" ? (
                        <button
                          type="button"
                          onClick={() => void acknowledgeAlert(alert)}
                          disabled={busy !== null}
                          className="sd-btn sd-btn--ghost sd-btn--sm"
                        >
                          <CheckCircle2 size={15} aria-hidden="true" /> Mark as seen
                        </button>
                      ) : (
                        <span className="text-[11px] text-[var(--color-text-secondary)]">
                          {alert.status === "reviewed" ? "Reviewed by the security team" : "Seen"}
                        </span>
                      )}
                    </div>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>
      )}
    </section>
  );
}

function signOutLocally(): void {
  if (typeof window === "undefined") return;
  clearCustomerSession();
  localStorage.removeItem("special_delicacies_token");
  localStorage.removeItem("special_delicacies_user");
  sessionStorage.removeItem("special_delicacies_token");
  sessionStorage.removeItem("special_delicacies_user");
}

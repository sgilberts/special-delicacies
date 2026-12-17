import { useCallback, useEffect, useState, type FormEvent } from "react";
import { KeyRound, LoaderCircle, MonitorSmartphone, RefreshCw, ShieldCheck, ShieldOff, Trash2 } from "lucide-react";
import {
  errorMessage,
  formatSecurityMoment,
  isCompleteAuthenticatorCode,
  normalizeAuthenticatorCode,
  securityEventLabel,
  twoFactorBase,
  twoFactorClient,
  type SecurityEvent,
  type TrustedDevice,
  type TwoFactorAccountType,
  type TwoFactorStatus,
} from "@/lib/twoFactor";

type Provisioning = { secret: string; otpauth_url: string; qr_svg: string };
type Mode = "idle" | "enroll" | "disable" | "regenerate";

export default function TwoFactorSecurityPanel({ accountType }: { accountType: TwoFactorAccountType }) {
  const client = twoFactorClient(accountType);
  const base = twoFactorBase(accountType);

  const [status, setStatus] = useState<TwoFactorStatus | null>(null);
  const [devices, setDevices] = useState<TrustedDevice[]>([]);
  const [events, setEvents] = useState<SecurityEvent[]>([]);
  const [mode, setMode] = useState<Mode>("idle");
  const [password, setPassword] = useState("");
  const [code, setCode] = useState("");
  const [provisioning, setProvisioning] = useState<Provisioning | null>(null);
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
  const [savedCodes, setSavedCodes] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    try {
      const [statusResponse, deviceResponse, eventResponse] = await Promise.all([
        client.get<{ data: TwoFactorStatus }>(base),
        client.get<{ data: { devices: TrustedDevice[] } }>(`${base}/devices`),
        client.get<{ data: { events: SecurityEvent[] } }>(accountType === "staff" ? "/auth/security/events" : "/customer/security/events"),
      ]);
      setStatus(statusResponse.data.data);
      setDevices(deviceResponse.data.data.devices ?? []);
      setEvents(eventResponse.data.data.events ?? []);
    } catch {
      setError("We could not load your two-factor settings. Refresh the page to try again.");
    }
  }, [accountType, base, client]);

  useEffect(() => { void load(); }, [load]);

  const reset = () => {
    setMode("idle");
    setPassword("");
    setCode("");
    setProvisioning(null);
    setRecoveryCodes([]);
    setSavedCodes(false);
    setError("");
  };

  const startEnrollment = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await client.post<{ data: Provisioning }>(`${base}/start`, { password });
      setProvisioning(response.data.data);
      setPassword("");
    } catch (cause) {
      setError(errorMessage(cause, "We could not start the authenticator setup."));
    } finally { setBusy(false); }
  };

  const confirmEnrollment = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true); setError("");
    try {
      const response = await client.post<{ data: { recovery_codes: string[] } }>(`${base}/confirm`, {
        code: normalizeAuthenticatorCode(code),
      });
      setRecoveryCodes(response.data.data.recovery_codes ?? []);
      setProvisioning(null);
      setCode("");
      await load();
    } catch (cause) {
      setError(errorMessage(cause, "That authenticator code is not valid. Check your app and try again."));
    } finally { setBusy(false); }
  };

  const regenerate = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await client.post<{ data: { recovery_codes: string[] } }>(`${base}/recovery-codes`, { password });
      setRecoveryCodes(response.data.data.recovery_codes ?? []);
      setPassword("");
      await load();
    } catch (cause) {
      setError(errorMessage(cause, "We could not regenerate your recovery codes."));
    } finally { setBusy(false); }
  };

  const disable = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true); setError(""); setNotice("");
    try {
      await client.post(`${base}/disable`, { password, code: normalizeAuthenticatorCode(code) });
      reset();
      setNotice("Two-factor authentication is disabled for this account.");
      await load();
    } catch (cause) {
      setError(errorMessage(cause, "We could not disable two-factor authentication."));
    } finally { setBusy(false); }
  };

  const revoke = async (device: TrustedDevice) => {
    setBusy(true); setError(""); setNotice("");
    try {
      const response = await client.delete<{ data: { devices: TrustedDevice[] } }>(`${base}/devices/${device.id}`);
      setDevices(response.data.data.devices ?? []);
      setNotice("That trusted device was removed.");
      await load();
    } catch (cause) {
      setError(errorMessage(cause, "We could not remove that device."));
    } finally { setBusy(false); }
  };

  const enabled = Boolean(status?.enabled);

  return (
    <section className="sd-panel" aria-labelledby="two-factor-heading">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h3 id="two-factor-heading" className="sd-headline-sm flex items-center gap-2">
            <ShieldCheck size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Two-factor authentication
          </h3>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
            {accountType === "staff"
              ? "Required for every staff account. Sign-in needs your password and a code from your authenticator app."
              : "Add an authenticator app as a second step at sign-in, so a password alone cannot open your account."}
          </p>
        </div>
        <span className={enabled ? "sd-status sd-status--completed" : status?.required ? "sd-status sd-status--pending" : "sd-status"}>
          {enabled ? "Enabled" : status?.required ? "Required — not enrolled" : "Not enabled"}
        </span>
      </div>

      {status && (
        <dl className="mt-4 grid gap-3 text-sm sm:grid-cols-2">
          <div>
            <dt className="text-[var(--color-text-secondary)]">Enrolled</dt>
            <dd className="font-semibold text-[var(--color-text)]">{enabled ? formatSecurityMoment(status.enrolled_at) : "Not enrolled"}</dd>
          </div>
          <div>
            <dt className="text-[var(--color-text-secondary)]">Last successful verification</dt>
            <dd className="font-semibold text-[var(--color-text)]">{formatSecurityMoment(status.last_verified_at)}</dd>
          </div>
          <div>
            <dt className="text-[var(--color-text-secondary)]">Recovery codes remaining</dt>
            <dd className="font-semibold text-[var(--color-text)]">{enabled ? status.recovery_codes_remaining : "—"}</dd>
          </div>
          <div>
            <dt className="text-[var(--color-text-secondary)]">Trusted devices</dt>
            <dd className="font-semibold text-[var(--color-text)]">{status.trusted_devices}</dd>
          </div>
        </dl>
      )}

      {notice && <p role="status" className="mt-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-2.5 text-sm text-[var(--color-success)]">{notice}</p>}
      {error && <p role="alert" className="mt-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-2.5 text-sm text-[var(--color-danger)]">{error}</p>}

      {recoveryCodes.length > 0 && (
        <div className="mt-4 rounded-[var(--radius-md)] border border-[var(--color-border)] p-3">
          <p className="text-sm font-semibold text-[var(--color-text)]">Your new recovery codes — shown only once</p>
          <ul className="mt-2 grid grid-cols-2 gap-2 font-mono text-sm" aria-label="Recovery codes">
            {recoveryCodes.map((recoveryCode) => (
              <li key={recoveryCode} className="rounded-[var(--radius-sm)] bg-[var(--color-surface-muted)] px-3 py-2 tracking-[0.16em]">{recoveryCode}</li>
            ))}
          </ul>
          <label className="mt-3 flex cursor-pointer items-start gap-2.5 text-sm text-[var(--color-text)]">
            <input type="checkbox" checked={savedCodes} onChange={(event) => setSavedCodes(event.target.checked)} className="mt-0.5 h-4 w-4 accent-[var(--color-accent)]" />
            I have saved these recovery codes somewhere safe.
          </label>
          <button type="button" disabled={!savedCodes} onClick={() => { setRecoveryCodes([]); setSavedCodes(false); setMode("idle"); }} className="sd-btn sd-btn--primary sd-btn--sm mt-3">
            Done
          </button>
        </div>
      )}

      {mode === "idle" && recoveryCodes.length === 0 && (
        <div className="mt-4 flex flex-wrap gap-2">
          {!enabled && (
            <button type="button" onClick={() => { setMode("enroll"); setError(""); setNotice(""); }} className="sd-btn sd-btn--primary sd-btn--sm">
              <ShieldCheck size={15} aria-hidden="true" /> Enable two-factor authentication
            </button>
          )}
          {enabled && (
            <>
              <button type="button" onClick={() => { setMode("regenerate"); setError(""); setNotice(""); }} className="sd-btn sd-btn--secondary sd-btn--sm">
                <RefreshCw size={15} aria-hidden="true" /> Regenerate recovery codes
              </button>
              <button type="button" onClick={() => { setMode("disable"); setError(""); setNotice(""); }} className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]">
                <ShieldOff size={15} aria-hidden="true" /> Disable two-factor
              </button>
            </>
          )}
        </div>
      )}

      {mode === "enroll" && !provisioning && (
        <form onSubmit={startEnrollment} className="mt-4 space-y-3">
          <p className="text-sm text-[var(--color-text-secondary)]">Confirm your password to begin authenticator setup.</p>
          <label className="sd-field">
            <span className="sd-field-label">Current password</span>
            <input required type="password" autoComplete="current-password" value={password} onChange={(event) => setPassword(event.target.value)} className="sd-input" />
          </label>
          <div className="flex flex-wrap gap-2">
            <button type="submit" disabled={busy} className="sd-btn sd-btn--primary sd-btn--sm">
              {busy ? <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> : null}
              {busy ? "Preparing…" : "Continue"}
            </button>
            <button type="button" onClick={reset} className="sd-btn sd-btn--ghost sd-btn--sm">Cancel</button>
          </div>
        </form>
      )}

      {mode === "enroll" && provisioning && (
        <form onSubmit={confirmEnrollment} className="mt-4 space-y-3">
          <div className="flex flex-col items-center gap-3 sm:flex-row sm:items-start">
            <img src={provisioning.qr_svg} alt="QR code containing your two-factor setup key" className="h-40 w-40 shrink-0 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-white p-2" />
            <div className="space-y-1 text-sm">
              <p className="font-semibold text-[var(--color-text)]">Scan with your authenticator app</p>
              <p className="text-[var(--color-text-secondary)]">Or enter this setup key manually:</p>
              <code className="block break-all rounded-[var(--radius-sm)] bg-[var(--color-surface-muted)] px-3 py-2 font-mono text-xs tracking-[0.14em]">{provisioning.secret}</code>
            </div>
          </div>
          <label className="sd-field">
            <span className="sd-field-label">Six-digit code from your app</span>
            <input
              required
              value={code}
              onChange={(event) => setCode(normalizeAuthenticatorCode(event.target.value))}
              inputMode="numeric"
              autoComplete="one-time-code"
              maxLength={6}
              placeholder="000000"
              className="sd-input w-40 text-center text-lg font-semibold tracking-[0.4em] tabular-nums"
            />
          </label>
          <div className="flex flex-wrap gap-2">
            <button type="submit" disabled={busy || !isCompleteAuthenticatorCode(code)} className="sd-btn sd-btn--primary sd-btn--sm">
              {busy ? "Verifying…" : "Verify and enable"}
            </button>
            <button type="button" onClick={reset} className="sd-btn sd-btn--ghost sd-btn--sm">Cancel</button>
          </div>
        </form>
      )}

      {mode === "regenerate" && (
        <form onSubmit={regenerate} className="mt-4 space-y-3">
          <p className="text-sm text-[var(--color-text-secondary)]">Confirm your password. All existing recovery codes stop working.</p>
          <label className="sd-field">
            <span className="sd-field-label">Current password</span>
            <input required type="password" autoComplete="current-password" value={password} onChange={(event) => setPassword(event.target.value)} className="sd-input" />
          </label>
          <div className="flex flex-wrap gap-2">
            <button type="submit" disabled={busy} className="sd-btn sd-btn--primary sd-btn--sm">{busy ? "Generating…" : "Generate new codes"}</button>
            <button type="button" onClick={reset} className="sd-btn sd-btn--ghost sd-btn--sm">Cancel</button>
          </div>
        </form>
      )}

      {mode === "disable" && (
        <form onSubmit={disable} className="mt-4 space-y-3">
          <p className="text-sm text-[var(--color-text-secondary)]">Confirm your password and a current authenticator code to turn protection off.</p>
          <label className="sd-field">
            <span className="sd-field-label">Current password</span>
            <input required type="password" autoComplete="current-password" value={password} onChange={(event) => setPassword(event.target.value)} className="sd-input" />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">Authenticator code</span>
            <input
              required
              value={code}
              onChange={(event) => setCode(normalizeAuthenticatorCode(event.target.value))}
              inputMode="numeric"
              autoComplete="one-time-code"
              maxLength={6}
              placeholder="000000"
              className="sd-input w-40 text-center text-lg font-semibold tracking-[0.4em] tabular-nums"
            />
          </label>
          <div className="flex flex-wrap gap-2">
            <button type="submit" disabled={busy || !isCompleteAuthenticatorCode(code)} className="sd-btn sd-btn--sm text-[var(--color-danger)]">
              {busy ? "Disabling…" : "Disable two-factor"}
            </button>
            <button type="button" onClick={reset} className="sd-btn sd-btn--ghost sd-btn--sm">Cancel</button>
          </div>
        </form>
      )}

      {enabled && devices.length > 0 && (
        <div className="mt-5">
          <h4 className="sd-eyebrow flex items-center gap-2"><MonitorSmartphone size={14} aria-hidden="true" /> Trusted devices</h4>
          <ul className="mt-2 divide-y divide-[var(--color-border)]">
            {devices.map((device) => (
              <li key={device.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                <div>
                  <p className="font-semibold text-[var(--color-text)]">{device.label || "Web browser"}</p>
                  <p className="text-xs text-[var(--color-text-secondary)]">
                    Last used {formatSecurityMoment(device.last_used_at)} · expires {formatSecurityMoment(device.expires_at)}
                  </p>
                </div>
                <button type="button" disabled={busy} onClick={() => void revoke(device)} className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]">
                  <Trash2 size={14} aria-hidden="true" /> Remove
                </button>
              </li>
            ))}
          </ul>
        </div>
      )}

      {events.length > 0 && (
        <div className="mt-5">
          <h4 className="sd-eyebrow flex items-center gap-2"><KeyRound size={14} aria-hidden="true" /> Security activity</h4>
          <ul className="mt-2 space-y-1.5 text-sm">
            {events.slice(0, 8).map((securityEvent, index) => (
              <li key={`${securityEvent.event}-${securityEvent.occurred_at}-${index}`} className="flex flex-wrap items-baseline justify-between gap-2">
                <span className="text-[var(--color-text)]">{securityEventLabel(securityEvent.event)}</span>
                <span className="text-xs text-[var(--color-text-secondary)]">{formatSecurityMoment(securityEvent.occurred_at)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  );
}

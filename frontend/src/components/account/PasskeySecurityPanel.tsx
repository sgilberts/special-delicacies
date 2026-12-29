import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Fingerprint, KeyRound, LoaderCircle, Pencil, ShieldCheck, Smartphone, Trash2 } from "lucide-react";
import { errorMessage, formatSecurityMoment, normalizeAuthenticatorCode } from "@/lib/twoFactor";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import Tooltip from "@/components/ui/Tooltip";
import {
  buildPasskeyReauthentication,
  passkeyFieldErrors,
  type PasskeyReauthenticationErrors,
} from "@/lib/passkeyReauthentication";
import {
  createPasskeyCredential,
  passkeyBase,
  passkeyClient,
  passkeyErrorMessage,
  passkeySecurityEventLabel,
  passkeysSupported,
  type PasskeyAccountType,
  type PasskeyCeremony,
  type PasskeyDevice,
  type PasskeySecurityEvent,
} from "@/lib/passkeys";

type Mode = "idle" | "add" | "revoke-all";

type Props = { accountType: PasskeyAccountType };

/**
 * "Biometric Login & Passkeys" on the account security page.
 *
 * The panel explains what a passkey is, lists the registered credentials and
 * lets the owner add, rename or remove them. Sensitive changes ask for the
 * account password and, when the account has one, the existing second factor.
 */
export default function PasskeySecurityPanel({ accountType }: Props) {
  const restaurantName = useRestaurantName();
  const client = passkeyClient(accountType);
  const base = passkeyBase(accountType);
  const supported = passkeysSupported();

  const [passkeys, setPasskeys] = useState<PasskeyDevice[]>([]);
  const [events, setEvents] = useState<PasskeySecurityEvent[]>([]);
  const [secondFactorRequired, setSecondFactorRequired] = useState(accountType === "staff");
  const [loaded, setLoaded] = useState(false);
  const [mode, setMode] = useState<Mode>("idle");
  const [label, setLabel] = useState("");
  const [password, setPassword] = useState("");
  const [code, setCode] = useState("");
  const [renaming, setRenaming] = useState<string | null>(null);
  const [renameValue, setRenameValue] = useState("");
  const [removing, setRemoving] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [fieldErrors, setFieldErrors] = useState<PasskeyReauthenticationErrors>({});

  const load = useCallback(async () => {
    try {
      const response = await client.get<{
        data: { passkeys: PasskeyDevice[]; events: PasskeySecurityEvent[]; second_factor_required: boolean };
      }>(base);
      setPasskeys(response.data.data.passkeys ?? []);
      setEvents(response.data.data.events ?? []);
      setSecondFactorRequired(Boolean(response.data.data.second_factor_required));
      setLoaded(true);
    } catch {
      setError("We could not load your passkeys. Refresh the page to try again.");
    }
  }, [base, client]);

  useEffect(() => { void load(); }, [load]);

  const reset = () => {
    setMode("idle");
    setLabel("");
    setPassword("");
    setCode("");
    setRemoving(null);
    setError("");
    setFieldErrors({});
  };

  const active = passkeys.filter((passkey) => passkey.status === "active");

  const addPasskey = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setError("");
    setNotice("");

    try {
      const startResponse = await client.post<{ data: PasskeyCeremony }>(`${base}/options`, {
        password,
        code: secondFactorRequired ? normalizeAuthenticatorCode(code) : null,
      });

      const { challenge, options } = startResponse.data.data;
      const credential = await createPasskeyCredential(options);

      await client.post(base, {
        challenge_id: challenge.challenge_id,
        token: challenge.token,
        label: label.trim() || null,
        credential,
      });

      setNotice("Passkey registered. This device can now sign in without a password.");
      reset();
      await load();
    } catch (cause) {
      setError(errorMessage(cause, passkeyErrorMessage(cause, "We could not register this passkey.")));
    } finally {
      setBusy(false);
    }
  };

  const rename = async (passkey: PasskeyDevice) => {
    if (busy) return;

    const { errors, payload } = buildPasskeyReauthentication({ password, code }, secondFactorRequired);
    if (payload === null) {
      setFieldErrors(errors);
      setError("");
      setNotice("");
      return;
    }

    setBusy(true);
    setError("");
    setNotice("");
    setFieldErrors({});

    try {
      await client.patch(`${base}/${passkey.id}`, { label: renameValue.trim() || null, ...payload });
      setRenaming(null);
      setRenameValue("");
      setPassword("");
      setCode("");
      setNotice("Passkey renamed.");
      await load();
    } catch (cause) {
      const fields = passkeyFieldErrors(cause);
      setFieldErrors(fields);
      setError(fields.password || fields.code ? "" : errorMessage(cause, "We could not rename that passkey."));
    } finally {
      setBusy(false);
    }
  };

  const remove = async (event: FormEvent, passkey: PasskeyDevice) => {
    event.preventDefault();
    setBusy(true);
    setError("");
    setNotice("");

    try {
      await client.delete(`${base}/${passkey.id}`, {
        data: {
          password,
          code: secondFactorRequired ? normalizeAuthenticatorCode(code) : null,
        },
      });
      setRemoving(null);
      setPassword("");
      setCode("");
      setNotice("That passkey can no longer sign in to this account.");
      await load();
    } catch (cause) {
      setError(errorMessage(cause, "We could not remove that passkey."));
    } finally {
      setBusy(false);
    }
  };

  const revokeAll = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setError("");
    setNotice("");

    try {
      await client.delete(base, {
        data: {
          password,
          code: secondFactorRequired ? normalizeAuthenticatorCode(code) : null,
        },
      });
      reset();
      setNotice("Every passkey was removed from this account.");
      await load();
    } catch (cause) {
      setError(errorMessage(cause, "We could not remove your passkeys."));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="sd-panel" aria-labelledby="passkeys-heading" data-testid="passkey-panel">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h3 id="passkeys-heading" className="sd-headline-sm flex items-center gap-2">
            <Fingerprint size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Biometric Login &amp; Passkeys
          </h3>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
            Sign in with the fingerprint, face or screen lock on your own device — no password to type.
            Your biometric data stays on the device; {restaurantName} stores only the public key of each passkey.
          </p>
        </div>
        <span className={active.length > 0 ? "sd-status sd-status--completed" : "sd-status"}>
          {active.length > 0 ? `${active.length} registered` : "Not set up"}
        </span>
      </div>

      {!supported && (
        <p role="note" className="mt-3 rounded-[var(--radius-md)] bg-[var(--color-surface-muted)] p-3 text-sm text-[var(--color-text-secondary)]" data-testid="passkey-panel-unsupported">
          This browser or device cannot create a passkey. You can still sign in with your password
          {accountType === "staff" ? " and authenticator code" : ""}; open the site on a device with
          Face ID, Touch ID, Windows Hello, Android biometrics or a security key to add one.
        </p>
      )}

      {notice && <p role="status" className="mt-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-2.5 text-sm text-[var(--color-success)]">{notice}</p>}
      {error && <p role="alert" className="mt-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-2.5 text-sm text-[var(--color-danger)]">{error}</p>}

      {loaded && passkeys.length === 0 && (
        <p className="mt-4 text-sm text-[var(--color-text-secondary)]" data-testid="passkey-empty">
          No passkeys yet. Add this device to sign in without typing your password.
        </p>
      )}

      {passkeys.length > 0 && (
        <ul className="mt-4 space-y-3" aria-label="Registered passkeys">
          {passkeys.map((passkey) => (
            <li
              key={passkey.id}
              data-testid="passkey-item"
              className="rounded-[var(--radius-md)] border border-[var(--color-border)] p-3"
            >
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="flex min-w-0 items-start gap-2.5">
                  <span className="mt-0.5 grid h-8 w-8 shrink-0 place-items-center rounded-[var(--radius-sm)] bg-[var(--accent-bg)] text-[var(--color-accent)]">
                    {passkey.backup_eligible ? <KeyRound size={15} aria-hidden="true" /> : <Smartphone size={15} aria-hidden="true" />}
                  </span>
                  <div className="min-w-0">
                    <p className="truncate text-sm font-semibold text-[var(--color-text)]">
                      {passkey.label}
                      {passkey.status === "revoked" && (
                        <span className="ml-2 text-[11px] font-semibold uppercase tracking-wider text-[var(--color-danger)]">Removed</span>
                      )}
                    </p>
                    <p className="text-xs text-[var(--color-text-secondary)]">
                      Added {formatSecurityMoment(passkey.created_at)} · Last used {formatSecurityMoment(passkey.last_used_at)}
                    </p>
                    <p className="mt-0.5 text-[11px] text-[var(--color-text-secondary)]">
                      {passkey.backup_eligible
                        ? "Synced passkey — may be available on your other signed-in devices."
                        : "Passkey — this device or its security key holds the credential."}
                    </p>
                  </div>
                </div>

                {passkey.status === "active" && (
                  <div className="flex shrink-0 gap-1.5">
                    <Tooltip label={`Rename ${passkey.label}`}>
                      <button
                        type="button"
                        onClick={() => {
                          setRenaming(passkey.id);
                          setRenameValue(passkey.label);
                          setPassword("");
                          setCode("");
                          setFieldErrors({});
                          setError("");
                          setNotice("");
                        }}
                        className="sd-btn sd-btn--ghost sd-btn--sm"
                        aria-label={`Rename ${passkey.label}`}
                      >
                        <Pencil size={14} aria-hidden="true" />
                      </button>
                    </Tooltip>
                    <Tooltip label={`Remove ${passkey.label}`}>
                      <button
                        type="button"
                        onClick={() => { setRemoving(passkey.id); setPassword(""); setCode(""); setError(""); }}
                        className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]"
                        aria-label={`Remove ${passkey.label}`}
                      >
                        <Trash2 size={14} aria-hidden="true" />
                      </button>
                    </Tooltip>
                  </div>
                )}
              </div>

              {renaming === passkey.id && (
                <form className="mt-3 space-y-2" onSubmit={(event) => { event.preventDefault(); void rename(passkey); }}>
                  <p className="text-sm text-[var(--color-text-secondary)]">
                    Confirm your identity to rename this passkey. Renaming changes the label only — the passkey keeps working.
                  </p>
                  <label className="sd-field">
                    <span className="sd-field-label">Device name</span>
                    <input
                      value={renameValue}
                      maxLength={60}
                      onChange={(event) => setRenameValue(event.target.value)}
                      className="sd-input"
                      placeholder="My Android Phone"
                    />
                  </label>
                  <label className="sd-field">
                    <span className="sd-field-label">Current password</span>
                    <input
                      type="password"
                      autoComplete="current-password"
                      value={password}
                      onChange={(event) => setPassword(event.target.value)}
                      className="sd-input"
                    />
                    {fieldErrors.password && (
                      <p className="mt-1 text-xs text-[var(--color-danger)]">{fieldErrors.password}</p>
                    )}
                  </label>
                  {secondFactorRequired && (
                    <label className="sd-field">
                      <span className="sd-field-label">Authenticator code</span>
                      <input
                        value={code}
                        onChange={(event) => setCode(normalizeAuthenticatorCode(event.target.value))}
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        maxLength={6}
                        placeholder="000000"
                        className="sd-input w-40 text-center tracking-[0.3em]"
                      />
                      {fieldErrors.code && (
                        <p className="mt-1 text-xs text-[var(--color-danger)]">{fieldErrors.code}</p>
                      )}
                    </label>
                  )}
                  <div className="flex flex-wrap gap-2">
                    <button type="submit" disabled={busy} className="sd-btn sd-btn--primary sd-btn--sm">
                      {busy ? "Saving…" : "Save name"}
                    </button>
                    <button
                      type="button"
                      onClick={() => { setRenaming(null); setPassword(""); setCode(""); setFieldErrors({}); }}
                      className="sd-btn sd-btn--ghost sd-btn--sm"
                    >
                      Cancel
                    </button>
                  </div>
                </form>
              )}

              {removing === passkey.id && (
                <form className="mt-3 space-y-2" onSubmit={(event) => void remove(event, passkey)}>
                  <p className="text-sm text-[var(--color-text-secondary)]">
                    Confirm your identity to remove this passkey. It stops working immediately.
                  </p>
                  <label className="sd-field">
                    <span className="sd-field-label">Current password</span>
                    <input required type="password" autoComplete="current-password" value={password} onChange={(event) => setPassword(event.target.value)} className="sd-input" />
                  </label>
                  {secondFactorRequired && (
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
                        className="sd-input w-40 text-center tracking-[0.3em]"
                      />
                    </label>
                  )}
                  <div className="flex flex-wrap gap-2">
                    <button type="submit" disabled={busy} className="sd-btn sd-btn--primary sd-btn--sm">
                      {busy ? "Removing…" : "Remove passkey"}
                    </button>
                    <button type="button" onClick={() => setRemoving(null)} className="sd-btn sd-btn--ghost sd-btn--sm">Cancel</button>
                  </div>
                </form>
              )}
            </li>
          ))}
        </ul>
      )}

      {mode === "idle" && supported && (
        <div className="mt-4 flex flex-wrap gap-2">
          <button
            type="button"
            data-testid="passkey-add"
            onClick={() => { setMode("add"); setError(""); setNotice(""); }}
            className="sd-btn sd-btn--primary sd-btn--sm"
          >
            <Fingerprint size={15} aria-hidden="true" /> Add a passkey
          </button>
          {active.length > 0 && (
            <button
              type="button"
              onClick={() => { setMode("revoke-all"); setPassword(""); setCode(""); setError(""); setNotice(""); }}
              className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]"
            >
              <Trash2 size={15} aria-hidden="true" /> Remove all passkeys
            </button>
          )}
        </div>
      )}

      {mode === "add" && (
        <form onSubmit={addPasskey} className="mt-4 space-y-3" data-testid="passkey-add-form">
          <div className="rounded-[var(--radius-md)] bg-[var(--color-surface-muted)] p-3 text-sm text-[var(--color-text-secondary)]">
            <p className="flex items-center gap-2 font-semibold text-[var(--color-text)]">
              <ShieldCheck size={15} aria-hidden="true" /> How a passkey protects you
            </p>
            <ul className="mt-2 list-disc space-y-1 pl-5">
              <li>Your device verifies your fingerprint, face or screen lock locally.</li>
              <li>Only the public key is sent to {restaurantName} — never a fingerprint or face image.</li>
              <li>Add one passkey per device, and remove a lost device here immediately.</li>
            </ul>
          </div>

          <label className="sd-field">
            <span className="sd-field-label">Device name</span>
            <input
              value={label}
              maxLength={60}
              onChange={(event) => setLabel(event.target.value)}
              className="sd-input"
              placeholder="My Android Phone, Office Laptop, MacBook Touch ID"
            />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">Current password</span>
            <input required type="password" autoComplete="current-password" value={password} onChange={(event) => setPassword(event.target.value)} className="sd-input" />
          </label>
          {secondFactorRequired && (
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
                className="sd-input w-40 text-center tracking-[0.3em]"
              />
            </label>
          )}
          <div className="flex flex-wrap gap-2">
            <button type="submit" disabled={busy} className="sd-btn sd-btn--primary sd-btn--sm">
              {busy ? <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> : <Fingerprint size={15} aria-hidden="true" />}
              {busy ? "Waiting for your device…" : "Register this device"}
            </button>
            <button type="button" onClick={reset} className="sd-btn sd-btn--ghost sd-btn--sm">Cancel</button>
          </div>
        </form>
      )}

      {mode === "revoke-all" && (
        <form onSubmit={revokeAll} className="mt-4 space-y-3" data-testid="passkey-revoke-all-form">
          <p className="text-sm text-[var(--color-text-secondary)]">
            This removes every passkey from your account. Passkey sign-in stops working until you add one again;
            your password and authenticator app keep working.
          </p>
          <label className="sd-field">
            <span className="sd-field-label">Current password</span>
            <input required type="password" autoComplete="current-password" value={password} onChange={(event) => setPassword(event.target.value)} className="sd-input" />
          </label>
          {secondFactorRequired && (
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
                className="sd-input w-40 text-center tracking-[0.3em]"
              />
            </label>
          )}
          <div className="flex flex-wrap gap-2">
            <button type="submit" disabled={busy} className="sd-btn sd-btn--primary sd-btn--sm">
              {busy ? "Removing…" : "Remove all passkeys"}
            </button>
            <button type="button" onClick={reset} className="sd-btn sd-btn--ghost sd-btn--sm">Cancel</button>
          </div>
        </form>
      )}

      {events.length > 0 && (
        <div className="mt-5">
          <h4 className="sd-eyebrow">Recent passkey activity</h4>
          <ul className="mt-2 space-y-1.5 text-sm" aria-label="Recent passkey activity">
            {events.slice(0, 6).map((event, index) => (
              <li key={`${event.event}-${event.occurred_at}-${index}`} className="flex flex-wrap justify-between gap-2 border-b border-[var(--color-border)] pb-1.5 last:border-0">
                <span className="text-[var(--color-text)]">{passkeySecurityEventLabel(event.event)}</span>
                <span className="text-xs text-[var(--color-text-secondary)]">{formatSecurityMoment(event.occurred_at)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  );
}

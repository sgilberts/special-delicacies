import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import { CheckCircle2, LoaderCircle, ShieldCheck, Smartphone } from "lucide-react";
import api from "@/lib/api";
import {
  errorMessage,
  isCompleteAuthenticatorCode,
  normalizeAuthenticatorCode,
  type TwoFactorChallenge,
} from "@/lib/twoFactor";

type Provisioning = {
  secret: string;
  otpauth_url: string;
  qr_svg: string;
};

type Props = {
  challenge: TwoFactorChallenge;
  onComplete: (data: Record<string, unknown>) => void;
  onCancel: () => void;
};

export default function TwoFactorEnrollmentPanel({ challenge, onComplete, onCancel }: Props) {
  const [provisioning, setProvisioning] = useState<Provisioning | null>(null);
  const [code, setCode] = useState("");
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
  const [savedCodes, setSavedCodes] = useState(false);
  const [completed, setCompleted] = useState<Record<string, unknown> | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const inputRef = useRef<HTMLInputElement>(null);

  const provision = useCallback(async () => {
    setBusy(true);
    setError("");
    try {
      const response = await api.post<{ data: Provisioning }>("/auth/2fa/enrollment/provision", {
        challenge_id: challenge.challenge_id,
        token: challenge.token,
      });
      setProvisioning(response.data.data);
      window.setTimeout(() => inputRef.current?.focus(), 50);
    } catch (cause) {
      setError(errorMessage(cause, "We could not start the authenticator setup. Sign in again and retry."));
    } finally {
      setBusy(false);
    }
  }, [challenge.challenge_id, challenge.token]);

  useEffect(() => {
    void provision();
  }, [provision]);

  const confirm = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setError("");
    try {
      const response = await api.post<{ data: { recovery_codes?: string[] } & Record<string, unknown> }>("/auth/2fa/enrollment/confirm", {
        challenge_id: challenge.challenge_id,
        token: challenge.token,
        code: normalizeAuthenticatorCode(code),
      });
      setRecoveryCodes(response.data.data?.recovery_codes ?? []);
      setCompleted(response.data.data ?? {});
    } catch (cause) {
      setError(errorMessage(cause, "That authenticator code is not valid. Check your app and try again."));
      setCode("");
      inputRef.current?.focus();
    } finally {
      setBusy(false);
    }
  };

  if (recoveryCodes.length > 0 && completed) {
    return (
      <div className="space-y-4">
        <div className="flex items-start gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_10%,transparent)] p-3">
          <CheckCircle2 size={18} className="mt-0.5 shrink-0 text-[var(--color-success)]" aria-hidden="true" />
          <p className="text-sm text-[var(--color-text)]">
            Two-factor authentication is now protecting your staff account. Store these recovery codes securely — they are shown only once.
          </p>
        </div>

        <ul className="grid grid-cols-2 gap-2 font-mono text-sm" aria-label="Recovery codes">
          {recoveryCodes.map((recoveryCode) => (
            <li key={recoveryCode} className="rounded-[var(--radius-sm)] border border-[var(--color-border)] bg-[var(--color-surface-muted)] px-3 py-2 tracking-[0.16em]">
              {recoveryCode}
            </li>
          ))}
        </ul>

        <label className="flex cursor-pointer items-start gap-2.5 text-sm text-[var(--color-text)]">
          <input type="checkbox" checked={savedCodes} onChange={(event) => setSavedCodes(event.target.checked)} className="mt-0.5 h-4 w-4 accent-[var(--color-accent)]" />
          I have saved these recovery codes somewhere safe.
        </label>

        <button type="button" disabled={!savedCodes} onClick={() => onComplete(completed)} className="sd-btn sd-btn--primary sd-btn--block">
          Continue to the staff console
        </button>
      </div>
    );
  }

  return (
    <form onSubmit={confirm} className="space-y-4">
      <div className="flex items-start gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-accent)_8%,transparent)] p-3">
        <ShieldCheck size={18} className="mt-0.5 shrink-0 text-[var(--color-accent)]" aria-hidden="true" />
        <p className="text-sm text-[var(--color-text-secondary)]">
          Two-factor authentication is required for every staff account, including administrators. Scan the QR code with Google Authenticator or Microsoft Authenticator, then enter the current code.
        </p>
      </div>

      {error && (
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">
          {error}
        </p>
      )}

      {!provisioning ? (
        <div className="grid place-items-center gap-3 py-8 text-center">
          <LoaderCircle size={22} className="animate-spin text-[var(--color-accent)]" aria-hidden="true" />
          <p className="text-sm text-[var(--color-text-secondary)]">{busy ? "Preparing your authenticator setup…" : "Setup could not be prepared."}</p>
          {!busy && (
            <button type="button" onClick={() => void provision()} className="sd-btn sd-btn--secondary sd-btn--sm">
              Try again
            </button>
          )}
        </div>
      ) : (
        <>
          <div className="flex flex-col items-center gap-3 sm:flex-row sm:items-start">
            <img
              src={provisioning.qr_svg}
              alt="QR code containing your two-factor setup key"
              className="h-44 w-44 shrink-0 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-white p-2"
            />
            <div className="space-y-2 text-sm">
              <p className="flex items-center gap-2 font-semibold text-[var(--color-text)]">
                <Smartphone size={15} aria-hidden="true" /> Can’t scan the code?
              </p>
              <p className="text-[var(--color-text-secondary)]">Enter this setup key in your authenticator app manually:</p>
              <code className="block break-all rounded-[var(--radius-sm)] border border-[var(--color-border)] bg-[var(--color-surface-muted)] px-3 py-2 font-mono text-xs tracking-[0.14em]">
                {provisioning.secret}
              </code>
            </div>
          </div>

          <label className="sd-field">
            <span className="sd-field-label">Six-digit code from your app</span>
            <input
              ref={inputRef}
              required
              value={code}
              onChange={(event) => setCode(normalizeAuthenticatorCode(event.target.value))}
              inputMode="numeric"
              autoComplete="one-time-code"
              maxLength={6}
              placeholder="000000"
              className="sd-input text-center text-xl font-semibold tracking-[0.5em] tabular-nums"
            />
          </label>

          <button type="submit" disabled={busy || !isCompleteAuthenticatorCode(code)} className="sd-btn sd-btn--primary sd-btn--block">
            {busy ? <LoaderCircle size={16} className="animate-spin" aria-hidden="true" /> : null}
            {busy ? "Verifying…" : "Verify and enable two-factor"}
          </button>
        </>
      )}

      <button type="button" onClick={onCancel} className="w-full text-sm text-[var(--color-text-secondary)]">
        Back to sign in
      </button>
    </form>
  );
}

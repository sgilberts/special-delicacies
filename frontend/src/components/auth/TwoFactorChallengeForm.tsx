import { useEffect, useRef, useState, type FormEvent } from "react";
import { KeyRound, LoaderCircle, ShieldCheck } from "lucide-react";
import {
  errorMessage,
  isCompleteAuthenticatorCode,
  normalizeAuthenticatorCode,
  twoFactorClient,
  type TwoFactorAccountType,
  type TwoFactorChallenge,
} from "@/lib/twoFactor";

type Props = {
  accountType: TwoFactorAccountType;
  challenge: TwoFactorChallenge;
  remember?: boolean;
  onVerified: (data: Record<string, unknown>) => void;
  onCancel: () => void;
};

export default function TwoFactorChallengeForm({ accountType, challenge, remember, onVerified, onCancel }: Props) {
  const [mode, setMode] = useState<"authenticator" | "recovery">("authenticator");
  const [code, setCode] = useState("");
  const [recoveryCode, setRecoveryCode] = useState("");
  const [trustDevice, setTrustDevice] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const inputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    inputRef.current?.focus();
  }, [mode]);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setError("");
    setBusy(true);
    try {
      const payload: Record<string, unknown> = {
        challenge_id: challenge.challenge_id,
        token: challenge.token,
        remember: Boolean(remember),
        trust_device: trustDevice,
      };
      if (mode === "authenticator") payload.code = normalizeAuthenticatorCode(code);
      else payload.recovery_code = recoveryCode.trim();

      const endpoint = accountType === "staff" ? "/auth/2fa/verify" : "/customers/login/two-factor";
      const response = await twoFactorClient(accountType).post<{ data: Record<string, unknown> }>(endpoint, payload);
      onVerified(response.data?.data ?? {});
    } catch (cause) {
      setError(errorMessage(cause, "That code is not valid. Check your authenticator app and try again."));
      if (mode === "authenticator") {
        setCode("");
        inputRef.current?.focus();
      }
    } finally {
      setBusy(false);
    }
  };

  const canSubmit = mode === "authenticator" ? isCompleteAuthenticatorCode(code) : recoveryCode.trim().length >= 6;

  return (
    <form onSubmit={submit} className="space-y-4">
      <div className="flex items-start gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-accent)_8%,transparent)] p-3">
        <ShieldCheck size={18} className="mt-0.5 shrink-0 text-[var(--color-accent)]" aria-hidden="true" />
        <p className="text-sm text-[var(--color-text-secondary)]">
          Your password was accepted. Enter the current six-digit code from your authenticator app to finish signing in.
        </p>
      </div>

      {error && (
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">
          {error}
        </p>
      )}

      {mode === "authenticator" ? (
        <label className="sd-field">
          <span className="sd-field-label">Authenticator code</span>
          <input
            ref={inputRef}
            required
            value={code}
            onChange={(event) => setCode(normalizeAuthenticatorCode(event.target.value))}
            inputMode="numeric"
            autoComplete="one-time-code"
            maxLength={6}
            placeholder="000000"
            aria-describedby="two-factor-code-hint"
            className="sd-input text-center text-xl font-semibold tracking-[0.5em] tabular-nums"
          />
          <span id="two-factor-code-hint" className="mt-1 block text-xs text-[var(--color-text-secondary)]">
            The code changes every 30 seconds. Paste works too.
          </span>
        </label>
      ) : (
        <label className="sd-field">
          <span className="sd-field-label">Recovery code</span>
          <input
            ref={inputRef}
            required
            value={recoveryCode}
            onChange={(event) => setRecoveryCode(event.target.value.toUpperCase())}
            autoComplete="one-time-code"
            placeholder="XXXX-XXXX"
            className="sd-input font-mono uppercase tracking-[0.2em]"
          />
          <span className="mt-1 block text-xs text-[var(--color-text-secondary)]">
            Each recovery code works once. Two-factor protection stays active.
          </span>
        </label>
      )}

      <label className="flex min-h-11 cursor-pointer items-center gap-2.5 text-sm text-[var(--color-text)]">
        <input
          type="checkbox"
          checked={trustDevice}
          onChange={(event) => setTrustDevice(event.target.checked)}
          className="h-4 w-4 accent-[var(--color-accent)]"
        />
        Trust this browser for 30 days
      </label>

      <button type="submit" disabled={busy || !canSubmit} className="sd-btn sd-btn--primary sd-btn--block">
        {busy ? <LoaderCircle size={16} className="animate-spin" aria-hidden="true" /> : <KeyRound size={16} aria-hidden="true" />}
        {busy ? "Verifying…" : "Verify and sign in"}
      </button>

      <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
        <button
          type="button"
          onClick={() => { setMode(mode === "authenticator" ? "recovery" : "authenticator"); setError(""); }}
          className="font-semibold text-[var(--color-accent)]"
        >
          {mode === "authenticator" ? "Use a recovery code instead" : "Use an authenticator code"}
        </button>
        <button type="button" onClick={onCancel} className="text-[var(--color-text-secondary)]">
          Back to sign in
        </button>
      </div>
    </form>
  );
}

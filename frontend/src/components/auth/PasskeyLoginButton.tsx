import { useState } from "react";
import { Fingerprint, LoaderCircle } from "lucide-react";
import { errorMessage } from "@/lib/twoFactor";
import {
  getPasskeyAssertion,
  passkeyClient,
  passkeyErrorMessage,
  passkeysSupported,
  type PasskeyAccountType,
  type PasskeyChallenge,
  type PasskeySessionPayload,
} from "@/lib/passkeys";

type Props = {
  accountType: PasskeyAccountType;
  identifier?: string;
  remember?: boolean;
  disabled?: boolean;
  onAuthenticated: (data: PasskeySessionPayload) => void;
  onSecondFactor: (challenge: PasskeyChallenge, data: PasskeySessionPayload) => void;
  onError: (message: string) => void;
};

/**
 * "Sign in with Passkey". The browser shows the native fingerprint, face or
 * screen-lock prompt; this component only relays the signed assertion to the
 * backend, which verifies it before any session exists.
 */
export default function PasskeyLoginButton({
  accountType,
  identifier,
  remember,
  disabled,
  onAuthenticated,
  onSecondFactor,
  onError,
}: Props) {
  const [busy, setBusy] = useState(false);
  const supported = passkeysSupported();

  const signIn = async () => {
    setBusy(true);
    onError("");

    try {
      const client = passkeyClient(accountType);
      const optionsResponse = await client.post<{ data: { challenge: PasskeyChallenge; options: Record<string, unknown> } }>(
        "/auth/passkeys/authentication/options",
        {
          account_type: accountType,
          identifier: identifier?.trim() ? identifier.trim() : null,
        },
      );

      const { challenge, options } = optionsResponse.data.data;
      const credential = await getPasskeyAssertion(options);

      const verifyResponse = await client.post<{ data: PasskeySessionPayload }>("/auth/passkeys/authentication/verify", {
        account_type: accountType,
        challenge_id: challenge.challenge_id,
        token: challenge.token,
        remember: Boolean(remember),
        credential,
      });

      const data = verifyResponse.data.data;

      if ((data.two_factor_required || data.two_factor_enrollment_required) && data.challenge) {
        onSecondFactor(data.challenge, data);
        return;
      }

      onAuthenticated(data);
    } catch (cause) {
      onError(errorMessage(cause, passkeyErrorMessage(cause, "Passkey sign-in did not complete. Use your password instead.")));
    } finally {
      setBusy(false);
    }
  };

  if (!supported) {
    return (
      <p className="mt-4 text-xs text-[var(--color-text-secondary)]" data-testid="passkey-unsupported">
        Passkey sign-in is not available in this browser or device. Sign in with your password
        {accountType === "staff" ? " and authenticator code" : ""} as usual.
      </p>
    );
  }

  return (
    <div className="mt-4" data-testid="passkey-login-section">
      <div className="mb-3 flex items-center gap-3" aria-hidden="true">
        <span className="h-px flex-1 bg-[var(--color-border)]" />
        <span className="text-[11px] font-semibold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">or</span>
        <span className="h-px flex-1 bg-[var(--color-border)]" />
      </div>
      <button
        type="button"
        onClick={() => void signIn()}
        disabled={busy || disabled}
        data-testid="passkey-login"
        className={
          accountType === "staff"
            ? "flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-4 py-3 text-sm font-bold text-[var(--color-text)] transition hover:border-[var(--color-accent)] disabled:opacity-50"
            : "sd-btn sd-btn--secondary sd-btn--block"
        }
      >
        {busy ? <LoaderCircle size={16} className="animate-spin" aria-hidden="true" /> : <Fingerprint size={16} aria-hidden="true" />}
        {busy ? "Waiting for your device…" : "Sign in with Passkey"}
      </button>
      <p className="mt-2 text-center text-[11px] text-[var(--color-text-secondary)]">
        Use the fingerprint, face or screen lock on this device. Your biometric data never leaves it.
      </p>
    </div>
  );
}

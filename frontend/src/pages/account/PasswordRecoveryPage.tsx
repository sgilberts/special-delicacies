import { useEffect, useRef, useState } from "react";
import { Link, Navigate, useNavigate, useSearchParams } from "react-router-dom";
import { ArrowLeft, CheckCircle2, KeyRound, MailCheck, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
import customerApi from "@/lib/customerApi";
import AuthShell from "@/components/auth/AuthShell";
import NewPasswordStep from "@/components/auth/recovery/NewPasswordStep";
import RequestPinStep from "@/components/auth/recovery/RequestPinStep";
import VerifyPinStep from "@/components/auth/recovery/VerifyPinStep";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import { useCountdown } from "@/hooks/useCountdown";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import {
  clearRecovery, deadlineFrom, loadPendingPin, loadResetTransaction, recoveryEndpoints, recoveryFailure, recoveryPaths,
  savePendingPin, saveResetTransaction,
  type PendingPin, type RecoveryAccount, type RecoveryChannel, type ResetTransaction,
} from "@/lib/passwordRecovery";

type Step = "request" | "verify" | "reset";
type Props = { accountType: RecoveryAccount; step: Step };

const STEP_NUMBER: Record<Step, number> = { request: 1, verify: 2, reset: 3 };
const STEP_ICON = { request: KeyRound, verify: MailCheck, reset: ShieldCheck };

/**
 * Forgotten password: request a PIN, verify it, choose a new password. Each
 * step has its own address, and progress survives a refresh of the same tab.
 */
export default function PasswordRecoveryPage({ accountType, step }: Props) {
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const { content } = useRestaurantContent();
  const restaurantName = useRestaurantName();
  const isStaff = accountType === "staff";
  const client = isStaff ? api : customerApi;
  const paths = recoveryPaths(accountType);
  const endpoints = recoveryEndpoints(accountType);

  const [pending, setPending] = useState<PendingPin | null>(() => loadPendingPin(sessionStorage, accountType));
  const [transaction, setTransaction] = useState<ResetTransaction | null>(() => {
    const challengeId = params.get("challenge");
    const token = params.get("token");
    // The emailed link carries its own single-use token.
    if (challengeId && token) return { challengeId, token, expiresAt: null };
    return loadResetTransaction(sessionStorage, accountType);
  });
  const [busy, setBusy] = useState<"" | "request" | "verify" | "resend" | "reset">("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [blockedUntil, setBlockedUntil] = useState(0);
  const [done, setDone] = useState(false);
  const requestWait = useCountdown(blockedUntil);
  const heading = useRef<HTMLHeadingElement>(null);

  // Take a link token out of the address bar and history straight away.
  useEffect(() => {
    if (step !== "reset" || !params.has("token") || !transaction) return;
    saveResetTransaction(sessionStorage, accountType, transaction);
    navigate(paths.reset, { replace: true });
  }, [step, params, transaction, accountType, navigate, paths.reset]);

  useEffect(() => {
    document.title = `${isStaff ? "Staff password" : "Password"} reset | ${restaurantName}`;
  }, [isStaff, restaurantName]);

  // The success view has no field to focus, so announce its heading.
  useEffect(() => {
    if (done) heading.current?.focus();
  }, [done]);

  async function sendPin(channel: RecoveryChannel, identifier: string, mode: "request" | "resend"): Promise<boolean> {
    setBusy(mode); setError(""); setNotice("");
    try {
      const response = await client.post<{ data: { expires_in: number; resend_in: number } }>(
        endpoints.request(channel),
        { [channel]: identifier },
      );
      const { expires_in, resend_in } = response.data.data;
      const next: PendingPin = { channel, identifier, expiresAt: deadlineFrom(expires_in), resendAt: deadlineFrom(resend_in) };
      savePendingPin(sessionStorage, accountType, next);
      setPending(next);
      if (mode === "request") navigate(paths.verify);
      else setNotice("A new PIN is on its way. Earlier PINs no longer work.");
      return true;
    } catch (cause) {
      const failure = recoveryFailure(cause, "We could not send a PIN. Check your connection and try again.");
      setError(failure.message);
      if (failure.resendIn !== null) {
        const until = deadlineFrom(failure.resendIn);
        if (mode === "request") setBlockedUntil(until);
        else if (pending) {
          const next = { ...pending, resendAt: until };
          savePendingPin(sessionStorage, accountType, next);
          setPending(next);
        }
      }
      return false;
    } finally { setBusy(""); }
  }

  async function verifyPin(pin: string): Promise<boolean> {
    if (!pending) return false;
    setBusy("verify"); setError(""); setNotice("");
    try {
      const response = await client.post<{ data: { challenge_id: string; token: string; expires_in: number } }>(
        endpoints.verify,
        { [pending.channel]: pending.identifier, code: pin },
      );
      const { challenge_id, token, expires_in } = response.data.data;
      const next: ResetTransaction = { challengeId: challenge_id, token, expiresAt: deadlineFrom(expires_in) };
      saveResetTransaction(sessionStorage, accountType, next);
      setTransaction(next);
      navigate(paths.reset, { replace: true });
      return true;
    } catch (cause) {
      setError(recoveryFailure(cause, "We could not check that PIN. Check your connection and try again.").message);
      return false;
    } finally { setBusy(""); }
  }

  async function resetPassword(password: string, confirmation: string) {
    if (!transaction) return;
    setBusy("reset"); setError("");
    try {
      await client.post(endpoints.reset, {
        challenge_id: transaction.challengeId,
        token: transaction.token,
        password,
        password_confirmation: confirmation,
      });
      clearRecovery(sessionStorage, accountType);
      setDone(true);
    } catch (cause) {
      const response = (cause as { response?: { status?: number; data?: { errors?: Record<string, string[]> } } })?.response;
      const errors = response?.data?.errors ?? {};
      // Anything but a password problem means the authorisation has lapsed.
      if (response?.status === 404 || errors.token || errors.challenge) {
        clearRecovery(sessionStorage, accountType);
        setTransaction(null);
      } else {
        setError(recoveryFailure(cause, "Your password could not be saved. Try again.").message);
      }
    } finally { setBusy(""); }
  }

  function startAgain() {
    clearRecovery(sessionStorage, accountType);
    setPending(null); setTransaction(null); setError(""); setNotice("");
    navigate(paths.request, { replace: true });
  }

  if (step === "verify" && !pending) return <Navigate to={transaction ? paths.reset : paths.request} replace />;

  const lapsed = step === "reset" && !transaction && !done;
  const Icon = done ? CheckCircle2 : STEP_ICON[step];
  const title = done ? "Password updated"
    : lapsed ? "This reset has expired"
      : step === "request" ? "Forgot your password?"
        : step === "verify" ? "Enter your PIN"
          : "Choose a new password";
  const intro = done ? `Sign in with your new password.${isStaff ? " You will still need your authenticator code." : " Other devices have been signed out."}`
    : lapsed ? "For your security, a reset can only be used once and for a short time. Request a new PIN to continue."
      : step === "request" ? `Enter the email address or phone number on your ${isStaff ? "staff" : "customer"} account. We will send a six-digit PIN.`
        : step === "verify" ? <>If <strong className="break-all text-[var(--color-text)]">{pending?.identifier}</strong> matches an account, a six-digit PIN has been sent to it.</>
          : "Your PIN was accepted. Pick a password you do not use anywhere else.";

  return (
    <AuthShell
      backTo={paths.login}
      backLabel="Back to sign in"
      brandName={restaurantName}
      brandLogo={content.restaurant_logo}
    >
      <MotionPage className="sd-container grid min-h-[calc(100vh-64px)] place-items-center py-8 sm:py-12">
        <section aria-labelledby="recovery-title" className="sd-card w-full max-w-md p-5 sm:p-8">
          <div className="flex items-center justify-between gap-3">
            <span className="grid h-11 w-11 place-items-center rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
              <Icon size={21} aria-hidden="true" />
            </span>
            {!done && !lapsed && (
              <span className="text-xs font-semibold text-[var(--color-text-secondary)]">
                {isStaff ? "Staff · " : ""}Step {STEP_NUMBER[step]} of 3
              </span>
            )}
          </div>
          <h1 id="recovery-title" ref={heading} tabIndex={-1} className="sd-headline-lg mt-4 outline-none">{title}</h1>
          <p className="sd-body mb-6 mt-2 text-[var(--color-text-secondary)]">{intro}</p>

          {done ? (
            <Link to={paths.login} className="sd-btn sd-btn--primary sd-btn--block no-underline">Go to sign in</Link>
          ) : lapsed ? (
            <button type="button" onClick={startAgain} className="sd-btn sd-btn--primary sd-btn--block">Request a new PIN</button>
          ) : step === "request" ? (
            <RequestPinStep
              busy={busy === "request"}
              error={error}
              waitSeconds={requestWait}
              onRequest={(channel, identifier) => void sendPin(channel, identifier, "request")}
            />
          ) : step === "verify" && pending ? (
            <VerifyPinStep
              pending={pending}
              busy={busy === "verify" || busy === "resend" ? busy : ""}
              error={error}
              notice={notice}
              onVerify={verifyPin}
              onResend={() => sendPin(pending.channel, pending.identifier, "resend")}
              onChangeIdentifier={startAgain}
            />
          ) : (
            <NewPasswordStep busy={busy === "reset"} error={error} onReset={(password, confirmation) => void resetPassword(password, confirmation)} />
          )}

          {!done && (
            <Link to={paths.login} className="mt-5 flex min-h-11 items-center justify-center gap-2 text-sm font-semibold text-[var(--color-accent)] no-underline hover:underline">
              <ArrowLeft size={16} aria-hidden="true" /> Back to sign in
            </Link>
          )}
        </section>
      </MotionPage>
    </AuthShell>
  );
}

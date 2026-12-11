import { useEffect, useState, type FormEvent } from "react";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import {
  AlertCircle,
  ArrowLeft,
  ArrowRight,
  BadgeCheck,
  Info,
  KeyRound,
  LifeBuoy,
  Mail,
  MailCheck,
  Shield,
  Smartphone,
} from "lucide-react";
import api from "@/lib/api";
import customerApi from "@/lib/customerApi";
import PasswordInput from "@/components/ui/PasswordInput";
import AuthShell from "@/components/auth/AuthShell";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";

type Props = { accountType: "customer" | "staff" };
type Channel = "email" | "phone";

export default function PasswordRecoveryPage({ accountType }: Props) {
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const { content } = useRestaurantContent();
  const isStaff = accountType === "staff";
  const client = isStaff ? api : customerApi;
  const [channel, setChannel] = useState<Channel>(params.get("method") === "phone" ? "phone" : "email");
  const [email, setEmail] = useState("");
  const [phone, setPhone] = useState("");
  const [challengeId, setChallengeId] = useState(params.get("challenge") ?? "");
  const [token, setToken] = useState(params.get("token") ?? "");
  const [code, setCode] = useState("");
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [cooldown, setCooldown] = useState(0);
  const [phoneRequestSent, setPhoneRequestSent] = useState(false);
  const [codeEntry, setCodeEntry] = useState(params.get("method") === "code");
  const isReset = Boolean(params.get("token") || challengeId || phoneRequestSent || codeEntry);

  useEffect(() => {
    if (cooldown <= 0) return;
    const timer = window.setInterval(() => setCooldown((seconds) => Math.max(0, seconds - 1)), 1000);
    return () => window.clearInterval(timer);
  }, [cooldown]);

  function errorMessage(err: unknown, fallback: string): string {
    const response = (err as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } }).response;
    if (response?.status === 429) return "Too many attempts. Please wait a minute before trying again.";
    const first = Object.values(response?.data?.errors ?? {})[0]?.[0];
    return first || response?.data?.message || fallback;
  }

  async function requestRecovery(event: FormEvent) {
    event.preventDefault();
    if (cooldown > 0) return;
    setBusy(true); setError(""); setMessage("");
    try {
      const url = channel === "email"
        ? (isStaff ? "/auth/password/forgot" : "/customers/password/forgot")
        : (isStaff ? "/auth/password/phone/forgot" : "/customers/password/phone/forgot");
      await client.post(url, channel === "email" ? { email } : { phone });
      if (channel === "phone") setPhoneRequestSent(true);
      setCooldown(60);
      setMessage(channel === "email"
        ? "If the account can use email recovery, a message with a reset link and a six-digit code will be sent. Check your inbox."
        : "If the account can use phone recovery and SMS delivery is configured, an SMS will be sent. Enter the reference and code from that message below.");
    } catch (err) {
      setError(errorMessage(err, "We could not process the request. Please wait a moment and try again."));
    } finally { setBusy(false); }
  }

  async function resendPhoneCode() {
    if (cooldown > 0 || !phone.trim()) return;
    setBusy(true); setError(""); setMessage("");
    try {
      const url = isStaff ? "/auth/password/phone/forgot" : "/customers/password/phone/forgot";
      await client.post(url, { phone });
      setCooldown(60);
      setMessage("A new recovery message has been requested. Use the newest reference and code.");
    } catch (err) {
      setError(errorMessage(err, "We could not resend the recovery message yet."));
    } finally { setBusy(false); }
  }

  async function resetPassword(event: FormEvent) {
    event.preventDefault(); setBusy(true); setError(""); setMessage("");
    try {
      const url = channel === "phone"
        ? (isStaff ? "/auth/password/phone/reset" : "/customers/password/phone/reset")
        : token
          ? (isStaff ? "/auth/password/reset" : "/customers/password/reset")
          : (isStaff ? "/auth/password/email-code/reset" : "/customers/password/email-code/reset");
      await client.post(url, {
        challenge_id: challengeId,
        ...(channel === "phone" ? { code } : token ? { token } : { code }),
        password,
        password_confirmation: confirmation,
      });
      setMessage("Password reset successfully. Sign in with your new password.");
      setPassword(""); setConfirmation(""); setToken(""); setCode("");
    } catch (err) {
      setError(errorMessage(err, "The reset details may be invalid or expired. Request a new reset and try again."));
    } finally { setBusy(false); }
  }

  function startOver() {
    setPhoneRequestSent(false);
    setCodeEntry(false);
    setChallengeId("");
    setToken("");
    setCode("");
    setPassword("");
    setConfirmation("");
    setMessage("");
    setError("");
    setCooldown(0);
    navigate(isStaff ? "/admin/password/forgot" : "/account/password/forgot", { replace: true });
  }

  const loginPath = isStaff ? "/admin/login" : "/account/login";
  const brandName = content.restaurant_name || "Special Delicacies";

  return (
    <AuthShell
      backTo={loginPath}
      backLabel="Back to sign in"
      brandName={brandName}
      brandLogo={content.restaurant_logo}
    >
      <MotionPage className="relative flex min-h-[calc(100vh-64px)] flex-col items-center px-4 py-8 sm:py-12">
        {/* Ambient culinary glows */}
        <span className="auth-glow -left-12 -top-12 h-48 w-48 bg-[var(--color-highlight)] opacity-25" aria-hidden="true" />
        <span className="auth-glow -right-10 top-40 h-44 w-44 bg-[var(--color-primary)] opacity-10" aria-hidden="true" />

        <div className="relative z-10 w-full max-w-md">
          <div className="mb-5 flex flex-col gap-1.5">
            <div className="inline-flex items-center gap-2">
              <span className="h-2 w-2 rounded-full bg-[var(--color-primary)]" aria-hidden="true" />
              <p className="auth-eyebrow text-[var(--color-primary)]">
                Security recovery • {brandName}
              </p>
            </div>
            <h1 className="text-[26px] font-extrabold leading-[34px] tracking-[-0.015em] text-[var(--color-text)] sm:text-[30px] sm:leading-[38px]">
              {isReset ? "Choose a new password" : "Reset your password"}
            </h1>
            <p className="text-sm leading-relaxed text-[var(--color-text-secondary)]">
              {isReset
                ? "Enter the details from your recovery message, then choose a new password for your account."
                : "Enter your registered email address or Ghanaian phone number and we’ll send you an instant reset link and OTP code."}
            </p>
          </div>

          {message && (
            <div role="status" className="auth-status auth-status--success mb-4">
              <MailCheck size={18} aria-hidden="true" className="mt-0.5 shrink-0" />
              <span>{message}</span>
            </div>
          )}
          {error && (
            <div role="alert" className="auth-status auth-status--error mb-4">
              <AlertCircle size={18} aria-hidden="true" className="mt-0.5 shrink-0" />
              <span>{error}</span>
            </div>
          )}

          {!isReset && (
            <div className="auth-card p-5 sm:p-6">
              <div className="auth-segmented" role="group" aria-label="Choose recovery method">
                <button
                  type="button"
                  onClick={() => setChannel("email")}
                  aria-pressed={channel === "email"}
                  className="auth-segmented__option"
                >
                  <Mail size={16} aria-hidden="true" />
                  Email link
                </button>
                <button
                  type="button"
                  onClick={() => setChannel("phone")}
                  aria-pressed={channel === "phone"}
                  className="auth-segmented__option"
                >
                  <Smartphone size={16} aria-hidden="true" />
                  Phone code
                </button>
              </div>

              <form onSubmit={requestRecovery} className="mt-5 space-y-4">
                {channel === "email" ? (
                  <label className="block">
                    <span className="mb-1.5 flex items-center justify-between gap-2 text-sm font-semibold text-[var(--color-text)]">
                      Email address
                      <span className="flex items-center gap-1 text-[11px] font-semibold text-[var(--color-primary)]">
                        <Shield size={13} aria-hidden="true" />
                        Secure delivery
                      </span>
                    </span>
                    <span className="relative flex items-center">
                      <Mail size={20} aria-hidden="true" className="pointer-events-none absolute left-3.5 text-[var(--color-text-secondary)]" />
                      <input
                        required
                        type="email"
                        autoComplete="email"
                        value={email}
                        onChange={event => setEmail(event.target.value)}
                        placeholder="kofi@example.com"
                        className="pub-input pl-11"
                      />
                    </span>
                  </label>
                ) : (
                  <label className="block">
                    <span className="mb-1.5 flex items-center justify-between gap-2 text-sm font-semibold text-[var(--color-text)]">
                      Ghana telephone number
                      <span className="flex items-center gap-1 text-[11px] font-semibold text-[var(--color-primary)]">
                        <Shield size={13} aria-hidden="true" />
                        Ghanaian dialing OK
                      </span>
                    </span>
                    <span className="relative flex items-center">
                      <Smartphone size={20} aria-hidden="true" className="pointer-events-none absolute left-3.5 text-[var(--color-text-secondary)]" />
                      <input
                        required
                        type="tel"
                        autoComplete="tel"
                        value={phone}
                        onChange={event => setPhone(event.target.value)}
                        placeholder="024 XXX XXXX"
                        className="pub-input pl-11"
                      />
                    </span>
                    <span className="auth-helper mt-2">
                      <Info size={15} aria-hidden="true" className="mt-0.5 shrink-0 text-[var(--color-primary)]" />
                      <span>Supports MTN, Telecel and AT Ghana networks.</span>
                    </span>
                  </label>
                )}

                <button disabled={busy || cooldown > 0} className="auth-gradient-btn">
                  {busy ? "Sending…" : cooldown > 0 ? `Resend available in ${cooldown}s` : "Send recovery instructions"}
                  {!busy && <ArrowRight size={18} aria-hidden="true" />}
                </button>
              </form>

              <button
                type="button"
                onClick={() => {
                  setCodeEntry(true);
                  navigate(`${isStaff ? "/admin/password/reset" : "/account/password/reset"}?method=code`, { replace: true });
                }}
                className="mt-3 flex w-full min-h-11 items-center justify-center gap-2 rounded-full border border-[var(--color-border)] text-sm font-semibold text-[var(--color-text)] transition-colors hover:bg-[var(--color-surface-secondary)]"
              >
                <KeyRound size={18} aria-hidden="true" />
                I already have a recovery code
              </button>

              <Link
                to={loginPath}
                className="mt-2 flex min-h-11 items-center justify-center gap-2 rounded-full text-sm font-semibold text-[var(--color-primary)] transition-colors hover:bg-[var(--color-surface-secondary)]"
              >
                <ArrowLeft size={18} aria-hidden="true" />
                Back to sign in
              </Link>
            </div>
          )}

          {isReset && (
            <div className="auth-card p-5 sm:p-6">
              <form onSubmit={resetPassword} className="space-y-4">
                {channel === "phone" ? (
                  <>
                    <label className="block">
                      <span className="mb-1.5 block text-sm font-semibold text-[var(--color-text)]">Request reference</span>
                      <span className="relative flex items-center">
                        <KeyRound size={20} aria-hidden="true" className="pointer-events-none absolute left-3.5 text-[var(--color-text-secondary)]" />
                        <input
                          required
                          value={challengeId}
                          onChange={event => setChallengeId(event.target.value)}
                          className="pub-input pl-11"
                        />
                      </span>
                    </label>
                    <label className="block">
                      <span className="mb-1.5 block text-sm font-semibold text-[var(--color-text)]">Six-digit code</span>
                      <span className="relative flex items-center">
                        <Smartphone size={20} aria-hidden="true" className="pointer-events-none absolute left-3.5 text-[var(--color-text-secondary)]" />
                        <input
                          required
                          inputMode="numeric"
                          pattern="[0-9]{6}"
                          maxLength={6}
                          value={code}
                          onChange={event => setCode(event.target.value)}
                          className="pub-input pl-11 tracking-[0.2em]"
                        />
                      </span>
                    </label>
                  </>
                ) : token ? (
                  <>
                    <label className="block">
                      <span className="mb-1.5 block text-sm font-semibold text-[var(--color-text)]">Reset token</span>
                      <PasswordInput
                        required
                        aria-label="Reset token"
                        autoComplete="off"
                        value={token}
                        onChange={event => setToken(event.target.value)}
                        className="pub-input"
                      />
                    </label>
                    <input type="hidden" value={challengeId} readOnly />
                  </>
                ) : (
                  <>
                    <label className="block">
                      <span className="mb-1.5 block text-sm font-semibold text-[var(--color-text)]">Request reference</span>
                      <span className="relative flex items-center">
                        <KeyRound size={20} aria-hidden="true" className="pointer-events-none absolute left-3.5 text-[var(--color-text-secondary)]" />
                        <input
                          required
                          value={challengeId}
                          onChange={event => setChallengeId(event.target.value)}
                          placeholder="Reference from your recovery email"
                          className="pub-input pl-11"
                        />
                      </span>
                    </label>
                    <label className="block">
                      <span className="mb-1.5 block text-sm font-semibold text-[var(--color-text)]">Six-digit code</span>
                      <span className="relative flex items-center">
                        <Mail size={20} aria-hidden="true" className="pointer-events-none absolute left-3.5 text-[var(--color-text-secondary)]" />
                        <input
                          required
                          inputMode="numeric"
                          pattern="[0-9]{6}"
                          maxLength={6}
                          value={code}
                          onChange={event => setCode(event.target.value)}
                          className="pub-input pl-11 tracking-[0.2em]"
                        />
                      </span>
                    </label>
                  </>
                )}

                <label className="block">
                  <span className="mb-1.5 flex items-center justify-between gap-2 text-sm font-semibold text-[var(--color-text)]">
                    New password
                    <span className="flex items-center gap-1 text-[11px] font-semibold text-[var(--color-primary)]">
                      <BadgeCheck size={13} aria-hidden="true" />
                      At least 10 characters
                    </span>
                  </span>
                  <PasswordInput
                    required
                    minLength={10}
                    autoComplete="new-password"
                    value={password}
                    onChange={event => setPassword(event.target.value)}
                    className="pub-input"
                  />
                </label>

                <label className="block">
                  <span className="mb-1.5 block text-sm font-semibold text-[var(--color-text)]">Confirm new password</span>
                  <PasswordInput
                    required
                    minLength={10}
                    autoComplete="new-password"
                    value={confirmation}
                    onChange={event => setConfirmation(event.target.value)}
                    className="pub-input"
                  />
                </label>

                <button disabled={busy} className="auth-gradient-btn">
                  {busy ? "Updating…" : "Reset password"}
                  {!busy && <ArrowRight size={18} aria-hidden="true" />}
                </button>
              </form>

              <div className="mt-3 flex flex-wrap items-center justify-between gap-2 text-sm">
                {channel === "phone" ? (
                  <button
                    type="button"
                    onClick={() => void resendPhoneCode()}
                    disabled={busy || cooldown > 0 || !phone.trim()}
                    className="font-semibold text-[var(--color-primary)] disabled:opacity-50"
                  >
                    {cooldown > 0 ? `Resend code in ${cooldown}s` : "Resend code"}
                  </button>
                ) : (
                  <button type="button" onClick={startOver} className="font-semibold text-[var(--color-primary)]">
                    Request a new link
                  </button>
                )}
                <button type="button" onClick={startOver} className="font-semibold text-[var(--color-text-secondary)]">
                  Start over
                </button>
              </div>
            </div>
          )}

          {/* Concierge reassurance */}
          <div className="auth-helper mt-4 items-center p-4">
            <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--color-surface)] text-[var(--color-primary)] shadow-[var(--shadow-sm)]">
              <LifeBuoy size={20} aria-hidden="true" />
            </span>
            <span>
              <span className="block text-sm font-bold text-[var(--color-text)]">Need help signing in?</span>
              <span className="block text-xs text-[var(--color-text-secondary)]">
                Contact your restaurant administrator for account or access help.
              </span>
            </span>
          </div>

          <p className="mt-5 text-center text-sm">
            <Link className="font-semibold text-[var(--color-primary)] hover:underline" to={loginPath}>
              Return to sign in
            </Link>
          </p>
        </div>
      </MotionPage>
    </AuthShell>
  );
}

import { useState, type FormEvent } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { motion, useReducedMotion } from "framer-motion";
import { LogIn, ShieldCheck, Utensils } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { customerAccount } from "@/lib/customerAccountCache";
import type { CustomerProfileRecord } from "@/lib/customerProfile";
import AuthShell from "@/components/auth/AuthShell";
import TwoFactorChallengeForm from "@/components/auth/TwoFactorChallengeForm";
import PasskeyLoginButton from "@/components/auth/PasskeyLoginButton";
import PasswordInput from "@/components/ui/PasswordInput";
import type { TwoFactorChallenge } from "@/lib/twoFactor";
import { MotionPage, SD_SPRING } from "@/components/ui/MotionPrimitives";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { assetUrl } from "@/lib/assetUrl";

export default function CustomerLoginPage() {
  const { content } = useRestaurantContent();
  const restaurantName = useRestaurantName();
  const brandLogo = assetUrl(content.restaurant_logo);
  const reduce = useReducedMotion();
  const navigate = useNavigate();
  const location = useLocation();
  const from = (location.state as { from?: { pathname?: string } } | null)?.from?.pathname || "/account";

  const [identifier, setIdentifier] = useState("");
  const [password, setPassword] = useState("");
  const [remember, setRemember] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [challenge, setChallenge] = useState<TwoFactorChallenge | null>(null);

  const completeSignIn = (token: string | null, customer: unknown) => {
    const store = remember ? localStorage : sessionStorage;
    if (token) {
      store.setItem("special_delicacies_customer_token", token);
    }
    // A remembered sign-in arrives as an HttpOnly cookie instead of a bearer
    // token, so the account record is what marks the session for the route guard.
    store.setItem("special_delicacies_customer", JSON.stringify(customer));
    // Seed the account from the login response and start the progressive
    // account load. Navigation does not wait for the non-critical datasets.
    customerAccount.seedLogin(customer as CustomerProfileRecord);
    void customerAccount.bootstrap();
    navigate(from, { replace: true });
  };

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      const trimmed = identifier.trim();
      const credential = trimmed.includes("@") ? { email: trimmed } : { phone: trimmed };
      const res = await customerApi.post<{
        data: {
          token?: string | null;
          customer?: unknown;
          two_factor_required?: boolean;
          challenge?: TwoFactorChallenge;
        };
      }>("/customers/login", {
        ...credential,
        password,
      });
      const data = res.data.data;
      if (data?.two_factor_required && data.challenge) {
        setChallenge(data.challenge);
        return;
      }
      if (data?.customer) {
        completeSignIn(data.token ?? null, data.customer);
      } else {
        setError("Unexpected login response.");
      }
    } catch (err) {
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(msg || "Sign in failed. Check your email/phone and password.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <AuthShell
      backTo="/"
      backLabel="Back to home"
      brandName={restaurantName}
      brandLogo={content.restaurant_logo}
    >
      <MotionPage className="sd-container grid min-h-[calc(100vh-64px)] place-items-center py-10 sm:py-14">
        <div className="auth-card w-full max-w-4xl overflow-hidden rounded-[var(--radius-lg)] border border-[var(--color-border)] bg-[var(--color-surface)] shadow-[var(--shadow-md)] lg:grid lg:grid-cols-[1.05fr_1fr]">
          <aside className="hidden flex-col justify-between gap-8 bg-[var(--color-primary)] p-10 text-[var(--color-on-primary)] lg:flex">
            <span className="flex items-center gap-2.5">
              {brandLogo ? (
                <img
                  src={brandLogo}
                  alt=""
                  className="h-9 w-9 shrink-0 rounded-xl border border-white/25 bg-white/95 object-contain p-1"
                />
              ) : (
                <span className="grid h-9 w-9 place-items-center rounded-xl bg-[color-mix(in_srgb,var(--color-on-primary)_16%,transparent)]">
                  <Utensils size={16} aria-hidden="true" />
                </span>
              )}
              <span className="sd-eyebrow text-[var(--color-on-primary)] opacity-80">{restaurantName}</span>
            </span>
            <div>
              <h2 className="sd-headline-lg">Your table, your orders, your history — all in one place.</h2>
              <p className="sd-body mt-3 text-[color-mix(in_srgb,var(--color-on-primary)_78%,transparent)]">
                Sign in to track deliveries, review receipts, manage reservations and keep your organisation meals moving.
              </p>
            </div>
            <p className="flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.14em] text-[color-mix(in_srgb,var(--color-on-primary)_70%,transparent)]">
              <ShieldCheck size={15} aria-hidden="true" /> Secure customer access
            </p>
          </aside>

          <section className="p-6 sm:p-9">
            {challenge ? (
              <>
                <span className="sd-eyebrow">Two-step verification</span>
                <h1 className="sd-headline-lg mt-2">One more step</h1>
                <p className="sd-body mt-2 text-[var(--color-text-secondary)]">
                  Your account is protected with an authenticator app. Enter the current code to continue.
                </p>
                <div className="mt-6">
                  <TwoFactorChallengeForm
                    accountType="customer"
                    challenge={challenge}
                    remember={remember}
                    onVerified={(data) => completeSignIn((data.token as string | null) ?? null, data.customer)}
                    onCancel={() => { setChallenge(null); setError(""); }}
                  />
                </div>
              </>
            ) : (
              <>
            <span className="sd-eyebrow">Customer sign in</span>
            <h1 className="sd-headline-lg mt-2">Welcome back</h1>
            <p className="sd-body mt-2 text-[var(--color-text-secondary)]">Use your email address or telephone number to continue.</p>

            {error && (
              <p role="alert" className="mt-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">
                {error}
              </p>
            )}

            <form onSubmit={submit} className="mt-6 space-y-4">
              <label className="sd-field">
                <span className="sd-field-label">Email or telephone number</span>
                <input required autoComplete="username" value={identifier} onChange={e => setIdentifier(e.target.value)} className="sd-input" />
              </label>
              <label className="sd-field">
                <span className="sd-field-label">Password</span>
                <PasswordInput required autoComplete="current-password" value={password} onChange={e => setPassword(e.target.value)} className="sd-input" />
              </label>
              <label className="flex min-h-11 cursor-pointer items-center gap-2.5 text-sm text-[var(--color-text)]">
                <input type="checkbox" checked={remember} onChange={e => setRemember(e.target.checked)} className="h-4 w-4 accent-[var(--color-accent)]" />
                Remember me on this device
              </label>
              <motion.button
                disabled={busy}
                whileHover={reduce || busy ? undefined : { y: -1 }}
                whileTap={reduce || busy ? undefined : { scale: 0.98 }}
                transition={SD_SPRING}
                className="sd-btn sd-btn--primary sd-btn--block"
              >
                <LogIn size={16} aria-hidden="true" />
                {busy ? "Signing in…" : "Sign in"}
              </motion.button>
            </form>

            <PasskeyLoginButton
              accountType="customer"
              identifier={identifier}
              remember={remember}
              disabled={busy}
              onAuthenticated={(data) => completeSignIn(data.token ?? null, data.customer)}
              onSecondFactor={(nextChallenge) => { setChallenge(nextChallenge); setError(""); }}
              onError={setError}
            />

            <div className="mt-5 flex flex-wrap items-center justify-between gap-3 text-sm">
              <Link className="font-semibold text-[var(--color-accent)] no-underline" to="/account/password/forgot">Forgot password?</Link>
              <span className="text-[var(--color-text-secondary)]">
                New here? <Link className="font-semibold text-[var(--color-accent)] no-underline" to="/account/register">Create an account</Link>
              </span>
            </div>
            <p className="mt-4 text-center text-xs text-[var(--color-text-secondary)]">
              Connection problem? <Link className="font-semibold text-[var(--color-accent)] no-underline" to="/deployment-settings">Open deployment settings</Link>
            </p>
              </>
            )}
          </section>
        </div>
      </MotionPage>
    </AuthShell>
  );
}

import { useState, type FormEvent } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { motion, useReducedMotion } from "framer-motion";
import { ArrowLeft, LoaderCircle, Lock, ShieldCheck, UtensilsCrossed } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { assetUrl } from "@/lib/assetUrl";
import type { ApiResponse, AuthUser } from "@/types/api";
import type { TwoFactorChallenge } from "@/lib/twoFactor";
import AuthShell from "@/components/auth/AuthShell";
import PasswordInput from "@/components/ui/PasswordInput";
import PasskeyLoginButton from "@/components/auth/PasskeyLoginButton";
import { MotionPage, SD_SPRING } from "@/components/ui/MotionPrimitives";

export default function AdminLoginPage() {
  const { login } = useAuth();
  const { content } = useRestaurantContent();
  const restaurantName = useRestaurantName();
  const brandLogo = assetUrl(content.restaurant_logo);
  const reduce = useReducedMotion();
  const navigate = useNavigate();
  const location = useLocation();
  const from = (location.state as { from?: { pathname?: string } } | null)?.from?.pathname || "/admin";

  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      const res = await api.post<ApiResponse<{
        token?: string | null;
        user?: AuthUser;
        two_factor_required?: boolean;
        two_factor_enrollment_required?: boolean;
        challenge?: TwoFactorChallenge;
      }>>("/auth/login", { email, password });
      const data = res.data?.data;
      if (data?.two_factor_required || data?.two_factor_enrollment_required) {
        navigate("/admin/2fa", {
          state: {
            mode: data.two_factor_enrollment_required ? "enrollment" : "challenge",
            challenge: data.challenge,
          },
        });
      } else if (data?.user) {
        login(data.token ?? null, data.user);
        navigate(from, { replace: true });
      } else {
        setError("Unexpected login response.");
      }
    } catch (err) {
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(msg || "Sign in failed. Verify your staff credentials.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <AuthShell
      backTo="/"
      backLabel="Public site"
      brandName={restaurantName}
      brandLogo={content.restaurant_logo}
    >
      <MotionPage className="relative flex min-h-[calc(100vh-64px)] items-center justify-center px-4 py-10 text-[var(--color-text)]">
        <div className="auth-card w-full max-w-4xl overflow-hidden rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-[var(--shadow-lg)] grid lg:grid-cols-12">
        {/* Left Branded Hospitality Panel */}
        <div className="relative hidden lg:col-span-5 lg:flex lg:flex-col lg:justify-between overflow-hidden bg-[#14110F] p-8 text-[#FAF7F2]">
          <img
            src="/images/hero-dining.jpg"
            alt={`${restaurantName} dining hall`}
            className="absolute inset-0 h-full w-full object-cover opacity-35"
          />
          <div className="absolute inset-0 bg-gradient-to-t from-[#14110F] via-[#14110F]/80 to-[#14110F]/55" />
          <div className="relative z-10 flex items-center gap-3">
            {brandLogo ? (
              <img
                src={brandLogo}
                alt=""
                className="h-10 w-10 shrink-0 rounded-xl border border-white/20 bg-white/95 object-contain p-1 shadow-md"
              />
            ) : (
              <span className="grid h-10 w-10 place-items-center rounded-xl bg-[var(--color-accent)] text-white shadow-md">
                <UtensilsCrossed className="h-5 w-5" />
              </span>
            )}
            <div>
              <p className="font-display text-sm font-extrabold tracking-tight text-white">{restaurantName}</p>
              <p className="text-[11px] font-semibold uppercase tracking-[0.2em] text-[var(--color-highlight)]">Operations Suite</p>
            </div>
          </div>

          <div className="relative z-10 space-y-4">
            <div className="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/10 px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-[var(--color-highlight)]">
              <ShieldCheck className="h-3.5 w-3.5" /> Staff Command Console
            </div>
            <h2 className="font-display text-2xl font-extrabold leading-tight text-white">
              Kitchen, floor, dispatch & finance in one rhythm.
            </h2>
            <p className="text-xs leading-relaxed text-[#CFC8BE]">
              Real-time ticket orchestration across dining tables, live kitchen pass, rider drops, inventory, and institutional catering.
            </p>
          </div>
        </div>

        {/* Right Sign In Form */}
        <div className="lg:col-span-7 p-6 sm:p-9">
          <div className="flex items-center gap-3">
            <div className="grid h-11 w-11 shrink-0 place-items-center rounded-2xl bg-[var(--accent-bg)] text-[var(--color-accent)] border border-[var(--accent-border)]">
              <Lock className="h-5 w-5" />
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">
                {restaurantName}
              </p>
              <h1 className="font-display text-2xl font-extrabold tracking-tight">Staff & Operations Portal</h1>
            </div>
          </div>

          {error && (
            <p
              role="alert"
              className="mt-5 rounded-2xl border border-rose-500/30 bg-rose-500/10 px-4 py-3 text-sm font-medium text-rose-700 dark:text-rose-300"
            >
              {error}
            </p>
          )}

          <form onSubmit={submit} className="mt-6 space-y-4">
            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Staff Email
              </label>
              <input
                required
                type="email"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="super-admin@special-delicacies.local"
                className="pub-input"
              />
            </div>

            <div>
              <div className="mb-1.5 flex items-center justify-between">
                <label className="block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Password
                </label>
                <Link
                  to="/admin/password/forgot"
                  className="text-xs font-semibold text-[var(--color-accent)] no-underline hover:underline"
                >
                  Reset password
                </Link>
              </div>
              <PasswordInput
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="Enter staff password"
                className="pub-input"
              />
            </div>

            <motion.button
              type="submit"
              disabled={busy}
              whileHover={reduce || busy ? undefined : { y: -1 }}
              whileTap={reduce || busy ? undefined : { scale: 0.98 }}
              transition={SD_SPRING}
              className="btn-accent flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl py-3 text-sm font-bold disabled:opacity-50"
            >
              {busy && <LoaderCircle className="h-4 w-4 animate-spin" />}
              {busy ? "Signing in..." : "Sign In to Console"}
            </motion.button>
          </form>

          <PasskeyLoginButton
            accountType="staff"
            identifier={email}
            disabled={busy}
            onAuthenticated={(data) => {
              if (!data.user) {
                setError("Unexpected login response.");
                return;
              }
              login(data.token ?? null, data.user as AuthUser);
              navigate(from, { replace: true });
            }}
            onSecondFactor={(challenge, data) => {
              navigate("/admin/2fa", {
                state: {
                  mode: data.two_factor_enrollment_required ? "enrollment" : "challenge",
                  challenge,
                },
              });
            }}
            onError={setError}
          />

          <div className="mt-5 flex items-center justify-between">
            <Link
              to="/"
              className="inline-flex items-center gap-1.5 text-xs font-semibold text-[var(--color-text-secondary)] no-underline hover:text-[var(--color-accent)]"
            >
              <ArrowLeft className="h-3.5 w-3.5" /> Return to public restaurant site
            </Link>
            <span className="text-[11px] text-[var(--color-text-secondary)]">Role-gated console</span>
          </div>
          <p className="mt-4 text-center text-xs text-[var(--color-text-secondary)]">
            Connection problem? <Link to="/deployment-settings" className="font-semibold text-[var(--color-accent)] no-underline">Open deployment settings</Link>
          </p>
        </div>
      </div>
      </MotionPage>
    </AuthShell>
  );
}

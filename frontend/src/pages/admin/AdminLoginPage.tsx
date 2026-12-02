import { useState, type FormEvent } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { ArrowLeft, KeyRound, LoaderCircle, Lock, ShieldCheck, UtensilsCrossed } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import type { ApiResponse, AuthUser } from "@/types/api";
import PasswordInput from "@/components/ui/PasswordInput";

const DEMO_ACCOUNTS = [
  { label: "Super Admin", role: "Full Ops", email: "super-admin@special-delicacies.local" },
  { label: "Waiter", role: "Floor", email: "waiter@special-delicacies.local" },
  { label: "Kitchen", role: "KDS Pass", email: "kitchen@special-delicacies.local" },
  { label: "Driver", role: "Dispatch", email: "delivery@special-delicacies.local" },
];

export default function AdminLoginPage() {
  const { login } = useAuth();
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
      const res = await api.post<ApiResponse<{ token: string; user: AuthUser }>>("/auth/login", {
        email,
        password,
      });
      if (res.data?.data?.user) {
        login(res.data.data.token, res.data.data.user);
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
    <div className="relative flex min-h-screen items-center justify-center bg-[var(--color-background)] px-4 py-10 text-[var(--color-text)]">
      <div className="w-full max-w-4xl overflow-hidden rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-[var(--shadow-lg)] grid lg:grid-cols-12">
        {/* Left Branded Hospitality Panel */}
        <div className="relative hidden lg:col-span-5 lg:flex lg:flex-col lg:justify-between overflow-hidden bg-[#14110F] p-8 text-[#FAF7F2]">
          <img
            src="/images/hero-dining.jpg"
            alt="Special Delicacies dining hall"
            className="absolute inset-0 h-full w-full object-cover opacity-35"
          />
          <div className="absolute inset-0 bg-gradient-to-t from-[#14110F] via-[#14110F]/80 to-[#14110F]/55" />
          <div className="relative z-10 flex items-center gap-3">
            <span className="grid h-10 w-10 place-items-center rounded-xl bg-[var(--color-accent)] text-white shadow-md">
              <UtensilsCrossed className="h-5 w-5" />
            </span>
            <div>
              <p className="font-display text-sm font-extrabold tracking-tight text-white">Special Delicacies</p>
              <p className="text-[11px] font-semibold uppercase tracking-[0.2em] text-[#D8AA65]">Operations Suite</p>
            </div>
          </div>

          <div className="relative z-10 space-y-4">
            <div className="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/10 px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-[#D8AA65]">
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
                Special Delicacies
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

            <button
              type="submit"
              disabled={busy}
              className="btn-accent flex min-h-[46px] w-full items-center justify-center gap-2 rounded-xl py-3 text-sm font-bold disabled:opacity-50"
            >
              {busy && <LoaderCircle className="h-4 w-4 animate-spin" />}
              {busy ? "Signing in..." : "Sign In to Console"}
            </button>
          </form>

          <div className="mt-6 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-4">
            <p className="mb-2.5 flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              <KeyRound className="h-3.5 w-3.5 text-[var(--color-accent)]" /> Quick Fill Demo Role (password: password)
            </p>
            <div className="grid grid-cols-2 gap-2">
              {DEMO_ACCOUNTS.map((acc) => {
                const selected = email === acc.email;
                return (
                  <button
                    key={acc.email}
                    type="button"
                    onClick={() => {
                      setEmail(acc.email);
                      setPassword("password");
                    }}
                    className={`flex items-center justify-between rounded-xl border px-3 py-2 text-left transition-all ${
                      selected
                        ? "border-[var(--color-accent)] bg-[var(--accent-bg)] text-[var(--color-accent)]"
                        : "border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text)] hover:border-[var(--color-accent)]"
                    }`}
                  >
                    <span className="text-xs font-bold">{acc.label}</span>
                    <span className="text-[10px] font-semibold uppercase tracking-wider opacity-75">{acc.role}</span>
                  </button>
                );
              })}
            </div>
          </div>

          <div className="mt-5 flex items-center justify-between">
            <Link
              to="/"
              className="inline-flex items-center gap-1.5 text-xs font-semibold text-[var(--color-text-secondary)] no-underline hover:text-[var(--color-accent)]"
            >
              <ArrowLeft className="h-3.5 w-3.5" /> Return to public restaurant site
            </Link>
            <span className="text-[11px] text-[var(--color-text-secondary)]">Role-gated console</span>
          </div>
        </div>
      </div>
    </div>
  );
}

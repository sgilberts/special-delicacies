import { useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { LogIn, ShieldCheck } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PasswordInput from "@/components/ui/PasswordInput";

type AuthResponse = { success: boolean; data?: { token: string }; message?: string; errors?: Record<string, string[]> };

export default function CustomerLoginPage() {
  const navigate = useNavigate();
  const [identifier, setIdentifier] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [remember, setRemember] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault(); setBusy(true); setError("");
    try {
      const credential = identifier.includes("@") ? { email: identifier.trim() } : { phone: identifier.trim() };
      const response = await customerApi.post<AuthResponse>("/customers/login", { ...credential, password, remember });
      if (!remember && !response.data.data?.token) throw new Error(response.data.message || "Sign-in failed.");
      if (response.data.data?.token) sessionStorage.setItem("special_delicacies_customer_token", response.data.data.token);
      else sessionStorage.removeItem("special_delicacies_customer_token");
      navigate("/account", { replace: true });
    } catch (cause) {
      const message = cause instanceof Error ? cause.message : "Unable to sign in.";
      setError(message);
    } finally { setBusy(false); }
  }

  return (
    <div className="sd-container grid min-h-[72vh] place-items-center py-10 sm:py-16">
      <div className="w-full max-w-4xl overflow-hidden rounded-[var(--radius-lg)] border border-[var(--color-border)] bg-[var(--color-surface)] shadow-[var(--shadow-md)] lg:grid lg:grid-cols-[1.05fr_1fr]">
        <aside className="hidden flex-col justify-between gap-8 bg-[var(--color-primary)] p-10 text-[var(--color-on-primary)] lg:flex">
          <span className="sd-eyebrow text-[var(--color-on-primary)] opacity-70">Special Delicacies</span>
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
            <button disabled={busy} className="sd-btn sd-btn--primary sd-btn--block">
              <LogIn size={16} aria-hidden="true" />
              {busy ? "Signing in…" : "Sign in"}
            </button>
          </form>

          <div className="mt-5 flex flex-wrap items-center justify-between gap-3 text-sm">
            <Link className="font-semibold text-[var(--color-accent)] no-underline" to="/account/password/forgot">Forgot password?</Link>
            <span className="text-[var(--color-text-secondary)]">
              New here? <Link className="font-semibold text-[var(--color-accent)] no-underline" to="/account/register">Create an account</Link>
            </span>
          </div>
        </section>
      </div>
    </div>
  );
}

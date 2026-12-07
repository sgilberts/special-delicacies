import { useState, type FormEvent } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { LoaderCircle, LogIn, Utensils } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { customerAccount } from "@/lib/customerAccountCache";
import type { CustomerProfileRecord } from "@/lib/customerProfile";
import PasswordInput from "@/components/ui/PasswordInput";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";

export default function CustomerLoginPage() {
  const { content } = useRestaurantContent();
  const brandLogo = assetUrl(content.restaurant_logo);
  const navigate = useNavigate();
  const location = useLocation();
  const from = (location.state as { from?: { pathname?: string } } | null)?.from?.pathname || "/account";

  const [identifier, setIdentifier] = useState("");
  const [password, setPassword] = useState("");
  const [remember, setRemember] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      const trimmed = identifier.trim();
      const credential = trimmed.includes("@") ? { email: trimmed } : { phone: trimmed };
      const res = await customerApi.post<{ data: { token: string; customer: unknown } }>("/customers/login", {
        ...credential,
        password,
      });
      const { token, customer } = res.data.data;
      if (remember) {
        localStorage.setItem("special_delicacies_customer_token", token);
        localStorage.setItem("special_delicacies_customer", JSON.stringify(customer));
      } else {
        sessionStorage.setItem("special_delicacies_customer_token", token);
        sessionStorage.setItem("special_delicacies_customer", JSON.stringify(customer));
      }
      // Seed the account from the login response and start the progressive
      // account load. Navigation does not wait for the non-critical datasets.
      customerAccount.seedLogin(customer as CustomerProfileRecord);
      void customerAccount.bootstrap();
      navigate(from, { replace: true });
    } catch (err) {
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(msg || "Sign in failed. Check your email/phone and password.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="mx-auto max-w-md px-4 py-10 md:py-14">
      <div className="pub-card overflow-hidden shadow-[var(--shadow)]">
        <div className="relative h-28 w-full overflow-hidden bg-[#1B1410]">
          <img src="/images/hero-jollof.jpg" alt="" className="h-full w-full object-cover opacity-55" />
          <div className="absolute inset-0 bg-gradient-to-t from-black/80 to-black/25" />
          <div className="absolute bottom-4 left-6 flex items-center gap-2.5 text-white">
            {brandLogo ? (
              <img
                src={brandLogo}
                alt=""
                className="h-9 w-9 shrink-0 rounded-xl border border-white/25 bg-white/95 object-contain p-1"
              />
            ) : (
              <span className="grid h-9 w-9 place-items-center rounded-xl" style={{ background: "var(--gradient-sunset-spice)" }}>
                <Utensils size={16} />
              </span>
            )}
            <div>
              <p className="text-[10px] font-bold uppercase tracking-[0.2em] text-[#F5D293]">Guest Portal</p>
              <p className="font-display text-sm font-extrabold">{content.restaurant_name}</p>
            </div>
          </div>
        </div>

        <div className="p-6 sm:p-8">
          <h1 className="font-display text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">
            Welcome back
          </h1>
          <p className="mt-1.5 text-sm text-[var(--color-text-secondary)]">
            Manage orders, table reservations, deposits, loyalty rewards, and corporate meal plans.
          </p>

          {error && (
            <p role="alert" className="mt-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm font-medium text-rose-700 dark:text-rose-300">
              {error}
            </p>
          )}

          <form onSubmit={submit} className="mt-6 space-y-4">
            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Email or phone number
              </label>
              <input
                required
                type="text"
                value={identifier}
                onChange={(e) => setIdentifier(e.target.value)}
                placeholder="you@example.com or +233XXXXXXXXX"
                className="pub-input"
              />
            </div>

            <div>
              <div className="mb-1.5 flex items-center justify-between">
                <label className="block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Password
                </label>
                <Link to="/account/password/forgot" className="text-xs font-bold no-underline hover:underline text-[var(--color-accent)]">
                  Forgot password?
                </Link>
              </div>
              <PasswordInput
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="Enter password"
                className="pub-input"
              />
            </div>

            <label className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
              <input type="checkbox" checked={remember} onChange={(e) => setRemember(e.target.checked)} className="accent-[var(--color-accent)]" />
              Keep me signed in on this device
            </label>

            <button
              type="submit"
              disabled={busy}
              className="btn-accent w-full"
            >
              {busy ? <LoaderCircle className="h-4 w-4 animate-spin" /> : <LogIn className="h-4 w-4" />}
              {busy ? "Signing in..." : "Sign In"}
            </button>
          </form>

          <p className="mt-6 text-center text-sm text-[var(--color-text-secondary)]">
            New to Special Delicacies?{" "}
            <Link to="/account/register" className="font-bold no-underline hover:underline text-[var(--color-accent)]">
              Create an account
            </Link>
          </p>
        </div>
      </div>
    </div>
  );
}

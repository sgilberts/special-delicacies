import { useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { LoaderCircle, UserPlus } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { customerAccount } from "@/lib/customerAccountCache";
import type { CustomerProfileRecord } from "@/lib/customerProfile";
import PasswordInput from "@/components/ui/PasswordInput";

export default function CustomerRegisterPage() {
  const navigate = useNavigate();
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [phone, setPhone] = useState("");
  const [password, setPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    if (password !== confirmPassword) {
      setError("The two passwords do not match.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      const res = await customerApi.post<{ data: { token: string; customer: unknown } }>("/customers/register", {
        name,
        email,
        phone,
        password,
        // The API confirms the password before creating the account.
        password_confirmation: confirmPassword,
      });
      localStorage.setItem("special_delicacies_customer_token", res.data.data.token);
      localStorage.setItem("special_delicacies_customer", JSON.stringify(res.data.data.customer));
      // Start the account cache for the new customer before the portal mounts.
      customerAccount.seedLogin(res.data.data.customer as CustomerProfileRecord);
      void customerAccount.bootstrap();
      navigate("/account", { replace: true });
    } catch (err) {
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(msg || "Registration failed. Review your details and try again.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="mx-auto max-w-md px-4 py-10 md:py-14">
      <div className="pub-card p-6 sm:p-8 shadow-[var(--shadow)]">
        <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">
          Join Special Delicacies
        </p>
        <h1 className="font-display mt-2 text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">
          Create Guest Account
        </h1>
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
          Earn loyalty points on every order, track catering quotes, and save Accra delivery addresses.
        </p>

        {error && (
          <p role="alert" className="mt-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm font-medium text-rose-700 dark:text-rose-300">
            {error}
          </p>
        )}

        <form onSubmit={submit} className="mt-6 space-y-4">
          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Full Name
            </label>
            <input required value={name} onChange={(e) => setName(e.target.value)} placeholder="Ama Serwaa" className="pub-input" />
          </div>

          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Telephone Number
            </label>
            <input required value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="+233244112233" className="pub-input" />
          </div>

          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Email Address
            </label>
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="ama@example.com" className="pub-input" />
          </div>

          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Password
            </label>
            <PasswordInput required minLength={10} value={password} onChange={(e) => setPassword(e.target.value)} placeholder="Minimum 10 characters" className="pub-input" />
          </div>

          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Confirm Password
            </label>
            <PasswordInput required minLength={10} value={confirmPassword} onChange={(e) => setConfirmPassword(e.target.value)} placeholder="Re-enter your password" className="pub-input" />
          </div>

          <button type="submit" disabled={busy} className="btn-accent w-full">
            {busy ? <LoaderCircle className="h-4 w-4 animate-spin" /> : <UserPlus className="h-4 w-4" />}
            {busy ? "Creating account..." : "Create Account"}
          </button>
        </form>

        <p className="mt-6 text-center text-sm text-[var(--color-text-secondary)]">
          Already registered?{" "}
          <Link to="/account/login" className="font-bold no-underline hover:underline text-[var(--color-accent)]">
            Sign in
          </Link>
        </p>
      </div>
    </div>
  );
}

import { useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { UserPlus } from "lucide-react";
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
    <div className="sd-container grid min-h-[72vh] place-items-center py-10 sm:py-16">
      <section className="w-full max-w-xl rounded-[var(--radius-lg)] border border-[var(--color-border)] bg-[var(--color-surface)] p-6 shadow-[var(--shadow-md)] sm:p-9">
        <span className="sd-eyebrow">Customer access</span>
        <h1 className="sd-headline-lg mt-2">Create your account</h1>
        <p className="sd-body mt-2 text-[var(--color-text-secondary)]">
          Save addresses, follow every order and keep your receipts together. Guest checkout remains available if you prefer not to register.
        </p>

        {error && (
          <p role="alert" className="mt-4 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">
            {error}
          </p>
        )}

        <form onSubmit={submit} className="mt-6 grid gap-4 sm:grid-cols-2">
          <label className="sd-field sm:col-span-2">
            <span className="sd-field-label">Full name</span>
            <input required value={name} onChange={(e) => setName(e.target.value)} placeholder="Ama Serwaa" className="sd-input" />
          </label>
          <label className="sd-field sm:col-span-2">
            <span className="sd-field-label">Telephone number</span>
            <input required type="tel" value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="+233244112233" className="sd-input" />
          </label>
          <label className="sd-field sm:col-span-2">
            <span className="sd-field-label">Email address (optional)</span>
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="ama@example.com" className="sd-input" />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">Password</span>
            <PasswordInput required minLength={10} autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} placeholder="Minimum 10 characters" className="sd-input" />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">Confirm password</span>
            <PasswordInput required minLength={10} autoComplete="new-password" value={confirmPassword} onChange={(e) => setConfirmPassword(e.target.value)} placeholder="Re-enter your password" className="sd-input" />
          </label>
          <button disabled={busy} className="sd-btn sd-btn--primary sd-btn--block mt-1 sm:col-span-2">
            <UserPlus size={16} aria-hidden="true" />
            {busy ? "Creating account…" : "Create account"}
          </button>
        </form>

        <p className="sd-body mt-5 text-[var(--color-text-secondary)]">
          Already registered? <Link className="font-semibold text-[var(--color-accent)] no-underline" to="/account/login">Sign in</Link>
        </p>
      </section>
    </div>
  );
}

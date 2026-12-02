import { useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { UserPlus } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PasswordInput from "@/components/ui/PasswordInput";

type AuthResponse = { success: boolean; data?: { token: string }; message?: string };

export default function CustomerRegisterPage() {
  const navigate = useNavigate();
  const [form, setForm] = useState({ name: "", phone: "", email: "", password: "", password_confirmation: "" });
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault(); setBusy(true); setError("");
    try {
      const response = await customerApi.post<AuthResponse>("/customers/register", form);
      if (!response.data.data?.token) throw new Error(response.data.message || "Registration failed.");
      sessionStorage.setItem("special_delicacies_customer_token", response.data.data.token);
      navigate("/account", { replace: true });
    } catch (cause) {
      const fallback = "Please check your details and try again.";
      const message = cause instanceof Error && "response" in cause
        ? ((cause as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response?.data?.message ?? fallback)
        : cause instanceof Error ? cause.message : fallback;
      setError(message);
    } finally { setBusy(false); }
  }

  const field = (name: keyof typeof form, label: string, type = "text", required = true) => (
    <label className="sd-field">
      <span className="sd-field-label">{label}</span>
      {type === "password" ? (
        <PasswordInput required={required} autoComplete="new-password" value={form[name]} onChange={e => setForm({ ...form, [name]: e.target.value })} className="sd-input" />
      ) : (
        <input required={required} type={type} autoComplete={name} value={form[name]} onChange={e => setForm({ ...form, [name]: e.target.value })} className="sd-input" />
      )}
    </label>
  );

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
          <div className="sm:col-span-2">{field("name", "Full name")}</div>
          <div className="sm:col-span-2">{field("phone", "Telephone number", "tel")}</div>
          <div className="sm:col-span-2">{field("email", "Email address (optional)", "email", false)}</div>
          {field("password", "Password", "password")}
          {field("password_confirmation", "Confirm password", "password")}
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

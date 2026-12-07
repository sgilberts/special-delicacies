import { useState, type FormEvent } from "react";
import { KeyRound, LoaderCircle } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PasswordInput from "@/components/ui/PasswordInput";
import { storeCustomerToken } from "@/lib/customerProfile";

type FieldErrors = Partial<Record<"current_password" | "password" | "password_confirmation", string[]>>;

/**
 * Separate customer password section. The current password is checked by the
 * API, the customer policy (minimum 10, confirmed) is enforced server-side, and
 * the response carries a replacement token because all older sessions are
 * revoked.
 */
export default function ChangePasswordPanel() {
  const [currentPassword, setCurrentPassword] = useState("");
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({});

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setNotice("");
    setError("");
    setFieldErrors({});
    try {
      const response = await customerApi.post<{ data: { token: string }; message?: string }>("/customer/profile/password", {
        current_password: currentPassword,
        password,
        password_confirmation: confirmation,
      });
      if (response.data.data?.token) storeCustomerToken(response.data.data.token);
      setCurrentPassword("");
      setPassword("");
      setConfirmation("");
      setNotice(response.data.message || "Password changed. Other sessions have been signed out.");
    } catch (cause) {
      const data = (cause as { response?: { data?: { message?: string; errors?: FieldErrors } } })?.response?.data;
      setFieldErrors(data?.errors ?? {});
      setError(data?.message || "Your password could not be changed.");
    } finally {
      setBusy(false);
    }
  };

  const fieldError = (key: keyof FieldErrors) => fieldErrors[key]?.[0];

  return (
    <section className="pub-card p-6" aria-labelledby="change-password-heading">
      <div className="flex items-center gap-2">
        <KeyRound className="h-5 w-5 text-[var(--color-accent)]" />
        <h2 id="change-password-heading" className="font-display text-lg font-extrabold text-[var(--color-text)]">
          Change password
        </h2>
      </div>
      <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
        Use at least 10 characters. Changing your password signs out your other sessions.
      </p>

      {notice && (
        <p role="status" className="mt-3 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">
          {notice}
        </p>
      )}
      {error && (
        <p role="alert" className="mt-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm font-medium text-rose-700 dark:text-rose-300">
          {error}
        </p>
      )}

      <form onSubmit={submit} className="mt-4 space-y-4">
        <div>
          <label htmlFor="current-password" className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Current password
          </label>
          <PasswordInput
            id="current-password"
            autoComplete="current-password"
            value={currentPassword}
            onChange={(event) => setCurrentPassword(event.target.value)}
            className="pub-input w-full"
            required
          />
          {fieldError("current_password") && <p className="mt-1 text-xs text-rose-500">{fieldError("current_password")}</p>}
        </div>
        <div>
          <label htmlFor="new-password" className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            New password
          </label>
          <PasswordInput
            id="new-password"
            autoComplete="new-password"
            value={password}
            onChange={(event) => setPassword(event.target.value)}
            className="pub-input w-full"
            minLength={10}
            required
          />
          {fieldError("password") && <p className="mt-1 text-xs text-rose-500">{fieldError("password")}</p>}
        </div>
        <div>
          <label htmlFor="confirm-password" className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Confirm new password
          </label>
          <PasswordInput
            id="confirm-password"
            autoComplete="new-password"
            value={confirmation}
            onChange={(event) => setConfirmation(event.target.value)}
            className="pub-input w-full"
            minLength={10}
            required
          />
          {fieldError("password_confirmation") && <p className="mt-1 text-xs text-rose-500">{fieldError("password_confirmation")}</p>}
        </div>
        <button type="submit" disabled={busy} className="btn-accent">
          {busy ? <LoaderCircle className="h-4 w-4 animate-spin" /> : null}
          {busy ? "Changing…" : "Change Password"}
        </button>
      </form>
    </section>
  );
}

import { useState, type FormEvent } from "react";
import { CheckCircle2, LoaderCircle } from "lucide-react";
import PasswordInput from "@/components/ui/PasswordInput";
import { MIN_PASSWORD_LENGTH, passwordProblem } from "@/lib/passwordRecovery";
import RecoveryAlert from "./RecoveryAlert";

type Props = {
  busy: boolean;
  error: string;
  onReset: (password: string, confirmation: string) => void;
};

function Rule({ met, children }: { met: boolean; children: string }) {
  return (
    <li className="flex items-center gap-1.5 text-xs font-semibold" style={{ color: met ? "var(--color-success)" : "var(--color-text-secondary)" }}>
      <CheckCircle2 size={14} aria-hidden="true" /> {children}
      <span className="sr-only">{met ? "(met)" : "(not met)"}</span>
    </li>
  );
}

export default function NewPasswordStep({ busy, error, onReset }: Props) {
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [problem, setProblem] = useState("");
  const mismatch = confirmation.length > 0 && password !== confirmation;

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const found = passwordProblem(password, confirmation);
    setProblem(found);
    if (!found) onReset(password, confirmation);
  };

  return (
    <form onSubmit={submit} noValidate className="grid gap-4">
      {(problem || error) && <RecoveryAlert tone="danger">{problem || error}</RecoveryAlert>}
      <label className="sd-field">
        <span className="sd-field-label">New password</span>
        <PasswordInput
          autoFocus
          autoComplete="new-password"
          value={password}
          onChange={(event) => { setPassword(event.target.value); setProblem(""); }}
          className="sd-input"
        />
      </label>
      <label className="sd-field">
        <span className="sd-field-label">Confirm new password</span>
        <PasswordInput
          autoComplete="new-password"
          value={confirmation}
          onChange={(event) => { setConfirmation(event.target.value); setProblem(""); }}
          aria-invalid={mismatch || undefined}
          className="sd-input"
        />
        {mismatch && <span className="sd-error">The two passwords do not match.</span>}
      </label>
      <ul className="flex flex-wrap gap-x-4 gap-y-1.5">
        <Rule met={password.length >= MIN_PASSWORD_LENGTH}>{`At least ${MIN_PASSWORD_LENGTH} characters`}</Rule>
        <Rule met={password.length > 0 && password === confirmation}>Passwords match</Rule>
      </ul>
      <button type="submit" disabled={busy} className="sd-btn sd-btn--primary sd-btn--block">
        {busy && <LoaderCircle size={16} className="animate-spin" aria-hidden="true" />}
        {busy ? "Saving password…" : "Reset password"}
      </button>
    </form>
  );
}

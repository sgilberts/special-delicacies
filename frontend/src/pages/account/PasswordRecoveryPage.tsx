import { useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, KeyRound } from "lucide-react";

export default function PasswordRecoveryPage({ accountType }: { accountType: "customer" | "staff" }) {
  const [identifier, setIdentifier] = useState("");
  const [submitted, setSubmitted] = useState(false);

  const handleSubmit = (event: FormEvent) => {
    event.preventDefault();
    setSubmitted(true);
  };

  return (
    <div className="flex min-h-[75vh] items-center justify-center bg-[var(--color-background)] px-4 py-12 text-[var(--color-text)]">
      <div className="w-full max-w-md rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] p-7 sm:p-8 shadow-[var(--shadow)]">
        <div className="grid h-11 w-11 place-items-center rounded-2xl bg-[var(--accent-bg)] text-[var(--color-accent)] border border-[var(--accent-border)]">
          <KeyRound className="h-5 w-5" />
        </div>
        <p className="mt-4 text-[11px] font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">
          {accountType === "staff" ? "Staff Recovery" : "Customer Recovery"}
        </p>
        <h1 className="font-display mt-1 text-2xl font-extrabold tracking-tight text-[var(--color-text)]">
          Reset your password
        </h1>
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
          Enter your registered email address or telephone number to receive recovery instructions.
        </p>

        {submitted ? (
          <div
            role="status"
            className="mt-6 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm text-emerald-700 dark:text-emerald-300"
          >
            If an account exists for <strong>{identifier}</strong>, recovery instructions have been queued.
          </div>
        ) : (
          <form onSubmit={handleSubmit} className="mt-6 space-y-4">
            <label className="block">
              <span className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Email or Telephone
              </span>
              <input
                required
                value={identifier}
                onChange={(e) => setIdentifier(e.target.value)}
                placeholder="name@example.com"
                className="pub-input"
              />
            </label>
            <button type="submit" className="btn-accent w-full min-h-[44px] rounded-xl text-sm font-bold">
              Send Recovery Link
            </button>
          </form>
        )}

        <div className="mt-6 text-center text-sm">
          <Link
            to={accountType === "staff" ? "/admin/login" : "/account/login"}
            className="inline-flex items-center gap-1.5 font-semibold text-[var(--color-accent)] no-underline hover:underline"
          >
            <ArrowLeft className="h-3.5 w-3.5" /> Back to sign in
          </Link>
        </div>
      </div>
    </div>
  );
}

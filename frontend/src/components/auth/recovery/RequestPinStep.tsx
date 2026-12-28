import { useState, type FormEvent } from "react";
import { LoaderCircle, Mail, Smartphone } from "lucide-react";
import type { RecoveryChannel } from "@/lib/passwordRecovery";
import RecoveryAlert from "./RecoveryAlert";

type Props = {
  busy: boolean;
  error: string;
  /** Seconds before this address may ask again; 0 when it may ask now. */
  waitSeconds: number;
  onRequest: (channel: RecoveryChannel, identifier: string) => void;
};

const CHANNELS = [
  { id: "email", label: "Email", icon: Mail },
  { id: "phone", label: "Phone (SMS)", icon: Smartphone },
] as const;

export default function RequestPinStep({ busy, error, waitSeconds, onRequest }: Props) {
  const [channel, setChannel] = useState<RecoveryChannel>("email");
  const [values, setValues] = useState({ email: "", phone: "" });
  const [problem, setProblem] = useState("");
  const isEmail = channel === "email";
  const Icon = isEmail ? Mail : Smartphone;

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const identifier = values[channel].trim();
    const valid = isEmail ? /^\S+@\S+\.\S+$/.test(identifier) : identifier.replace(/\D/g, "").length >= 9;
    setProblem(valid ? "" : isEmail ? "Enter a valid email address, like ama@example.com." : "Enter a valid Ghanaian phone number.");
    if (valid) onRequest(channel, identifier);
  };

  return (
    <form onSubmit={submit} noValidate className="grid gap-4">
      {error && <RecoveryAlert tone="danger">{error}</RecoveryAlert>}
      <div className="sd-tabs w-full" role="group" aria-label="How should we send your PIN?">
        {CHANNELS.map(({ id, label, icon: ChannelIcon }) => (
          <button
            key={id}
            type="button"
            aria-pressed={channel === id}
            data-active={channel === id}
            onClick={() => { setChannel(id); setProblem(""); }}
            className="sd-tab inline-flex !flex-1 items-center justify-center gap-2"
          >
            <ChannelIcon size={15} aria-hidden="true" /> {label}
          </button>
        ))}
      </div>

      <div className="sd-field">
        <label htmlFor="recovery-identifier">{isEmail ? "Email address" : "Phone number"}</label>
        <div className="relative">
          <Icon size={17} aria-hidden="true" className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" />
          <input
            id="recovery-identifier"
            key={channel}
            autoFocus
            type={isEmail ? "email" : "tel"}
            autoComplete={isEmail ? "email" : "tel"}
            value={values[channel]}
            onChange={(event) => { setValues((current) => ({ ...current, [channel]: event.target.value })); setProblem(""); }}
            placeholder={isEmail ? "ama@example.com" : "024 123 4567"}
            aria-invalid={problem ? true : undefined}
            aria-describedby={problem ? "recovery-identifier-error" : undefined}
            className="sd-input sd-input--icon"
          />
        </div>
        {problem && <p id="recovery-identifier-error" role="alert" className="sd-error">{problem}</p>}
      </div>

      <button type="submit" disabled={busy || waitSeconds > 0} className="sd-btn sd-btn--primary sd-btn--block">
        {busy && <LoaderCircle size={16} className="animate-spin" aria-hidden="true" />}
        {busy ? "Sending PIN…" : waitSeconds > 0 ? `Try again in ${waitSeconds}s` : "Send PIN"}
      </button>
    </form>
  );
}

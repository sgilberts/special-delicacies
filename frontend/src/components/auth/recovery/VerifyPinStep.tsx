import { useState, type FormEvent } from "react";
import { Clock3, LoaderCircle, RefreshCw } from "lucide-react";
import { useCountdown } from "@/hooks/useCountdown";
import { PIN_LENGTH, formatCountdown, type PendingPin } from "@/lib/passwordRecovery";
import PinInput from "./PinInput";
import RecoveryAlert from "./RecoveryAlert";

type Props = {
  pending: PendingPin;
  busy: "" | "verify" | "resend";
  error: string;
  notice: string;
  onVerify: (pin: string) => Promise<boolean>;
  onResend: () => Promise<boolean>;
  onChangeIdentifier: () => void;
};

export default function VerifyPinStep({ pending, busy, error, notice, onVerify, onResend, onChangeIdentifier }: Props) {
  const [pin, setPin] = useState("");
  const remaining = useCountdown(pending.expiresAt);
  const resendWait = useCountdown(pending.resendAt);
  const expired = remaining === 0;
  const ending = remaining > 0 && remaining <= 60;

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (expired || pin.length !== PIN_LENGTH) return;
    if (!await onVerify(pin)) setPin("");
  };

  const resend = async () => {
    if (await onResend()) setPin("");
  };

  return (
    <form onSubmit={submit} className="grid gap-4">
      {notice && !error && !expired && <RecoveryAlert tone="success">{notice}</RecoveryAlert>}
      {expired
        ? <RecoveryAlert tone="danger" id="pin-status">This PIN has expired. Request a new one to continue.</RecoveryAlert>
        : error && <RecoveryAlert tone="danger" id="pin-status">{error}</RecoveryAlert>}

      <PinInput value={pin} onChange={setPin} disabled={expired || busy !== ""} invalid={Boolean(error) && !pin} describedBy="pin-status pin-expiry" />

      <p
        id="pin-expiry"
        role="timer"
        className="flex items-center gap-2 text-sm font-semibold tabular-nums"
        style={{ color: expired || ending ? "var(--color-danger)" : "var(--color-text-secondary)" }}
      >
        <Clock3 size={16} aria-hidden="true" />
        {expired ? "Code expired" : `Code expires in ${formatCountdown(remaining)}`}
      </p>

      <button type="submit" disabled={expired || busy !== "" || pin.length !== PIN_LENGTH} className="sd-btn sd-btn--primary sd-btn--block">
        {busy === "verify" && <LoaderCircle size={16} className="animate-spin" aria-hidden="true" />}
        {busy === "verify" ? "Checking PIN…" : "Verify PIN"}
      </button>

      <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--color-border)] pt-3">
        <button type="button" onClick={() => void resend()} disabled={busy !== "" || resendWait > 0} className="sd-btn sd-btn--ghost sd-btn--sm">
          <RefreshCw size={14} className={busy === "resend" ? "animate-spin" : ""} aria-hidden="true" />
          <span className="tabular-nums">
            {busy === "resend" ? "Sending…" : resendWait > 0 ? `Resend in ${formatCountdown(resendWait)}` : "Resend PIN"}
          </span>
        </button>
        <button type="button" onClick={onChangeIdentifier} className="sd-btn sd-btn--ghost sd-btn--sm">
          Use a different {pending.channel === "email" ? "email" : "number"}
        </button>
      </div>
    </form>
  );
}

import { useEffect, useState } from "react";
import { BadgeCheck } from "lucide-react";
import api from "@/lib/api";
import customerApi from "@/lib/customerApi";

type Props = {
  accountType: "customer" | "staff";
  email?: string | null;
  phone?: string | null;
  emailVerifiedAt?: string | null;
  phoneVerifiedAt?: string | null;
  onVerified?: () => void;
};

export default function AccountSecurityPanel(props: Props) {
  const [channel, setChannel] = useState<"email" | "phone">("phone");
  const [challengeId, setChallengeId] = useState("");
  const [code, setCode] = useState("");
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [verified, setVerified] = useState({ email: Boolean(props.emailVerifiedAt), phone: Boolean(props.phoneVerifiedAt) });
  const isCustomer = props.accountType === "customer";
  const client = isCustomer ? customerApi : api;
  const base = isCustomer ? "/customer/verification" : "/auth/verification";

  useEffect(() => setVerified({ email: Boolean(props.emailVerifiedAt), phone: Boolean(props.phoneVerifiedAt) }), [props.emailVerifiedAt, props.phoneVerifiedAt]);

  async function requestCode() {
    setBusy(true); setError(""); setMessage("");
    try {
      const url = isCustomer ? `${base}/${channel}/request` : `${base}/${channel}/request`;
      const response = await client.post<{ data?: { challenge_id?: string }; message?: string }>(url);
      setChallengeId(response.data.data?.challenge_id ?? "");
      setMessage("A one-time code was requested. It expires in 10 minutes.");
    } catch (cause) {
      const data = (cause as { response?: { data?: { message?: string } } })?.response?.data;
      setError(data?.message ?? "We could not send a verification code. Check your contact details or try later.");
    } finally { setBusy(false); }
  }

  async function verifyCode() {
    setBusy(true); setError(""); setMessage("");
    try {
      await client.post(`${base}/${channel}/verify`, { challenge_id: challengeId, code });
      setVerified(previous => ({ ...previous, [channel]: true }));
      setChallengeId(""); setCode(""); setMessage(`${channel === "phone" ? "Phone number" : "Email address"} verified.`);
      props.onVerified?.();
    } catch (cause) {
      const data = (cause as { response?: { data?: { message?: string } } })?.response?.data;
      setError(data?.message ?? "That code is invalid or expired. Request a new one and try again.");
    } finally { setBusy(false); }
  }

  const contact = channel === "phone" ? props.phone : props.email;
  const isVerified = verified[channel];

  return (
    <section className="sd-panel">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h3 className="sd-headline-sm flex items-center gap-2">
            <BadgeCheck size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Contact verification
          </h3>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Verification codes are single-use. Codes are never shown in the application.</p>
        </div>
        <span className={isVerified ? "sd-status sd-status--completed" : "sd-status sd-status--pending"}>
          {isVerified ? "Verified" : "Not verified"}
        </span>
      </div>

      <div className="mt-4 flex flex-wrap gap-2">
        {(["phone", "email"] as const).map(value => (
          <button
            key={value}
            type="button"
            aria-pressed={channel === value}
            onClick={() => { setChannel(value); setChallengeId(""); setCode(""); setError(""); }}
            className={`sd-btn sd-btn--sm ${channel === value ? "sd-btn--primary" : "sd-btn--secondary"}`}
          >
            {value === "phone" ? "Phone" : "Email"}
          </button>
        ))}
      </div>

      <p className="sd-body mt-3">
        <span className="text-[var(--color-text-secondary)]">{channel === "phone" ? "Telephone" : "Email"}:</span>{" "}
        <span className="font-semibold text-[var(--color-text)]">{contact || "Not provided"}</span>
      </p>

      {message && <p role="status" className="mt-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-2.5 text-sm text-[var(--color-success)]">{message}</p>}
      {error && <p role="alert" className="mt-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-2.5 text-sm text-[var(--color-danger)]">{error}</p>}

      {!isVerified && !challengeId && (
        <button type="button" disabled={busy || !contact} onClick={() => void requestCode()} className="sd-btn sd-btn--primary sd-btn--sm mt-3">
          {busy ? "Requesting…" : "Send verification code"}
        </button>
      )}

      {!isVerified && challengeId && (
        <div className="mt-3 flex flex-wrap items-end gap-2">
          <label className="sd-field">
            <span className="sd-field-label">Verification code</span>
            <input
              id="account-verification-code"
              inputMode="numeric"
              autoComplete="one-time-code"
              maxLength={6}
              value={code}
              onChange={event => setCode(event.target.value.replace(/\D/g, ""))}
              placeholder="6-digit code"
              className="sd-input w-40"
            />
          </label>
          <button type="button" disabled={busy || code.length !== 6} onClick={() => void verifyCode()} className="sd-btn sd-btn--primary sd-btn--sm">
            {busy ? "Verifying…" : "Verify"}
          </button>
        </div>
      )}
    </section>
  );
}

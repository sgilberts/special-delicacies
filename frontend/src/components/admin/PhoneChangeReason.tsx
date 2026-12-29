interface PhoneChangeReasonProps {
  value: string;
  error?: string;
  onChange: (value: string) => void;
}

/** Asked for only when staff replace a phone number the account holder has verified. */
export default function PhoneChangeReason({ value, error, onChange }: PhoneChangeReasonProps) {
  return (
    <div>
      <label htmlFor="phone-change-reason" className="block text-xs font-semibold text-[var(--color-text)] mb-1">
        Reason for changing the verified number *
      </label>
      <textarea
        id="phone-change-reason"
        rows={2}
        maxLength={500}
        autoFocus
        value={value}
        onChange={(event) => onChange(event.target.value)}
        aria-invalid={error ? true : undefined}
        aria-describedby={error ? "phone-change-reason-error" : undefined}
        className="w-full px-3.5 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
      />
      {error && <p id="phone-change-reason-error" className="text-xs text-rose-600 mt-1">{error}</p>}
    </div>
  );
}

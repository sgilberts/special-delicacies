import { useEffect, useState } from "react";
import { AlertTriangle, Banknote, Loader2 } from "lucide-react";
import api from "@/lib/api";
import { apiErrorMessage } from "@/lib/apiErrorMessage";
import { formatTimestamp } from "@/lib/reservationStatus";
import type { ApiResponse, ReservationDepositPosition } from "@/types/api";

interface ReservationDepositPanelProps {
  reservationId: number;
}

const OBLIGATION_STATUS_LABEL: Record<string, string> = {
  open: "Deposit required",
  superseded: "Superseded",
  cancelled: "Cancelled",
};

/** Integer minor units to a display string; no calculation happens here. */
function formatMinor(minor: number, currency: string): string {
  return `${currency} ${(minor / 100).toFixed(2)}`;
}

/**
 * Stage 5.5 — read-only deposit position on a reservation.
 *
 * Shows only what the backend has recorded. Until an owner-approved policy and
 * an obligation exist, it states that no deposit is configured rather than
 * inventing an amount, and it never presents an unpaid deposit as a payment.
 */
export default function ReservationDepositPanel({ reservationId }: ReservationDepositPanelProps) {
  const [position, setPosition] = useState<ReservationDepositPosition | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError("");

    void (async () => {
      try {
        const response = await api.get<ApiResponse<ReservationDepositPosition>>(
          `/admin/reservations/${reservationId}/deposit`,
        );
        if (active) setPosition(response.data.data);
      } catch (cause: unknown) {
        if (active) setError(apiErrorMessage(cause, "Deposit information could not be loaded."));
      } finally {
        if (active) setLoading(false);
      }
    })();

    return () => {
      active = false;
    };
  }, [reservationId]);

  const obligation = position?.obligation ?? null;

  return (
    <div className="rounded-xl border border-[var(--color-border)] p-3">
      <p className="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">
        <Banknote className="w-3.5 h-3.5" /> Deposit
      </p>

      {loading ? (
        <p className="mt-2 flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
          <Loader2 className="w-3.5 h-3.5 animate-spin" /> Loading deposit position…
        </p>
      ) : error ? (
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">{error}</p>
      ) : position?.policy_conflict ? (
        <div className="mt-2 space-y-1.5">
          <p className="flex items-start gap-2 text-sm font-semibold text-[var(--color-warning)]">
            <AlertTriangle className="mt-0.5 w-4 h-4 shrink-0" />
            {position.policy_conflict.message}
          </p>
          <p className="text-xs text-[var(--color-text-secondary)]">
            No deposit amount has been calculated for this reservation.
          </p>
          {position.policy_conflict.candidates.length > 0 && (
            <ul className="space-y-1 text-xs text-[var(--color-text-secondary)]">
              {position.policy_conflict.candidates.map((candidate) => (
                <li key={candidate.id}>
                  #{candidate.id} {candidate.name}
                  {candidate.effective_from || candidate.effective_to
                    ? ` · ${candidate.effective_from ?? "no start"} → ${candidate.effective_to ?? "no end"}`
                    : " · no effective window"}
                </li>
              ))}
            </ul>
          )}
        </div>
      ) : position?.policy_error ? (
        <p className="mt-2 flex items-start gap-2 text-sm text-[var(--color-warning)]">
          <AlertTriangle className="mt-0.5 w-4 h-4 shrink-0" />
          Deposit policy configuration needs attention: {position.policy_error}
        </p>
      ) : obligation ? (
        <div className="mt-2 space-y-1.5">
          <p className="text-lg font-bold text-[var(--color-text)]">
            {formatMinor(obligation.required_amount_minor, obligation.currency)}
          </p>
          <p className="text-sm font-semibold text-[var(--color-text)]">
            {OBLIGATION_STATUS_LABEL[obligation.status] ?? obligation.status}
          </p>
          <p className="text-sm text-[var(--color-text-secondary)]">
            {obligation.basis === "percentage" && obligation.percentage_basis_points !== null
              ? `${(obligation.percentage_basis_points / 100).toFixed(2)}% of the booking value`
              : "Fixed deposit amount"}
            {obligation.status === "open"
              ? ` · outstanding ${formatMinor(obligation.outstanding_amount_minor, obligation.currency)}`
              : ""}
          </p>
          <p className="text-xs text-[var(--color-text-secondary)]">
            {obligation.payment_recorded
              ? "A payment is recorded against this deposit."
              : "No payment is recorded against this deposit."}
            {obligation.created_at ? ` Recorded ${formatTimestamp(obligation.created_at)}.` : ""}
          </p>
          {obligation.cancellation_reason && (
            <p className="text-xs italic text-[var(--color-text-secondary)]">“{obligation.cancellation_reason}”</p>
          )}
        </div>
      ) : position?.policy_applies ? (
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
          A deposit policy applies to this reservation, but no deposit obligation has been recorded.
        </p>
      ) : (
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
          No deposit policy is configured. No deposit is required for this reservation.
        </p>
      )}
    </div>
  );
}

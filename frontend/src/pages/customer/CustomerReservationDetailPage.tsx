import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, Loader2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import type { ReservationRecord } from "@/types/reservations";

function money(value: string | undefined, currency = "GHS"): string {
  if (value === undefined) return "—";
  return `${currency === "GHS" ? "GH₵" : currency} ${Number(value).toFixed(2)}`;
}

export default function CustomerReservationDetailPage() {
  const { reference = "" } = useParams();
  const [reservation, setReservation] = useState<ReservationRecord | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [message, setMessage] = useState("");
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    setLoading(true);
    customerApi.get<{ data: ReservationRecord }>(`/customer/reservations/${reference}`)
      .then((response) => setReservation(response.data.data))
      .catch(() => setError("We could not load that reservation."))
      .finally(() => setLoading(false));
  }, [reference]);

  useEffect(() => {
    document.title = `Reservation ${reference} | Special Delicacies`;
    load();
  }, [load]);

  const act = async (action: "cancel" | "modify" | "deposit") => {
    if (!reservation) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      if (action === "cancel") {
        const { data } = await customerApi.post<{ data: ReservationRecord }>(`/customer/reservations/${reference}/cancel`, {});
        setReservation(data.data);
        setNotice("Your reservation has been cancelled.");
      } else if (action === "modify") {
        await customerApi.post(`/customer/reservations/${reference}/modification-request`, { message });
        setMessage("");
        setNotice("Your modification request has been sent to the restaurant.");
      } else {
        const { data } = await customerApi.post<{ data: { checkout_url: string } }>(`/customer/reservations/${reference}/deposit`);
        window.location.assign(data.data.checkout_url);
      }
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      setError(e?.response?.data?.message || "That action could not be completed.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <div>
      <PageHeader
        eyebrow="Reservation"
        title={reservation?.category.name ?? "Your reservation"}
        subtitle={
          reservation
            ? `${reservation.reference} · ${new Date(reservation.starts_at).toLocaleString("en-GB", { weekday: "long", day: "2-digit", month: "long", hour: "2-digit", minute: "2-digit" })}`
            : "Loading your booking details…"
        }
        align="start"
        actions={
          <Link to="/account/reservations" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> My reservations
          </Link>
        }
      />

      <div className="sd-container grid max-w-3xl gap-5 py-8 sm:py-10">
        {loading && <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> Loading…</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-4 text-sm text-[var(--color-success)]">{notice}</p>}

        {reservation && (
          <>
            <section className="sd-panel">
              <p className="sd-body text-[var(--color-text-secondary)]">
                {new Date(reservation.starts_at).toLocaleString("en-GB", { weekday: "long", day: "2-digit", month: "long", hour: "2-digit", minute: "2-digit" })}
                {" – "}{new Date(reservation.ends_at).toLocaleString("en-GB", { weekday: "short", day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" })}
              </p>
              <div className="mt-3 flex flex-wrap gap-2">
                <span className="sd-status sd-status--confirmed">{reservation.status_label}</span>
                <span className="sd-chip">{reservation.payment_status_label}</span>
              </div>
              <p className="sd-body mt-3 text-[var(--color-text-secondary)]">
                {reservation.party_size} guests · {reservation.resource_mode === "venue" ? "Exclusive whole venue" : reservation.seating_area?.name || reservation.tables.map((table) => table.display_name).join(", ") || "Allocation pending"}
              </p>
              {reservation.special_requests && (
                <p className="sd-inset mt-3 p-3 text-sm text-[var(--color-text)]">“{reservation.special_requests}”</p>
              )}
            </section>

            {reservation.financials && (
              <section className="sd-panel">
                <h2 className="sd-eyebrow">Payment</h2>
                <dl className="mt-3 grid gap-2 text-sm">
                  <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Reservation total</dt><dd className="font-semibold">{money(reservation.financials.price_total)}</dd></div>
                  <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Deposit ({Number(reservation.financials.deposit_percentage)}%)</dt><dd className="font-semibold">{money(reservation.financials.deposit_required)}</dd></div>
                  <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Verified payments</dt><dd className="font-semibold">{money(reservation.financials.amount_paid)}</dd></div>
                  <div className="flex justify-between border-t border-[var(--color-border)] pt-2"><dt className="font-bold">Outstanding deposit</dt><dd className="font-bold">{money(reservation.financials.deposit_outstanding)}</dd></div>
                  <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Remaining balance</dt><dd className="font-semibold">{money(reservation.financials.balance)}</dd></div>
                </dl>
                {reservation.can_pay_deposit && (
                  <button type="button" onClick={() => act("deposit")} disabled={busy} className="sd-btn sd-btn--primary mt-4">Pay deposit</button>
                )}
              </section>
            )}

            <section className="sd-panel">
              <h2 className="sd-eyebrow">Manage</h2>
              <label className="sd-field mt-3">
                <span className="sd-field-label">Request a change</span>
                <textarea rows={2} value={message} onChange={(event) => setMessage(event.target.value)} placeholder="Tell us what you would like to change" className="sd-textarea" />
              </label>
              <div className="mt-3 flex flex-wrap gap-2">
                <button type="button" onClick={() => act("modify")} disabled={busy || message.trim().length < 3} className="sd-btn sd-btn--secondary">Send request</button>
                {reservation.can_cancel && (
                  <button type="button" onClick={() => act("cancel")} disabled={busy} className="sd-btn sd-btn--danger">Cancel reservation</button>
                )}
              </div>
              <p className="sd-hint mt-3">Cancellation eligibility follows the restaurant's cancellation window; any deposit refund is handled by our team.</p>
            </section>
          </>
        )}
      </div>
    </div>
  );
}

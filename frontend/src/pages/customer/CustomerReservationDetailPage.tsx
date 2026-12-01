import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { Loader2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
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
    <main className="mx-auto max-w-3xl space-y-5 px-4 py-8 sm:px-6">
      <Link to="/account/reservations" className="text-sm font-semibold text-[var(--color-accent)]">← My reservations</Link>
      {loading && <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 className="h-4 w-4 animate-spin" /> Loading…</p>}
      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {notice && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-4 text-sm text-[var(--color-success)]">{notice}</p>}

      {reservation && (
        <>
          <header className="rounded-2xl border bg-[var(--color-surface)] p-6" style={{ borderColor: "var(--color-border)" }}>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">{reservation.reference}</p>
            <h1 className="mt-1 text-2xl font-extrabold text-[var(--color-text)]">{reservation.category.name}</h1>
            <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
              {new Date(reservation.starts_at).toLocaleString("en-GB", { weekday: "long", day: "2-digit", month: "long", hour: "2-digit", minute: "2-digit" })}
              {" – "}{new Date(reservation.ends_at).toLocaleString("en-GB", { weekday: "short", day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" })}
            </p>
            <p className="mt-3 text-sm font-semibold text-[var(--color-text)]">{reservation.status_label} · {reservation.payment_status_label}</p>
            <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
              {reservation.party_size} guests · {reservation.resource_mode === "venue" ? "Exclusive whole venue" : reservation.seating_area?.name || reservation.tables.map((table) => table.display_name).join(", ") || "Allocation pending"}
            </p>
            {reservation.special_requests && <p className="mt-3 rounded-xl bg-[var(--color-surface-secondary)] p-3 text-sm">“{reservation.special_requests}”</p>}
          </header>

          {reservation.financials && (
            <section className="rounded-2xl border bg-[var(--color-surface)] p-6" style={{ borderColor: "var(--color-border)" }}>
              <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Payment</h2>
              <dl className="mt-3 space-y-2 text-sm">
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Reservation total</dt><dd className="font-semibold">{money(reservation.financials.price_total)}</dd></div>
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Deposit ({Number(reservation.financials.deposit_percentage)}%)</dt><dd className="font-semibold">{money(reservation.financials.deposit_required)}</dd></div>
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Verified payments</dt><dd className="font-semibold">{money(reservation.financials.amount_paid)}</dd></div>
                <div className="flex justify-between border-t pt-2" style={{ borderColor: "var(--color-border)" }}><dt className="font-bold">Outstanding deposit</dt><dd className="font-bold">{money(reservation.financials.deposit_outstanding)}</dd></div>
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Remaining balance</dt><dd className="font-semibold">{money(reservation.financials.balance)}</dd></div>
              </dl>
              {reservation.can_pay_deposit && (
                <button type="button" onClick={() => act("deposit")} disabled={busy} className="mt-4 min-h-11 rounded-xl bg-[var(--color-accent)] px-5 text-sm font-bold text-white disabled:opacity-60">
                  Pay deposit
                </button>
              )}
            </section>
          )}

          <section className="space-y-3 rounded-2xl border bg-[var(--color-surface)] p-6" style={{ borderColor: "var(--color-border)" }}>
            <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Manage</h2>
            <label className="block text-sm font-semibold text-[var(--color-text)]">
              <span className="mb-1 block">Request a change</span>
              <textarea rows={2} value={message} onChange={(event) => setMessage(event.target.value)} placeholder="Tell us what you would like to change" className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
            </label>
            <div className="flex flex-wrap gap-2">
              <button type="button" onClick={() => act("modify")} disabled={busy || message.trim().length < 3} className="min-h-11 rounded-xl border border-[var(--color-border)] px-4 text-sm font-semibold disabled:opacity-50">Send request</button>
              {reservation.can_cancel && (
                <button type="button" onClick={() => act("cancel")} disabled={busy} className="min-h-11 rounded-xl bg-[var(--color-danger)] px-4 text-sm font-bold text-white disabled:opacity-60">Cancel reservation</button>
              )}
            </div>
            <p className="text-xs text-[var(--color-text-secondary)]">Cancellation eligibility follows the restaurant's cancellation window; any deposit refund is handled by our team.</p>
          </section>
        </>
      )}
    </main>
  );
}

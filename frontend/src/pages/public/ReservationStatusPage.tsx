import { useCallback, useEffect, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { AlertTriangle, CheckCircle2, Clock, Loader2, MapPin, Receipt, Users } from "lucide-react";
import customerApi from "@/lib/customerApi";
import type { ReservationRecord } from "@/types/reservations";
import TrackingTimeline from "@/components/customer/TrackingTimeline";

function money(value: string | undefined, currency = "GHS"): string {
  if (value === undefined) return "—";
  return `${currency === "GHS" ? "GH₵" : currency} ${Number(value).toFixed(2)}`;
}

function formatRange(reservation: ReservationRecord): string {
  const start = new Date(reservation.starts_at);
  const end = new Date(reservation.ends_at);
  const startText = start.toLocaleString("en-GB", { weekday: "short", day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" });
  const sameDay = start.toDateString() === end.toDateString();
  const endText = end.toLocaleString("en-GB", sameDay ? { hour: "2-digit", minute: "2-digit" } : { weekday: "short", day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" });
  return `${startText} – ${endText}`;
}

function statusTone(status: string): string {
  if (status === "confirmed") return "var(--color-success)";
  if (status === "awaiting_payment" || status === "pending") return "var(--color-warning)";
  if (["cancelled", "declined", "expired"].includes(status)) return "var(--color-danger)";
  return "var(--color-text-secondary)";
}

export default function ReservationStatusPage() {
  const { reference = "" } = useParams();
  const [searchParams, setSearchParams] = useSearchParams();
  const [token, setToken] = useState<string>(
    searchParams.get("token") || sessionStorage.getItem(`reservation_token_${reference}`) || "",
  );
  const [tokenInput, setTokenInput] = useState("");
  const [reservation, setReservation] = useState<ReservationRecord | null>(null);
  const [loading, setLoading] = useState(true);
  const [verifying, setVerifying] = useState(false);
  const [paying, setPaying] = useState(false);
  const [error, setError] = useState("");
  const [banner, setBanner] = useState("");
  const [showCancel, setShowCancel] = useState(false);
  const [cancelReason, setCancelReason] = useState("");
  const [cancelling, setCancelling] = useState(false);

  const load = useCallback(async (accessToken: string) => {
    setLoading(true);
    setError("");
    try {
      const { data } = await customerApi.get<{ data: ReservationRecord }>(`/reservations/${reference}`, { params: { token: accessToken } });
      setReservation(data.data);
      sessionStorage.setItem(`reservation_token_${reference}`, accessToken);
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      setError(e?.response?.data?.message || "We could not find that reservation with the supplied access token.");
      setReservation(null);
    } finally {
      setLoading(false);
    }
  }, [reference]);

  useEffect(() => {
    document.title = `Reservation ${reference} | Special Delicacies`;
    if (!token) {
      setLoading(false);
      return;
    }
    const gatewayReference = searchParams.get("reference");
    if (gatewayReference) {
      setVerifying(true);
      customerApi.post(`/reservations/${reference}/payment/verify`, {}, { params: { token, reference: gatewayReference } })
        .then((response) => {
          const updated = (response.data as { data: { reservation: ReservationRecord } }).data.reservation;
          setReservation(updated);
          setBanner("We checked your payment with the provider. The status below is the verified result.");
        })
        .catch(() => setBanner("We could not verify that payment yet. The reservation status below has not changed."))
        .finally(() => {
          setVerifying(false);
          setSearchParams({}, { replace: true });
          void load(token);
        });
      return;
    }
    void load(token);
  }, [load, reference, searchParams, setSearchParams, token]);

  const payDeposit = async () => {
    if (!reservation || !token) return;
    setPaying(true);
    setError("");
    try {
      const { data } = await customerApi.post<{ data: { checkout_url: string } }>(`/reservations/${reservation.reference}/deposit`, {}, { params: { token } });
      window.location.assign(data.data.checkout_url);
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      setError(e?.response?.data?.message || "We could not start the deposit payment. Please try again.");
      setPaying(false);
    }
  };

  const cancel = async () => {
    if (!reservation || !token) return;
    setCancelling(true);
    setError("");
    try {
      const { data } = await customerApi.post<{ data: ReservationRecord }>(`/reservations/${reservation.reference}/cancel`, { reason: cancelReason }, { params: { token } });
      setReservation(data.data);
      setShowCancel(false);
      setBanner("Your reservation has been cancelled.");
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      setError(e?.response?.data?.message || "We could not cancel the reservation.");
    } finally {
      setCancelling(false);
    }
  };

  if (!token) {
    return (
      <main className="mx-auto max-w-xl px-4 py-12 sm:px-6">
        <h1 className="text-2xl font-extrabold text-[var(--color-text)]">Reservation {reference}</h1>
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
          Enter the access token you received when the reservation was created. It is stored in this browser when you book here.
        </p>
        <form
          className="mt-4 space-y-3"
          onSubmit={(event) => {
            event.preventDefault();
            if (tokenInput.trim()) setToken(tokenInput.trim());
          }}
        >
          <label className="block text-sm font-semibold text-[var(--color-text)]">
            <span className="mb-1 block">Access token</span>
            <input value={tokenInput} onChange={(event) => setTokenInput(event.target.value)} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
          </label>
          <button type="submit" className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white">View reservation</button>
        </form>
        {error && <p role="alert" className="mt-3 rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}
      </main>
    );
  }

  return (
    <main className="mx-auto max-w-3xl px-4 py-10 sm:px-6">
      <Link to="/reservations" className="text-sm font-semibold text-[var(--color-accent)]">← Book another table</Link>

      {loading && (
        <div className="mt-6 flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
          <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" /> Loading your reservation…
        </div>
      )}
      {verifying && <p role="status" className="mt-4 rounded-xl bg-[var(--color-warning)]/10 p-3 text-sm text-[var(--color-warning)]">Verifying your deposit with the payment provider…</p>}

      {error && !reservation && (
        <div className="mt-6 rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">
          <p role="alert">{error}</p>
          <button type="button" onClick={() => { setToken(""); setTokenInput(""); }} className="mt-2 font-semibold underline">Use a different token</button>
        </div>
      )}

      {reservation && (
        <article className="mt-6 space-y-5">
          <header className="rounded-2xl border bg-[var(--color-surface)] p-6" style={{ borderColor: "var(--color-border)" }}>
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">Reservation {reservation.reference}</p>
                <h1 className="mt-1 text-2xl font-extrabold text-[var(--color-text)]">{reservation.category.name}</h1>
              </div>
              <span className="rounded-full px-3 py-1 text-xs font-bold" style={{ color: statusTone(reservation.status), background: "color-mix(in srgb, currentColor 12%, transparent)" }}>
                {reservation.status_label}
              </span>
            </div>

            <dl className="mt-4 grid gap-3 text-sm sm:grid-cols-2">
              <div className="flex items-start gap-2"><Clock className="mt-0.5 h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" /><div><dt className="text-xs text-[var(--color-text-secondary)]">When</dt><dd className="font-semibold text-[var(--color-text)]">{formatRange(reservation)}</dd></div></div>
              <div className="flex items-start gap-2"><Users className="mt-0.5 h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" /><div><dt className="text-xs text-[var(--color-text-secondary)]">Party size</dt><dd className="font-semibold text-[var(--color-text)]">{reservation.party_size} guests</dd></div></div>
              <div className="flex items-start gap-2"><MapPin className="mt-0.5 h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" /><div><dt className="text-xs text-[var(--color-text-secondary)]">Allocated</dt><dd className="font-semibold text-[var(--color-text)]">
                {reservation.resource_mode === "venue" ? "Exclusive whole venue" : reservation.seating_area ? reservation.seating_area.name : reservation.tables.map((table) => table.display_name).join(", ") || "To be confirmed"}
              </dd></div></div>
              <div className="flex items-start gap-2"><Receipt className="mt-0.5 h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" /><div><dt className="text-xs text-[var(--color-text-secondary)]">Contact</dt><dd className="font-semibold text-[var(--color-text)]">{reservation.contact.name} · {reservation.contact.phone}</dd></div></div>
            </dl>

            {reservation.special_requests && (
              <p className="mt-4 rounded-xl bg-[var(--color-surface-secondary)] p-3 text-sm text-[var(--color-text)]">“{reservation.special_requests}”</p>
            )}

            {reservation.status === "pending" && (
              <p className="mt-4 flex items-start gap-2 rounded-xl bg-[var(--color-warning)]/10 p-3 text-sm text-[var(--color-warning)]">
                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                This is a request awaiting our team's review. It is not confirmed yet.
              </p>
            )}
            {reservation.status === "awaiting_payment" && (
              <p className="mt-4 flex items-start gap-2 rounded-xl bg-[var(--color-warning)]/10 p-3 text-sm text-[var(--color-warning)]">
                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                Your table is temporarily held{reservation.hold_expires_at ? ` until ${new Date(reservation.hold_expires_at).toLocaleTimeString("en-GB", { hour: "2-digit", minute: "2-digit" })}` : ""}. Pay the deposit to confirm it.
              </p>
            )}
            {reservation.status === "confirmed" && (
              <p className="mt-4 flex items-start gap-2 rounded-xl bg-[var(--color-success)]/10 p-3 text-sm text-[var(--color-success)]">
                <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" /> Your reservation is confirmed.
              </p>
            )}
            {banner && <p role="status" className="mt-4 rounded-xl bg-[var(--color-surface-secondary)] p-3 text-sm text-[var(--color-text)]">{banner}</p>}
            {error && reservation && <p role="alert" className="mt-4 rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}
          </header>

          {reservation.financials && (
            <section className="rounded-2xl border bg-[var(--color-surface)] p-6" style={{ borderColor: "var(--color-border)" }}>
              <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Payment</h2>
              <dl className="mt-3 space-y-2 text-sm">
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Reservation total</dt><dd className="font-semibold">{money(reservation.financials.price_total, reservation.financials.currency)}</dd></div>
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Deposit ({Number(reservation.financials.deposit_percentage)}%)</dt><dd className="font-semibold">{money(reservation.financials.deposit_required, reservation.financials.currency)}</dd></div>
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Verified payments</dt><dd className="font-semibold">{money(reservation.financials.amount_paid, reservation.financials.currency)}</dd></div>
                <div className="flex justify-between border-t pt-2" style={{ borderColor: "var(--color-border)" }}><dt className="font-bold">Deposit outstanding</dt><dd className="font-bold">{money(reservation.financials.deposit_outstanding, reservation.financials.currency)}</dd></div>
                <div className="flex justify-between"><dt className="text-[var(--color-text-secondary)]">Remaining balance</dt><dd className="font-semibold">{money(reservation.financials.balance, reservation.financials.currency)}</dd></div>
              </dl>
              <p className="mt-3 text-xs text-[var(--color-text-secondary)]">Payment status: {reservation.payment_status_label}. A payment is only counted after the provider confirms it to our server.</p>

              {reservation.can_pay_deposit && (
                <button type="button" onClick={payDeposit} disabled={paying} className="mt-4 inline-flex min-h-11 items-center gap-2 rounded-xl bg-[var(--color-accent)] px-5 text-sm font-bold text-white disabled:opacity-60">
                  {paying && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />} Pay deposit
                </button>
              )}
            </section>
          )}

          <section className="rounded-2xl border bg-[var(--color-surface)] p-6" style={{ borderColor: "var(--color-border)" }}>
            <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Progress</h2>
            {reservation.next_step && <p className="mt-2 text-sm text-[var(--color-text)]">{reservation.next_step}</p>}
            <div className="mt-4">
              <TrackingTimeline events={reservation.timeline ?? []} emptyLabel="No milestones have been recorded yet." />
            </div>
          </section>

          {reservation.can_cancel && (
            <section className="rounded-2xl border bg-[var(--color-surface)] p-6" style={{ borderColor: "var(--color-border)" }}>
              {!showCancel ? (
                <button type="button" onClick={() => setShowCancel(true)} className="text-sm font-semibold text-[var(--color-danger)]">Cancel this reservation</button>
              ) : (
                <div className="space-y-3">
                  <label className="block text-sm font-semibold text-[var(--color-text)]">
                    <span className="mb-1 block">Reason (optional)</span>
                    <textarea rows={2} value={cancelReason} onChange={(event) => setCancelReason(event.target.value)} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
                  </label>
                  <div className="flex gap-2">
                    <button type="button" onClick={cancel} disabled={cancelling} className="min-h-11 rounded-xl bg-[var(--color-danger)] px-4 text-sm font-bold text-white disabled:opacity-60">
                      {cancelling ? "Cancelling…" : "Confirm cancellation"}
                    </button>
                    <button type="button" onClick={() => setShowCancel(false)} className="min-h-11 rounded-xl border border-[var(--color-border)] px-4 text-sm font-semibold">Keep reservation</button>
                  </div>
                  <p className="text-xs text-[var(--color-text-secondary)]">Deposit refunds follow the restaurant's cancellation policy; our team will confirm any refund separately.</p>
                </div>
              )}
            </section>
          )}

          <p className="text-xs text-[var(--color-text-secondary)]">
            Keep this page's link and access token private — they are what lets you view and manage this booking.
          </p>
        </article>
      )}
    </main>
  );
}

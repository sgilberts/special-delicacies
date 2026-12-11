import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { AlertCircle, CalendarDays, CheckCircle2, Clock, CreditCard, RefreshCw, Search, Users } from "lucide-react";
import LoadingSpinner from "@/components/public/LoadingSpinner";
import TrackingTimeline from "@/components/customer/TrackingTimeline";
import CopyButton from "@/components/ui/CopyButton";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import api from "@/lib/api";
import { formatCedis } from "@/lib/hospitality";
import type { ReservationRecord } from "@/types/reservations";

interface LookupSummary {
  reference: string;
  resource_mode: "table" | "seating_area" | "whole_venue";
  category: { name: string | null };
  party_size: number;
  starts_at: string;
  ends_at: string;
  tables: Array<{ display_name: string | null }>;
  seating_areas: Array<{ name: string | null }>;
  status: string;
  status_label: string;
  payment_status_label: string;
  next_step: string | null;
}

function statusTone(status: string): string {
  if (["confirmed", "completed"].includes(status)) return "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300";
  if (["cancelled", "declined", "expired"].includes(status)) return "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300";
  return "border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300";
}

function statusMessage(reservation: ReservationRecord): string {
  switch (reservation.status) {
    case "confirmed":
      return "Your booking is confirmed. We look forward to welcoming you.";
    case "awaiting_payment":
      return "Your table is being held. Pay the required deposit to confirm the reservation.";
    case "pending":
      return "Your request has been received and is awaiting review by our team. It is not confirmed yet.";
    case "declined":
      return reservation.decision_reason || "This reservation request was declined. Please contact the restaurant for alternatives.";
    case "cancelled":
      return reservation.cancellation_reason || "This reservation has been cancelled.";
    case "expired":
      return "This reservation hold has expired. Please make a new booking.";
    case "completed":
      return "This reservation has been completed. Thank you for dining with us.";
    default:
      return reservation.next_step || "We have your reservation on file.";
  }
}

export default function ReservationStatusPage() {
  const { reference = "" } = useParams();
  const [params] = useSearchParams();
  const [reservation, setReservation] = useState<ReservationRecord | null>(null);
  const [lookupResult, setLookupResult] = useState<LookupSummary | null>(null);
  const [lookupContact, setLookupContact] = useState("");
  const [lookupBusy, setLookupBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [paying, setPaying] = useState(false);
  const [verifying, setVerifying] = useState(false);
  const [cancelReason, setCancelReason] = useState("");
  const [showCancelPrompt, setShowCancelPrompt] = useState(false);

  const paymentRef = params.get("reference") || params.get("trxref") || "";

  const token = params.get("token")
    || (() => {
      try {
        return sessionStorage.getItem(`sd_reservation_${reference}`) ?? "";
      } catch {
        return "";
      }
    })();

  const loadReservation = useCallback(async () => {
    if (!token) {
      setLoading(false);
      return;
    }
    setLoading(true);
    setError("");
    try {
      const res = await api.get<{ data: ReservationRecord }>(`/reservations/${encodeURIComponent(reference)}`, { params: { token } });
      setReservation(res.data.data);
    } catch {
      setError("We could not open this reservation. Check the reference or verify with your phone number or email below.");
    } finally {
      setLoading(false);
    }
  }, [reference, token]);

  useEffect(() => {
    void loadReservation();
  }, [loadReservation]);

  // Verify deposit payment when returning from hosted checkout callback.
  useEffect(() => {
    if (!token || !paymentRef) return;
    setVerifying(true);
    api
      .post<{ data: { provider_status?: string | null; reservation: ReservationRecord } }>(
        `/reservations/${encodeURIComponent(reference)}/payment/verify`,
        { access_token: token },
        { params: { reference: paymentRef } },
      )
      .then((res) => {
        setReservation(res.data.data.reservation);
        setNotice(
          res.data.data.reservation.payment_status === "paid"
            ? "Deposit payment confirmed."
            : "Payment status refreshed from provider.",
        );
      })
      .catch(() => {
        setError("Could not confirm the deposit payment yet. You can retry verification or refresh.");
      })
      .finally(() => setVerifying(false));
  }, [paymentRef, reference, token]);

  async function submitLookup(event: FormEvent) {
    event.preventDefault();
    const cleaned = lookupContact.trim();
    if (!cleaned || !reference) return;
    setLookupBusy(true);
    setError("");
    setLookupResult(null);
    const isEmail = cleaned.includes("@");
    try {
      const res = await api.post<{ data: LookupSummary }>("/reservations/lookup", {
        reference,
        contact_email: isEmail ? cleaned : undefined,
        contact_phone: !isEmail ? cleaned : undefined,
      });
      setLookupResult(res.data.data);
    } catch (err: unknown) {
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(msg || "We could not find a booking matching that reference and contact.");
    } finally {
      setLookupBusy(false);
    }
  }

  async function payDeposit() {
    if (!reservation || !token) return;
    setPaying(true);
    setError("");
    try {
      const res = await api.post<{ data: { checkout_url?: string } }>(
        `/reservations/${encodeURIComponent(reservation.reference)}/deposit`,
        { access_token: token },
      );
      if (res.data.data?.checkout_url) {
        window.location.assign(res.data.data.checkout_url);
        return;
      }
      setError("Checkout link was not returned. Please try again.");
    } catch (err: unknown) {
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(msg || "Deposit payment could not be started online.");
    } finally {
      setPaying(false);
    }
  }

  async function cancelBooking(event?: FormEvent) {
    event?.preventDefault();
    if (!reservation || !token) return;
    setBusy(true);
    setError("");
    try {
      const res = await api.post<{ data: ReservationRecord }>(
        `/reservations/${encodeURIComponent(reservation.reference)}/cancel`,
        { access_token: token, reason: cancelReason.trim() || undefined },
      );
      setReservation(res.data.data);
      setShowCancelPrompt(false);
      setNotice("Reservation cancelled.");
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "This reservation could not be cancelled online.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <MotionPage className="max-w-3xl mx-auto px-4 py-10 md:py-12 space-y-6">
      {loading && <LoadingSpinner message="Loading reservation..." />}

      {!loading && !reservation && !lookupResult && (
        <div className="pub-card p-6 md:p-8 space-y-5 shadow-[var(--shadow-sm)]">
          <div className="flex items-start gap-3">
            <AlertCircle className="text-[var(--color-accent)] shrink-0 mt-0.5" size={24} />
            <div>
              <h1 className="font-display text-xl font-extrabold text-[var(--color-text)]">Look up reservation {reference}</h1>
              <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
                {error || "Enter the phone number or email address used when booking to check live reservation status."}
              </p>
            </div>
          </div>

          <form onSubmit={submitLookup} className="flex flex-col sm:flex-row gap-2.5">
            <input
              required
              value={lookupContact}
              onChange={(e) => setLookupContact(e.target.value)}
              placeholder="Phone number or email used for booking"
              aria-label="Booking phone or email"
              className="pub-input"
            />
            <button type="submit" disabled={lookupBusy} className="btn-accent shrink-0">
              <Search size={16} /> {lookupBusy ? "Checking..." : "Verify & View"}
            </button>
          </form>

          <div className="pt-1">
            <Link to="/reservations" className="btn-ghost inline-flex">Back to Reservations</Link>
          </div>
        </div>
      )}

      {lookupResult && !reservation && (
        <div className="pub-card p-6 md:p-8 shadow-[var(--shadow-sm)] space-y-5">
          <div className="flex flex-wrap items-start justify-between gap-4 border-b border-[var(--color-border)] pb-4">
            <div>
              <p className="text-xs font-bold uppercase tracking-[0.18em] text-[var(--color-accent)]">{lookupResult.category?.name || "Reservation"}</p>
              <div className="mt-1 flex flex-wrap items-center gap-3">
                <h1 className="font-display tabular-nums text-2xl font-extrabold text-[var(--color-text)]">{lookupResult.reference}</h1>
                <CopyButton value={lookupResult.reference} label="Copy Reference" />
              </div>
            </div>
            <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusTone(lookupResult.status)}`}>
              {lookupResult.status_label}
            </span>
          </div>
          <dl className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Party Size</dt>
              <dd className="mt-1 flex items-center gap-1.5 font-bold"><Users size={14} /> {lookupResult.party_size} guests</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date &amp; Time</dt>
              <dd className="mt-1 flex items-center gap-1.5 font-bold">
                <CalendarDays size={14} />
                {new Date(lookupResult.starts_at).toLocaleString()} – {new Date(lookupResult.ends_at).toLocaleTimeString()}
              </dd>
            </div>
          </dl>
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--color-border)] p-3.5 text-sm">
            <span className="font-semibold text-[var(--color-text)]">Payment Status</span>
            <span className="text-[var(--color-text-secondary)]">{lookupResult.payment_status_label}</span>
          </div>
          {lookupResult.next_step && (
            <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3.5 text-sm text-[var(--color-text)]">{lookupResult.next_step}</p>
          )}
          <Link to="/reservations" className="btn-accent inline-flex">Back to Reservations</Link>
        </div>
      )}

      {reservation && (
        <div className="pub-card p-6 md:p-8 shadow-[var(--shadow-sm)] space-y-6">
          <div className="flex flex-wrap items-start justify-between gap-4 border-b border-[var(--color-border)] pb-5">
            <div>
              <p className="text-xs font-bold uppercase tracking-[0.18em] text-[var(--color-accent)]">{reservation.category.name}</p>
              <div className="mt-1 flex flex-wrap items-center gap-3">
                <h1 className="font-display tabular-nums text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">{reservation.reference}</h1>
                <CopyButton value={reservation.reference} label="Copy Reference" />
              </div>
            </div>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => void loadReservation()}
                className="inline-flex h-8 w-8 items-center justify-center rounded-full border border-[var(--color-border)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
                aria-label="Refresh booking status"
              >
                <RefreshCw size={14} className={verifying ? "animate-spin" : ""} />
              </button>
              <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusTone(reservation.status)}`}>
                {reservation.status_label}
              </span>
            </div>
          </div>

          {notice && (
            <p role="status" className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3.5 text-sm text-emerald-700 dark:text-emerald-300">
              {notice}
            </p>
          )}
          {error && (
            <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">
              {error}
            </p>
          )}

          <div className={`flex items-start gap-2.5 rounded-xl border p-4 text-sm ${statusTone(reservation.status)}`}>
            {["confirmed", "completed"].includes(reservation.status)
              ? <CheckCircle2 size={18} className="mt-0.5 shrink-0" />
              : <Clock size={18} className="mt-0.5 shrink-0" />}
            <div>
              <p>{statusMessage(reservation)}</p>
              {reservation.hold_expires_at && reservation.status === "awaiting_payment" && (
                <p className="mt-1 text-xs font-semibold">Hold expires at {new Date(reservation.hold_expires_at).toLocaleString()}.</p>
              )}
            </div>
          </div>

          <dl className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Guest</dt>
              <dd className="mt-1 font-bold">{reservation.contact.name}</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Party Size</dt>
              <dd className="mt-1 flex items-center gap-1.5 font-bold"><Users size={14} /> {reservation.party_size} guests</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date &amp; Time</dt>
              <dd className="mt-1 flex items-center gap-1.5 font-bold">
                <CalendarDays size={14} />
                {new Date(reservation.starts_at).toLocaleString()} – {new Date(reservation.ends_at).toLocaleTimeString()}
              </dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                {reservation.resource_mode === "venue" ? "Booking" : reservation.resource_mode === "table" ? "Tables" : "Seating Areas"}
              </dt>
              <dd className="mt-1 font-bold">
                {reservation.resource_mode === "venue"
                  ? "Whole venue"
                  : reservation.resource_mode === "table"
                    ? reservation.tables.map((table) => table.display_name).filter(Boolean).join(", ") || "Allocated by the restaurant"
                    : reservation.seating_areas?.map((area) => area.name).filter(Boolean).join(", ") || "Allocated by the restaurant"}
              </dd>
            </div>
          </dl>

          <div className="rounded-xl border border-[var(--color-border)] p-4 space-y-3 text-sm">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <span className="font-semibold text-[var(--color-text)]">Payment Status</span>
              <span className="font-bold text-[var(--color-accent)]">{reservation.payment_status_label}</span>
            </div>
            {reservation.financials && (
              <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 pt-2 border-t border-[var(--color-border)] text-xs">
                <div>
                  <p className="text-[var(--color-text-secondary)]">Estimated Total</p>
                  <p className="font-bold tabular-nums">{formatCedis(reservation.financials.price_total)}</p>
                </div>
                <div>
                  <p className="text-[var(--color-text-secondary)]">Deposit Required ({reservation.financials.deposit_percentage}%)</p>
                  <p className="font-bold tabular-nums">{formatCedis(reservation.financials.deposit_required)}</p>
                </div>
                <div>
                  <p className="text-[var(--color-text-secondary)]">Amount Paid</p>
                  <p className="font-bold tabular-nums text-emerald-600 dark:text-emerald-400">{formatCedis(reservation.financials.amount_paid)}</p>
                </div>
                <div>
                  <p className="text-[var(--color-text-secondary)]">Deposit Due</p>
                  <p className="font-bold tabular-nums text-[var(--color-accent)]">{formatCedis(reservation.financials.deposit_outstanding)}</p>
                </div>
              </div>
            )}
          </div>

          {reservation.special_requests && (
            <p className="rounded-xl bg-[var(--color-surface-secondary)] p-4 text-sm text-[var(--color-text)]">
              <strong className="font-bold">Notes:</strong> {reservation.special_requests}
            </p>
          )}

          {reservation.timeline && reservation.timeline.length > 0 && (
            <div className="border-t border-[var(--color-border)] pt-4">
              <p className="mb-3 text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Reservation Progress</p>
              <TrackingTimeline events={reservation.timeline} label="Reservation progress" />
            </div>
          )}

          {showCancelPrompt && (
            <form onSubmit={cancelBooking} className="rounded-2xl border border-rose-500/30 bg-rose-500/5 p-4 space-y-3">
              <p className="text-sm font-bold text-[var(--color-text)]">Cancel this reservation?</p>
              <input
                value={cancelReason}
                onChange={(e) => setCancelReason(e.target.value)}
                placeholder="Optional cancellation reason"
                className="pub-input"
              />
              <div className="flex flex-wrap gap-2">
                <button type="submit" disabled={busy} className="btn-accent !bg-rose-600 hover:!bg-rose-700">
                  {busy ? "Cancelling..." : "Confirm Cancellation"}
                </button>
                <button type="button" onClick={() => setShowCancelPrompt(false)} className="btn-ghost">Keep Booking</button>
              </div>
            </form>
          )}

          <div className="flex flex-wrap gap-3 pt-2">
            {reservation.can_pay_deposit && token && (
              <button type="button" onClick={() => void payDeposit()} disabled={paying} className="btn-accent">
                <CreditCard size={16} /> {paying ? "Opening Payment..." : "Pay Deposit Online"}
              </button>
            )}
            <Link to="/reservations" className="btn-ghost">Book Another</Link>
            {reservation.can_cancel && ["pending", "awaiting_payment", "confirmed"].includes(reservation.status) && !showCancelPrompt && (
              <button type="button" onClick={() => setShowCancelPrompt(true)} disabled={busy} className="btn-ghost !text-[var(--color-danger)]">
                Cancel Reservation
              </button>
            )}
          </div>
        </div>
      )}
    </MotionPage>
  );
}

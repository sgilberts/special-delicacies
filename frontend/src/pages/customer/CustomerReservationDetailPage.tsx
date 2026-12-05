import { useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import customerApi from "@/lib/customerApi";
import CopyButton from "@/components/ui/CopyButton";
import type { ReservationRecord } from "@/types/reservations";

function statusTone(status: string): string {
  if (["confirmed", "completed"].includes(status)) return "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300";
  if (["cancelled", "declined", "expired"].includes(status)) return "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300";
  return "border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300";
}

/** Repeat the date on the end only when the booking runs into another day. */
function formatRange(record: ReservationRecord): string {
  const start = new Date(record.starts_at);
  const end = new Date(record.ends_at);
  const sameDay = start.toDateString() === end.toDateString();
  const startText = start.toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" });
  const endText = sameDay
    ? end.toLocaleTimeString(undefined, { timeStyle: "short" })
    : end.toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" });
  return `${startText} – ${endText}`;
}

export default function CustomerReservationDetailPage() {
  const { reference } = useParams();
  const [record, setRecord] = useState<ReservationRecord | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [cancelling, setCancelling] = useState(false);

  useEffect(() => {
    if (!reference) return;
    customerApi
      .get<{ data: ReservationRecord }>(`/customer/reservations/${encodeURIComponent(reference)}`)
      .then((res) => setRecord(res.data.data))
      .catch(() => setError("This reservation could not be loaded."))
      .finally(() => setLoading(false));
  }, [reference]);

  const cancelBooking = async () => {
    if (!record) return;
    setError("");
    setCancelling(true);
    try {
      const res = await customerApi.post<{ data: ReservationRecord }>(`/customer/reservations/${encodeURIComponent(record.reference)}/cancel`);
      setRecord(res.data.data);
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "This reservation could not be cancelled online.");
    } finally {
      setCancelling(false);
    }
  };

  const resources = record?.resource_mode === "table"
    ? record.tables.map((table) => table.display_name).filter(Boolean).join(", ")
    : record?.seating_areas?.map((area) => area.name).filter(Boolean).join(", ");

  return (
    <div className="mx-auto max-w-3xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account/reservations" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to reservations
      </Link>

      {error && <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300">{error}</p>}

      {loading ? (
        <p className="text-sm text-[var(--color-text-secondary)]">Loading reservation…</p>
      ) : !record ? (
        <p className="text-sm text-rose-500">Reservation not found.</p>
      ) : (
        <div className="pub-card space-y-5 p-6 sm:p-7">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--color-border)] pb-4">
            <div className="flex flex-wrap items-center gap-2.5">
              <h1 className="font-display tabular-nums text-2xl font-extrabold text-[var(--color-text)]">{record.reference}</h1>
              <CopyButton value={record.reference} label="Copy Reference" />
            </div>
            <span className={`inline-flex items-center rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusTone(record.status)}`}>
              {record.status_label}
            </span>
          </div>
          <div className="grid gap-3 text-sm sm:grid-cols-2 text-[var(--color-text-secondary)]">
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Category</strong>
              <span className="font-bold text-[var(--color-text)]">{record.category.name}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">{record.resource_mode === "venue" ? "Booking" : "Seating"}</strong>
              <span className="font-bold text-[var(--color-text)]">{record.resource_mode === "venue" ? "Whole venue" : resources || "Allocated by the restaurant"}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Party Size</strong>
              <span className="font-bold text-[var(--color-text)]">{record.party_size} guests</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Date &amp; Time</strong>
              <span className="font-bold text-[var(--color-text)]">{formatRange(record)}</span>
            </div>
          </div>
          <p className="rounded-xl border border-[var(--color-border)] p-3.5 text-sm">
            <strong className="font-bold">Payment:</strong> {record.payment_status_label}
            {record.status === "awaiting_payment" && record.hold_expires_at && (
              <span className="mt-1 block text-xs font-bold text-amber-600 dark:text-amber-400">
                This booking is held until {new Date(record.hold_expires_at).toLocaleString()}.
              </span>
            )}
          </p>
          {record.special_requests && (
            <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3.5 text-sm text-[var(--color-text)]">
              Requests: {record.special_requests}
            </p>
          )}
          {record.can_cancel && (
            <button
              type="button"
              onClick={() => void cancelBooking()}
              disabled={cancelling}
              className="btn-ghost !text-rose-500 !border-rose-500/40"
            >
              {cancelling ? "Cancelling…" : "Cancel Reservation"}
            </button>
          )}
        </div>
      )}
    </div>
  );
}

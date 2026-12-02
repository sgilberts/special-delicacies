import { useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { getOrderStatusMeta } from "@/lib/hospitality";
import type { ReservationRecord } from "@/types/api";

export default function CustomerReservationDetailPage() {
  const { reference } = useParams();
  const [record, setRecord] = useState<ReservationRecord | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    if (!reference) return;
    customerApi
      .get<{ data: ReservationRecord }>(`/customer/reservations/${encodeURIComponent(reference)}`)
      .then((res) => setRecord(res.data.data))
      .finally(() => setLoading(false));
  }, [reference]);

  const cancelBooking = async () => {
    if (!record) return;
    const res = await customerApi.post<{ data: ReservationRecord }>(`/reservations/${encodeURIComponent(record.reference)}/cancel`);
    setRecord(res.data.data);
  };

  const meta = getOrderStatusMeta(record?.status);

  return (
    <div className="mx-auto max-w-3xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account/reservations" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to reservations
      </Link>

      {loading ? (
        <p className="text-sm text-[var(--color-text-secondary)]">Loading reservation…</p>
      ) : !record ? (
        <p className="text-sm text-rose-500">Reservation not found.</p>
      ) : (
        <div className="pub-card space-y-5 p-6 sm:p-7">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--color-border)] pb-4">
            <h1 className="font-display tabular-nums text-2xl font-extrabold text-[var(--color-text)]">{record.reference}</h1>
            <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${meta.badgeClass}`}>
              <span className="h-1.5 w-1.5 rounded-full" style={{ background: meta.dotColor }} />
              {record.status}
            </span>
          </div>
          <div className="grid gap-3 text-sm sm:grid-cols-2 text-[var(--color-text-secondary)]">
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Category</strong>
              <span className="font-bold text-[var(--color-text)]">{record.category_name}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Seating</strong>
              <span className="font-bold text-[var(--color-text)]">{record.seating_area_name}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Party Size</strong>
              <span className="font-bold text-[var(--color-text)]">{record.party_size} guests</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Date &amp; Time</strong>
              <span className="font-bold text-[var(--color-text)]">{new Date(record.starts_at).toLocaleString()}</span>
            </div>
          </div>
          {record.special_requests && (
            <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3.5 text-sm text-[var(--color-text)]">
              Requests: {record.special_requests}
            </p>
          )}
          {record.status !== "cancelled" && (
            <button type="button" onClick={() => void cancelBooking()} className="btn-ghost !text-rose-500 !border-rose-500/40">
              Cancel Reservation
            </button>
          )}
        </div>
      )}
    </div>
  );
}

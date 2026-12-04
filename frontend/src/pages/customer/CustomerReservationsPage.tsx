import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Calendar, Plus } from "lucide-react";
import CopyReference from "@/components/ui/CopyReference";
import customerApi from "@/lib/customerApi";
import { getOrderStatusMeta } from "@/lib/hospitality";
import type { ReservationRecord } from "@/types/api";

export default function CustomerReservationsPage() {
  const [items, setItems] = useState<ReservationRecord[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    customerApi
      .get<{ data: ReservationRecord[] }>("/customer/reservations")
      .then((res) => setItems(res.data.data || []))
      .finally(() => setLoading(false));
  }, []);

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
            <ArrowLeft className="h-4 w-4" /> Back to account
          </Link>
          <h1 className="font-display mt-2 text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">My Reservations</h1>
        </div>
        <Link to="/reservations" className="btn-accent no-underline">
          <Plus className="h-4 w-4" /> New Reservation
        </Link>
      </div>

      {loading ? (
        <p className="text-sm text-[var(--color-text-secondary)]">Loading reservations…</p>
      ) : items.length === 0 ? (
        <div className="pub-card p-10 text-center">
          <Calendar className="mx-auto h-9 w-9 text-[var(--color-accent)]" />
          <p className="mt-2 font-bold text-[var(--color-text)]">No reservations yet</p>
          <Link to="/reservations" className="mt-3 inline-block text-sm font-bold no-underline text-[var(--color-accent)]">
            Book a table →
          </Link>
        </div>
      ) : (
        <div className="space-y-3">
          {items.map((r) => {
            const meta = getOrderStatusMeta(r.status);
            return (
              <div key={r.id} className="pub-card pub-card-hover flex flex-wrap items-center justify-between gap-3 p-5">
                <div>
                  <p className="font-display font-bold text-[var(--color-text)]">{r.reference} · {r.category_name}</p>
                  <p className="mt-0.5 text-sm text-[var(--color-text-secondary)]">
                    {r.party_size} guests · {r.seating_area_name} · {new Date(r.starts_at).toLocaleString()}
                  </p>
                  <div className="mt-2 flex flex-wrap items-center gap-2">
                    <CopyReference value={r.reference} label="Copy reference" />
                    <Link
                      to={`/account/reservations/${encodeURIComponent(r.reference)}`}
                      className="text-xs font-bold no-underline text-[var(--color-accent)] hover:underline"
                    >
                      Open reservation →
                    </Link>
                  </div>
                </div>
                <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase tracking-wider ${meta.badgeClass}`}>
                  <span className="h-1.5 w-1.5 rounded-full" style={{ background: meta.dotColor }} />
                  {r.status}
                </span>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}

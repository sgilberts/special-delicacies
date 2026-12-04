import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Calendar, Plus } from "lucide-react";
import customerApi from "@/lib/customerApi";
import CopyButton from "@/components/ui/CopyButton";
import type { ReservationRecord } from "@/types/reservations";

function statusTone(status: string): string {
  if (["confirmed", "completed"].includes(status)) return "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300";
  if (["cancelled", "declined", "expired"].includes(status)) return "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300";
  return "border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300";
}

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
            const resources = r.resource_mode === "table"
              ? r.tables.map((table) => table.display_name).filter(Boolean).join(", ")
              : r.seating_areas?.map((area) => area.name).filter(Boolean).join(", ");
            return (
              <div key={r.id} className="pub-card flex flex-wrap items-center justify-between gap-3 p-5">
                <div>
                  <div className="flex flex-wrap items-center gap-2">
                    <Link to={`/account/reservations/${encodeURIComponent(r.reference)}`} className="font-display font-bold tabular-nums text-[var(--color-text)] no-underline hover:text-[var(--color-accent)]">
                      {r.reference}
                    </Link>
                    <CopyButton value={r.reference} label="Copy" />
                    <span className={`inline-flex items-center rounded-full border px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider ${statusTone(r.status)}`}>
                      {r.status_label}
                    </span>
                  </div>
                  <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
                    {r.category.name} · {r.party_size} guests{resources ? ` · ${resources}` : ""} · {new Date(r.starts_at).toLocaleString()}
                  </p>
                </div>
                <Link to={`/account/reservations/${encodeURIComponent(r.reference)}`} className="btn-ghost !min-h-9 !px-3.5 !text-xs no-underline">
                  Open
                </Link>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}

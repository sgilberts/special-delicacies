import { useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import type { CateringRequestRecord } from "@/types/api";

export default function CustomerCateringDetailPage() {
  const { reference } = useParams();
  const [record, setRecord] = useState<CateringRequestRecord | null>(null);

  useEffect(() => {
    if (!reference) return;
    customerApi.post<{ data: CateringRequestRecord }>("/catering/lookup", { reference }).then((res) => setRecord(res.data.data));
  }, [reference]);

  const meta = getOrderStatusMeta(record?.status);

  return (
    <div className="mx-auto max-w-3xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account/catering" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to catering
      </Link>
      {record ? (
        <div className="pub-card space-y-5 p-6 sm:p-7">
          <div className="flex items-center justify-between border-b border-[var(--color-border)] pb-4">
            <h1 className="font-display tabular-nums text-2xl font-extrabold text-[var(--color-text)]">{record.reference}</h1>
            <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${meta.badgeClass}`}>
              <span className="h-1.5 w-1.5 rounded-full" style={{ background: meta.dotColor }} />
              {record.status}
            </span>
          </div>
          <div className="grid gap-3 text-sm sm:grid-cols-2 text-[var(--color-text-secondary)]">
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Event</strong>
              <span className="font-bold text-[var(--color-text)]">{record.event_type}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Date</strong>
              <span className="font-bold text-[var(--color-text)]">{record.event_date}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Guests</strong>
              <span className="font-bold tabular-nums text-[var(--color-text)]">{record.guest_count}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Service Style</strong>
              <span className="font-bold text-[var(--color-text)]">{record.service_style}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Venue</strong>
              <span className="font-bold text-[var(--color-text)]">{record.venue_address}</span>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <strong className="block text-[11px] uppercase tracking-wider">Budget Estimate</strong>
              <span className="font-bold tabular-nums text-[var(--color-accent)]">{formatCedis(record.budget_estimate)}</span>
            </div>
          </div>
          {record.notes && <p className="rounded-xl bg-[var(--color-surface-secondary)] p-3.5 text-sm text-[var(--color-text)]">{record.notes}</p>}
        </div>
      ) : (
        <p className="text-sm text-[var(--color-text-secondary)]">Loading catering details…</p>
      )}
    </div>
  );
}

import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Plus } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { getOrderStatusMeta } from "@/lib/hospitality";
import type { CateringRequestRecord } from "@/types/api";

export default function CustomerCateringPage() {
  const [items, setItems] = useState<CateringRequestRecord[]>([]);

  useEffect(() => {
    customerApi.get<{ data: CateringRequestRecord[] }>("/customer/catering").then((res) => setItems(res.data.data || []));
  }, []);

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
            <ArrowLeft className="h-4 w-4" /> Back to account
          </Link>
          <h1 className="font-display mt-2 text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">My Catering Enquiries</h1>
        </div>
        <Link to="/catering" className="btn-accent no-underline">
          <Plus className="h-4 w-4" /> Request Catering
        </Link>
      </div>

      <div className="space-y-3">
        {items.map((c) => {
          const meta = getOrderStatusMeta(c.status);
          return (
            <Link
              key={c.id}
              to={`/account/catering/${encodeURIComponent(c.reference)}`}
              className="pub-card pub-card-hover flex flex-wrap items-center justify-between gap-3 p-5 no-underline"
            >
              <div>
                <p className="font-display font-bold text-[var(--color-text)]">{c.reference} · {c.event_type}</p>
                <p className="mt-0.5 text-sm text-[var(--color-text-secondary)]">
                  {c.event_date} · {c.guest_count} guests · {c.venue_address}
                </p>
              </div>
              <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${meta.badgeClass}`}>
                <span className="h-1.5 w-1.5 rounded-full" style={{ background: meta.dotColor }} />
                {c.status}
              </span>
            </Link>
          );
        })}
      </div>
    </div>
  );
}

import { useEffect, useState, type FormEvent } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { PackageSearch, Search } from "lucide-react";
import TrackingTimeline from "@/components/customer/TrackingTimeline";
import ThemeToggle from "@/components/public/ThemeToggle";
import api from "@/lib/api";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import type { TrackingTimelineEvent } from "@/types/tracking";

interface TrackPayload {
  order: {
    order_number: string;
    order_type: string;
    status: string;
    total_amount: number;
    customer_name: string;
    items: Array<{ id: number; name: string; quantity: number; line_total: number }>;
  };
  timeline: TrackingTimelineEvent[];
}

export default function OrderTrackingPage() {
  const [params] = useSearchParams();
  const [orderNumber, setOrderNumber] = useState(params.get("order") || "SD-20261201-101");
  const [data, setData] = useState<TrackPayload | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);

  async function lookup(num: string) {
    if (!num.trim()) return;
    setLoading(true);
    setError("");
    try {
      const res = await api.get<{ data: TrackPayload }>(`/orders/track/${encodeURIComponent(num.trim())}`);
      setData(res.data.data);
    } catch {
      setData(null);
      setError("Order number not found. Try SD-20261201-101.");
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    void lookup(orderNumber);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function submit(e: FormEvent) {
    e.preventDefault();
    void lookup(orderNumber);
  }

  const statusMeta = getOrderStatusMeta(data?.order.status);

  return (
    <div className="min-h-screen bg-[var(--color-background)] px-4 py-8 md:py-12">
      <div className="max-w-3xl mx-auto space-y-6">
        <div className="flex items-center justify-between gap-3">
          <div className="flex items-center gap-3">
            <span className="grid h-10 w-10 place-items-center rounded-xl text-white" style={{ background: "var(--gradient-sunset-spice)" }}>
              <PackageSearch size={19} />
            </span>
            <h1 className="font-display text-2xl font-extrabold text-[var(--color-text)]">Track Your Order</h1>
          </div>
          <div className="flex items-center gap-2">
            <ThemeToggle />
            <Link to="/" className="btn-ghost text-sm">Home</Link>
          </div>
        </div>

        <form onSubmit={submit} className="flex flex-col sm:flex-row gap-2.5">
          <input value={orderNumber} onChange={(e) => setOrderNumber(e.target.value)} placeholder="SD-20261201-101" className="pub-input" />
          <button type="submit" disabled={loading} className="btn-accent shrink-0">
            <Search size={16} /> {loading ? "Checking..." : "Track Order"}
          </button>
        </form>

        {error && <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-700 dark:text-rose-300">{error}</p>}

        {data && (
          <div className="pub-card p-6 md:p-7 shadow-[var(--shadow-sm)] space-y-6">
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--color-border)] pb-4">
              <div>
                <h2 className="font-display tabular-nums text-xl font-extrabold">{data.order.order_number}</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">
                  {data.order.customer_name} · {data.order.order_type.replace("_", " ")}
                </p>
              </div>
              <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusMeta.badgeClass}`}>
                <span className="h-1.5 w-1.5 rounded-full" style={{ background: statusMeta.dotColor }} />
                {statusMeta.label}
              </span>
            </div>

            <TrackingTimeline events={data.timeline} label="Order progress" />

            <div className="border-t border-[var(--color-border)] pt-4">
              <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)] mb-3">Order Items</p>
              <ul className="space-y-2 text-sm">
                {data.order.items.map((item) => (
                  <li key={item.id} className="flex justify-between">
                    <span className="font-medium">{item.quantity}× {item.name}</span>
                    <span className="tabular-nums font-semibold">{formatCedis(item.line_total)}</span>
                  </li>
                ))}
              </ul>
              <div className="mt-4 flex justify-between font-extrabold text-base border-t border-[var(--color-border)] pt-3">
                <span>Total</span>
                <span className="tabular-nums text-[var(--color-accent)]">{formatCedis(data.order.total_amount)}</span>
              </div>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

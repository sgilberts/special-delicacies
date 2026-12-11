import { useEffect, useState, type FormEvent } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { ArrowLeft, PackageSearch, Search } from "lucide-react";
import TrackingTimeline from "@/components/customer/TrackingTimeline";
import CopyButton from "@/components/ui/CopyButton";
import ThemeToggle from "@/components/public/ThemeToggle";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import api from "@/lib/api";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";
import type { TrackingTimelineEvent } from "@/types/tracking";

/**
 * The public tracking endpoint returns a flat, privacy-safe projection of one
 * order: no internal id, customer contact details, address or staff identity.
 */
interface TrackPayload {
  order_number: string;
  order_type: string;
  status: string;
  total: number | string;
  grand_total?: number | string | null;
  created_at?: string | null;
  items: Array<{ item_name: string; quantity: number }>;
  timeline: TrackingTimelineEvent[];
  next_step?: string | null;
  table?: { table_number?: string | null } | null;
  delivery_zone?: { name?: string | null } | null;
}

export default function OrderTrackingPage() {
  const [params] = useSearchParams();
  // Notification deep links carry ?order_number=, public links carry ?order=.
  const requestedReference = params.get("order") ?? params.get("order_number") ?? "";
  const [orderNumber, setOrderNumber] = useState(requestedReference);
  const [data, setData] = useState<TrackPayload | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);

  async function lookup(num: string) {
    const reference = num.trim();
    if (!reference) return;
    setLoading(true);
    setError("");
    try {
      const res = await api.get<{ data: TrackPayload }>(`/orders/track/${encodeURIComponent(reference)}`);
      setData(res.data.data);
    } catch (err) {
      setData(null);
      const status = (err as { response?: { status?: number } }).response?.status;
      setError(
        status === 404
          ? "We could not find an order with that reference. Check the order number on your receipt or confirmation message and try again."
          : "We could not reach order tracking just now. Please check your connection and try again.",
      );
    } finally {
      setLoading(false);
    }
  }

  // Only look up a reference the visitor actually supplied in the URL. The old
  // page auto-searched a hardcoded example number and showed a false "not found".
  useEffect(() => {
    const initial = params.get("order") ?? params.get("order_number");
    if (initial?.trim()) void lookup(initial);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function submit(e: FormEvent) {
    e.preventDefault();
    void lookup(orderNumber);
  }

  const statusMeta = getOrderStatusMeta(data?.status);
  const context = data?.table?.table_number
    ? `Table ${data.table.table_number}`
    : data?.delivery_zone?.name
      ? `Delivery · ${data.delivery_zone.name}`
      : null;

  return (
    <div className="min-h-screen bg-[var(--color-background)]">
      <header className="sd-glass-bar sticky top-0 z-30 border-b border-[var(--color-border)] px-4 md:px-8 h-16 flex items-center justify-between gap-3">
        <Link to="/" className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-text)] no-underline hover:text-[var(--color-accent)]">
          <ArrowLeft size={16} /> Home
        </Link>
        <div className="flex items-center gap-2">
          <span className="grid h-8 w-8 place-items-center rounded-lg text-white" style={{ background: "var(--gradient-sunset-spice)" }}>
            <PackageSearch size={16} />
          </span>
          <span className="font-display text-sm font-extrabold text-[var(--color-text)]">Track Order</span>
        </div>
        <ThemeToggle />
      </header>

      <MotionPage className="max-w-3xl mx-auto px-4 py-8 md:py-10 space-y-6">
        <div>
          <h1 className="font-display text-2xl font-extrabold text-[var(--color-text)]">Track Your Order</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Live kitchen, rider, and fulfilment status.</p>
        </div>

        <form onSubmit={submit} className="flex flex-col sm:flex-row gap-2.5">
          <label className="sr-only" htmlFor="order-tracking-reference">Order number</label>
          <input
            id="order-tracking-reference"
            value={orderNumber}
            onChange={(e) => setOrderNumber(e.target.value)}
            placeholder="Enter your order number"
            autoComplete="off"
            className="pub-input"
          />
          <button type="submit" disabled={loading || !orderNumber.trim()} className="btn-accent shrink-0">
            <Search size={16} /> {loading ? "Checking..." : "Track Order"}
          </button>
        </form>

        {error && <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-700 dark:text-rose-300">{error}</p>}

        {!data && !error && !loading && (
          <div className="pub-card p-8 text-center">
            <p className="font-display text-lg font-extrabold text-[var(--color-text)]">Enter your order number</p>
            <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
              Your order number appears on the confirmation page and on the receipt from your order.
            </p>
          </div>
        )}

        {data && (
          <div className="pub-card p-6 md:p-7 shadow-[var(--shadow-sm)] space-y-6">
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--color-border)] pb-4">
              <div>
                <h2 className="font-display tabular-nums text-xl font-extrabold">{data.order_number}</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">
                  {data.order_type.replace("_", " ")}
                  {context ? ` · ${context}` : ""}
                </p>
                <div className="mt-2">
                  <CopyButton value={data.order_number} label="Copy Reference" />
                </div>
              </div>
              <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusMeta.badgeClass}`}>
                <span className="h-1.5 w-1.5 rounded-full" style={{ background: statusMeta.dotColor }} />
                {statusMeta.label}
              </span>
            </div>

            <TrackingTimeline events={data.timeline ?? []} label="Order progress" />

            {data.next_step && (
              <p className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3.5 text-sm text-[var(--color-text)]">
                Next: {data.next_step}
              </p>
            )}

            <div className="border-t border-[var(--color-border)] pt-4">
              <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)] mb-3">Order Items</p>
              {data.items?.length ? (
                <ul className="space-y-2 text-sm">
                  {data.items.map((item, index) => (
                    <li key={`${item.item_name}-${index}`} className="flex justify-between gap-3">
                      <span className="font-medium">{item.quantity}× {item.item_name}</span>
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="text-sm text-[var(--color-text-secondary)]">No item lines are available for this order.</p>
              )}
              <div className="mt-4 flex justify-between font-extrabold text-base border-t border-[var(--color-border)] pt-3">
                <span>Total</span>
                <span className="tabular-nums text-[var(--color-accent)]">{formatCedis(data.grand_total ?? data.total)}</span>
              </div>
            </div>
          </div>
        )}
      </MotionPage>
    </div>
  );
}

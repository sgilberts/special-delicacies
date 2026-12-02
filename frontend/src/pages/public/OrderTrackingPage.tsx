import { useCallback, useEffect, useState } from "react";
import type { FormEvent } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { LoaderCircle, MapPin, Search } from "lucide-react";
import api from "@/lib/api";
import echo from "@/lib/echo";
import type { ApiResponse, PaymentDetails } from "@/types/api";
import type { TrackingTimelineEvent } from "@/types/tracking";
import TrackingTimeline from "@/components/customer/TrackingTimeline";
import PageHeader from "@/components/public/PageHeader";

interface TrackedOrder {
  order_number: string;
  tracking_channel: string;
  order_type: string;
  status: string;
  total: string;
  payment_details: PaymentDetails;
  items: Array<{ item_name: string; quantity: number }>;
  table: { table_number: string } | null;
  delivery_zone: { name: string } | null;
  created_at: string;
  status_history: Array<{ status: string; created_at: string }>;
  // Phase 18: the authoritative milestone timeline and the next step.
  timeline?: TrackingTimelineEvent[];
  next_step?: string | null;
  // Phase 17: coarse operational milestones only.
  production_progress?: {
    order_number: string;
    milestones: Array<{
      reference: string;
      fulfilment_method: string;
      fulfilment_date: string | null;
      milestone: string | null;
      ready: boolean;
      fulfilled: boolean;
      out_for_delivery: boolean;
    }>;
  };
}

const kitchenMilestones: Record<string, string> = {
  production_queued: "Queued for the kitchen",
  order_accepted: "Order accepted",
  preparation_started: "Preparation started",
  preparation_completed: "Preparation completed",
  being_packaged: "Being packaged",
  ready_for_collection: "Ready for collection",
  ready_for_dispatch: "Ready for dispatch",
  fulfilled: "Fulfilled",
  cancelled: "Cancelled",
  in_progress: "In progress",
};

export default function OrderTrackingPage() {
  const [params] = useSearchParams();
  const [reference, setReference] = useState(params.get("order_number") || "");
  const [order, setOrder] = useState<TrackedOrder | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");

  const track = useCallback(async (value: string) => {
    const orderNumber = value.trim();
    if (!orderNumber) return;
    setLoading(true);
    setError("");
    try {
      const response = await api.get<ApiResponse<TrackedOrder>>(`/orders/track/${encodeURIComponent(orderNumber)}`);
      if (!response.data.success) throw new Error(response.data.message || "Order not found.");
      setOrder(response.data.data);
      setReference(response.data.data.order_number);
    } catch (cause) {
      setOrder(null);
      setError((cause as { response?: { data?: { message?: string } }; message?: string })?.response?.data?.message || "We could not find that order. Check the reference and try again.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    document.title = "Track Your Order | Special Delicacies";
    const initial = params.get("order_number");
    if (initial) void track(initial);
  // Load only when the route's initial order number changes.
  }, [params, track]);

  useEffect(() => {
    if (!order?.tracking_channel) return;
    const channelName = order.tracking_channel;
    const channel = echo.channel(channelName);
    const refresh = () => { void track(order.order_number); };
    channel.listen(".order.tracking.updated", refresh);
    // Polling recovers any updates missed while the socket was disconnected.
    const timer = window.setInterval(refresh, 30_000);
    const onVisible = () => { if (document.visibilityState === "visible") refresh(); };
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener("visibilitychange", onVisible);
      echo.leaveChannel(channelName);
    };
  }, [order?.order_number, order?.tracking_channel, track]);

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    void track(reference);
  };

  return (
    <div className="flex min-h-screen flex-col bg-[var(--color-background)] text-[var(--color-text)]">
      <PageHeader
        eyebrow="Order status"
        title="Track your order"
        subtitle="Enter the order reference from your confirmation to follow live kitchen and delivery progress."
        align="start"
      />

      <section className="sd-section-tight flex-1">
        <div className="sd-container">
          <div className="mx-auto w-full max-w-2xl space-y-5">
            <div className="sd-panel">
              <form onSubmit={submit} className="flex flex-col gap-2 sm:flex-row">
                <input
                  aria-label="Order reference"
                  required
                  value={reference}
                  onChange={(event) => setReference(event.target.value)}
                  placeholder="SD-20261124-…"
                  className="sd-input min-w-0 flex-1 font-mono"
                />
                <button type="submit" disabled={loading} className="sd-btn sd-btn--primary">
                  {loading ? (
                    <LoaderCircle size={16} className="animate-spin" aria-hidden="true" />
                  ) : (
                    <Search size={16} aria-hidden="true" />
                  )}
                  Track order
                </button>
              </form>
              {error && (
                <p role="alert" className="sd-error mt-3">
                  {error}
                </p>
              )}
            </div>

            {order && (
              <div aria-live="polite" className="sd-card sd-card--raised p-5 sm:p-7">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <p className="font-mono text-lg font-bold">{order.order_number}</p>
                    <p className="mt-1 text-sm capitalize text-[var(--color-text-secondary)]">
                      {order.order_type.replaceAll("_", " ")} · {order.status.replaceAll("_", " ")}
                    </p>
                    <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                      {new Date(order.created_at).toLocaleString()}
                    </p>
                  </div>
                  <span
                    className={`sd-status ${
                      order.payment_details.status === "paid"
                        ? "sd-status--completed"
                        : "sd-status--pending"
                    }`}
                  >
                    {order.payment_details.status === "paid" ? "Paid" : "Payment pending"}
                  </span>
                </div>

                <div className="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                  <div className="sd-inset p-3">
                    <p className="sd-label-sm text-[var(--color-text-secondary)]">Payment</p>
                    <p className="mt-1 font-semibold">
                      {order.payment_details.gateway_name ||
                        (order.payment_details.method === "cash" ? "Cash" : "Online payment")}
                    </p>
                    <p className="mt-1 text-xs">
                      GH₵ {Number(order.payment_details.amount).toFixed(2)} ·{" "}
                      {order.payment_details.status}
                    </p>
                    {order.payment_details.reference && (
                      <p className="mt-1 break-all font-mono text-[11px] text-[var(--color-text-secondary)]">
                        Reference: {order.payment_details.reference}
                      </p>
                    )}
                  </div>
                  <div className="sd-inset p-3">
                    <p className="sd-label-sm text-[var(--color-text-secondary)]">Fulfilment</p>
                    <p className="mt-1 flex items-center gap-2 font-semibold">
                      <MapPin size={15} aria-hidden="true" />
                      {order.table
                        ? `Table ${order.table.table_number}`
                        : order.order_type === "pickup"
                          ? "Collect at restaurant"
                          : order.delivery_zone?.name || "Home delivery"}
                    </p>
                    <p className="mt-1 text-xs">
                      Order total · GH₵{" "}
                      {Number(order.payment_details.grand_total ?? order.total).toFixed(2)}
                    </p>
                    {Number(order.payment_details.delivery_fee ?? 0) > 0 && (
                      <p className="mt-1 text-xs">
                        Delivery fee · GH₵{" "}
                        {Number(order.payment_details.delivery_fee).toFixed(2)} ·{" "}
                        {order.payment_details.delivery_fee_payment_status === "paid"
                          ? "Paid"
                          : "Awaiting cash collection"}
                      </p>
                    )}
                  </div>
                </div>

                <div className="sd-divider my-4" />
                <h2 className="sd-label-lg">Items</h2>
                <ul className="mt-2 space-y-1">
                  {order.items.map((item, i) => (
                    <li
                      key={`${item.item_name}-${i}`}
                      className="text-sm text-[var(--color-text-secondary)]"
                    >
                      {item.quantity} × {item.item_name}
                    </li>
                  ))}
                </ul>

                {order.production_progress && order.production_progress.milestones.length > 0 && (
                  <>
                    <div className="sd-divider my-4" />
                    <h2 className="sd-label-lg">Kitchen progress</h2>
                    <ul className="mt-2 space-y-1">
                      {order.production_progress.milestones.map((milestone, i) => (
                        <li
                          key={`${milestone.reference}-${i}`}
                          className="flex flex-wrap items-center justify-between gap-2 text-sm"
                        >
                          <span className="font-semibold">
                            {kitchenMilestones[milestone.milestone ?? "in_progress"] ?? "In progress"}
                          </span>
                          <span className="text-xs text-[var(--color-text-secondary)]">
                            {milestone.out_for_delivery
                              ? "Out for delivery"
                              : milestone.fulfilment_method === "delivery"
                                ? "Delivery"
                                : "Collection"}
                          </span>
                        </li>
                      ))}
                    </ul>
                  </>
                )}

                <div className="sd-divider my-4" />
                <h2 className="sd-label-lg">Order progress</h2>
                {order.next_step && (
                  <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{order.next_step}</p>
                )}
                <div className="mt-3">
                  <TrackingTimeline
                    events={
                      order.timeline ??
                      order.status_history.map((entry, i) => ({
                        key: `${entry.status}-${i}`,
                        at: entry.created_at,
                        label: entry.status.replaceAll("_", " "),
                      }))
                    }
                  />
                </div>
              </div>
            )}

            <div className="text-center">
              <Link to="/" className="sd-btn sd-btn--ghost">
                Return to homepage
              </Link>
            </div>
          </div>
        </div>
      </section>
    </div>
  );
}

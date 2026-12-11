import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { ArrowLeft, CheckCircle2, Clock3, LoaderCircle, RefreshCw, Search, XCircle } from "lucide-react";
import ThemeToggle from "@/components/public/ThemeToggle";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import api from "@/lib/api";
import type { ApiResponse, PaymentDetails } from "@/types/api";

interface PaymentResult {
  order_number: string;
  order_status: string;
  payment_status: string;
  provider_payment_status: string | null;
  payment_details: PaymentDetails;
}

interface TrackedOrder {
  order_number: string;
  order_type: string;
  status: string;
  total: string;
  payment_details: PaymentDetails;
  items: Array<{ item_name: string; quantity: number }>;
}

const CANCELLED_STATES = ["cancelled", "canceled", "failed", "failure", "abandoned", "declined"];

export default function PaymentResultPage() {
  const [params] = useSearchParams();
  const references = [
    ...new Set(
      [params.get("reference"), params.get("trxref"), params.get("transaction_reference")].filter(
        (value): value is string => Boolean(value),
      ),
    ),
  ];
  const returnStatus = (params.get("status") || params.get("payment_status") || "").toLowerCase();

  const [result, setResult] = useState<PaymentResult | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [orderNumber, setOrderNumber] = useState(params.get("order_number") || "");
  const [trackedOrder, setTrackedOrder] = useState<TrackedOrder | null>(null);
  const [tracking, setTracking] = useState(false);
  const [trackingError, setTrackingError] = useState("");

  const trackOrder = useCallback(async (number: string) => {
    const cleaned = number.trim();
    if (!cleaned) return;
    setTracking(true);
    setTrackingError("");
    try {
      const response = await api.get<ApiResponse<TrackedOrder>>(`/orders/track/${encodeURIComponent(cleaned)}`);
      if (!response.data.success) throw new Error(response.data.message || "Order could not be found.");
      setTrackedOrder(response.data.data);
      setOrderNumber(response.data.data.order_number);
    } catch {
      setTrackedOrder(null);
      setTrackingError("We could not find that order. Check the order number and try again.");
    } finally {
      setTracking(false);
    }
  }, []);

  const verify = useCallback(async () => {
    if (references.length === 0) {
      setError("No payment reference was returned. Enter your order number below to check its status.");
      setLoading(false);
      return;
    }
    setLoading(true);
    setError("");
    try {
      let payment: PaymentResult | null = null;
      for (const candidate of references) {
        try {
          const response = await api.get<ApiResponse<PaymentResult>>(`/payments/verify/${encodeURIComponent(candidate)}`);
          if (response.data.success) {
            payment = response.data.data;
            break;
          }
        } catch (err) {
          if ((err as { response?: { status?: number } })?.response?.status !== 404) throw err;
        }
      }
      if (!payment) throw new Error("Payment reference was not found.");
      setResult(payment);
      setOrderNumber(payment.order_number);
      if (payment.payment_status === "paid") sessionStorage.removeItem("sd_delivery_cart");
      await trackOrder(payment.order_number);
    } catch {
      setError("We could not confirm this payment yet. You can retry or track the order below.");
    } finally {
      setLoading(false);
    }
  }, [references, trackOrder]);

  useEffect(() => {
    void verify();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [params.toString()]);

  const submitTracking = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    void trackOrder(orderNumber);
  };

  const paid = result?.payment_status === "paid" || trackedOrder?.payment_details.status === "paid";
  const paymentCancelled =
    CANCELLED_STATES.includes(returnStatus) ||
    params.get("cancelled") === "true" ||
    CANCELLED_STATES.includes((result?.provider_payment_status || "").toLowerCase());

  const heading = loading
    ? "Checking your payment"
    : paid
      ? "Payment successful"
      : paymentCancelled
        ? "Payment cancelled"
        : result
          ? "Payment not completed yet"
          : "Payment status unavailable";

  const tone = loading
    ? "text-[var(--color-text-secondary)] bg-[var(--color-surface-secondary)]"
    : paid
      ? "bg-emerald-500/15 text-emerald-600 dark:text-emerald-400"
      : paymentCancelled
        ? "bg-rose-500/15 text-rose-600 dark:text-rose-400"
        : "bg-amber-500/15 text-amber-600 dark:text-amber-400";

  const Icon = loading ? LoaderCircle : paid ? CheckCircle2 : paymentCancelled ? XCircle : Clock3;

  return (
    <div className="min-h-screen flex flex-col bg-[var(--color-background)]">
      <header className="sd-glass-bar sticky top-0 z-30 border-b border-[var(--color-border)] px-4 md:px-8 h-16 flex items-center justify-between gap-3">
        <Link to="/" className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-text)] no-underline hover:text-[var(--color-accent)]">
          <ArrowLeft size={16} /> Home
        </Link>
        <span className="font-display text-sm font-extrabold text-[var(--color-accent)]">Payment Verification</span>
        <ThemeToggle />
      </header>

      <MotionPage className="flex-1 flex items-center justify-center px-4 py-10">
        <div className="max-w-lg w-full pub-card p-8 text-center shadow-[var(--shadow)] space-y-5">
          <div className={`mx-auto grid h-16 w-16 place-items-center rounded-2xl ${tone}`}>
            <Icon size={36} className={loading ? "animate-spin" : ""} />
          </div>

          <div>
            <h1 className="font-display text-2xl font-extrabold">{heading}</h1>
            {result?.order_number && (
              <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
                Order <strong className="font-mono text-[var(--color-text)]">{result.order_number}</strong>
                {result.payment_status && <> · Payment {result.payment_status.replace(/_/g, " ")}</>}
              </p>
            )}
            {error && <p className="mt-3 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3 text-sm">{error}</p>}
          </div>

          {trackedOrder && (
            <div className="rounded-2xl border border-[var(--color-border)] p-4 text-left text-sm space-y-1.5">
              <p className="flex justify-between gap-2">
                <span className="text-[var(--color-text-secondary)]">Order status</span>
                <strong className="capitalize">{trackedOrder.status.replace(/_/g, " ")}</strong>
              </p>
              <p className="flex justify-between gap-2">
                <span className="text-[var(--color-text-secondary)]">Total</span>
                <strong className="tabular-nums">GH₵ {Number(trackedOrder.total).toFixed(2)}</strong>
              </p>
              <p className="text-[var(--color-text-secondary)]">
                {trackedOrder.items.map((item) => `${item.quantity}× ${item.item_name}`).join(", ")}
              </p>
            </div>
          )}

          <form onSubmit={submitTracking} className="flex flex-col sm:flex-row gap-2">
            <input
              value={orderNumber}
              onChange={(e) => setOrderNumber(e.target.value)}
              placeholder="Order number, e.g. SD-2026-0001"
              className="pub-input"
              aria-label="Order number"
            />
            <button type="submit" disabled={tracking} className="btn-ghost shrink-0">
              <Search size={15} /> {tracking ? "Checking..." : "Track"}
            </button>
          </form>
          {trackingError && <p className="text-sm text-[var(--color-danger)]">{trackingError}</p>}

          <div className="flex flex-wrap justify-center gap-3 pt-1">
            {!paid && references.length > 0 && (
              <button type="button" onClick={() => void verify()} className="btn-ghost">
                <RefreshCw size={15} /> Check again
              </button>
            )}
            <Link to="/track-order" className="btn-accent">Track Order</Link>
            <Link to="/" className="btn-ghost">Home</Link>
          </div>
        </div>
      </MotionPage>
    </div>
  );
}

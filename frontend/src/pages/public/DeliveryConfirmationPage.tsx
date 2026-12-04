import { Link, useParams } from "react-router-dom";
import { CheckCircle2 } from "lucide-react";
import CopyButton from "@/components/ui/CopyButton";

export default function DeliveryConfirmationPage() {
  const { orderNumber = "" } = useParams();
  return (
    <div className="min-h-screen flex items-center justify-center px-4 bg-[var(--color-background)]">
      <div className="max-w-md w-full pub-card p-8 text-center shadow-[var(--shadow)] space-y-5">
        <div className="mx-auto grid h-16 w-16 place-items-center rounded-2xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
          <CheckCircle2 size={36} />
        </div>
        <div>
          <h1 className="font-display text-2xl font-extrabold text-[var(--color-text)]">Order Received!</h1>
          <p className="mt-2 text-sm text-[var(--color-text-secondary)] leading-relaxed">
            Your order reference is <strong className="font-mono text-[var(--color-text)]">{orderNumber}</strong> and has been sent directly to our kitchen pass.
          </p>
          <p className="mt-2 text-xs text-[var(--color-text-secondary)] leading-relaxed">
            Please copy and save this reference. You may need it when contacting the restaurant or receiving your delivery.
          </p>
          <div className="mt-3 flex justify-center">
            <CopyButton value={orderNumber} label="Copy Reference" />
          </div>
        </div>
        <div className="flex flex-wrap justify-center gap-3 pt-2">
          <Link to={`/track-order?order=${encodeURIComponent(orderNumber)}`} className="btn-accent">Track Order</Link>
          <Link to="/" className="btn-ghost">Back Home</Link>
        </div>
      </div>
    </div>
  );
}

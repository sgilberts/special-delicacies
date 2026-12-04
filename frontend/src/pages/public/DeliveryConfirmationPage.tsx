import { Link, useParams } from "react-router-dom";
import { CheckCircle2 } from "lucide-react";
import CopyReference from "@/components/ui/CopyReference";

export default function DeliveryConfirmationPage() {
  const { orderNumber = "" } = useParams();
  return (
    <div className="min-h-screen flex items-center justify-center px-4 bg-[var(--color-background)]">
      <div className="max-w-md w-full pub-card p-8 text-center shadow-[var(--shadow)] space-y-5">
        <div className="mx-auto grid h-16 w-16 place-items-center rounded-2xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
          <CheckCircle2 size={36} />
        </div>
        <div>
          <h1 className="font-display text-2xl font-extrabold text-[var(--color-text)]">Your order has been received!</h1>
          <p className="mt-2 text-sm text-[var(--color-text-secondary)] leading-relaxed">
            Order <strong className="font-mono text-[var(--color-text)]">{orderNumber}</strong> has been sent directly to our kitchen pass.
          </p>
        </div>

        <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 text-left">
          <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Order reference</p>
          <p className="mt-1 select-all font-mono text-lg font-extrabold text-[var(--color-text)]">{orderNumber}</p>
          <div className="mt-2">
            <CopyReference value={orderNumber} label="Copy reference" />
          </div>
          <p className="mt-2 text-xs leading-relaxed text-[var(--color-text-secondary)]">
            Please copy and save this reference. You will need it when contacting the restaurant, tracking your order, or receiving your delivery.
          </p>
        </div>

        <div className="flex flex-wrap justify-center gap-3 pt-2">
          <Link to={`/track-order?order=${encodeURIComponent(orderNumber)}`} className="btn-accent">Track Order</Link>
          <Link to="/" className="btn-ghost">Back Home</Link>
        </div>
      </div>
    </div>
  );
}

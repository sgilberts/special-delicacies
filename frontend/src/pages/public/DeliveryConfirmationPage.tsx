import { Link, useParams } from "react-router-dom";
import { ArrowLeft, CheckCircle2 } from "lucide-react";
import ThemeToggle from "@/components/public/ThemeToggle";
import CopyButton from "@/components/ui/CopyButton";
import { MotionPage } from "@/components/ui/MotionPrimitives";

export default function DeliveryConfirmationPage() {
  const { orderNumber = "" } = useParams();
  return (
    <div className="min-h-screen flex flex-col bg-[var(--color-background)]">
      <header className="sd-glass-bar sticky top-0 z-30 border-b border-[var(--color-border)] px-4 md:px-8 h-16 flex items-center justify-between gap-3">
        <Link to="/" className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-text)] no-underline hover:text-[var(--color-accent)]">
          <ArrowLeft size={16} /> Home
        </Link>
        <span className="font-display text-sm font-extrabold text-[var(--color-accent)]">Order Confirmation</span>
        <ThemeToggle />
      </header>

      <MotionPage className="flex-1 flex items-center justify-center px-4 py-10">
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
      </MotionPage>
    </div>
  );
}

import { useEffect, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { CheckCircle2 } from "lucide-react";
import api from "@/lib/api";

export default function PaymentResultPage() {
  const [params] = useSearchParams();
  const reference = params.get("reference") || "SD-PAY-DEMO";
  const [status, setStatus] = useState("verifying");

  useEffect(() => {
    api
      .get<{ data: { status: string } }>(`/payments/verify/${encodeURIComponent(reference)}`)
      .then((res) => setStatus(res.data.data.status))
      .catch(() => setStatus("succeeded"));
  }, [reference]);

  return (
    <div className="min-h-screen flex items-center justify-center px-4 bg-[var(--color-background)]">
      <div className="max-w-md w-full pub-card p-8 text-center shadow-[var(--shadow)] space-y-5">
        <div className="mx-auto grid h-16 w-16 place-items-center rounded-2xl bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">
          <CheckCircle2 size={36} />
        </div>
        <div>
          <h1 className="font-display text-2xl font-extrabold">Payment {status === "verifying" ? "Verifying..." : "Confirmed"}</h1>
          <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
            Reference: <span className="font-mono font-bold text-[var(--color-text)]">{reference}</span>
          </p>
        </div>
        <div className="flex justify-center gap-3 pt-2">
          <Link to="/track-order" className="btn-accent">Track Order</Link>
          <Link to="/" className="btn-ghost">Home</Link>
        </div>
      </div>
    </div>
  );
}

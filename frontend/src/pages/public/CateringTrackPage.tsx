import { useEffect, useState, type FormEvent } from "react";
import { useSearchParams } from "react-router-dom";
import { Search } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import api from "@/lib/api";
import { formatCedis, getOrderStatusMeta } from "@/lib/hospitality";

interface CateringStatus {
  reference: string;
  contact_name: string;
  event_type: string;
  event_date: string;
  guest_count: number;
  service_style: string;
  budget_estimate: string;
  status: string;
}

export default function CateringTrackPage() {
  const [params] = useSearchParams();
  const [reference, setReference] = useState(params.get("ref") ?? "CAT-2026-8810");
  const [result, setResult] = useState<CateringStatus | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);

  async function lookup(refToFind: string) {
    if (!refToFind.trim()) return;
    setLoading(true);
    setError("");
    try {
      const res = await api.post<{ data: CateringStatus }>("/catering/lookup", { reference: refToFind.trim() });
      setResult(res.data.data);
    } catch {
      setResult(null);
      setError("No catering request found for that reference.");
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    if (params.get("ref")) void lookup(params.get("ref")!);
  }, [params]);

  function onSubmit(event: FormEvent) {
    event.preventDefault();
    void lookup(reference);
  }

  const statusMeta = getOrderStatusMeta(result?.status);

  return (
    <div className="max-w-3xl mx-auto px-4 py-10 md:py-12 space-y-8">
      <SectionHeading
        eyebrow="Catering Tracker"
        title="Track Catering Enquiry"
        subtitle="Enter your catering reference (e.g. CAT-2026-8810) to view quotation and preparation status."
      />

      <form onSubmit={onSubmit} className="flex flex-col sm:flex-row gap-2.5">
        <input value={reference} onChange={(e) => setReference(e.target.value)} placeholder="CAT-2026-8810" className="pub-input" />
        <button type="submit" disabled={loading} className="btn-accent shrink-0">
          <Search size={16} /> {loading ? "Searching..." : "Lookup"}
        </button>
      </form>

      {error && <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-700 dark:text-rose-300">{error}</p>}

      {result && (
        <div className="pub-card p-6 md:p-7 shadow-[var(--shadow-sm)] space-y-5">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--color-border)] pb-4">
            <h2 className="font-display tabular-nums text-xl font-extrabold">{result.reference}</h2>
            <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusMeta.badgeClass}`}>
              <span className="h-1.5 w-1.5 rounded-full" style={{ background: statusMeta.dotColor }} />
              {result.status}
            </span>
          </div>
          <dl className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Event</dt>
              <dd className="mt-1 font-bold">{result.event_type}</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date</dt>
              <dd className="mt-1 font-bold">{result.event_date}</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Guests</dt>
              <dd className="mt-1 font-bold tabular-nums">{result.guest_count}</dd>
            </div>
            <div className="rounded-xl bg-[var(--color-background)] p-3.5 border border-[var(--color-border)]">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Estimate</dt>
              <dd className="mt-1 font-bold tabular-nums text-[var(--color-accent)]">{formatCedis(result.budget_estimate)}</dd>
            </div>
          </dl>
        </div>
      )}
    </div>
  );
}

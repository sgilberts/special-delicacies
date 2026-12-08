import { useEffect, useState, type FormEvent } from "react";
import { useSearchParams } from "react-router-dom";
import { ChevronDown, ChevronUp, Search } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import api from "@/lib/api";
import { getOrderStatusMeta } from "@/lib/hospitality";

interface CateringStatus {
  reference: string;
  request_type: string;
  contact_name: string;
  event_name: string | null;
  event_type: string | null;
  event_date: string | null;
  service_time: string | null;
  guest_count: number | null;
  venue_name: string | null;
  venue_address: string | null;
  area: string | null;
  fulfilment_method: string;
  additional_info: string | null;
  special_instructions: string | null;
  clarification_message: string | null;
  decline_reason: string | null;
  status: string;
  submitted_at: string | null;
  updated_at: string | null;
  items: Array<{ description: string; quantity: number; notes: string | null }>;
  quotation: { document_number: string; status: string; revision: number | null } | null;
  history: Array<{ action: string; created_at: string }>;
  next_step: string | null;
}

const label = (value: string | null | undefined) => (value ? value.replace(/_/g, " ") : "—");

export default function CateringTrackPage() {
  const [params] = useSearchParams();
  const [reference, setReference] = useState(params.get("ref") ?? "");
  const [email, setEmail] = useState(params.get("email") ?? "");
  const [result, setResult] = useState<CateringStatus | null>(null);
  const [showDetails, setShowDetails] = useState(false);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);

  async function lookup(refToFind: string, emailToUse: string) {
    if (!refToFind.trim() || !emailToUse.trim()) {
      setError("Enter your catering reference and the email address used for the enquiry.");
      return;
    }
    setLoading(true);
    setError("");
    setResult(null);
    setShowDetails(false);
    try {
      const res = await api.post<{ data: CateringStatus }>("/catering/lookup", {
        reference: refToFind.trim(),
        email: emailToUse.trim(),
      });
      setResult(res.data.data);
    } catch (err: unknown) {
      const response = (err as { response?: { status?: number; data?: { message?: string } } })?.response;
      if (response?.status === 404) {
        setError("No catering enquiry matches that reference and email address.");
      } else if (response?.status === 422) {
        setError("Check the reference and email address and try again.");
      } else {
        setError("The enquiry could not be loaded. Check your connection and retry.");
      }
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    if (params.get("ref") && params.get("email")) {
      void lookup(params.get("ref")!, params.get("email")!);
    }
    // Run only for the initial query-string hand-off.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function onSubmit(event: FormEvent) {
    event.preventDefault();
    void lookup(reference, email);
  }

  const statusMeta = getOrderStatusMeta(result?.status);

  return (
    <div className="mx-auto max-w-3xl space-y-8 px-4 py-10 md:py-12">
      <SectionHeading
        eyebrow="Catering Tracker"
        title="Track Catering Enquiry"
        subtitle="Enter your catering reference and the email address used for the enquiry to view its status."
      />

      <form onSubmit={onSubmit} className="grid gap-2.5 sm:grid-cols-[1fr_1fr_auto]">
        <input value={reference} onChange={(e) => setReference(e.target.value)} placeholder="Catering reference" aria-label="Catering reference" className="pub-input" />
        <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="Email used for the enquiry" aria-label="Email address" className="pub-input" />
        <button type="submit" disabled={loading} className="btn-accent shrink-0">
          <Search size={16} /> {loading ? "Searching..." : "Lookup"}
        </button>
      </form>

      {error && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm font-semibold text-rose-700 dark:text-rose-300">
          <span>{error}</span>
          <button type="button" onClick={() => void lookup(reference, email)} className="rounded-lg border border-rose-500/40 px-3 py-1 text-xs font-bold">Retry</button>
        </div>
      )}

      {result && (
        <div className="pub-card space-y-5 p-6 shadow-[var(--shadow-sm)] md:p-7">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--color-border)] pb-4">
            <div>
              <h2 className="font-display tabular-nums text-xl font-extrabold">{result.reference}</h2>
              <p className="text-xs text-[var(--color-text-secondary)]">Submitted {result.submitted_at ? new Date(result.submitted_at).toLocaleString() : "—"}</p>
            </div>
            <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-bold uppercase ${statusMeta.badgeClass}`}>
              <span className="h-1.5 w-1.5 rounded-full" style={{ background: statusMeta.dotColor }} />
              {label(result.status)}
            </span>
          </div>

          <dl className="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Event</dt>
              <dd className="mt-1 font-bold">{result.event_name || result.event_type || "Catering enquiry"}</dd>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Date</dt>
              <dd className="mt-1 font-bold">{result.event_date || "—"}{result.service_time ? ` · ${result.service_time}` : ""}</dd>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Guests</dt>
              <dd className="mt-1 font-bold tabular-nums">{result.guest_count ?? "—"}</dd>
            </div>
            <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3.5">
              <dt className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Fulfilment</dt>
              <dd className="mt-1 font-bold capitalize">{result.fulfilment_method}</dd>
            </div>
          </dl>

          {result.next_step && <p className="rounded-xl border border-[var(--color-accent)]/30 bg-[var(--accent-bg)] p-3 text-sm font-semibold text-[var(--color-text)]">{result.next_step}</p>}
          {result.clarification_message && <p className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-800 dark:text-amber-200"><strong>Clarification requested:</strong> {result.clarification_message}</p>}
          {result.decline_reason && <p className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300"><strong>Enquiry declined:</strong> {result.decline_reason}</p>}

          <button type="button" onClick={() => setShowDetails((value) => !value)} className="inline-flex items-center gap-1.5 text-sm font-bold text-[var(--color-accent)]">
            {showDetails ? <ChevronUp size={16} /> : <ChevronDown size={16} />} {showDetails ? "Hide details" : "View Details"}
          </button>

          {showDetails && (
            <div className="space-y-4 border-t border-[var(--color-border)] pt-4">
              <div className="grid gap-3 text-sm sm:grid-cols-2">
                <div className="rounded-xl border border-[var(--color-border)] p-3">
                  <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Contact</p>
                  <p className="mt-0.5 font-semibold text-[var(--color-text)]">{result.contact_name}</p>
                </div>
                <div className="rounded-xl border border-[var(--color-border)] p-3">
                  <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Venue</p>
                  <p className="mt-0.5 font-semibold text-[var(--color-text)]">{result.venue_name || result.venue_address || result.area || "—"}</p>
                </div>
              </div>

              {(result.additional_info || result.special_instructions) && (
                <div className="rounded-xl border border-[var(--color-border)] p-3 text-sm">
                  <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Catering requirements</p>
                  <p className="mt-1 text-[var(--color-text)]">{result.additional_info || result.special_instructions}</p>
                </div>
              )}

              {result.items.length > 0 && (
                <div className="rounded-xl border border-[var(--color-border)] p-3 text-sm">
                  <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Requested items</p>
                  <ul className="mt-1 list-disc pl-5 text-[var(--color-text)]">
                    {result.items.map((item, index) => (
                      <li key={`${item.description}-${index}`}>{item.quantity} × {item.description}{item.notes ? ` — ${item.notes}` : ""}</li>
                    ))}
                  </ul>
                </div>
              )}

              {result.quotation && (
                <div className="rounded-xl border border-[var(--color-border)] p-3 text-sm">
                  <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Quotation</p>
                  <p className="mt-1 font-semibold text-[var(--color-text)]">{result.quotation.document_number} · {label(result.quotation.status)}</p>
                </div>
              )}

              <div className="rounded-xl border border-[var(--color-border)] p-3 text-sm">
                <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Status history</p>
                {result.history.length === 0 ? (
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">No status changes recorded yet.</p>
                ) : (
                  <ul className="mt-2 space-y-1 text-xs text-[var(--color-text)]">
                    {result.history.map((event, index) => (
                      <li key={`${event.action}-${index}`} className="flex justify-between gap-2">
                        <span className="font-semibold capitalize">{label(event.action)}</span>
                        <span className="text-[var(--color-text-secondary)]">{new Date(event.created_at).toLocaleString()}</span>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  );
}

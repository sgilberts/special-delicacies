import { useEffect, useState, type FormEvent } from "react";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import { AlertTriangle, ChevronDown, ChevronUp, FileText, Search, UserPlus } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import CopyButton from "@/components/ui/CopyButton";
import { MotionPage, SD_EASE_OUT } from "@/components/ui/MotionPrimitives";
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
  const navigate = useNavigate();
  const reduce = useReducedMotion();
  const [reference, setReference] = useState(params.get("ref") ?? "");
  const [email, setEmail] = useState(params.get("email") ?? "");
  const [result, setResult] = useState<CateringStatus | null>(null);
  const [showDetails, setShowDetails] = useState(false);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);

  const [showClaim, setShowClaim] = useState(false);
  const [claimName, setClaimName] = useState("");
  const [claimPassword, setClaimPassword] = useState("");
  const [claimConfirm, setClaimConfirm] = useState("");
  const [claimBusy, setClaimBusy] = useState(false);
  const [claimError, setClaimError] = useState("");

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

  async function submitClaim(event: FormEvent) {
    event.preventDefault();
    if (!result || !email.trim()) return;
    setClaimBusy(true);
    setClaimError("");
    try {
      const res = await api.post<{ data: { token: string; customer: { name: string; email: string | null; phone: string } } }>(
        `/catering/requests/${encodeURIComponent(result.reference)}/claim`,
        {
          email: email.trim(),
          name: claimName.trim() || result.contact_name,
          password: claimPassword,
          password_confirmation: claimConfirm,
        },
      );
      if (res.data.data?.token) {
        sessionStorage.setItem("special_delicacies_customer_token", res.data.data.token);
        sessionStorage.setItem("special_delicacies_customer", JSON.stringify(res.data.data.customer));
        localStorage.setItem("special_delicacies_customer_token", res.data.data.token);
        localStorage.setItem("special_delicacies_customer", JSON.stringify(res.data.data.customer));
      }
      navigate("/account/catering");
    } catch (err: unknown) {
      const payload = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
      const first = payload?.errors ? Object.values(payload.errors)[0]?.[0] : undefined;
      setClaimError(first || payload?.message || "Could not link this enquiry to an account.");
    } finally {
      setClaimBusy(false);
    }
  }

  const statusMeta = getOrderStatusMeta(result?.status);
  const isSignedIn = Boolean(
    sessionStorage.getItem("special_delicacies_customer_token") ||
      localStorage.getItem("special_delicacies_customer_token"),
  );

  return (
    <MotionPage className="mx-auto max-w-3xl space-y-8 px-4 py-10 md:py-12">
      <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <SectionHeading
          eyebrow="Catering Tracker"
          title="Track Catering Enquiry"
          subtitle="Enter your catering reference and the email address used for the enquiry to view its status."
        />
        <Link to="/track-catering-enquiry" className="text-xs font-bold text-[var(--color-accent)] hover:underline shrink-0">
          Have a phone link instead?
        </Link>
      </div>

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
              <div className="flex flex-wrap items-center gap-2.5">
                <h2 className="font-display tabular-nums text-xl font-extrabold">{result.reference}</h2>
                <CopyButton value={result.reference} label="Copy" />
                {result.quotation && (
                  <span className="inline-flex items-center gap-1 rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-2.5 py-0.5 text-[11px] font-bold text-[var(--color-text)]">
                    <FileText size={11} className="text-[var(--color-accent)]" />
                    {result.quotation.document_number}
                    {result.quotation.revision ? ` · v${result.quotation.revision}` : ""}
                  </span>
                )}
              </div>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Submitted {result.submitted_at ? new Date(result.submitted_at).toLocaleString() : "—"}</p>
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
          {result.clarification_message && (
            <div className="flex items-start gap-2.5 rounded-xl border border-amber-500/35 bg-amber-500/10 p-3.5 text-sm text-amber-800 dark:text-amber-200">
              <AlertTriangle size={17} className="mt-0.5 shrink-0" />
              <p><strong>Clarification requested:</strong> {result.clarification_message}</p>
            </div>
          )}
          {result.decline_reason && <p className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300"><strong>Enquiry declined:</strong> {result.decline_reason}</p>}

          <div className="flex flex-wrap items-center justify-between gap-3">
            <button type="button" onClick={() => setShowDetails((value) => !value)} className="inline-flex items-center gap-1.5 text-sm font-bold text-[var(--color-accent)]">
              {showDetails ? <ChevronUp size={16} /> : <ChevronDown size={16} />} {showDetails ? "Hide details" : "View Details"}
            </button>
            {isSignedIn ? (
              <Link to="/account/catering" className="btn-ghost !text-xs">Manage in Customer Account</Link>
            ) : (
              <button type="button" onClick={() => setShowClaim((v) => !v)} className="btn-accent !min-h-9 !px-3.5 !py-1.5 !text-xs">
                <UserPlus size={14} /> Claim to my account
              </button>
            )}
          </div>

          <AnimatePresence initial={false}>
            {showClaim && !isSignedIn && (
              <motion.form
                initial={reduce ? false : { opacity: 0, height: 0 }}
                animate={{ opacity: 1, height: "auto" }}
                exit={reduce ? undefined : { opacity: 0, height: 0 }}
                transition={{ duration: reduce ? 0 : 0.2, ease: SD_EASE_OUT }}
                onSubmit={submitClaim}
                className="overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/60 p-4 space-y-3"
              >
                <p className="font-display text-sm font-extrabold text-[var(--color-text)]">Create an account to claim &amp; manage this quote</p>
                {claimError && <p role="alert" className="text-xs font-semibold text-[var(--color-danger)]">{claimError}</p>}
                <div className="grid gap-3 sm:grid-cols-3">
                  <input value={claimName} onChange={(e) => setClaimName(e.target.value)} placeholder="Your name" className="pub-input" />
                  <input type="password" required minLength={10} value={claimPassword} onChange={(e) => setClaimPassword(e.target.value)} placeholder="Password (min 10 chars)" className="pub-input" />
                  <input type="password" required minLength={10} value={claimConfirm} onChange={(e) => setClaimConfirm(e.target.value)} placeholder="Confirm password" className="pub-input" />
                </div>
                <div className="flex flex-wrap gap-2">
                  <button type="submit" disabled={claimBusy} className="btn-accent !text-xs">
                    {claimBusy ? "Linking..." : "Create Account & Claim"}
                  </button>
                  <Link to="/account/login" className="btn-ghost !text-xs">Already have an account?</Link>
                </div>
              </motion.form>
            )}
          </AnimatePresence>

          <AnimatePresence initial={false}>
            {showDetails && (
              <motion.div
                initial={reduce ? false : { opacity: 0, y: 6 }}
                animate={{ opacity: 1, y: 0 }}
                exit={reduce ? undefined : { opacity: 0, y: 6 }}
                transition={{ duration: reduce ? 0 : 0.2, ease: SD_EASE_OUT }}
                className="space-y-4 border-t border-[var(--color-border)] pt-4"
              >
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
                  <div className="rounded-xl border border-[var(--color-border)] p-3 text-sm flex flex-wrap items-center justify-between gap-2">
                    <div>
                      <p className="text-[10px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Quotation</p>
                      <p className="mt-1 font-semibold text-[var(--color-text)]">{result.quotation.document_number} · {label(result.quotation.status)}</p>
                    </div>
                    {result.quotation.revision && (
                      <span className="rounded-full bg-[var(--accent-bg)] px-2.5 py-0.5 text-xs font-bold text-[var(--color-accent)]">
                        Revision {result.quotation.revision}
                      </span>
                    )}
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
              </motion.div>
            )}
          </AnimatePresence>
        </div>
      )}
    </MotionPage>
  );
}

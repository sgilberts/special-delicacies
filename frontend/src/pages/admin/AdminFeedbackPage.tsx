import { useCallback, useEffect, useState } from "react";
import { AlertCircle, Loader2, MessageSquareHeart, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { can, CRM_PERMISSIONS, FEEDBACK_STATUS_LABELS, formatCrmDateTime } from "@/lib/crm";
import Tooltip from "@/components/ui/Tooltip";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import type { FeedbackRow } from "@/types/crm";

interface FeedbackResponse {
  data: FeedbackRow[];
  meta: { current_page: number; last_page: number; total: number };
  counts: Record<string, number>;
  publication: { public: boolean };
}

/**
 * Phase 20 — internal customer feedback moderation (C2).
 *
 * Feedback is for internal restaurant use only. Nothing on this screen can be
 * published: there is no public review surface anywhere in the application.
 */
export default function AdminFeedbackPage() {
  const restaurantName = useRestaurantName();
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const roles = user?.roles ?? [];
  const canView = can(permissions, roles, CRM_PERMISSIONS.feedbackView);
  const canModerate = can(permissions, roles, CRM_PERMISSIONS.feedbackModerate);

  const [rows, setRows] = useState<FeedbackRow[]>([]);
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [response, setResponse] = useState<Record<number, string>>({});
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    document.title = `Customer feedback | ${restaurantName} Admin`;
  }, [restaurantName]);

  const load = useCallback(async () => {
    if (!canView) return;
    setState("loading");
    setError("");
    try {
      const result = await api.get<FeedbackResponse>("/admin/customer-feedback", {
        params: { page, per_page: 20, ...(status !== "" ? { status } : {}) },
      });
      setRows(result.data.data);
      setMeta(result.data.meta);
      setCounts(result.data.counts);
      setState("ready");
    } catch (cause) {
      const failure = cause as { response?: { status?: number; data?: { message?: string } } };
      setState("error");
      setError(failure.response?.status === 403 ? "You do not have permission to view customer feedback." : "Feedback could not be loaded.");
    }
  }, [canView, page, status]);

  useEffect(() => { void load(); }, [load]);

  const moderate = async (row: FeedbackRow, next: string) => {
    setBusy(true);
    setError("");
    setMessage("");
    try {
      await api.patch(`/admin/customer-feedback/${row.id}`, {
        status: next,
        ...(response[row.id]?.trim() ? { response_body: response[row.id].trim() } : {}),
      });
      setMessage(`Feedback ${row.reference} marked ${FEEDBACK_STATUS_LABELS[next]?.toLowerCase() ?? next}.`);
      setResponse((current) => ({ ...current, [row.id]: "" }));
      await load();
    } catch (cause) {
      const failure = cause as { response?: { status?: number; data?: { message?: string } } };
      setError(failure.response?.status === 403 ? "Moderating feedback requires its own permission." : failure.response?.data?.message ?? "The feedback could not be updated.");
    } finally {
      setBusy(false);
    }
  };

  if (!canView) {
    return (
      <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-6">
        <h1 className="text-lg font-black text-[var(--color-text)]">Customer feedback</h1>
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">Your role does not include the customer feedback permission.</p>
      </section>
    );
  }

  return (
    <div className="space-y-4">
      <header>
        <h1 className="flex items-center gap-2 text-xl font-black tracking-tight text-[var(--color-text)]">
          <MessageSquareHeart size={20} className="text-[var(--brand-copper)]" /> Customer feedback
        </h1>
        <p className="mt-1 max-w-3xl text-sm text-[var(--color-text-secondary)]">
          Internal feedback submitted by signed-in customers. It is never published, never shown on the public website and never turned into a
          public rating or testimonial.
        </p>
      </header>

      <div className="flex flex-wrap items-center gap-2">
        <select
          value={status}
          onChange={(event) => { setStatus(event.target.value); setPage(1); }}
          aria-label="Filter feedback by status"
          className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2 text-xs font-semibold text-[var(--color-text)]"
        >
          <option value="">All statuses</option>
          {Object.entries(FEEDBACK_STATUS_LABELS).map(([key, label]) => (
            <option key={key} value={key}>{label} ({counts[key] ?? 0})</option>
          ))}
        </select>
        <Tooltip label="Refresh the feedback list">
          <button type="button" onClick={() => void load()} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-2 text-[var(--color-text-secondary)] hover:text-[var(--color-text)]" aria-label="Refresh feedback">
            <RefreshCw size={16} />
          </button>
        </Tooltip>
        <span className="text-xs text-[var(--color-text-secondary)]">{meta.total} record(s) · internal only</span>
      </div>

      {message && <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">{message}</p>}
      {error && <p role="alert" className="flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200"><AlertCircle size={16} /> {error}</p>}

      {state === "loading" ? (
        <p role="status" className="flex items-center justify-center gap-2 p-12 text-sm text-[var(--color-text-secondary)]"><Loader2 size={18} className="animate-spin" /> Loading feedback…</p>
      ) : rows.length === 0 ? (
        <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-12 text-center">
          <p className="font-semibold text-[var(--color-text)]">No feedback to show</p>
          <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Customers submit feedback from their account area.</p>
        </div>
      ) : (
        <ul className="space-y-3">
          {rows.map((row) => (
            <li key={row.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <p className="font-semibold text-[var(--color-text)]">
                    {row.customer?.name ?? "Customer"} <span className="font-mono text-[11px] text-[var(--color-text-secondary)]">{row.reference}</span>
                  </p>
                  <p className="text-xs text-[var(--color-text-secondary)]">
                    {row.rating ? `${row.rating}/5 · ` : ""}Submitted {formatCrmDateTime(row.submitted_at)} · {row.source}
                  </p>
                </div>
                <span className="rounded-full border border-[var(--color-border)] px-2.5 py-1 text-[11px] font-semibold text-[var(--color-text-secondary)]">
                  {FEEDBACK_STATUS_LABELS[row.status] ?? row.status}
                </span>
              </div>

              {row.comment && <p className="mt-2 text-sm text-[var(--color-text)]">{row.comment}</p>}

              {row.response_body && (
                <p className="mt-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-2 text-xs text-[var(--color-text)]">
                  <strong>Internal response:</strong> {row.response_body}
                </p>
              )}

              {canModerate && (
                <div className="mt-3 space-y-2">
                  <label htmlFor={`feedback-response-${row.id}`} className="text-xs font-semibold text-[var(--color-text-secondary)]">Internal response (optional)</label>
                  <textarea
                    id={`feedback-response-${row.id}`}
                    rows={2}
                    maxLength={2000}
                    value={response[row.id] ?? ""}
                    onChange={(event) => setResponse((current) => ({ ...current, [row.id]: event.target.value }))}
                    className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]"
                  />
                  <div className="flex flex-wrap gap-2">
                    <button type="button" disabled={busy} onClick={() => void moderate(row, "approved")} className="btn-accent px-3 py-1.5 text-xs font-semibold disabled:opacity-40">Approve internally</button>
                    <button type="button" disabled={busy} onClick={() => void moderate(row, "rejected")} className="rounded-lg border border-[var(--color-border)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text)] disabled:opacity-40">Reject</button>
                    <Tooltip label="Hide this feedback from the list">
                      <button type="button" disabled={busy} onClick={() => void moderate(row, "hidden")} className="rounded-lg border border-[var(--color-danger)] px-3 py-1.5 text-xs font-semibold text-[var(--color-danger)] disabled:opacity-40">Hide</button>
                    </Tooltip>
                  </div>
                </div>
              )}
            </li>
          ))}
        </ul>
      )}

      {meta.last_page > 1 && (
        <div className="flex items-center justify-between text-xs text-[var(--color-text-secondary)]">
          <p>Page {meta.current_page} of {meta.last_page}</p>
          <div className="flex gap-1">
            <button type="button" disabled={meta.current_page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))} className="rounded-lg border border-[var(--color-border)] px-3 py-1.5 font-semibold text-[var(--color-text)] disabled:opacity-40">Previous</button>
            <button type="button" disabled={meta.current_page >= meta.last_page} onClick={() => setPage((current) => current + 1)} className="rounded-lg border border-[var(--color-border)] px-3 py-1.5 font-semibold text-[var(--color-text)] disabled:opacity-40">Next</button>
          </div>
        </div>
      )}
    </div>
  );
}

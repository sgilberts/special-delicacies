import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { Loader2, MessageSquareHeart, Star } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { FEEDBACK_STATUS_LABELS, formatCrmDateTime } from "@/lib/crm";
import type { FeedbackRow } from "@/types/crm";

/**
 * Phase 20 — the customer's feedback to the restaurant (C2).
 *
 * Signed-in customers only, internal use only. The page states clearly that the
 * feedback is not a public review and is never shown on the public website.
 */
export default function CustomerFeedbackPage() {
  const [rows, setRows] = useState<FeedbackRow[]>([]);
  const [rating, setRating] = useState<number | "">("");
  const [comment, setComment] = useState("");
  const [orderNumber, setOrderNumber] = useState("");
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    document.title = "Your feedback | Special Delicacies";
    customerApi.get<{ data: FeedbackRow[] }>("/customer/feedback")
      .then((response) => { setRows(response.data.data); setState("ready"); })
      .catch(() => setState("error"));
  }, []);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setError("");
    setMessage("");
    try {
      const response = await customerApi.post<{ data: FeedbackRow }>("/customer/feedback", {
        ...(rating === "" ? {} : { rating: Number(rating) }),
        ...(comment.trim() === "" ? {} : { comment: comment.trim() }),
        ...(orderNumber.trim() === "" ? {} : { order_number: orderNumber.trim() }),
      });
      setRows((current) => [response.data.data, ...current]);
      setRating("");
      setComment("");
      setOrderNumber("");
      setMessage("Thank you. Your feedback has been sent to the restaurant team.");
    } catch (cause) {
      const failure = cause as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } };
      const firstError = failure.response?.data?.errors ? Object.values(failure.response.data.errors)[0]?.[0] : undefined;
      setError(failure.response?.status === 401 ? "Please sign in again to send feedback." : firstError ?? failure.response?.data?.message ?? "Your feedback could not be sent.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:px-6">
      <header>
        <h1 className="flex items-center gap-2 text-2xl font-bold text-[var(--color-text)]">
          <MessageSquareHeart size={22} className="text-[var(--brand-copper)]" /> Tell us about your experience
        </h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
          This feedback goes to the restaurant team for internal review. It is not a public review, and it is never published on the website.
        </p>
      </header>

      <form onSubmit={submit} className="space-y-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5">
        <fieldset>
          <legend className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">Rating (optional)</legend>
          <div className="mt-2 flex gap-1">
            {[1, 2, 3, 4, 5].map((value) => (
              <button
                key={value}
                type="button"
                aria-label={`${value} star${value === 1 ? "" : "s"}`}
                aria-pressed={rating === value}
                onClick={() => setRating(rating === value ? "" : value)}
                className={`rounded-lg p-1.5 ${rating === value ? "text-[var(--brand-copper)]" : "text-[var(--color-text-secondary)]"}`}
              >
                <Star size={22} fill={rating === value ? "currentColor" : "none"} />
              </button>
            ))}
          </div>
        </fieldset>

        <div>
          <label htmlFor="feedback-comment" className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">Your comment</label>
          <textarea
            id="feedback-comment"
            rows={4}
            maxLength={2000}
            value={comment}
            onChange={(event) => setComment(event.target.value)}
            className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]"
          />
        </div>

        <div>
          <label htmlFor="feedback-order" className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">Order reference (optional)</label>
          <input
            id="feedback-order"
            value={orderNumber}
            maxLength={60}
            onChange={(event) => setOrderNumber(event.target.value)}
            placeholder="SD-…"
            className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]"
          />
          <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">Only an order that belongs to your account can be referenced.</p>
        </div>

        {message && <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">{message}</p>}
        {error && <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">{error}</p>}

        <button type="submit" disabled={busy || (rating === "" && comment.trim() === "")} className="btn-accent px-4 py-2 text-sm font-semibold disabled:opacity-40">
          Send feedback
        </button>
      </form>

      <section aria-labelledby="feedback-history-heading">
        <h2 id="feedback-history-heading" className="mb-2 text-lg font-bold text-[var(--color-text)]">Your previous feedback</h2>
        {state === "loading" ? (
          <p role="status" className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 size={16} className="animate-spin" /> Loading…</p>
        ) : rows.length === 0 ? (
          <p className="text-sm text-[var(--color-text-secondary)]">You have not sent feedback yet.</p>
        ) : (
          <ul className="space-y-2">
            {rows.map((row) => (
              <li key={row.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 text-sm">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="font-semibold text-[var(--color-text)]">{row.rating ? `${row.rating}/5` : "Comment"}</span>
                  <span className="text-xs text-[var(--color-text-secondary)]">{formatCrmDateTime(row.submitted_at)} · {FEEDBACK_STATUS_LABELS[row.status] ?? row.status}</span>
                </div>
                {row.comment && <p className="mt-1 text-[var(--color-text)]">{row.comment}</p>}
                {row.response_body && <p className="mt-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-2 text-xs text-[var(--color-text)]"><strong>Restaurant:</strong> {row.response_body}</p>}
              </li>
            ))}
          </ul>
        )}
      </section>

      <p className="text-xs text-[var(--color-text-secondary)]"><Link to="/account" className="underline">Back to your account</Link></p>
    </div>
  );
}

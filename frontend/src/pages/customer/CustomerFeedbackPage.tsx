import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Loader2, MessageSquareHeart, Star } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { FEEDBACK_STATUS_LABELS, formatCrmDateTime } from "@/lib/crm";
import PageHeader from "@/components/public/PageHeader";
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
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Tell us about your experience"
        subtitle="This feedback goes to the restaurant team for internal review. It is not a public review, and it is never published on the website."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <div className="sd-container grid max-w-4xl gap-6 py-8 sm:py-10">
        <form onSubmit={submit} className="sd-panel space-y-5">
          <div>
            <h2 className="sd-eyebrow">Your rating</h2>
            <div className="mt-2 flex gap-1.5" role="group" aria-label="Rating">
              {[1, 2, 3, 4, 5].map((value) => (
                <button
                  key={value}
                  type="button"
                  aria-label={`${value} star${value === 1 ? "" : "s"}`}
                  aria-pressed={rating === value}
                  onClick={() => setRating(rating === value ? "" : value)}
                  className={`grid h-11 w-11 place-items-center rounded-full border transition-colors ${
                    rating === value
                      ? "border-[var(--color-accent)] bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]"
                      : "border-[var(--color-border)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
                  }`}
                >
                  <Star size={20} fill={rating === value ? "currentColor" : "none"} aria-hidden="true" />
                </button>
              ))}
            </div>
          </div>

          <label className="sd-field">
            <span className="sd-field-label">Your comment</span>
            <textarea
              rows={4}
              maxLength={2000}
              value={comment}
              onChange={(event) => setComment(event.target.value)}
              className="sd-textarea"
              placeholder="What worked well, and what could be better?"
            />
          </label>

          <label className="sd-field">
            <span className="sd-field-label">Order reference (optional)</span>
            <input
              value={orderNumber}
              maxLength={60}
              onChange={(event) => setOrderNumber(event.target.value)}
              placeholder="SD-…"
              className="sd-input"
            />
            <span className="sd-hint">Only an order that belongs to your account can be referenced.</span>
          </label>

          {message && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{message}</p>}
          {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

          <button type="submit" disabled={busy || (rating === "" && comment.trim() === "")} className="sd-btn sd-btn--primary">
            <MessageSquareHeart size={16} aria-hidden="true" />
            Send feedback
          </button>
        </form>

        <section aria-labelledby="feedback-history-heading">
          <h2 id="feedback-history-heading" className="sd-eyebrow mb-3">Your previous feedback</h2>
          {state === "loading" ? (
            <p role="status" className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 size={16} className="animate-spin" /> Loading…</p>
          ) : rows.length === 0 ? (
            <p className="sd-panel text-sm text-[var(--color-text-secondary)]">You have not sent feedback yet.</p>
          ) : (
            <ul className="grid gap-3">
              {rows.map((row) => (
                <li key={row.id} className="sd-card p-4 text-sm sm:p-5">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="sd-label text-[var(--color-text)]">{row.rating ? `${row.rating}/5` : "Comment"}</span>
                    <span className="text-xs text-[var(--color-text-secondary)]">{formatCrmDateTime(row.submitted_at)} · {FEEDBACK_STATUS_LABELS[row.status] ?? row.status}</span>
                  </div>
                  {row.comment && <p className="sd-body mt-2 text-[var(--color-text)]">{row.comment}</p>}
                  {row.response_body && (
                    <p className="sd-inset mt-3 p-3 text-xs text-[var(--color-text)]"><strong>Restaurant:</strong> {row.response_body}</p>
                  )}
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
    </div>
  );
}

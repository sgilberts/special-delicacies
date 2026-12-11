import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { motion, useReducedMotion } from "framer-motion";
import { ArrowLeft, MessageSquareHeart, Star } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage, SD_SPRING } from "@/components/ui/MotionPrimitives";

type FeedbackRow = {
  id: number;
  reference: string;
  rating: number;
  comment: string;
  status: string;
  submitted_at: string;
  response_body: string | null;
};

export default function CustomerFeedbackPage() {
  const reduce = useReducedMotion();
  const [rows, setRows] = useState<FeedbackRow[]>([]);
  const [rating, setRating] = useState(5);
  const [comment, setComment] = useState("");
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  // The exact text already sent, so the same feedback cannot be posted twice
  // from this page; editing the message enables the button again.
  const [lastSent, setLastSent] = useState("");

  const load = useCallback(async () => {
    try {
      const res = await customerApi.get<{ data: FeedbackRow[] }>("/customer/feedback");
      setRows(res.data.data || []);
    } catch {
      setError("We could not load your previous feedback. Check your connection and retry.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    if (busy) return;
    if (!comment.trim()) {
      setError("Please add a comment before submitting your feedback.");
      return;
    }
    if (comment.trim() === lastSent) {
      setError("You have already sent this feedback. Change your message before submitting it again.");
      return;
    }
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const response = await customerApi.post<{ data: FeedbackRow }>("/customer/feedback", {
        rating,
        comment: comment.trim(),
      });
      setLastSent(comment.trim());
      setComment("");
      setNotice(`Thank you — feedback ${response.data.data?.reference ?? ""} has been sent to the restaurant team.`.replace("  ", " "));
      await load();
    } catch (err: unknown) {
      const response = (err as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
      const firstFieldError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined;
      setError(firstFieldError || response?.data?.message || "Your feedback could not be saved. Please retry.");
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

      <MotionPage className="sd-container grid max-w-4xl gap-6 py-8 sm:py-10">
        <form onSubmit={submit} className="sd-panel space-y-5">
          <div>
            <h2 className="sd-eyebrow">Your rating</h2>
            <div className="mt-2 flex gap-1.5" role="group" aria-label="Rating">
              {[1, 2, 3, 4, 5].map((value) => (
                <motion.button
                  key={value}
                  type="button"
                  whileTap={reduce ? undefined : { scale: 0.9 }}
                  transition={SD_SPRING}
                  aria-label={`${value} star${value === 1 ? "" : "s"}`}
                  aria-pressed={rating === value}
                  onClick={() => setRating(value)}
                  className={`grid h-11 w-11 place-items-center rounded-full border transition-colors ${
                    value <= rating
                      ? "border-[var(--color-accent)] bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]"
                      : "border-[var(--color-border)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
                  }`}
                >
                  <Star size={20} fill={value <= rating ? "currentColor" : "none"} aria-hidden="true" />
                </motion.button>
              ))}
            </div>
          </div>

          <label className="sd-field">
            <span className="sd-field-label">Your comment</span>
            <textarea
              required
              rows={4}
              maxLength={2000}
              value={comment}
              onChange={(event) => setComment(event.target.value)}
              className="sd-textarea"
              placeholder="What worked well, and what could be better?"
            />
          </label>

          {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
          {error && (
            <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">
              <span>{error}</span>
              <button type="button" onClick={() => void load()} className="sd-btn sd-btn--ghost sd-btn--sm">Retry</button>
            </div>
          )}

          <button type="submit" disabled={busy || !comment.trim() || comment.trim() === lastSent} className="sd-btn sd-btn--primary disabled:cursor-not-allowed disabled:opacity-50">
            <MessageSquareHeart size={16} aria-hidden="true" />
            {busy ? "Sending…" : "Send feedback"}
          </button>
        </form>

        <section aria-labelledby="feedback-history-heading">
          <h2 id="feedback-history-heading" className="sd-eyebrow mb-3">Your previous feedback</h2>
          {loading ? (
            <p role="status" className="text-sm text-[var(--color-text-secondary)]">Loading…</p>
          ) : rows.length === 0 ? (
            <p className="sd-panel text-sm text-[var(--color-text-secondary)]">You have not sent feedback yet.</p>
          ) : (
            <ul className="grid gap-3">
              {rows.map((row) => (
                <li key={row.id} className="sd-card p-4 text-sm sm:p-5">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="sd-label text-[var(--color-text)]">{row.reference} · {row.rating}/5 ★</span>
                    <span className="text-xs capitalize text-[var(--color-text-secondary)]">{row.status} · {new Date(row.submitted_at).toLocaleDateString()}</span>
                  </div>
                  {row.comment && <p className="sd-body mt-2 text-[var(--color-text)]">{row.comment}</p>}
                  {row.response_body && (
                    <p className="sd-inset mt-3 p-3 text-xs text-[var(--color-text)]"><strong>Restaurant reply:</strong> {row.response_body}</p>
                  )}
                </li>
              ))}
            </ul>
          )}
        </section>
      </MotionPage>
    </div>
  );
}

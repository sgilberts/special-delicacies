import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Star } from "lucide-react";
import customerApi from "@/lib/customerApi";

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
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to account
      </Link>
      <div>
        <h1 className="font-display text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">Share Feedback</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Your feedback is sent privately to the restaurant team.</p>
      </div>

      {notice && <p role="status" className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-semibold text-emerald-700 dark:text-emerald-300">{notice}</p>}
      {error && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm font-semibold text-rose-700 dark:text-rose-300">
          <span>{error}</span>
          <button type="button" onClick={() => void load()} className="rounded-lg border border-rose-500/40 px-3 py-1 text-xs font-bold">Retry</button>
        </div>
      )}

      <form onSubmit={submit} className="pub-card space-y-4 p-6">
        <div>
          <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Rating</label>
          <div className="flex items-center gap-2 pt-1">
            {[1, 2, 3, 4, 5].map((value) => (
              <button
                key={value}
                type="button"
                aria-label={`${value} star${value === 1 ? "" : "s"}`}
                aria-pressed={value === rating}
                onClick={() => setRating(value)}
                className="p-1 transition-transform hover:scale-110"
              >
                <Star className={`h-6 w-6 ${value <= rating ? "fill-amber-400 text-amber-400" : "text-neutral-400"}`} />
              </button>
            ))}
          </div>
        </div>
        <div>
          <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Comments</label>
          <textarea required rows={3} value={comment} onChange={(e) => setComment(e.target.value)} placeholder="Tell our culinary and service team how we did..." className="pub-input" />
        </div>
        <button type="submit" disabled={busy || !comment.trim() || comment.trim() === lastSent} className="btn-accent disabled:cursor-not-allowed disabled:opacity-50">
          {busy ? "Sending..." : "Submit Feedback"}
        </button>
      </form>

      <div className="space-y-3">
        {loading ? (
          <p className="text-sm text-[var(--color-text-secondary)]">Loading your feedback…</p>
        ) : rows.length === 0 ? (
          <p className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]">You have not submitted feedback yet.</p>
        ) : (
          rows.map((row) => (
            <div key={row.id} className="pub-card p-5">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="font-display font-bold text-[var(--color-text)]">{row.reference} · {row.rating}/5 ★</p>
                <span className="text-xs capitalize text-[var(--color-text-secondary)]">{row.status} · {new Date(row.submitted_at).toLocaleDateString()}</span>
              </div>
              <p className="mt-1.5 text-sm leading-relaxed text-[var(--color-text-secondary)]">{row.comment}</p>
              {row.response_body && <p className="mt-2 rounded-lg bg-[var(--color-background)] p-2.5 text-xs text-[var(--color-text)]"><strong>Restaurant reply:</strong> {row.response_body}</p>}
            </div>
          ))
        )}
      </div>
    </div>
  );
}

import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Star } from "lucide-react";
import customerApi from "@/lib/customerApi";

type FeedbackRow = {
  id: number;
  rating: number;
  category: string;
  comment: string;
  status: string;
  created_at: string;
};

export default function CustomerFeedbackPage() {
  const [rows, setRows] = useState<FeedbackRow[]>([]);
  const [rating, setRating] = useState(5);
  const [category, setCategory] = useState("Dining Experience");
  const [comment, setComment] = useState("");
  const [busy, setBusy] = useState(false);

  const load = async () => {
    const res = await customerApi.get<{ data: FeedbackRow[] }>("/customer/feedback");
    setRows(res.data.data || []);
  };

  useEffect(() => {
    void load();
  }, []);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      await customerApi.post("/customer/feedback", { rating, category, comment });
      setComment("");
      await load();
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to account
      </Link>
      <h1 className="font-display text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">Share Feedback</h1>

      <form onSubmit={submit} className="pub-card space-y-4 p-6">
        <div className="grid gap-4 sm:grid-cols-2">
          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Topic</label>
            <select value={category} onChange={(e) => setCategory(e.target.value)} className="pub-input">
              <option>Dining Experience</option>
              <option>Home Delivery</option>
              <option>Catering Service</option>
              <option>Customer Support</option>
            </select>
          </div>
          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Rating</label>
            <div className="flex items-center gap-2 pt-2">
              {[1, 2, 3, 4, 5].map((value) => (
                <button key={value} type="button" onClick={() => setRating(value)} className="p-1 transition-transform hover:scale-110">
                  <Star className={`h-6 w-6 ${value <= rating ? "fill-amber-400 text-amber-400" : "text-neutral-400"}`} />
                </button>
              ))}
            </div>
          </div>
        </div>
        <div>
          <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Comments</label>
          <textarea required rows={3} value={comment} onChange={(e) => setComment(e.target.value)} placeholder="Tell our culinary and service team how we did..." className="pub-input" />
        </div>
        <button type="submit" disabled={busy} className="btn-accent">
          {busy ? "Sending..." : "Submit Feedback"}
        </button>
      </form>

      <div className="space-y-3">
        {rows.map((row) => (
          <div key={row.id} className="pub-card p-5">
            <div className="flex items-center justify-between">
              <p className="font-display font-bold text-[var(--color-text)]">{row.category} · {row.rating}/5 ★</p>
              <span className="text-xs text-[var(--color-text-secondary)]">{new Date(row.created_at).toLocaleDateString()}</span>
            </div>
            <p className="mt-1.5 text-sm leading-relaxed text-[var(--color-text-secondary)]">{row.comment}</p>
          </div>
        ))}
      </div>
    </div>
  );
}

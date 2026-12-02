import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import customerApi from "@/lib/customerApi";

export default function CustomerMarketingPage() {
  const [emailOptIn, setEmailOptIn] = useState(true);
  const [smsOptIn, setSmsOptIn] = useState(true);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    customerApi.get<{ data: { email_opt_in: boolean; sms_opt_in: boolean } }>("/customer/marketing-consent").then((res) => {
      setEmailOptIn(Boolean(res.data.data?.email_opt_in));
      setSmsOptIn(Boolean(res.data.data?.sms_opt_in));
    });
  }, []);

  const save = async () => {
    await customerApi.patch("/customer/marketing-consent", {
      email_opt_in: emailOptIn,
      sms_opt_in: smsOptIn,
    });
    setSaved(true);
    setTimeout(() => setSaved(false), 3000);
  };

  return (
    <div className="mx-auto max-w-3xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to account
      </Link>
      <div className="pub-card p-6 sm:p-7 space-y-5">
        <div>
          <h1 className="font-display text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">Communication Preferences</h1>
          <p className="mt-1.5 text-sm text-[var(--color-text-secondary)]">
            Choose how you receive seasonal tasting menus, chef specials, and loyalty rewards.
          </p>
        </div>

        {saved && (
          <p className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">
            Preferences saved.
          </p>
        )}

        <label className="flex items-center justify-between gap-4 rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] p-4 cursor-pointer">
          <div>
            <p className="font-display font-bold text-[var(--color-text)]">Email Updates</p>
            <p className="text-xs text-[var(--color-text-secondary)]">New menus, festive hampers, and exclusive tasting events.</p>
          </div>
          <input type="checkbox" checked={emailOptIn} onChange={(e) => setEmailOptIn(e.target.checked)} className="h-5 w-5 accent-[var(--color-accent)]" />
        </label>

        <label className="flex items-center justify-between gap-4 rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] p-4 cursor-pointer">
          <div>
            <p className="font-display font-bold text-[var(--color-text)]">SMS Alerts</p>
            <p className="text-xs text-[var(--color-text-secondary)]">Priority vouchers and reservation reminders.</p>
          </div>
          <input type="checkbox" checked={smsOptIn} onChange={(e) => setSmsOptIn(e.target.checked)} className="h-5 w-5 accent-[var(--color-accent)]" />
        </label>

        <button type="button" onClick={() => void save()} className="btn-accent">
          Save Preferences
        </button>
      </div>
    </div>
  );
}

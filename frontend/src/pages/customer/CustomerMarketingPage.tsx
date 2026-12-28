import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, LoaderCircle, Mail, MessageSquare } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage } from "@/components/ui/MotionPrimitives";
import {
  preferencesChanged, preferencesFrom,
  type ConsentSummary, type MarketingChannel, type MarketingPreferences,
} from "@/lib/marketingPreferences";

const OPTIONS: Array<{ channel: MarketingChannel; title: string; detail: string; icon: typeof Mail }> = [
  { channel: "email", title: "Email updates", detail: "New menus, festive hampers and exclusive tasting events.", icon: Mail },
  { channel: "sms", title: "SMS alerts", detail: "Priority vouchers and reservation reminders.", icon: MessageSquare },
];

type ConsentResponse = { data: { channels: ConsentSummary } };

export default function CustomerMarketingPage() {
  // Null until the saved choices arrive: a checkbox is never drawn from a guess.
  const [saved, setSaved] = useState<MarketingPreferences | null>(null);
  const [choices, setChoices] = useState<MarketingPreferences>({});
  const [loadFailed, setLoadFailed] = useState(false);
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoadFailed(false);
    try {
      const response = await customerApi.get<ConsentResponse>("/customer/marketing-consent");
      const next = preferencesFrom(response.data.data?.channels);
      setSaved(next);
      setChoices(next);
    } catch {
      setLoadFailed(true);
    }
  }, []);

  useEffect(() => { void load(); }, [load]);

  const save = async () => {
    setSaving(true); setNotice(""); setError("");
    try {
      const response = await customerApi.patch<ConsentResponse>("/customer/marketing-consent", choices);
      const next = preferencesFrom(response.data.data?.channels);
      setSaved(next);
      setChoices(next);
      setNotice("Preferences saved.");
    } catch {
      setError("Your preferences were not saved. Check your connection and try again.");
    } finally {
      setSaving(false);
    }
  };

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Marketing preferences"
        subtitle="Choose how you receive seasonal tasting menus, chef specials and loyalty rewards."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <MotionPage className="sd-container grid max-w-4xl gap-5 py-8 sm:py-10">
        {loadFailed && (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">
            <span>Your preferences could not be loaded.</span>
            <button type="button" onClick={() => void load()} className="sd-btn sd-btn--ghost sd-btn--sm">Try again</button>
          </div>
        )}

        <section aria-busy={saved === null && !loadFailed} className="sd-card divide-y divide-[var(--color-border)]">
          {OPTIONS.map(({ channel, title, detail, icon: Icon }) => {
            const available = saved !== null && saved[channel] !== undefined;
            return (
              <label key={channel} className={`flex items-center justify-between gap-3 p-4 sm:p-5 ${available ? "cursor-pointer" : ""}`}>
                <span className="flex min-w-0 items-start gap-3">
                  <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                    <Icon size={16} aria-hidden="true" />
                  </span>
                  <span>
                    <span className="sd-label block text-[var(--color-text)]">{title}</span>
                    <span className="mt-1 block text-xs text-[var(--color-text-secondary)]">{detail}</span>
                    {saved !== null && !available && (
                      <span className="mt-1 block text-xs font-semibold text-[var(--color-text-secondary)]">Not offered by the restaurant yet.</span>
                    )}
                  </span>
                </span>
                {saved === null ? (
                  <span className="h-5 w-5 shrink-0 rounded bg-[var(--color-border)]" aria-hidden="true" />
                ) : (
                  <input
                    type="checkbox"
                    checked={choices[channel] ?? false}
                    disabled={!available || saving}
                    onChange={(event) => {
                      const { checked } = event.target;
                      setChoices((current) => ({ ...current, [channel]: checked }));
                      setNotice("");
                    }}
                    className="h-5 w-5 shrink-0 accent-[var(--color-accent)] disabled:opacity-40"
                  />
                )}
              </label>
            );
          })}
        </section>

        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

        <button
          type="button"
          onClick={() => void save()}
          disabled={saving || saved === null || !preferencesChanged(saved, choices)}
          className="sd-btn sd-btn--primary sm:justify-self-start"
        >
          {saving && <LoaderCircle size={16} className="animate-spin" aria-hidden="true" />}
          {saving ? "Saving…" : "Save preferences"}
        </button>

        <p className="sd-hint">
          Order, delivery and receipt notifications are controlled separately in the{" "}
          <Link to="/account/notifications" className="underline">notification centre</Link>.
        </p>
      </MotionPage>
    </div>
  );
}

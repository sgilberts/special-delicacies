import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Mail } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage } from "@/components/ui/MotionPrimitives";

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
        <section className="sd-card divide-y divide-[var(--color-border)]">
          <label className="flex cursor-pointer flex-wrap items-center justify-between gap-3 p-4 sm:p-5">
            <div className="flex min-w-0 items-start gap-3">
              <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                <Mail size={16} aria-hidden="true" />
              </span>
              <div>
                <p className="sd-label text-[var(--color-text)]">Email updates</p>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">New menus, festive hampers and exclusive tasting events.</p>
              </div>
            </div>
            <input type="checkbox" checked={emailOptIn} onChange={(e) => setEmailOptIn(e.target.checked)} className="h-5 w-5 accent-[var(--color-accent)]" />
          </label>

          <label className="flex cursor-pointer flex-wrap items-center justify-between gap-3 p-4 sm:p-5">
            <div className="flex min-w-0 items-start gap-3">
              <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                <Mail size={16} aria-hidden="true" />
              </span>
              <div>
                <p className="sd-label text-[var(--color-text)]">SMS alerts</p>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Priority vouchers and reservation reminders.</p>
              </div>
            </div>
            <input type="checkbox" checked={smsOptIn} onChange={(e) => setSmsOptIn(e.target.checked)} className="h-5 w-5 accent-[var(--color-accent)]" />
          </label>
        </section>

        {saved && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">Preferences saved.</p>}

        <button type="button" onClick={() => void save()} className="sd-btn sd-btn--primary sm:justify-self-start">
          Save preferences
        </button>

        <p className="sd-hint">
          Order, delivery and receipt notifications are controlled separately in the{" "}
          <Link to="/account/notifications" className="underline">notification centre</Link>.
        </p>
      </MotionPage>
    </div>
  );
}

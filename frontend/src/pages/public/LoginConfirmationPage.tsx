import { useCallback, useEffect, useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { AlertTriangle, CheckCircle2, LoaderCircle, ShieldAlert, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { formatSecurityMoment } from "@/lib/twoFactor";

type ConfirmationEvent = {
  occurred_at: string | null;
  device_label: string;
  device_category: string | null;
  os: string | null;
  browser: string | null;
  location: string;
  risk_level: string;
  confirmation_status: string | null;
  session_status: "active" | "revoked" | null;
};

type ConfirmationSummary = {
  account: { name: string; email: string };
  event: ConfirmationEvent | null;
  expires_at: string;
  action: string | null;
  used: boolean;
  notice: string;
};

type Outcome = { status: "confirmed" | "reported"; sessionRevoked: boolean | null };

function failureMessage(cause: unknown): string {
  const data = (cause as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
  const fieldError = data?.data?.errors?.token?.[0];
  if (fieldError) return fieldError;
  if (data?.status === 429) return "Too many attempts. Wait a moment and open the link again.";
  return data?.data?.message || "This confirmation link could not be checked. Open your login devices to review the sign-in instead.";
}

/**
 * The public "was this you?" page.
 *
 * The single-use token from the security email is validated on the backend and
 * never rendered, logged or put in the document title. Redeeming it never signs
 * the visitor in and never shows anything beyond a masked account address.
 */
export default function LoginConfirmationPage() {
  const { publicId = "" } = useParams();
  const [searchParams, setSearchParams] = useSearchParams();
  const confirm = useConfirm();
  const restaurantName = useRestaurantName();

  // Captured once: after the action the token is stripped from the address bar.
  const [token] = useState(() => searchParams.get("token") ?? "");

  const [summary, setSummary] = useState<ConfirmationSummary | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState<"confirm" | "report" | null>(null);
  const [outcome, setOutcome] = useState<Outcome | null>(null);

  useEffect(() => {
    document.title = `Confirm a sign-in | ${restaurantName}`;
    const meta = document.createElement("meta");
    meta.name = "robots";
    meta.content = "noindex, nofollow";
    document.head.appendChild(meta);
    return () => { meta.remove(); };
  }, [restaurantName]);

  const load = useCallback(async () => {
    if (!publicId || !token) {
      setLoading(false);
      setError("This link is incomplete. Open the button in the security email again, or review the sign-in from your account security page.");
      return;
    }

    setLoading(true);
    setError("");
    try {
      const response = await api.get<{ success: boolean; data: ConfirmationSummary }>(
        `/security/confirmations/${encodeURIComponent(publicId)}`,
        { params: { token } },
      );
      setSummary(response.data.data);
    } catch (cause) {
      setSummary(null);
      setError(failureMessage(cause));
    } finally {
      setLoading(false);
    }
  }, [publicId, token]);

  useEffect(() => { void load(); }, [load]);

  const act = async (action: "confirm" | "report") => {
    if (!summary) return;

    if (action === "report") {
      const approved = await confirm({
        title: "Report this sign-in as not yours?",
        message:
          "The session will be ended where it is still active, the device will be marked as not recognised, and our security team will be alerted.",
        confirmLabel: "Report this sign-in",
        tone: "danger",
      });
      if (!approved) return;
    }

    setBusy(action);
    setError("");
    try {
      const response = await api.post<{ success: boolean; message?: string; data: { status: "confirmed" | "reported"; session_revoked?: boolean } }>(
        `/security/confirmations/${encodeURIComponent(publicId)}`,
        { token, action },
      );
      setOutcome({
        status: response.data.data.status,
        sessionRevoked: action === "report" ? Boolean(response.data.data.session_revoked) : null,
      });
      // The token is single-use and now spent; keep it out of the address bar.
      setSearchParams(new URLSearchParams(), { replace: true });
    } catch (cause) {
      setError(failureMessage(cause));
    } finally {
      setBusy(null);
    }
  };

  const shell = (children: React.ReactNode) => (
    <div className="min-h-screen bg-[var(--color-background)] px-4 py-10 sm:py-16">
      <div className="mx-auto w-full max-w-2xl">
        <Link to="/" className="sd-eyebrow inline-block text-[var(--color-text-secondary)] no-underline">
          {restaurantName}
        </Link>
        <div className="sd-panel mt-4">{children}</div>
        <p className="mt-4 text-center text-xs text-[var(--color-text-secondary)]">
          Sign-in details are confirmed by your account&apos;s own security records. Need help?{" "}
          <Link to="/contact" className="font-semibold text-[var(--color-accent)]">Contact us</Link>.
        </p>
      </div>
    </div>
  );

  if (loading) {
    return shell(
      <p className="flex items-center justify-center gap-2 py-8 text-sm text-[var(--color-text-secondary)]" role="status">
        <LoaderCircle size={18} className="animate-spin" aria-hidden="true" /> Checking this confirmation link…
      </p>,
    );
  }

  if (outcome) {
    const confirmed = outcome.status === "confirmed";
    return shell(
      <div className="space-y-4 text-center">
        <span className="mx-auto grid h-12 w-12 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]">
          {confirmed ? <ShieldCheck size={24} aria-hidden="true" /> : <ShieldAlert size={24} aria-hidden="true" />}
        </span>
        <h1 className="sd-headline-md text-[var(--color-text)]">
          {confirmed ? "Thank you — that sign-in is recorded as yours." : "Thank you for telling us."}
        </h1>

        {confirmed ? (
          <p className="sd-body text-[var(--color-text-secondary)]">
            No further action is needed. You can review every device signed in to your account at any time.
          </p>
        ) : (
          <div className="space-y-2 text-left">
            <p className="sd-body text-[var(--color-text-secondary)]">
              {outcome.sessionRevoked
                ? "That sign-in session has been ended, the device has been marked as not recognised, and our security team has been alerted."
                : "The sign-in had already ended, so there was no session left to revoke. The device has been marked as not recognised and our security team has been alerted."}
            </p>
            <p className="sd-body text-[var(--color-text-secondary)]">
              Next steps: change your password, review your login devices, and check that your authenticator and passkeys
              are still the ones you expect.
            </p>
          </div>
        )}

        <div className="flex flex-wrap justify-center gap-2 pt-2">
          <Link to="/account/security" className="sd-btn sd-btn--primary sd-btn--sm">Review my login devices</Link>
          <Link to="/account/password/forgot" className="sd-btn sd-btn--secondary sd-btn--sm">Change my password</Link>
        </div>
      </div>,
    );
  }

  if (!summary) {
    return shell(
      <div className="space-y-4 text-center">
        <span className="mx-auto grid h-12 w-12 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]">
          <AlertTriangle size={24} aria-hidden="true" />
        </span>
        <h1 className="sd-headline-md text-[var(--color-text)]">This link can no longer be used</h1>
        <p role="alert" className="sd-body text-[var(--color-text-secondary)]">{error}</p>
        <p className="text-xs text-[var(--color-text-secondary)]">
          Confirmation links expire quickly and work once. Your account&apos;s security page always shows the current
          state of every sign-in.
        </p>
        <div className="flex flex-wrap justify-center gap-2 pt-2">
          <Link to="/account/security" className="sd-btn sd-btn--primary sd-btn--sm">Review my login devices</Link>
          <Link to="/account/login" className="sd-btn sd-btn--secondary sd-btn--sm">Sign in</Link>
        </div>
      </div>,
    );
  }

  const event = summary.event;

  return shell(
    <div className="space-y-4">
      <div>
        <span className="sd-eyebrow">Sign-in confirmation</span>
        <h1 className="sd-headline-md mt-1 text-[var(--color-text)]">Was this you?</h1>
        <p className="sd-body mt-2 text-[var(--color-text-secondary)]">
          We sent a security notice to {summary.account.email}. Confirm whether the sign-in below was yours.
        </p>
      </div>

      {error && (
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">
          {error}
        </p>
      )}

      {event ? (
        <dl className="grid gap-3 rounded-[var(--radius-md)] bg-[var(--color-surface-muted)] p-4 sm:grid-cols-2">
          <div>
            <dt className="text-[11px] font-semibold uppercase tracking-[0.12em] text-[var(--color-text-secondary)]">When</dt>
            <dd className="text-sm font-semibold text-[var(--color-text)]">{formatSecurityMoment(event.occurred_at)}</dd>
          </div>
          <div>
            <dt className="text-[11px] font-semibold uppercase tracking-[0.12em] text-[var(--color-text-secondary)]">Device</dt>
            <dd className="text-sm font-semibold text-[var(--color-text)]">
              {event.device_label}
              {event.os ? ` · ${event.os}` : ""}
              {event.browser ? ` · ${event.browser}` : ""}
            </dd>
          </div>
          <div>
            <dt className="text-[11px] font-semibold uppercase tracking-[0.12em] text-[var(--color-text-secondary)]">Approximate location</dt>
            <dd className="text-sm font-semibold text-[var(--color-text)]">{event.location}</dd>
          </div>
          <div>
            <dt className="text-[11px] font-semibold uppercase tracking-[0.12em] text-[var(--color-text-secondary)]">Session</dt>
            <dd className="text-sm font-semibold text-[var(--color-text)]">
              {event.session_status === "revoked" ? "Ended" : event.session_status === "active" ? "Still signed in" : "Not recorded"}
            </dd>
          </div>
        </dl>
      ) : (
        <p className="rounded-[var(--radius-md)] bg-[var(--color-surface-muted)] p-4 text-sm text-[var(--color-text-secondary)]">
          The sign-in record for this link is no longer available. Review your login devices to see the current state.
        </p>
      )}

      {event && event.risk_level !== "low" && (
        <p className="flex items-start gap-2 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-warning,#d97706)_12%,transparent)] p-3 text-xs text-[var(--color-text-secondary)]">
          <AlertTriangle size={14} className="mt-0.5 shrink-0" aria-hidden="true" />
          This sign-in was flagged as unusual. That is a risk signal, not proof of compromise — VPNs, mobile carriers and
          corporate networks often change the apparent location.
        </p>
      )}

      <p className="text-xs text-[var(--color-text-secondary)]">{summary.notice}</p>

      <div className="flex flex-col gap-2 pt-2 sm:flex-row">
        <button
          type="button"
          onClick={() => void act("confirm")}
          disabled={busy !== null || !event}
          className="sd-btn sd-btn--primary sd-btn--sm flex-1"
        >
          {busy === "confirm" ? <><LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> Recording…</> : <><CheckCircle2 size={15} aria-hidden="true" /> Yes, that was me</>}
        </button>
        <button
          type="button"
          onClick={() => void act("report")}
          disabled={busy !== null || !event}
          className="sd-btn sd-btn--secondary sd-btn--sm flex-1 text-[var(--color-danger)]"
        >
          {busy === "report" ? <><LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> Reporting…</> : <><ShieldAlert size={15} aria-hidden="true" /> No, that was not me</>}
        </button>
      </div>

      <p className="text-center text-[11px] text-[var(--color-text-secondary)]">
        This link expires {formatSecurityMoment(summary.expires_at)} and can be used once.
        {summary.used ? " It has already been used." : ""}
      </p>
    </div>,
  );
}

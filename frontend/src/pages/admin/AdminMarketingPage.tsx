import { useCallback, useEffect, useState } from "react";
import { AlertCircle, Loader2, Mail, Megaphone, Send, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { CAMPAIGN_STATUS_LABELS, can, CRM_PERMISSIONS, formatCrmDateTime } from "@/lib/crm";
import type { CampaignRow, ConsentRow } from "@/types/crm";

type Tab = "consent" | "campaigns";

interface ConsentResponse {
  data: ConsentRow[];
  meta: { current_page: number; last_page: number; total: number };
  channels: string[];
  transactional_preferences_are_separate: boolean;
}

interface CampaignResponse {
  data: CampaignRow[];
  meta: { current_page: number; last_page: number; total: number };
  sending: { enabled: boolean; message: string | null };
  channels: string[];
}

/**
 * Phase 20 — marketing consent and campaign foundation.
 *
 * Consent is separate from the transactional notification preferences, and
 * campaign sending is disabled until the owner approves the marketing policy:
 * the backend refuses every send, so this screen can only draft and approve.
 */
export default function AdminMarketingPage() {
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const roles = user?.roles ?? [];

  const canView = can(permissions, roles, CRM_PERMISSIONS.marketingView);
  const canConsent = can(permissions, roles, CRM_PERMISSIONS.consent);
  const canCampaigns = can(permissions, roles, CRM_PERMISSIONS.campaigns);
  const canSend = can(permissions, roles, CRM_PERMISSIONS.campaignSend);

  const [tab, setTab] = useState<Tab>("consent");
  const [consentRows, setConsentRows] = useState<ConsentRow[]>([]);
  const [channels, setChannels] = useState<string[]>(["email"]);
  const [consentMeta, setConsentMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
  const [campaigns, setCampaigns] = useState<CampaignRow[]>([]);
  const [sending, setSending] = useState<{ enabled: boolean; message: string | null }>({ enabled: false, message: null });
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [busy, setBusy] = useState(false);
  const [consentForm, setConsentForm] = useState({ customer_id: "", channel: "email", state: "granted" });
  const [campaignForm, setCampaignForm] = useState({ subject: "", body: "" });

  useEffect(() => {
    document.title = "Marketing | Special Delicacies Admin";
  }, []);

  const loadConsent = useCallback(async () => {
    if (!canView) return;
    setState("loading");
    setError("");
    try {
      const response = await api.get<ConsentResponse>("/admin/marketing/consent");
      setConsentRows(response.data.data);
      setConsentMeta(response.data.meta);
      setChannels(response.data.channels);
      setState("ready");
    } catch (cause) {
      const failure = cause as { response?: { status?: number } };
      setState("error");
      setError(failure.response?.status === 403 ? "You do not have permission to view marketing consent." : "Marketing consent could not be loaded.");
    }
  }, [canView]);

  const loadCampaigns = useCallback(async () => {
    try {
      const response = await api.get<CampaignResponse>("/admin/marketing/campaigns");
      setCampaigns(response.data.data);
      setSending(response.data.sending);
    } catch {
      setCampaigns([]);
    }
  }, []);

  useEffect(() => { void loadConsent(); void loadCampaigns(); }, [loadConsent, loadCampaigns]);

  const recordConsent = async () => {
    setBusy(true);
    setError("");
    setMessage("");
    try {
      await api.post(`/admin/marketing/consent/${Number(consentForm.customer_id)}`, {
        channel: consentForm.channel,
        state: consentForm.state,
      });
      setMessage("Marketing consent recorded. Transactional notification preferences are unchanged.");
      setConsentForm({ customer_id: "", channel: channels[0] ?? "email", state: "granted" });
      await loadConsent();
    } catch (cause) {
      const failure = cause as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } };
      setError(failure.response?.status === 403 ? "Recording consent requires its own permission." : failure.response?.data?.message ?? "The consent event could not be recorded.");
    } finally {
      setBusy(false);
    }
  };

  const draft = async () => {
    setBusy(true);
    setError("");
    setMessage("");
    try {
      await api.post("/admin/marketing/campaigns", { subject: campaignForm.subject, body: campaignForm.body, channel: "email" });
      setMessage("Campaign drafted. Sending remains disabled until the marketing policy is approved.");
      setCampaignForm({ subject: "", body: "" });
      await loadCampaigns();
    } catch (cause) {
      const failure = cause as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } };
      const firstError = failure.response?.data?.errors ? Object.values(failure.response.data.errors)[0]?.[0] : undefined;
      setError(failure.response?.status === 403 ? "Drafting campaigns requires its own permission." : firstError ?? failure.response?.data?.message ?? "The campaign could not be drafted.");
    } finally {
      setBusy(false);
    }
  };

  const act = async (id: number, action: "submit" | "approve" | "send") => {
    setBusy(true);
    setError("");
    setMessage("");
    try {
      await api.post(`/admin/marketing/campaigns/${id}/${action}`);
      setMessage(action === "send" ? "Campaign sent." : `Campaign ${action === "submit" ? "submitted for approval" : "approved"}.`);
      await loadCampaigns();
    } catch (cause) {
      const failure = cause as { response?: { status?: number; data?: { message?: string } } };
      setError(failure.response?.data?.message ?? "The campaign action could not be completed.");
    } finally {
      setBusy(false);
    }
  };

  if (!canView) {
    return (
      <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-6">
        <h1 className="text-lg font-black text-[var(--color-text)]">Marketing</h1>
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">Your role does not include marketing access.</p>
      </section>
    );
  }

  return (
    <div className="space-y-4">
      <header>
        <h1 className="flex items-center gap-2 text-xl font-black tracking-tight text-[var(--color-text)]">
          <Megaphone size={20} className="text-[var(--brand-copper)]" /> Marketing
        </h1>
        <p className="mt-1 max-w-3xl text-sm text-[var(--color-text-secondary)]">
          Marketing consent is recorded separately from order and delivery notifications. Receiving a transactional message is never treated as
          consent, and withdrawing marketing consent never stops transactional messages.
        </p>
      </header>

      <nav aria-label="Marketing areas" className="flex gap-2">
        {([["consent", "Consent register"], ["campaigns", "Campaigns"]] as [Tab, string][]).map(([key, label]) => (
          <button key={key} type="button" onClick={() => setTab(key)} aria-current={tab === key ? "page" : undefined}
            className={`min-h-10 rounded-xl px-3 text-sm font-semibold ${tab === key ? "bg-[var(--color-accent)] text-white" : "bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"}`}>
            {label}
          </button>
        ))}
      </nav>

      {message && <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">{message}</p>}
      {error && <p role="alert" className="flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200"><AlertCircle size={16} /> {error}</p>}

      {tab === "consent" && (
        <section className="space-y-3">
          {canConsent && (
            <div className="flex flex-wrap items-end gap-2 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4">
              <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Customer ID
                <input type="number" min={1} value={consentForm.customer_id} onChange={(event) => setConsentForm({ ...consentForm, customer_id: event.target.value })} className="mt-1 block w-32 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
              </label>
              <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Channel
                <select value={consentForm.channel} onChange={(event) => setConsentForm({ ...consentForm, channel: event.target.value })} className="mt-1 block rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]">
                  {channels.map((channel) => <option key={channel} value={channel}>{channel}</option>)}
                </select>
              </label>
              <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Decision
                <select value={consentForm.state} onChange={(event) => setConsentForm({ ...consentForm, state: event.target.value })} className="mt-1 block rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]">
                  <option value="granted">Granted</option>
                  <option value="withdrawn">Withdrawn</option>
                </select>
              </label>
              <button type="button" disabled={busy || consentForm.customer_id === ""} onClick={() => void recordConsent()} className="btn-accent inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold disabled:opacity-40">
                <ShieldCheck size={14} /> Record consent
              </button>
            </div>
          )}

          <div className="overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)]">
            {state === "loading" ? (
              <p role="status" className="flex items-center justify-center gap-2 p-10 text-sm text-[var(--color-text-secondary)]"><Loader2 size={18} className="animate-spin" /> Loading consent…</p>
            ) : consentRows.length === 0 ? (
              <div className="p-10 text-center">
                <Mail size={26} className="mx-auto text-[var(--color-text-secondary)] opacity-50" />
                <p className="mt-2 font-semibold text-[var(--color-text)]">No marketing consent recorded</p>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">No consent event means no consent. Nobody can be marketed to yet.</p>
              </div>
            ) : (
              <table className="w-full text-left text-sm">
                <thead>
                  <tr className="border-b border-[var(--color-border)] bg-[var(--color-background)]/50 text-xs font-semibold uppercase tracking-wider text-[var(--color-text-secondary)]">
                    <th scope="col" className="px-4 py-3">Customer</th>
                    {channels.map((channel) => <th key={channel} scope="col" className="px-4 py-3 capitalize">{channel}</th>)}
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {consentRows.map((row) => (
                    <tr key={row.customer.id}>
                      <td className="px-4 py-3">
                        <p className="font-semibold text-[var(--color-text)]">{row.customer.name}</p>
                        <p className="text-xs text-[var(--color-text-secondary)]">{row.customer.email ?? row.customer.phone}</p>
                      </td>
                      {channels.map((channel) => {
                        const entry = row.channels[channel];
                        return (
                          <td key={channel} className="px-4 py-3 text-xs">
                            <p className="font-semibold text-[var(--color-text)]">{entry ? (entry.state === "granted" ? "Granted" : "Withdrawn") : "No consent"}</p>
                            {entry && <p className="text-[var(--color-text-secondary)]">{entry.source} · {formatCrmDateTime(entry.recorded_at)}</p>}
                          </td>
                        );
                      })}
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
            <p className="border-t border-[var(--color-border)] px-4 py-2 text-[11px] text-[var(--color-text-secondary)]">
              {consentMeta.total} customer(s) with a recorded consent event.
            </p>
          </div>
        </section>
      )}

      {tab === "campaigns" && (
        <section className="space-y-3">
          <div className="rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
            <p className="font-semibold">Campaign sending is disabled.</p>
            <p className="mt-1">{sending.message ?? "The owner must approve the marketing consent and delivery policy before any message is sent."}</p>
          </div>

          {canCampaigns && (
            <div className="space-y-2 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4">
              <label htmlFor="campaign-subject" className="text-xs font-semibold text-[var(--color-text-secondary)]">Subject</label>
              <input id="campaign-subject" value={campaignForm.subject} maxLength={200} onChange={(event) => setCampaignForm({ ...campaignForm, subject: event.target.value })} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
              <label htmlFor="campaign-body" className="text-xs font-semibold text-[var(--color-text-secondary)]">Message</label>
              <textarea id="campaign-body" rows={3} value={campaignForm.body} onChange={(event) => setCampaignForm({ ...campaignForm, body: event.target.value })} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
              <button type="button" disabled={busy || campaignForm.subject.trim() === "" || campaignForm.body.trim() === ""} onClick={() => void draft()} className="btn-accent px-4 py-2 text-sm font-semibold disabled:opacity-40">Save draft</button>
            </div>
          )}

          <div className="overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)]">
            {campaigns.length === 0 ? (
              <p className="p-10 text-center text-sm text-[var(--color-text-secondary)]">No campaigns drafted.</p>
            ) : (
              <ul className="divide-y divide-[var(--color-border)]">
                {campaigns.map((campaign) => (
                  <li key={campaign.id} className="space-y-2 p-4">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div>
                        <p className="font-semibold text-[var(--color-text)]">{campaign.subject}</p>
                        <p className="text-xs text-[var(--color-text-secondary)]">{campaign.channel} · drafted {formatCrmDateTime(campaign.created_at)}{campaign.approved_by ? ` · approved by ${campaign.approved_by}` : ""}</p>
                      </div>
                      <span className="rounded-full border border-[var(--color-border)] px-2.5 py-1 text-[11px] font-semibold text-[var(--color-text-secondary)]">
                        {CAMPAIGN_STATUS_LABELS[campaign.status] ?? campaign.status}
                      </span>
                    </div>
                    <p className="text-sm text-[var(--color-text)]">{campaign.body}</p>
                    <div className="flex flex-wrap gap-2">
                      {canCampaigns && campaign.status === "draft" && (
                        <button type="button" disabled={busy} onClick={() => void act(campaign.id, "submit")} className="rounded-lg border border-[var(--color-border)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text)] disabled:opacity-40">Submit for approval</button>
                      )}
                      {canSend && campaign.status === "awaiting_approval" && (
                        <button type="button" disabled={busy} onClick={() => void act(campaign.id, "approve")} className="rounded-lg border border-[var(--color-border)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text)] disabled:opacity-40">Approve</button>
                      )}
                      {canSend && (
                        <button
                          type="button"
                          disabled
                          title={sending.message ?? "Sending is disabled until the marketing policy is approved."}
                          aria-describedby={`campaign-send-note-${campaign.id}`}
                          className="inline-flex cursor-not-allowed items-center gap-1.5 rounded-lg border border-[var(--color-border)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text-secondary)] opacity-60"
                        >
                          <Send size={12} /> Send campaign
                        </button>
                      )}
                      <span id={`campaign-send-note-${campaign.id}`} className="self-center text-[11px] text-[var(--color-text-secondary)]">
                        Sending is refused by the backend until the marketing policy is approved.
                      </span>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </section>
      )}
    </div>
  );
}

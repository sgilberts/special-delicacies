import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, Building2, Check, GraduationCap } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";

type OrganisationSummary = { id: number; reference: string; name: string; type: string; status: string; role: string; membership_status: string };
const organisationTypeLabels: Record<string, string> = { corporate: "Corporate", school: "School" };
type ReceivedInvitation = { id: number; organisation: { id: number; reference: string; name: string }; invited_by: { name: string }; expires_at: string };

export default function OrganisationsPage() {
  const [organisations, setOrganisations] = useState<OrganisationSummary[]>([]);
  const [invitations, setInvitations] = useState<ReceivedInvitation[]>([]);
  const [form, setForm] = useState({ name: "", type: "corporate", description: "", business_email: "", business_phone: "", address: "" });
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [loading, setLoading] = useState(true);

  async function refresh() {
    setLoading(true);
    try {
      const [orgs, invites] = await Promise.all([
        customerApi.get<{ data: OrganisationSummary[] }>("/customer/organisations"),
        customerApi.get<{ data: ReceivedInvitation[] }>("/customer/invitations"),
      ]);
      setOrganisations(orgs.data.data); setInvitations(invites.data.data);
    } catch { setError("Could not load your organisations and invitations."); }
    finally { setLoading(false); }
  }
  useEffect(() => { void refresh(); }, []);

  async function create(event: FormEvent) {
    event.preventDefault(); setError(""); setNotice("");
    try {
      await customerApi.post("/customer/organisations", { ...form, business_email: form.business_email || null });
      setForm({ name: "", type: "corporate", description: "", business_email: "", business_phone: "", address: "" });
      setNotice("Organisation created. You are its owner."); refresh();
    } catch { setError("Organisation creation failed. Please check the details and try again."); }
  }

  async function acceptInvitation(invitationId: number) {
    setError(""); setNotice("");
    try {
      await customerApi.post(`/customer/invitations/${invitationId}/accept`);
      setNotice("Invitation accepted."); await refresh();
    } catch { setError("This invitation is expired or no longer available."); await refresh(); }
  }

  const input = (key: keyof typeof form, label: string, type = "text", required = false) => (
    <label className="sd-field">
      <span className="sd-field-label">{label}</span>
      <input required={required} type={type} value={form[key]} onChange={event => setForm({ ...form, [key]: event.target.value })} className="sd-input" />
    </label>
  );

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Your organisations"
        subtitle="Choose an organisation to manage its profile and memberships."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <MotionPage className="sd-container grid gap-8 py-8 sm:py-10">
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

        <section aria-labelledby="memberships-heading">
          <h2 id="memberships-heading" className="sd-eyebrow mb-3">Memberships</h2>
          {loading ? (
            <p className="text-sm text-[var(--color-text-secondary)]">Loading…</p>
          ) : organisations.length === 0 ? (
            <p className="sd-panel text-sm text-[var(--color-text-secondary)]">You do not belong to an organisation yet.</p>
          ) : (
            <div className="grid gap-3 sm:grid-cols-2">
              {organisations.map(org => (
                <MotionCard key={org.id}>
                  <Link to={org.type === "school" ? `/account/schools/${org.id}` : `/account/organisations/${org.id}`} className="sd-card block p-5 text-[var(--color-text)] no-underline transition-colors hover:border-[var(--color-accent)] h-full">
                    <span className="flex items-start justify-between gap-3">
                      <span className="sd-headline-sm">{org.name}</span>
                      <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                        {org.type === "school" ? <GraduationCap size={17} aria-hidden="true" /> : <Building2 size={17} aria-hidden="true" />}
                      </span>
                    </span>
                    <span className="mt-2 flex flex-wrap gap-1.5">
                      <span className="sd-chip">{organisationTypeLabels[org.type] ?? org.type}</span>
                      <span className="sd-chip">{org.role}</span>
                      <span className="sd-chip">{org.status}</span>
                    </span>
                    <span className="mt-2 block font-mono text-[11px] text-[var(--color-text-secondary)]">{org.reference}</span>
                  </Link>
                </MotionCard>
              ))}
            </div>
          )}
        </section>

        <section aria-labelledby="invitations-heading">
          <h2 id="invitations-heading" className="sd-eyebrow mb-3">Invitations for you</h2>
          {invitations.length === 0 ? (
            <p className="sd-panel text-sm text-[var(--color-text-secondary)]">No pending invitations.</p>
          ) : (
            <div className="grid gap-3">
              {invitations.map(invitation => (
                <article key={invitation.id} className="sd-card flex flex-wrap items-center justify-between gap-3 p-4 sm:p-5">
                  <div className="min-w-0">
                    <p className="sd-headline-sm">{invitation.organisation.name}</p>
                    <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Invited by {invitation.invited_by.name} · expires {new Date(invitation.expires_at).toLocaleDateString()}</p>
                  </div>
                  <button onClick={() => void acceptInvitation(invitation.id)} className="sd-btn sd-btn--primary sd-btn--sm">
                    <Check size={15} aria-hidden="true" /> Accept
                  </button>
                </article>
              ))}
            </div>
          )}
        </section>

        <section className="sd-panel">
          <h2 className="sd-headline-md">Create an organisation</h2>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">You will become its initial owner.</p>
          <form onSubmit={create} className="mt-5 grid gap-4 sm:grid-cols-2">
            {input("name", "Organisation name", "text", true)}
            <label className="sd-field">
              <span className="sd-field-label">Organisation type</span>
              <select required value={form.type} onChange={event => setForm({ ...form, type: event.target.value })} className="sd-select">
                <option value="corporate">Corporate</option>
                <option value="school">School</option>
              </select>
            </label>
            {input("business_email", "Business email", "email")}
            {input("business_phone", "Business telephone", "tel")}
            <label className="sd-field sm:col-span-2">
              <span className="sd-field-label">Description</span>
              <textarea rows={3} value={form.description} onChange={event => setForm({ ...form, description: event.target.value })} className="sd-textarea" />
            </label>
            <label className="sd-field sm:col-span-2">
              <span className="sd-field-label">Address</span>
              <textarea rows={2} value={form.address} onChange={event => setForm({ ...form, address: event.target.value })} className="sd-textarea" />
            </label>
            <button className="sd-btn sd-btn--primary sm:col-span-2 sm:justify-self-start">Create organisation</button>
          </form>
        </section>
      </MotionPage>
    </div>
  );
}

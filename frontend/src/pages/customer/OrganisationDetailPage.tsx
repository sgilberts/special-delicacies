import { useEffect, useState, type FormEvent } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, Users } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { MotionPage } from "@/components/ui/MotionPrimitives";

type Organisation = { id: number; reference: string; name: string; type: "corporate" | "school"; description: string | null; business_email: string | null; business_phone: string | null; address: string | null; status: "active" | "suspended"; role: "owner" | "administrator" | "manager" | "member" };
type Member = { id: number; customer: { id: number; name: string; email: string | null; phone: string }; role: string; status: string; permissions?: string[]; joined_at: string | null; approved_at: string | null };
type OrganisationInvitation = { id: number; customer: { id: number; name: string }; status: string; expires_at: string; accepted_at: string | null; cancelled_at: string | null };
type OrganisationOrder = { id: number; order_number: string; order_type: string; status: string; payment_status: string; total: string; created_at: string; items: { item_name: string; quantity: number }[] };

export default function OrganisationDetailPage() {
  const confirm = useConfirm();
  const { organisationId } = useParams();
  const [organisation, setOrganisation] = useState<Organisation | null>(null);
  const [members, setMembers] = useState<Member[]>([]);
  const [invitations, setInvitations] = useState<OrganisationInvitation[]>([]);
  const [orders, setOrders] = useState<OrganisationOrder[]>([]);
  const [customerId, setCustomerId] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  async function refresh() {
    if (!organisationId) return;
    try {
      const o = await customerApi.get<{ data: Organisation }>(`/customer/organisations/${organisationId}`);
      setOrganisation(o.data.data);
      if (o.data.data.status === "active") {
        const m = await customerApi.get<{ data: Member[] }>(`/customer/organisations/${organisationId}/members`);
        setMembers(m.data.data);
        if (["owner", "administrator", "manager"].includes(o.data.data.role)) {
          const orgOrders = await customerApi.get<{ data: OrganisationOrder[] }>(`/customer/organisations/${organisationId}/orders`);
          setOrders(orgOrders.data.data);
        } else setOrders([]);
        if (o.data.data.role === "owner" || o.data.data.role === "administrator") {
          const invites = await customerApi.get<{ data: OrganisationInvitation[] }>(`/customer/organisations/${organisationId}/invitations`);
          setInvitations(invites.data.data);
        } else setInvitations([]);
      } else { setMembers([]); setInvitations([]); setOrders([]); }
    } catch { setError("You cannot access this organisation, or it is no longer available."); }
  }
  useEffect(() => { void refresh(); }, [organisationId]);

  async function updateProfile(event: FormEvent) {
    event.preventDefault(); if (!organisationId || !organisation) return;
    setError(""); setNotice("");
    try {
      const response = await customerApi.patch<{ data: Organisation }>(`/customer/organisations/${organisationId}`, {
        name: organisation.name, type: organisation.type, description: organisation.description, business_email: organisation.business_email,
        business_phone: organisation.business_phone, address: organisation.address,
      });
      setOrganisation(response.data.data); setNotice("Organisation profile updated.");
    } catch { setError("You do not have permission to update this profile, or the submitted details are invalid."); }
  }

  async function changeStatus() {
    if (!organisationId || !organisation) return;
    setError(""); setNotice("");
    try {
      const status = organisation.status === "active" ? "suspended" : "active";
      const response = await customerApi.patch<{ data: Organisation }>(`/customer/organisations/${organisationId}/status`, { status });
      setOrganisation(response.data.data); setNotice(`Organisation ${status}.`);
    } catch { setError("Only the organisation owner can change its status."); }
  }

  async function changeMember(member: Member, updates: { role?: string; status?: string }) {
    if (!organisationId) return;
    setError(""); setNotice("");
    try {
      const operation = updates.role ? "role" : "status";
      await customerApi.patch(`/customer/organisations/${organisationId}/members/${member.id}/${operation}`, updates);
      setNotice("Membership updated."); await refresh();
    } catch { setError("This membership change is not allowed."); }
  }

  async function changeFinancialAccess(member: Member, enabled: boolean) {
    if (!organisationId) return;
    setError(""); setNotice("");
    try {
      await customerApi.patch(`/customer/organisations/${organisationId}/members/${member.id}/financial-access`, { enabled });
      setNotice(`Financial visibility ${enabled ? "granted" : "removed"} for ${member.customer.name}.`); await refresh();
    } catch { setError("Only an authorised organisation owner or administrator can change financial visibility for this member."); await refresh(); }
  }

  async function inviteCustomer(event: FormEvent) {
    event.preventDefault(); if (!organisationId) return;
    setError(""); setNotice("");
    try {
      await customerApi.post(`/customer/organisations/${organisationId}/invitations`, { customer_id: Number(customerId) });
      setCustomerId(""); setNotice("Invitation sent to the customer's in-app inbox."); await refresh();
    } catch { setError("Invitation could not be created. Confirm the customer ID and check for an existing membership or invitation."); }
  }

  async function cancelInvitation(invitationId: number) {
    if (!organisationId) return;
    if (!await confirm({
      title: "Cancel invitation?",
      message: "The pending invitation will be withdrawn and the person will no longer be able to accept it.",
      confirmLabel: "Cancel invitation",
      tone: "danger",
    })) return;
    setError(""); setNotice("");
    try { await customerApi.delete(`/customer/organisations/${organisationId}/invitations/${invitationId}`); setNotice("Invitation cancelled."); await refresh(); }
    catch { setError("Invitation is no longer pending."); await refresh(); }
  }

  if (error && !organisation) {
    return (
      <div className="sd-container py-8">
        <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>
        <Link to="/account/organisations" className="sd-btn sd-btn--ghost sd-btn--sm mt-4">Back to organisations</Link>
      </div>
    );
  }
  if (!organisation) return <div className="sd-container py-16 text-center text-[var(--color-text-secondary)]">Loading organisation…</div>;

  const canManage = organisation.role === "owner" || organisation.role === "administrator";
  const fields: (keyof Pick<Organisation, "name" | "business_email" | "business_phone" | "address" | "description">)[] = ["name", "business_email", "business_phone", "address", "description"];
  const labels: Record<string, string> = { name: "Name", business_email: "Business email", business_phone: "Business telephone", address: "Address", description: "Description" };

  return (
    <div>
      <PageHeader
        eyebrow={organisation.type === "school" ? "School organisation" : "Corporate organisation"}
        title={organisation.name}
        subtitle={`${organisation.reference} · ${organisation.role} · ${organisation.status}`}
        align="start"
        actions={
          <>
            {organisation.role === "owner" && (
              <button onClick={() => void changeStatus()} className="sd-btn sd-btn--secondary">
                {organisation.status === "active" ? "Suspend organisation" : "Reactivate organisation"}
              </button>
            )}
            <Link to="/account/organisations" className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> Organisations
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid max-w-5xl gap-7 py-8 sm:py-10">
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

        <section className="sd-panel">
          <h2 className="sd-eyebrow">Organisation profile</h2>
          <form onSubmit={updateProfile} className="mt-4 grid gap-4 sm:grid-cols-2">
            <label className="sd-field">
              <span className="sd-field-label">Organisation type</span>
              <select disabled={!canManage || organisation.status !== "active"} value={organisation.type} onChange={event => setOrganisation({ ...organisation, type: event.target.value as Organisation["type"] })} className="sd-select">
                <option value="corporate">Corporate</option>
                <option value="school">School</option>
              </select>
            </label>
            {fields.map(field => (
              <label key={field} className={`sd-field ${field === "address" || field === "description" ? "sm:col-span-2" : ""}`}>
                <span className="sd-field-label">{labels[field]}</span>
                {field === "description" || field === "address" ? (
                  <textarea
                    rows={field === "description" ? 3 : 2}
                    disabled={!canManage || organisation.status !== "active"}
                    value={organisation[field] ?? ""}
                    onChange={event => setOrganisation({ ...organisation, [field]: event.target.value })}
                    className="sd-textarea"
                  />
                ) : (
                  <input
                    required={field === "name"}
                    type={field === "business_email" ? "email" : field === "business_phone" ? "tel" : "text"}
                    disabled={!canManage || organisation.status !== "active"}
                    value={organisation[field] ?? ""}
                    onChange={event => setOrganisation({ ...organisation, [field]: event.target.value || null })}
                    className="sd-input"
                  />
                )}
              </label>
            ))}
            {canManage && organisation.status === "active" && (
              <button className="sd-btn sd-btn--primary sm:col-span-2 sm:justify-self-start">Save changes</button>
            )}
          </form>
        </section>

        {orders.length > 0 && (
          <section>
            <h2 className="sd-eyebrow mb-1">Organisation orders</h2>
            <p className="sd-body mb-3 text-[var(--color-text-secondary)]">Orders placed for {organisation.name}. Only members with order visibility can see this history.</p>
            <div className="grid gap-3">
              {orders.map(order => (
                <article key={order.id} className="sd-card p-4 sm:p-5">
                  <div className="flex flex-wrap justify-between gap-2">
                    <div>
                      <h3 className="sd-headline-sm">{order.order_number}</h3>
                      <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{new Date(order.created_at).toLocaleString()} · {order.order_type.replaceAll("_", " ")}</p>
                    </div>
                    <p className="sd-label-lg font-bold">GH₵{Number(order.total).toFixed(2)}</p>
                  </div>
                  <p className="mt-2 text-sm">{order.status.replaceAll("_", " ")} · payment {order.payment_status}</p>
                  <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{order.items.map(item => `${item.quantity} × ${item.item_name}`).join(", ")}</p>
                </article>
              ))}
            </div>
          </section>
        )}

        <section>
          <h2 className="sd-eyebrow mb-1">Members</h2>
          <p className="sd-body mb-3 text-[var(--color-text-secondary)]">Membership roles and access grants apply only to this organisation.</p>
          <div className="grid gap-3">
            {members.map(member => (
              <article key={member.id} className="sd-card grid gap-3 p-4 sm:grid-cols-[1fr_auto] sm:items-center sm:p-5">
                <div className="flex items-start gap-3">
                  <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                    <Users size={16} aria-hidden="true" />
                  </span>
                  <div>
                    <p className="sd-label text-[var(--color-text)]">{member.customer.name}{member.role === "owner" ? " · Owner" : ""}</p>
                    <p className="text-sm text-[var(--color-text-secondary)]">{member.customer.email || member.customer.phone} · {member.status}</p>
                  </div>
                </div>
                {canManage && member.status === "active" && (
                  <div className="flex flex-wrap items-center gap-2">
                    {member.role !== "owner" && (
                      <>
                        <select aria-label={`Role for ${member.customer.name}`} value={member.role} disabled={organisation.role === "administrator" && member.role === "administrator"} onChange={event => void changeMember(member, { role: event.target.value })} className="sd-select min-h-10 w-auto py-1.5 text-sm">
                          {!(organisation.role === "administrator" && member.role === "administrator") && <option value="administrator">Administrator</option>}
                          <option value="manager">Manager</option>
                          <option value="member">Member</option>
                        </select>
                        <select aria-label={`Status for ${member.customer.name}`} value={member.status} disabled={organisation.role === "administrator" && member.role === "administrator"} onChange={event => void changeMember(member, { status: event.target.value })} className="sd-select min-h-10 w-auto py-1.5 text-sm">
                          <option value="active">Active</option>
                          <option value="suspended">Suspended</option>
                          <option value="removed">Removed</option>
                        </select>
                      </>
                    )}
                    <label className="flex min-h-10 items-center gap-2 rounded-[var(--radius-pill)] border border-[var(--color-border)] px-3 text-sm">
                      <input type="checkbox" checked={member.permissions?.includes("financials.view") ?? false} disabled={organisation.role === "administrator" && (member.role === "administrator" || member.role === "owner")} onChange={event => void changeFinancialAccess(member, event.target.checked)} className="accent-[var(--color-accent)]" />
                      View invoice payment details
                    </label>
                  </div>
                )}
              </article>
            ))}
            {members.length === 0 && <p className="sd-panel text-sm text-[var(--color-text-secondary)]">No members yet.</p>}
          </div>
        </section>

        {canManage && organisation.status === "active" && (
          <section className="sd-panel">
            <h2 className="sd-headline-md">Invite an existing customer</h2>
            <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Enter their customer ID. The invitation appears only in that signed-in account and expires in seven days; no email or phone number is used as identity proof.</p>
            <form onSubmit={inviteCustomer} className="mt-4 flex flex-col gap-2 sm:flex-row">
              <label className="sr-only" htmlFor="invite-customer-id">Customer ID</label>
              <input id="invite-customer-id" required type="number" min="1" value={customerId} onChange={event => setCustomerId(event.target.value)} placeholder="Customer ID" className="sd-input min-w-0 flex-1" />
              <button className="sd-btn sd-btn--primary">Create invitation</button>
            </form>
            <div className="mt-4 grid gap-2">
              {invitations.map(invitation => (
                <div key={invitation.id} className="sd-inset flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
                  <span>{invitation.customer.name} · {invitation.status} · expires {new Date(invitation.expires_at).toLocaleDateString()}</span>
                  {invitation.status === "pending" && (
                    <button onClick={() => void cancelInvitation(invitation.id)} className="sd-btn sd-btn--secondary sd-btn--sm">Cancel</button>
                  )}
                </div>
              ))}
            </div>
          </section>
        )}
      </MotionPage>
    </div>
  );
}

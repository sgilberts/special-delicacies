import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, ArrowUpRight, Building2, Mail, MapPin, Phone, ShieldCheck, Users } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { ErrorBanner, LoadingState, Panel, StatusPill } from "@/components/inventory/InventoryUi";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { formatNotificationDate, notificationInitials, statusTone } from "@/lib/notifications";

type OrganisationMember = {
  id: number;
  customer: { id: number; name: string; email: string | null; phone: string | null } | null;
  role: string;
  status: string;
};

type OrganisationDetail = {
  id: number;
  reference: string;
  name: string;
  type: string;
  status: string;
  description: string | null;
  business_email: string | null;
  business_phone: string | null;
  address: string | null;
  requires_order_approval: boolean;
  approval_policy_updated_at: string | null;
  approval_policy_updated_by: string | null;
  created_at: string | null;
  memberships_count: number;
  corporate_orders_count: number;
  school_orders_count: number;
  documents_count: number;
  can_view_members: boolean;
  owner: { id: number; name: string; email: string | null; phone: string | null } | null;
  members: OrganisationMember[];
};

function DetailRow({ label, value }: { label: string; value: string | null | undefined }) {
  return (
    <div className="min-w-0">
      <dt className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">{label}</dt>
      <dd className="mt-1 break-words text-sm font-semibold text-[var(--color-text)]">{value || "—"}</dd>
    </div>
  );
}

function roleLabel(role: string): string {
  return role.replace(/_/g, " ").replace(/\b\w/g, (character) => character.toUpperCase());
}

/**
 * Staff destination for an organisation notification.
 *
 * The page only reads the organisation. It reuses the existing organisation
 * model and API conventions; it is not a second organisations module and has no
 * list, create or edit controls.
 */
export default function AdminOrganisationDetailPage() {
  const { organisationId = "" } = useParams();
  const { user } = useAuth();
  const [organisation, setOrganisation] = useState<OrganisationDetail | null>(null);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setError("");
    try {
      const response = await api.get<{ data: OrganisationDetail }>(`/admin/organisations/${organisationId}`);
      setOrganisation(response.data.data);
    } catch {
      setError("This organisation is not available for your account.");
      setOrganisation(null);
    }
  }, [organisationId]);

  useEffect(() => {
    void load();
  }, [load]);

  if (error) {
    return (
      <div className="mx-auto max-w-3xl space-y-4">
        <Link to="/admin/notifications" className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-accent)] no-underline hover:underline">
          <ArrowLeft className="h-4 w-4" /> Back to notifications
        </Link>
        <ErrorBanner message={error} />
      </div>
    );
  }

  if (!organisation) return <LoadingState label="Loading organisation…" />;

  const modulePath = organisation.type === "school" ? "/admin/schools" : "/admin/corporate-orders";
  const moduleLabel = organisation.type === "school" ? "Open school accounts" : "Open corporate orders";
  const canOpenModule = organisation.type === "school"
    ? hasAnyPermission(user?.permissions, ["school_accounts.view", "school_accounts.manage"], user?.roles)
    : hasAnyPermission(user?.permissions, ["corporate_orders.view", "corporate_orders.manage", "corporate_orders.approve"], user?.roles);

  return (
    <div className="mx-auto max-w-3xl space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Link to="/admin/notifications" className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-accent)] no-underline hover:underline">
          <ArrowLeft className="h-4 w-4" /> Back to notifications
        </Link>
        {canOpenModule ? (
          <Link to={modulePath} className="inline-flex items-center gap-1.5 text-sm font-bold text-[var(--color-accent)] no-underline hover:underline">
            {moduleLabel} <ArrowUpRight className="h-4 w-4" />
          </Link>
        ) : null}
      </div>

      <section
        className="overflow-hidden rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-sm"
        aria-labelledby="organisation-title"
      >
        <div className="relative px-5 py-6 sm:px-7" style={{ background: "var(--gradient-sunset-spice)" }}>
          <div className="flex flex-wrap items-center gap-2 text-white/90">
            <span className="inline-flex items-center gap-1.5 rounded-full bg-black/20 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em]">
              <Building2 className="h-3 w-3" /> {organisation.type}
            </span>
            <span className="inline-flex items-center gap-1.5 rounded-full bg-black/20 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em]">
              {organisation.reference}
            </span>
          </div>
          <h1 id="organisation-title" className="font-display mt-3 text-xl font-extrabold leading-snug text-white sm:text-2xl">
            {organisation.name}
          </h1>
          <div className="mt-2 flex flex-wrap items-center gap-2">
            <span className="rounded-full bg-white/90 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em] text-[#3b2314]">
              {organisation.status}
            </span>
            {organisation.requires_order_approval ? (
              <span className="rounded-full bg-black/20 px-2.5 py-1 text-[10px] font-bold uppercase tracking-[0.16em] text-white">
                Order approval required
              </span>
            ) : null}
          </div>
        </div>

        <div className="space-y-5 px-5 py-6 sm:px-7">
          {organisation.description ? (
            <div>
              <h2 className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--color-text-secondary)]">About</h2>
              <p className="mt-2 whitespace-pre-line text-sm leading-relaxed text-[var(--color-text)]">{organisation.description}</p>
            </div>
          ) : null}

          <dl className="grid gap-4 sm:grid-cols-2">
            <DetailRow label="Organisation type" value={roleLabel(organisation.type)} />
            <DetailRow label="Status" value={roleLabel(organisation.status)} />
            <DetailRow label="Business email" value={organisation.business_email} />
            <DetailRow label="Business telephone" value={organisation.business_phone} />
            <DetailRow label="Address" value={organisation.address} />
            <DetailRow label="Registered" value={formatNotificationDate(organisation.created_at)} />
          </dl>

          <div className="grid gap-3 sm:grid-cols-3">
            <div className="rounded-2xl border border-[var(--color-border)] p-3">
              <p className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Representatives</p>
              <p className="mt-1 text-lg font-extrabold text-[var(--color-text)]">{organisation.memberships_count}</p>
            </div>
            <div className="rounded-2xl border border-[var(--color-border)] p-3">
              <p className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Meal orders</p>
              <p className="mt-1 text-lg font-extrabold text-[var(--color-text)]">
                {organisation.type === "school" ? organisation.school_orders_count : organisation.corporate_orders_count}
              </p>
            </div>
            <div className="rounded-2xl border border-[var(--color-border)] p-3">
              <p className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">Documents</p>
              <p className="mt-1 text-lg font-extrabold text-[var(--color-text)]">{organisation.documents_count}</p>
            </div>
          </div>

          <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/60 p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="flex items-center gap-2">
                <ShieldCheck className="h-4 w-4 text-[var(--color-accent)]" />
                <p className="text-sm font-bold text-[var(--color-text)]">Order approval policy</p>
              </div>
              <StatusPill label={organisation.requires_order_approval ? "Approval required" : "Direct ordering"} tone={organisation.requires_order_approval ? "warning" : "success"} />
            </div>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
              {organisation.requires_order_approval
                ? "Representatives submit orders and a different authorised representative approves them."
                : "Representatives place orders directly."}
              {organisation.approval_policy_updated_at
                ? ` Last changed by ${organisation.approval_policy_updated_by ?? "staff"} on ${formatNotificationDate(organisation.approval_policy_updated_at)}.`
                : " Default policy."}
            </p>
          </div>

          <div className="rounded-2xl border border-[var(--color-border)] p-4">
            <div className="flex items-center gap-2">
              <Users className="h-4 w-4 text-[var(--color-accent)]" />
              <p className="text-sm font-bold text-[var(--color-text)]">People</p>
            </div>

            {!organisation.can_view_members ? (
              <p className="mt-2 text-xs text-[var(--color-text-secondary)]">
                Representative contact details require the customers.view permission.
              </p>
            ) : (
              <div className="mt-3 space-y-3">
                {organisation.owner ? (
                  <div className="flex items-start gap-3">
                    <span
                      className="grid h-10 w-10 shrink-0 place-items-center rounded-full text-xs font-bold text-white"
                      style={{ background: "var(--gradient-sunset-spice)" }}
                      aria-hidden="true"
                    >
                      {notificationInitials(organisation.owner.name)}
                    </span>
                    <div className="min-w-0">
                      <p className="text-sm font-bold text-[var(--color-text)]">{organisation.owner.name}</p>
                      <p className="text-xs text-[var(--color-text-secondary)]">Owner</p>
                      <p className="mt-0.5 flex items-center gap-1.5 text-xs text-[var(--color-text-secondary)]">
                        <Phone className="h-3 w-3" /> {organisation.owner.phone || "No phone on file"}
                      </p>
                      <p className="mt-0.5 flex items-center gap-1.5 text-xs text-[var(--color-text-secondary)]">
                        <Mail className="h-3 w-3" /> {organisation.owner.email || "No email on file"}
                      </p>
                    </div>
                  </div>
                ) : null}

                {organisation.members.length === 0 ? (
                  <p className="text-xs text-[var(--color-text-secondary)]">No representatives recorded yet.</p>
                ) : (
                  <ul className="divide-y divide-[var(--color-border)]">
                    {organisation.members.map((member) => (
                      <li key={member.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div className="min-w-0">
                          <p className="truncate text-sm font-semibold text-[var(--color-text)]">
                            {member.customer?.name ?? "Removed representative"}
                          </p>
                          <p className="text-xs text-[var(--color-text-secondary)]">
                            {roleLabel(member.role)}
                            {member.customer?.email ? ` · ${member.customer.email}` : ""}
                            {member.customer?.phone ? ` · ${member.customer.phone}` : ""}
                          </p>
                        </div>
                        <StatusPill label={roleLabel(member.status)} tone={statusTone(member.status)} />
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            )}
          </div>

          <div className="flex items-start gap-2 rounded-xl bg-[var(--color-surface-secondary)]/60 p-3 text-[11px] text-[var(--color-text-secondary)]">
            <MapPin className="mt-0.5 h-3.5 w-3.5 shrink-0 text-[var(--color-accent)]" />
            This page only reads the organisation. Profile, membership and financial changes stay in their owning modules.
          </div>
        </div>
      </section>

      <Panel>
        <p className="text-xs text-[var(--color-text-secondary)]">
          Opened from a notification. Deleting that notification never changes this organisation.
        </p>
      </Panel>
    </div>
  );
}

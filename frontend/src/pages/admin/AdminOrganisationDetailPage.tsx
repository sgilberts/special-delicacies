import { useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, Building2, GraduationCap, Mail, MapPin, Phone, Users } from "lucide-react";
import api from "@/lib/api";
import { LoadingState, PageHeader, Panel, StatusPill } from "@/components/inventory/InventoryUi";
import { formatDateTime } from "@/lib/intelligence";
import { statusTone } from "@/lib/notifications";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { useRestaurantName } from "@/hooks/useRestaurantName";

/**
 * Read-only staff destination for an organisation notification.
 *
 * The organisation is resolved by the id the notification carries, so the
 * action always opens that exact record. A missing or forbidden organisation
 * renders the unavailable state instead of an empty page or a crash.
 */

interface OrganisationMember {
  id: number;
  name: string | null;
  email: string | null;
  phone: string | null;
  role: string;
  status: string;
  joined_at: string | null;
}

interface OrganisationDetail {
  id: number;
  reference: string;
  name: string;
  type: "corporate" | "school";
  status: string;
  description: string | null;
  business_email: string | null;
  business_phone: string | null;
  address: string | null;
  requires_order_approval: boolean;
  approval_policy_updated_at: string | null;
  approval_policy_updated_by: string | null;
  owner_name: string | null;
  created_at: string | null;
  counts: { memberships: number; active_memberships: number; corporate_meal_orders: number };
  membership_roles: Record<string, number>;
  members: OrganisationMember[];
}

function humanise(value: string | null | undefined): string {
  if (!value) return "—";
  return value.replace(/_/g, " ").replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function Fact({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <dt className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">{label}</dt>
      <dd className="mt-1 text-sm font-semibold text-[var(--color-text)]">{value}</dd>
    </div>
  );
}

export default function AdminOrganisationDetailPage() {
  const restaurantName = useRestaurantName();
  const { organisationId } = useParams();
  const [organisation, setOrganisation] = useState<OrganisationDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    document.title = `Organisation | ${restaurantName} Admin`;
  }, [restaurantName]);

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError(null);
    api
      .get<{ data: OrganisationDetail }>(`/admin/organisations/${organisationId}`)
      .then((response) => {
        if (active) setOrganisation(response.data.data);
      })
      .catch((err: unknown) => {
        if (!active) return;
        const status = (err as { response?: { status?: number } })?.response?.status;
        setError(
          status === 404
            ? "This organisation is no longer available. It may have been deleted, or your account no longer has access to it."
            : "The organisation could not be loaded. Please retry in a moment.",
        );
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [organisationId]);

  const backLink = (
    <Link
      to="/admin/notifications"
      className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-accent)] no-underline hover:underline"
    >
      <ArrowLeft className="h-4 w-4" /> Back to notifications
    </Link>
  );

  if (loading) {
    return (
      <div className="space-y-4">
        {backLink}
        <LoadingState label="Loading organisation…" />
      </div>
    );
  }

  if (error || !organisation) {
    return (
      <div className="space-y-4">
        {backLink}
        <Panel>
          <div className="flex items-start gap-3">
            <span className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]">
              <Building2 className="h-5 w-5" />
            </span>
            <div>
              <h1 className="text-lg font-extrabold text-[var(--color-text)]">Organisation unavailable</h1>
              <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
                {error ?? "This organisation is no longer available."}
              </p>
              <Link
                to="/admin/notifications"
                className="mt-3 inline-flex text-sm font-bold text-[var(--color-accent)] no-underline hover:underline"
              >
                Return to the notification centre
              </Link>
            </div>
          </div>
        </Panel>
      </div>
    );
  }

  const TypeIcon = organisation.type === "school" ? GraduationCap : Building2;

  // Every member is loaded with the organisation, so the shared table sorts and pages them.
  const memberColumns: DataTableColumn<OrganisationMember>[] = [
    {
      key: "member",
      label: "Member",
      cardTitle: true,
      sortValue: (member) => member.name ?? "",
      sortType: "text",
      render: (member) => member.name || "Unknown member",
    },
    {
      key: "role",
      label: "Role",
      sortValue: (member) => member.role,
      sortType: "text",
      render: (member) => humanise(member.role),
    },
    {
      key: "status",
      label: "Status",
      sortValue: (member) => member.status,
      sortType: "status",
      render: (member) => <StatusPill label={humanise(member.status)} tone={statusTone(member.status)} />,
    },
    {
      key: "joined",
      label: "Joined",
      sortValue: (member) => member.joined_at,
      sortType: "date",
      render: (member) => formatDateTime(member.joined_at),
    },
  ];

  return (
    <div className="mx-auto max-w-4xl space-y-5">
      {backLink}

      <PageHeader
        title={organisation.name}
        subtitle={`${organisation.reference} · ${organisation.type === "school" ? "School account" : "Corporate account"}`}
        actions={<StatusPill label={humanise(organisation.status)} tone={statusTone(organisation.status)} />}
      />

      <Panel>
        <div className="flex items-start gap-4">
          <span
            className="grid h-14 w-14 shrink-0 place-items-center rounded-2xl text-white"
            style={{ background: "var(--gradient-sunset-spice)" }}
            aria-hidden="true"
          >
            <TypeIcon className="h-6 w-6" />
          </span>
          <div className="min-w-0">
            <p className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--color-text-secondary)]">About</p>
            <p className="mt-1 text-sm leading-relaxed text-[var(--color-text)]">
              {organisation.description || "No description was recorded for this organisation."}
            </p>
          </div>
        </div>

        <dl className="mt-5 grid gap-4 border-t border-[var(--color-border)] pt-4 sm:grid-cols-2 lg:grid-cols-3">
          <Fact label="Account owner" value={organisation.owner_name || "—"} />
          <Fact label="Created" value={formatDateTime(organisation.created_at)} />
          <Fact label="Classification" value={humanise(organisation.type)} />
          <Fact
            label="Order approval"
            value={organisation.requires_order_approval ? "Internal approval required" : "Orders placed directly"}
          />
          <Fact
            label="Policy last changed"
            value={
              organisation.approval_policy_updated_at
                ? `${formatDateTime(organisation.approval_policy_updated_at)}${organisation.approval_policy_updated_by ? ` · ${organisation.approval_policy_updated_by}` : ""}`
                : "Never changed"
            }
          />
          <Fact label="Corporate meal orders" value={String(organisation.counts.corporate_meal_orders)} />
        </dl>
      </Panel>

      <Panel>
        <h2 className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">
          Contact details
        </h2>
        <div className="mt-3 grid gap-3 sm:grid-cols-3">
          <p className="flex items-start gap-2 text-sm text-[var(--color-text)]">
            <Mail className="mt-0.5 h-4 w-4 shrink-0 text-[var(--color-accent)]" />
            <span className="min-w-0 break-words">{organisation.business_email || "No business email on file"}</span>
          </p>
          <p className="flex items-start gap-2 text-sm text-[var(--color-text)]">
            <Phone className="mt-0.5 h-4 w-4 shrink-0 text-[var(--color-accent)]" />
            <span className="min-w-0 break-words">{organisation.business_phone || "No business phone on file"}</span>
          </p>
          <p className="flex items-start gap-2 text-sm text-[var(--color-text)]">
            <MapPin className="mt-0.5 h-4 w-4 shrink-0 text-[var(--color-accent)]" />
            <span className="min-w-0 break-words">{organisation.address || "No address on file"}</span>
          </p>
        </div>
      </Panel>

      <Panel>
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h2 className="flex items-center gap-2 text-sm font-bold text-[var(--color-text)]">
            <Users className="h-4 w-4 text-[var(--color-accent)]" /> Membership
          </h2>
          <p className="text-xs font-semibold text-[var(--color-text-secondary)]">
            {organisation.counts.active_memberships} active of {organisation.counts.memberships}
          </p>
        </div>

        <div className="mt-3">
          <DataTable
            columns={memberColumns}
            rows={organisation.members}
            rowKey={(member) => member.id}
            caption={`${restaurantName} organisation membership`}
            emptyLabel={`Individual ${restaurantName} member records are shown only to staff who may already read customer records. The membership count above is always available.`}
            defaultPageSize={10}
          />
        </div>
      </Panel>
    </div>
  );
}

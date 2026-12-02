import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, ArrowUpRight, Building2, FileText, ShoppingBag } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";

type Organisation = {
  id: number;
  reference: string;
  name: string;
  status: string;
  role: string;
  requires_order_approval: boolean;
  abilities: { view_menus: boolean; place_orders: boolean; approve_orders: boolean; view_orders: boolean };
  pending_approvals: number;
  open_orders: number;
};

const roleLabels: Record<string, string> = {
  owner: "Owner", administrator: "Administrator", manager: "Meal-order manager", member: "Member",
};

export default function CorporateDashboardPage() {
  const [organisations, setOrganisations] = useState<Organisation[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    customerApi.get<{ data: Organisation[] }>("/customer/corporate")
      .then((response) => setOrganisations(response.data.data))
      .catch(() => setError("We could not load your corporate accounts. Please sign in again."))
      .finally(() => setLoading(false));
  }, []);

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Corporate meals"
        subtitle="Browse weekly menus, place meal orders and follow approval and payment."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <div className="sd-container grid max-w-5xl gap-5 py-8 sm:py-10">
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
        {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading your corporate accounts…</p>}

        {!loading && !error && organisations.length === 0 && (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
            You do not belong to a corporate account yet. <Link to="/account/organisations" className="font-semibold text-[var(--color-accent)]">Create or join an organisation</Link>.
          </p>
        )}

        <div className="grid gap-4 sm:grid-cols-2">
          {organisations.map((organisation) => (
            <section key={organisation.id} className="sd-panel flex flex-col gap-4">
              <div className="flex items-start justify-between gap-3">
                <div>
                  <h2 className="sd-headline-md">{organisation.name}</h2>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{organisation.reference} · {roleLabels[organisation.role] ?? organisation.role}</p>
                </div>
                <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                  <Building2 size={18} aria-hidden="true" />
                </span>
              </div>

              <div className="flex flex-wrap gap-2">
                {organisation.requires_order_approval
                  ? <span className="sd-chip sd-chip--accent">Approval required</span>
                  : <span className="sd-chip">Direct ordering</span>}
                {organisation.status !== "active" && <span className="sd-chip text-[var(--color-danger)]">Suspended</span>}
                {organisation.pending_approvals > 0 && <span className="sd-chip">{organisation.pending_approvals} awaiting approval</span>}
              </div>

              <div className="mt-auto flex flex-wrap gap-2">
                {organisation.abilities.view_menus && (
                  <Link to={`/account/corporate/${organisation.id}/menu`} className="sd-btn sd-btn--secondary sd-btn--sm">
                    <FileText size={15} aria-hidden="true" /> Weekly menu
                  </Link>
                )}
                {organisation.abilities.view_orders && (
                  <Link to={`/account/corporate/${organisation.id}/orders`} className="sd-btn sd-btn--secondary sd-btn--sm">
                    <ShoppingBag size={15} aria-hidden="true" /> Orders{organisation.open_orders > 0 ? ` (${organisation.open_orders})` : ""}
                  </Link>
                )}
                {organisation.abilities.place_orders && (
                  <Link to={`/account/corporate/${organisation.id}/orders/new`} className="sd-btn sd-btn--primary sd-btn--sm">
                    <ArrowUpRight size={15} aria-hidden="true" /> New meal order
                  </Link>
                )}
                <Link to={`/account/organisations/${organisation.id}/contracts`} className="sd-btn sd-btn--ghost sd-btn--sm">Contracts</Link>
              </div>
            </section>
          ))}
        </div>
      </div>
    </div>
  );
}

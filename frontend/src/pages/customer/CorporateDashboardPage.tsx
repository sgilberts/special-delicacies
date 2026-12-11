import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, ArrowUpRight, Building2, FileText, ShoppingBag } from "lucide-react";
import customerApi, { clearCustomerSession } from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";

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

type LoadError =
  | { kind: "auth"; message: string }
  | { kind: "verification"; message: string; missing: string[] }
  | { kind: "network"; message: string }
  | null;

const roleLabels: Record<string, string> = {
  owner: "Owner", administrator: "Administrator", manager: "Meal-order manager", member: "Member",
};

export default function CorporateDashboardPage() {
  const [organisations, setOrganisations] = useState<Organisation[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<LoadError>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const response = await customerApi.get<{ data: Organisation[] }>("/customer/corporate");
      setOrganisations(Array.isArray(response.data.data) ? response.data.data : []);
    } catch (err) {
      const status = (err as { response?: { status?: number; data?: { message?: string; code?: string; missing?: string[] } } })
        .response;
      if (status?.status === 401) {
        clearCustomerSession();
        setError({ kind: "auth", message: "Your session has expired. Sign in again to view your corporate accounts." });
      } else if (status?.status === 403 && status.data?.code === "customer_verification_required") {
        setError({
          kind: "verification",
          message: status.data.message || "Verify both your email address and telephone number to use corporate meals.",
          missing: status.data.missing ?? [],
        });
      } else if (status?.status === 403) {
        setError({ kind: "auth", message: status.data?.message || "This customer account cannot access corporate meals." });
      } else {
        setError({ kind: "network", message: "We could not load your corporate accounts. Check your connection and try again." });
      }
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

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

      <MotionPage className="sd-container grid max-w-5xl gap-5 py-8 sm:py-10">
        {error && (
          <div role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">
            <p>{error.message}</p>
            {error.kind === "auth" && (
              <Link to="/account/login" className="mt-2 inline-block font-semibold underline">Sign in again</Link>
            )}
            {error.kind === "verification" && (
              <Link to="/account" className="mt-2 inline-block font-semibold underline">
                Verify {error.missing.length ? error.missing.join(" and ") : "your account details"}
              </Link>
            )}
          </div>
        )}
        {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading your corporate accounts…</p>}

        {!loading && !error && organisations.length === 0 && (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
            You do not belong to a corporate account yet. <Link to="/account/organisations" className="font-semibold text-[var(--color-accent)]">Create or join an organisation</Link>.
          </p>
        )}

        <div className="grid gap-4 sm:grid-cols-2">
          {organisations.map((organisation) => (
            <MotionCard key={organisation.id}>
              <section className="sd-panel flex flex-col gap-4 h-full">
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
            </MotionCard>
          ))}
        </div>
        {error?.kind === "network" && (
          <button type="button" onClick={() => void load()} className="sd-btn sd-btn--secondary sd-btn--sm sm:justify-self-start">
            Try again
          </button>
        )}
      </MotionPage>
    </div>
  );
}

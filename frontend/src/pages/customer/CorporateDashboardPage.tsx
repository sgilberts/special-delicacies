import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import customerApi from "@/lib/customerApi";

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
    <main className="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to="/account" className="text-sm font-semibold text-[var(--color-accent)]">← Your account</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Corporate meals</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Browse weekly menus, place meal orders and follow approval and payment.</p>
        </div>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading your corporate accounts…</p>}

      {!loading && !error && organisations.length === 0 && (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>
          You do not belong to a corporate account yet. <Link to="/account/organisations" className="font-semibold text-[var(--color-accent)]">Create or join an organisation</Link>.
        </p>
      )}

      <div className="grid gap-4 sm:grid-cols-2">
        {organisations.map((organisation) => (
          <section key={organisation.id} className="space-y-3 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <div>
              <h2 className="text-lg font-bold text-[var(--color-text)]">{organisation.name}</h2>
              <p className="text-xs text-[var(--color-text-secondary)]">{organisation.reference} · {roleLabels[organisation.role] ?? organisation.role}</p>
            </div>
            <div className="flex flex-wrap gap-2 text-xs">
              {organisation.requires_order_approval
                ? <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 font-semibold text-[var(--color-accent)]">Approval required</span>
                : <span className="rounded-full bg-[var(--color-success)]/10 px-3 py-1 font-semibold text-[var(--color-success)]">Direct ordering</span>}
              {organisation.status !== "active" && <span className="rounded-full bg-[var(--color-danger)]/10 px-3 py-1 font-semibold text-[var(--color-danger)]">Suspended</span>}
              {organisation.pending_approvals > 0 && <span className="rounded-full bg-[var(--color-warning)]/10 px-3 py-1 font-semibold text-[var(--color-warning)]">{organisation.pending_approvals} awaiting approval</span>}
            </div>
            <div className="flex flex-wrap gap-2">
              {organisation.abilities.view_menus && (
                <Link to={`/account/corporate/${organisation.id}/menu`} className="inline-flex min-h-11 items-center rounded-xl border px-4 text-sm font-semibold no-underline" style={{ borderColor: "var(--color-border)", color: "var(--color-text)" }}>Weekly menu</Link>
              )}
              {organisation.abilities.view_orders && (
                <Link to={`/account/corporate/${organisation.id}/orders`} className="inline-flex min-h-11 items-center rounded-xl border px-4 text-sm font-semibold no-underline" style={{ borderColor: "var(--color-border)", color: "var(--color-text)" }}>Orders{organisation.open_orders > 0 ? ` (${organisation.open_orders})` : ""}</Link>
              )}
              {organisation.abilities.place_orders && (
                <Link to={`/account/corporate/${organisation.id}/orders/new`} className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline">New meal order</Link>
              )}
              <Link to={`/account/organisations/${organisation.id}/contracts`} className="inline-flex min-h-11 items-center rounded-xl border px-4 text-sm font-semibold no-underline" style={{ borderColor: "var(--color-border)", color: "var(--color-text)" }}>Contracts</Link>
            </div>
          </section>
        ))}
      </div>
    </main>
  );
}

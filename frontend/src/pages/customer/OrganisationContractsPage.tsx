import { useCallback, useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { organisationContractsApi } from "@/lib/contracts";

interface OrgContract {
  id: number;
  reference: string;
  title: string;
  contract_type: string;
  status: string;
  start_date: string | null;
  end_date: string | null;
  billing_frequency: string;
  payment_terms: string | null;
  payment_terms_days: number | null;
  next_scheduled_service: string | null;
  plans: { id: number; reference: string; name: string; meal_type: string; menu_name: string; status: string; frequency: string; default_quantity: number }[];
  locations: { id: number; label: string; address: string | null }[];
}

interface OrgOccurrence {
  id: number;
  reference: string;
  service_date: string | null;
  meal_type: string;
  menu_name: string;
  location: string | null;
  plan: string | null;
  planned_quantity: number;
  confirmed_quantity: number | null;
  confirmation_status: string;
  confirmation_deadline: string | null;
  operational_status: string;
  order: { order_number: string; status: string } | null;
}

function label(value: string | null | undefined): string {
  if (!value) return "—";
  return value.replace(/_/g, " ").replace(/\b\w/g, (character) => character.toUpperCase());
}

function formatDate(value: string | null | undefined): string {
  if (!value) return "—";
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString();
}

export default function OrganisationContractsPage() {
  const { organisationId } = useParams<{ organisationId: string }>();
  const id = Number(organisationId);

  const [contracts, setContracts] = useState<OrgContract[]>([]);
  const [occurrences, setOccurrences] = useState<OrgOccurrence[]>([]);
  const [quantities, setQuantities] = useState<Record<number, string>>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [contractsResponse, occurrencesResponse] = await Promise.all([
        organisationContractsApi.list(id),
        organisationContractsApi.occurrences(id, { per_page: 50 }),
      ]);
      setContracts(contractsResponse.data.data ?? []);
      setOccurrences(occurrencesResponse.data.data ?? []);
    } catch {
      setError("We could not load your contracts. Please sign in again or contact your account owner.");
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => {
    if (Number.isFinite(id)) void load();
  }, [id, load]);

  async function confirm(occurrence: OrgOccurrence) {
    const raw = quantities[occurrence.id] ?? String(occurrence.confirmed_quantity ?? occurrence.planned_quantity);
    const quantity = Number(raw);
    if (!Number.isFinite(quantity) || quantity < 1) {
      setError("Enter a confirmed quantity of at least one meal.");
      return;
    }

    setBusy(occurrence.id);
    setError("");
    setNotice("");
    try {
      await organisationContractsApi.confirm(id, occurrence.id, quantity);
      setNotice(`Quantity confirmed for ${formatDate(occurrence.service_date)}.`);
      await load();
    } catch (caught: unknown) {
      const message = (caught as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message ?? "The quantity could not be confirmed.");
    } finally {
      setBusy(null);
    }
  }

  return (
    <main className="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
      <div>
        <Link to="/account/corporate" className="text-sm font-semibold text-[var(--color-accent)]">← Corporate meals</Link>
        <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Contracts & recurring meals</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Review your agreed service plans, confirm meal quantities and follow upcoming deliveries.</p>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {notice && <p className="rounded-xl bg-[var(--color-success)]/10 p-4 text-sm text-[var(--color-success)]">{notice}</p>}
      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading your contracts…</p>}

      {!loading && contracts.length === 0 && (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>
          No active service contract is recorded for this organisation yet.
        </p>
      )}

      {contracts.map((contract) => (
        <section key={contract.id} className="space-y-3 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h2 className="text-lg font-bold text-[var(--color-text)]">{contract.title}</h2>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {contract.reference} · {label(contract.contract_type)} · {formatDate(contract.start_date)} → {contract.end_date ? formatDate(contract.end_date) : "open-ended"}
              </p>
            </div>
            <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-semibold text-[var(--color-accent)]">{label(contract.status)}</span>
          </div>

          <div className="flex flex-wrap gap-2 text-xs text-[var(--color-text-secondary)]">
            <span className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1">Billing: {label(contract.billing_frequency)}</span>
            {contract.payment_terms_days != null && <span className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1">Payment: {contract.payment_terms_days} days</span>}
            {contract.next_scheduled_service && <span className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1">Next service: {formatDate(contract.next_scheduled_service)}</span>}
          </div>

          <div className="grid gap-2 sm:grid-cols-2">
            {contract.plans.map((plan) => (
              <div key={plan.id} className="rounded-xl border p-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
                <p className="font-semibold text-[var(--color-text)]">{plan.name}</p>
                <p className="text-xs text-[var(--color-text-secondary)]">{plan.reference} · {label(plan.meal_type)} · {plan.menu_name}</p>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{label(plan.frequency)} · {plan.default_quantity} meals · {label(plan.status)}</p>
              </div>
            ))}
          </div>
        </section>
      ))}

      {!loading && occurrences.length > 0 && (
        <section className="space-y-3 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
          <h2 className="text-lg font-bold text-[var(--color-text)]">Upcoming service dates</h2>
          <div className="space-y-3">
            {occurrences.map((occurrence) => (
              <div key={occurrence.id} className="rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <p className="font-semibold text-[var(--color-text)]">{formatDate(occurrence.service_date)} · {label(occurrence.meal_type)}</p>
                    <p className="text-xs text-[var(--color-text-secondary)]">
                      {occurrence.plan ?? "—"} · {occurrence.menu_name}{occurrence.location ? ` · ${occurrence.location}` : ""}
                    </p>
                  </div>
                  <div className="flex flex-wrap gap-2 text-xs">
                    <span className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1">Planned {occurrence.planned_quantity}</span>
                    <span className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1">{label(occurrence.confirmation_status)}</span>
                    {occurrence.order && <span className="rounded-full bg-[var(--color-surface-secondary)] px-3 py-1">Order {occurrence.order.order_number}</span>}
                  </div>
                </div>

                {occurrence.order === null && occurrence.operational_status !== "cancelled" && (
                  <div className="mt-3 flex flex-wrap items-end gap-2">
                    <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
                      Confirmed quantity
                      <input
                        className="mt-1 block w-28 rounded-xl border bg-[var(--color-surface)] px-3 py-2 text-sm text-[var(--color-text)]"
                        style={{ borderColor: "var(--color-border)" }}
                        type="number"
                        min={1}
                        value={quantities[occurrence.id] ?? String(occurrence.confirmed_quantity ?? occurrence.planned_quantity)}
                        onChange={(event) => setQuantities({ ...quantities, [occurrence.id]: event.target.value })}
                      />
                    </label>
                    <button
                      type="button"
                      onClick={() => void confirm(occurrence)}
                      disabled={busy === occurrence.id}
                      className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white disabled:opacity-60"
                    >
                      {busy === occurrence.id ? "Confirming…" : "Confirm quantity"}
                    </button>
                    {occurrence.confirmation_deadline && (
                      <span className="pb-2 text-xs text-[var(--color-text-secondary)]">Cut-off {formatDate(occurrence.confirmation_deadline)}</span>
                    )}
                  </div>
                )}
              </div>
            ))}
          </div>
        </section>
      )}
    </main>
  );
}

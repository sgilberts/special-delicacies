import { useCallback, useEffect, useState } from "react";
import api from "@/lib/api";

type Organisation = {
  id: number;
  reference: string;
  name: string;
  status: string;
  requires_order_approval: boolean;
  approval_policy_updated_at: string | null;
  approval_policy_updated_by: string | null;
};

/**
 * Staff management of `organisations.requires_order_approval`. Only staff with
 * the corporate manage permission receive the list; every change records the
 * staff member and time on the organisation and in the audit log.
 */
export default function OrganisationApprovalPolicyPanel() {
  const [organisations, setOrganisations] = useState<Organisation[]>([]);
  const [search, setSearch] = useState("");
  const [busyId, setBusyId] = useState<number | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    try {
      const response = await api.get<{ data: Organisation[] }>("/admin/organisations", { params: { per_page: 100 } });
      setOrganisations(response.data.data);
      setError("");
    } catch {
      // Without the manage permission the panel stays hidden.
      setOrganisations([]);
    }
  }, []);

  useEffect(() => { void load(); }, [load]);

  async function toggle(organisation: Organisation) {
    setBusyId(organisation.id);
    setError("");
    setNotice("");
    try {
      const response = await api.put<{ data: Organisation; message: string }>(`/admin/organisations/${organisation.id}/approval-policy`, {
        requires_order_approval: !organisation.requires_order_approval,
      });
      setOrganisations((current) => current.map((row) => (row.id === organisation.id ? response.data.data : row)));
      setNotice(response.data.message);
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "The approval policy could not be changed.");
    } finally {
      setBusyId(null);
    }
  }

  if (organisations.length === 0 && !search) return null;

  const term = search.trim().toLowerCase();
  const rows = term
    ? organisations.filter((row) => row.name.toLowerCase().includes(term) || row.reference.toLowerCase().includes(term))
    : organisations;

  return (
    <section className="space-y-3 rounded-2xl border bg-[var(--color-surface)] p-4" style={{ borderColor: "var(--color-border)" }}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h2 className="font-bold text-[var(--color-text)]">Organisation approval policy</h2>
          <p className="text-xs text-[var(--color-text-secondary)]">Requires approval: representatives submit, a different authorised representative approves.</p>
        </div>
        <input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search organisations"
          className="min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-3 text-sm sm:w-64" style={{ borderColor: "var(--color-border)" }} />
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}
      {notice && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm text-[var(--color-success)]">{notice}</p>}

      <ul className="divide-y" style={{ borderColor: "var(--color-border)" }}>
        {rows.map((organisation) => (
          <li key={organisation.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
            <div className="min-w-0">
              <p className="truncate text-sm font-semibold text-[var(--color-text)]">{organisation.name}</p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {organisation.reference} · {organisation.status}
                {organisation.approval_policy_updated_at
                  ? ` · changed by ${organisation.approval_policy_updated_by ?? "staff"} on ${new Date(organisation.approval_policy_updated_at).toLocaleDateString()}`
                  : " · default policy"}
              </p>
            </div>
            <button type="button" disabled={busyId === organisation.id} onClick={() => void toggle(organisation)}
              aria-pressed={organisation.requires_order_approval}
              className={`min-h-10 rounded-xl border px-3 text-sm font-semibold disabled:opacity-50 ${organisation.requires_order_approval ? "bg-[var(--color-accent)] text-white" : "bg-[var(--color-background)] text-[var(--color-text)]"}`}
              style={{ borderColor: "var(--color-border)" }}>
              {organisation.requires_order_approval ? "Approval required" : "Direct ordering"}
            </button>
          </li>
        ))}
        {rows.length === 0 && <li className="py-2 text-sm text-[var(--color-text-secondary)]">No organisation matches that search.</li>}
      </ul>
    </section>
  );
}
